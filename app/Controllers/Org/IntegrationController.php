<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Http;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\Audit;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;
use App\Services\Comm\SmtpClient;

/**
 * Organization integrations hub: SMTP email, WhatsApp Business Cloud API, SMS gateway.
 * Credentials are encrypted (AES-256-GCM) and never rendered back – only masked.
 */
final class IntegrationController extends Controller
{
    public const MODULE = ['smtp' => 'email', 'whatsapp' => 'whatsapp', 'sms' => 'sms'];
    public const SECRETS = ['smtp' => ['password'], 'whatsapp' => ['access_token'], 'sms' => ['auth_token', 'api_key']];
    public const NAMES = ['smtp' => 'SMTP Email', 'whatsapp' => 'WhatsApp Business', 'sms' => 'SMS Gateway'];

    public function index(Request $request): Response
    {
        Auth::authorize('integrations.view');
        $rows = [];
        foreach (DB::select('SELECT * FROM integrations WHERE organization_id = ?', [Tenant::id()]) as $r) {
            $cfg = Crypto::decryptArray($r['config']);
            foreach (self::SECRETS[$r['provider']] ?? [] as $s) {
                $cfg[$s . '_masked'] = Crypto::mask($cfg[$s] ?? '');
                unset($cfg[$s]);
            }
            $r['config'] = $cfg;
            $rows[$r['provider']] = $r;
        }
        $meta = null;
        if (Modules::enabled('meta_leads')) {
            $meta = [
                'accounts' => (int) DB::value("SELECT COUNT(*) FROM meta_accounts WHERE organization_id = ? AND status = 'active'", [Tenant::id()]),
                'broken' => (int) DB::value("SELECT COUNT(*) FROM meta_accounts WHERE organization_id = ? AND status <> 'active'", [Tenant::id()]),
                'pages' => (int) DB::value('SELECT COUNT(*) FROM meta_pages WHERE organization_id = ? AND is_selected = 1', [Tenant::id()]),
                'forms' => (int) DB::value('SELECT COUNT(*) FROM meta_forms WHERE organization_id = ? AND is_enabled = 1', [Tenant::id()]),
            ];
        }
        $platformMail = Settings::platform('mail.driver', 'none') !== 'none';
        return $this->view('org/integrations/index', [
            'title' => 'Integrations', 'rows' => $rows, 'meta' => $meta, 'platformMail' => $platformMail,
            'modules' => ['email' => Modules::enabled('email'), 'whatsapp' => Modules::enabled('whatsapp'), 'sms' => Modules::enabled('sms'), 'api' => Modules::enabled('api')],
            'canManage' => Auth::can('integrations.manage'),
        ]);
    }

    public function save(Request $request, string $provider): Response
    {
        $this->guard($provider);
        $existing = DB::first('SELECT * FROM integrations WHERE organization_id = ? AND provider = ?', [Tenant::id(), $provider]);
        $old = $existing ? Crypto::decryptArray($existing['config']) : [];
        $cfg = $this->validated($request, $provider, $old);
        $data = ['name' => self::NAMES[$provider], 'config' => Crypto::encryptArray($cfg), 'is_active' => $request->bool('is_active') || !$request->has('is_active') ? 1 : 0, 'updated_at' => DB::now()];
        if ($existing) {
            if (json_encode($cfg) !== json_encode($old)) {
                $data['status'] = 'not_configured';
                $data['last_error'] = null;
            }
            DB::update('integrations', $data, ['id' => $existing['id'], 'organization_id' => Tenant::id()]);
        } else {
            DB::insert('integrations', $data + ['organization_id' => Tenant::id(), 'provider' => $provider, 'status' => 'not_configured', 'created_at' => DB::now()]);
        }
        Audit::log('integration.saved', 'integration', null, self::NAMES[$provider] . ' settings updated');
        return $this->done($request, self::NAMES[$provider] . ' settings saved. Use “Test” to verify the connection.', '/integrations');
    }

    public function test(Request $request, string $provider): Response
    {
        $this->guard($provider);
        $int = Channels::integration($provider);
        if (!$int || !$int['config']) {
            return $this->result($request, $provider, false, 'Save the settings first.', false);
        }
        $c = $int['config'];
        try {
            switch ($provider) {
                case 'smtp':
                    (new SmtpClient((string) $c['host'], (int) $c['port'], (string) $c['encryption'], (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), 20, true))->test();
                    if (!$int['is_active']) {
                        return $this->result($request, $provider, true, 'Connected and authenticated. Activate the integration to send emails through it.');
                    }
                    $res = Mailer::send(user()['email'], 'Test email from your CRM', '<p>Your SMTP settings work. Emails from the CRM will be sent through <strong>' . e($c['host']) . '</strong>.</p>', ['user_id' => Auth::id()]);
                    if (!$res['ok']) {
                        throw new \RuntimeException((string) $res['error']);
                    }
                    return $this->result($request, $provider, true, 'Connected. A test email was sent to ' . user()['email'] . '.');
                case 'whatsapp':
                    $to = preg_replace('/\D+/', '', $request->str('to'));
                    if ($to !== '') {
                        if (!$int['is_active']) {
                            throw new \RuntimeException('Activate the integration before sending a test message.');
                        }
                        $tpl = $request->str('template', 'hello_world');
                        $res = Channels::whatsapp($to, ['template' => $tpl, 'language' => $request->str('language', 'en_US')], ['user_id' => Auth::id()]);
                        if (!$res['ok']) {
                            throw new \RuntimeException((string) $res['error']);
                        }
                        return $this->result($request, $provider, true, "Test template \"$tpl\" sent to +$to.");
                    }
                    $ver = Settings::platform('meta.graph_version', 'v24.0');
                    $r = Http::get("https://graph.facebook.com/$ver/" . rawurlencode((string) $c['phone_number_id']), ['fields' => 'display_phone_number,verified_name,quality_rating'], ['headers' => ['Authorization: Bearer ' . $c['access_token']]]);
                    if ($r['status'] !== 200 || empty($r['json']['display_phone_number'])) {
                        throw new \RuntimeException($r['json']['error']['message'] ?? ($r['error'] ?: 'Graph API HTTP ' . $r['status']));
                    }
                    return $this->result($request, $provider, true, 'Connected to ' . ($r['json']['verified_name'] ?? 'WhatsApp') . ' (' . $r['json']['display_phone_number'] . ').');
                case 'sms':
                    $to = $request->str('to');
                    if (!preg_match('/^\+?[0-9]{8,15}$/', $to)) {
                        throw new ValidationException(['to' => 'Enter a phone number with country code to receive the test SMS.']);
                    }
                    if (!$int['is_active']) {
                        throw new \RuntimeException('Activate the integration before sending a test SMS.');
                    }
                    $res = Channels::sms($to, 'Test SMS from ' . (Tenant::org()['name'] ?? 'your CRM') . '. Your gateway works.', ['user_id' => Auth::id()]);
                    if (!$res['ok']) {
                        throw new \RuntimeException((string) $res['error']);
                    }
                    return $this->result($request, $provider, true, "Test SMS sent to $to.");
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->result($request, $provider, false, $e->getMessage());
        }
        throw new HttpException(404);
    }

    public function disconnect(Request $request, string $provider): Response
    {
        $this->guard($provider);
        DB::update('integrations', ['config' => null, 'is_active' => 0, 'status' => 'not_configured', 'last_error' => null, 'updated_at' => DB::now()], ['organization_id' => Tenant::id(), 'provider' => $provider]);
        Audit::log('integration.disconnected', 'integration', null, self::NAMES[$provider] . ' disconnected');
        return $this->done($request, self::NAMES[$provider] . ' disconnected and credentials removed.', '/integrations');
    }

    public function messages(Request $request): Response
    {
        Auth::authorize('integrations.view');
        $q = (new \App\Core\QueryBuilder('message_logs', 'm'))->select('m.*', 'u.name AS user_name')->join('LEFT JOIN users u ON u.id = m.user_id')->where('m.organization_id', Tenant::id());
        if (in_array($ch = $request->str('channel'), ['email', 'whatsapp', 'sms'], true)) {
            $q->where('m.channel', $ch);
        }
        if (in_array($st = $request->str('status'), ['queued', 'sent', 'failed', 'delivered', 'read'], true)) {
            $q->where('m.status', $st);
        }
        $q->search(['m.recipient', 'm.subject'], $request->str('q'))->orderBy('m.id', 'DESC');
        return $this->view('org/integrations/messages', ['title' => 'Message log', 'p' => $q->paginate($request->int('page', 1), 30), 'filters' => $request->query]);
    }

    // ------------------------------------------------------------------

    private function guard(string $provider): void
    {
        Auth::authorize('integrations.manage');
        if (!isset(self::MODULE[$provider])) {
            throw new HttpException(404);
        }
        if (!Modules::enabled(self::MODULE[$provider])) {
            throw new HttpException(403, self::NAMES[$provider] . ' is not included in your plan.');
        }
    }

    private function result(Request $request, string $provider, bool $ok, string $message, bool $record = true): Response
    {
        if ($record) {
            DB::update('integrations', ['status' => $ok ? 'connected' : 'error', 'last_tested_at' => DB::now(), 'last_error' => $ok ? null : mb_substr($message, 0, 1000)], ['organization_id' => Tenant::id(), 'provider' => $provider]);
        }
        if ($request->wantsJson()) {
            return $this->json(['ok' => $ok, 'message' => $ok ? $message : 'Test failed: ' . $message], $ok ? 200 : 422);
        }
        return $this->redirect('/integrations', $ok ? $message : 'Test failed: ' . $message, $ok ? 'success' : 'error');
    }

    private function validated(Request $request, string $provider, array $old): array
    {
        $in = $request->all();
        $keepSecret = function (string $k) use ($in, $old) {
            $v = trim((string) ($in[$k] ?? ''));
            return $v !== '' ? $v : ($old[$k] ?? '');
        };
        switch ($provider) {
            case 'smtp':
                $v = Validator::validate($in, [
                    'host' => 'required|max:190|regex:/^[A-Za-z0-9.-]+$/', 'port' => 'required|integer|in:' . implode(',', SmtpClient::PUBLIC_PORTS), 'encryption' => 'required|in:tls,ssl,none',
                    'username' => 'nullable|max:190', 'from_email' => 'required|email', 'from_name' => 'required|max:120',
                ], ['from_email' => 'From email', 'from_name' => 'From name']);
                return ['host' => $v['host'], 'port' => (int) $v['port'], 'encryption' => $v['encryption'], 'username' => (string) ($v['username'] ?? ''),
                    'password' => $keepSecret('password'), 'from_email' => $v['from_email'], 'from_name' => $v['from_name']];
            case 'whatsapp':
                $v = Validator::validate($in, ['phone_number_id' => 'required|regex:/^\d{5,30}$/', 'business_account_id' => 'nullable|regex:/^\d{5,30}$/'], ['phone_number_id' => 'Phone number ID', 'business_account_id' => 'WhatsApp Business Account ID']);
                $token = $keepSecret('access_token');
                if ($token === '') {
                    throw new ValidationException(['access_token' => 'Access token is required.']);
                }
                return ['phone_number_id' => $v['phone_number_id'], 'business_account_id' => (string) ($v['business_account_id'] ?? ''), 'access_token' => $token];
            case 'sms':
                $driver = ($in['driver'] ?? 'http') === 'twilio' ? 'twilio' : 'http';
                if ($driver === 'twilio') {
                    $v = Validator::validate($in, ['account_sid' => 'required|regex:/^AC[0-9a-fA-F]{32}$/', 'from' => 'required|max:40'], ['account_sid' => 'Account SID', 'from' => 'From number / sender']);
                    $tok = $keepSecret('auth_token');
                    if ($tok === '') {
                        throw new ValidationException(['auth_token' => 'Auth token is required.']);
                    }
                    return ['driver' => 'twilio', 'account_sid' => $v['account_sid'], 'auth_token' => $tok, 'from' => $v['from']];
                }
                $v = Validator::validate($in, [
                    'url' => 'required|url|max:500', 'method' => 'required|in:GET,POST', 'format' => 'required|in:form,json',
                    'params' => 'nullable|max:2000', 'headers' => 'nullable|max:2000', 'sender' => 'nullable|max:40', 'success_contains' => 'nullable|max:120',
                ], ['url' => 'Gateway URL']);
                if (!str_starts_with(strtolower($v['url']), 'https://')) {
                    throw new ValidationException(['url' => 'Gateway URL must use HTTPS.']);
                }
                try {
                    // Placeholders never sit in the host part, so filling them with dummies keeps the host intact.
                    \App\Core\Http::publicTarget(strtr($v['url'], ['{to}' => '0', '{message}' => 'x', '{sender}' => 'x', '{api_key}' => 'x']));
                } catch (\RuntimeException $e) {
                    throw new ValidationException(['url' => 'Gateway URL: ' . $e->getMessage()]);
                }
                return ['driver' => 'http', 'url' => $v['url'], 'method' => $v['method'], 'format' => $v['format'], 'params' => (string) ($v['params'] ?? ''),
                    'headers' => (string) ($v['headers'] ?? ''), 'sender' => (string) ($v['sender'] ?? ''), 'api_key' => $keepSecret('api_key'), 'success_contains' => (string) ($v['success_contains'] ?? '')];
        }
        throw new HttpException(404);
    }
}
