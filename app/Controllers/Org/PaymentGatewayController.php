<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\Audit;
use App\Services\OnlinePayments;

/**
 * Online Payments settings (/payment-gateways, permission payments.manage): Razorpay and Stripe credentials.
 * Secrets are stored encrypted and never rendered back (a blank field keeps the saved value).
 */
final class PaymentGatewayController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('payments.manage');
        $gateways = [];
        foreach (OnlinePayments::GATEWAYS as $gw => $label) {
            $row = OnlinePayments::gateway($gw);
            $cfg = $row['config'] ?? [];
            $saved = [];
            foreach (OnlinePayments::SECRETS[$gw] as $s) {
                $saved[$s] = !empty($cfg[$s]);
            }
            $gateways[$gw] = [
                'label' => $label,
                'row' => $row ? ['is_active' => (bool) $row['is_active'], 'last_webhook_at' => $row['last_webhook_at'], 'updated_at' => $row['updated_at']] : null,
                'key_id' => $gw === 'razorpay' ? (string) ($cfg['key_id'] ?? '') : '',
                'saved' => $saved,
                'mode' => OnlinePayments::mode($gw, $cfg),
                'configured' => OnlinePayments::configured($row),
                'webhook_url' => $row ? OnlinePayments::webhookUrl($gw, (string) $row['webhook_key']) : null,
            ];
        }
        $recent = DB::select(
            'SELECT a.id, a.gateway, a.amount, a.currency, a.status, a.gateway_payment_id, a.created_at, d.id AS document_id, d.number
             FROM payment_attempts a JOIN sales_documents d ON d.id = a.document_id AND d.organization_id = a.organization_id
             WHERE a.organization_id = ? ORDER BY a.id DESC LIMIT 15', [Tenant::id()]);
        return $this->view('org/payments/index', ['title' => 'Payment gateways', 'gateways' => $gateways, 'recent' => $recent]);
    }

    public function save(Request $request, string $gateway): Response
    {
        $this->guard($gateway);
        $existing = DB::first('SELECT * FROM payment_gateways WHERE organization_id = ? AND gateway = ?', [Tenant::id(), $gateway]);
        $old = $existing ? Crypto::decryptArray($existing['config']) : [];
        $cfg = $this->validated($request, $gateway, $old);
        $data = ['config' => Crypto::encryptArray($cfg), 'is_active' => $request->bool('is_active') ? 1 : 0, 'updated_at' => DB::now()];
        if ($existing) {
            DB::update('payment_gateways', $data, ['id' => $existing['id'], 'organization_id' => Tenant::id()]);
        } else {
            DB::insert('payment_gateways', $data + [
                'organization_id' => Tenant::id(), 'gateway' => $gateway, 'webhook_key' => Crypto::randomToken(24), 'created_at' => DB::now(),
            ]);
        }
        $changed = array_keys(array_filter($cfg, fn ($v, $k) => ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        Audit::log('payments.gateway_saved', 'payment_gateway', null, OnlinePayments::GATEWAYS[$gateway] . ' settings saved' . ($changed ? ' (changed: ' . implode(', ', $changed) . ')' : ''));
        return $this->done($request, OnlinePayments::GATEWAYS[$gateway] . ' settings saved.', '/payment-gateways');
    }

    /** Check the credentials with a harmless read call. */
    public function test(Request $request, string $gateway): Response
    {
        $this->guard($gateway);
        $row = OnlinePayments::gateway($gateway);
        $c = $row['config'] ?? [];
        $ok = false;
        $msg = 'Save the credentials first.';
        if ($gateway === 'razorpay' && !empty($c['key_id']) && !empty($c['key_secret'])) {
            $r = Http::get(OnlinePayments::RAZORPAY_API . '/orders', ['count' => 1], ['basic' => [(string) $c['key_id'], (string) $c['key_secret']]]);
            $ok = $r['status'] === 200;
            $msg = $ok ? 'Connected to Razorpay.' : 'Razorpay rejected the credentials: ' . ($r['json']['error']['description'] ?? ($r['error'] ?: 'HTTP ' . $r['status']));
        } elseif ($gateway === 'stripe' && !empty($c['secret_key'])) {
            $r = Http::get(OnlinePayments::STRIPE_API . '/balance', [], ['basic' => [(string) $c['secret_key'], '']]);
            $ok = $r['status'] === 200;
            $msg = $ok ? 'Connected to Stripe.' : 'Stripe rejected the key: ' . ($r['json']['error']['message'] ?? ($r['error'] ?: 'HTTP ' . $r['status']));
        }
        if ($request->wantsJson()) {
            return Response::json(['ok' => $ok, 'message' => $msg], $ok ? 200 : 422);
        }
        return $this->redirect('/payment-gateways', $msg, $ok ? 'success' : 'error');
    }

    public function disconnect(Request $request, string $gateway): Response
    {
        $this->guard($gateway);
        DB::delete('payment_gateways', ['organization_id' => Tenant::id(), 'gateway' => $gateway]);
        Audit::log('payments.gateway_disconnected', 'payment_gateway', null, OnlinePayments::GATEWAYS[$gateway] . ' disconnected and credentials removed');
        return $this->done($request, OnlinePayments::GATEWAYS[$gateway] . ' disconnected and credentials removed.', '/payment-gateways');
    }

    private function guard(string $gateway): void
    {
        Auth::authorize('payments.manage');
        if (!isset(OnlinePayments::GATEWAYS[$gateway])) {
            throw new HttpException(404);
        }
    }

    private function validated(Request $request, string $gateway, array $old): array
    {
        $in = $request->all();
        $str = fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $keep = fn (string $k): string => $str($k) !== '' ? $str($k) : (string) ($old[$k] ?? '');
        $errors = [];
        if ($gateway === 'razorpay') {
            $cfg = ['key_id' => $str('key_id'), 'key_secret' => $keep('key_secret'), 'webhook_secret' => $keep('webhook_secret')];
            if (!preg_match('/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/', $cfg['key_id'])) {
                $errors['key_id'] = 'Enter the Razorpay Key ID (starts with rzp_test_ or rzp_live_).';
            }
            if ($cfg['key_secret'] === '') {
                $errors['key_secret'] = 'Key secret is required.';
            }
        } else {
            $cfg = ['secret_key' => $keep('secret_key'), 'webhook_secret' => $keep('webhook_secret')];
            if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{10,255}$/', $cfg['secret_key'])) {
                $errors['secret_key'] = 'Enter a Stripe secret key (starts with sk_test_ / sk_live_, or a restricted rk_ key).';
            }
            if ($cfg['webhook_secret'] !== '' && !str_starts_with($cfg['webhook_secret'], 'whsec_')) {
                $errors['webhook_secret'] = 'The Stripe webhook signing secret starts with whsec_.';
            }
        }
        foreach ($cfg as $k => $v) {
            if (strlen($v) > 255 || preg_match('/[\x00-\x20]/', $v)) {
                $errors[$k] ??= 'This value is invalid.';
            }
        }
        if ($errors) {
            $safe = array_diff_key($in, array_flip(OnlinePayments::SECRETS[$gateway]));
            throw new ValidationException($errors, $safe);
        }
        return $cfg;
    }
}
