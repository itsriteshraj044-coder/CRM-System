<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\CustomFields;
use App\Services\Meta\LeadIngestor;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaConnection;
use App\Services\TenantGuard;

/** Integrations → Facebook & Instagram Leads (per organization). */
final class MetaController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('meta.view');
        $org = Tenant::id();
        $accounts = DB::select('SELECT a.*, u.name AS connected_by_name FROM meta_accounts a LEFT JOIN users u ON u.id = a.connected_by WHERE a.organization_id = ? ORDER BY a.id', [$org]);
        $pages = DB::select('SELECT * FROM meta_pages WHERE organization_id = ? ORDER BY is_selected DESC, name', [$org]);
        $forms = DB::select(
            'SELECT f.*, p.name AS page_name, p.is_selected, s.name AS status_name, r.name AS rule_name
             FROM meta_forms f JOIN meta_pages p ON p.id = f.meta_page_id
             LEFT JOIN lead_statuses s ON s.id = f.default_status_id LEFT JOIN lead_assignment_rules r ON r.id = f.assignment_rule_id
             WHERE f.organization_id = ? ORDER BY p.is_selected DESC, p.name, f.name',
            [$org]
        );
        $logs = DB::select(
            'SELECT l.*, f.name AS form_name, p.name AS page_name, ld.full_name FROM meta_lead_sync_logs l
             LEFT JOIN meta_forms f ON f.id = l.meta_form_id LEFT JOIN meta_pages p ON p.id = l.meta_page_id LEFT JOIN leads ld ON ld.id = l.lead_id
             WHERE l.organization_id = ? ORDER BY l.id DESC LIMIT 15',
            [$org]
        );
        $chart = DB::select(
            "SELECT DATE(created_at) d, SUM(meta_platform = 'fb') fb, SUM(meta_platform = 'ig') ig FROM leads
             WHERE organization_id = ? AND meta_lead_id IS NOT NULL AND created_at >= ? GROUP BY DATE(created_at) ORDER BY d",
            [$org, gmdate('Y-m-d', strtotime('-29 days'))]
        );
        return $this->view('org/meta/index', [
            'title' => 'Facebook & Instagram Leads',
            'configured' => MetaClient::configured(),
            'accounts' => $accounts, 'pages' => $pages, 'forms' => $forms, 'logs' => $logs, 'chart' => $chart,
            'stats' => MetaConnection::stats(),
            'webhookOk' => (bool) Settings::platform('meta.webhook_verified_at'),
            'lastPlatformWebhook' => Settings::platform('meta.last_webhook_at'),
            'pageLimit' => PlanLimits::limit('meta_pages'),
            'canManage' => Auth::can('meta.manage'),
            'statuses' => DB::select('SELECT id, name FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'rules' => DB::select('SELECT id, name FROM lead_assignment_rules WHERE organization_id = ? ORDER BY priority', [$org]),
            'products' => DB::select('SELECT id, name FROM products WHERE organization_id = ? AND is_active = 1 ORDER BY name', [$org]),
            'customFields' => CustomFields::for('lead'),
        ]);
    }

    /** Step 1: redirect to Facebook Login (OAuth) with a CSRF state bound to this org + user. */
    public function connect(Request $request): Response
    {
        Auth::authorize('meta.manage');
        if (!MetaClient::configured()) {
            return $this->redirect('/integrations/meta', 'The platform administrator has not configured the Meta App yet.', 'error');
        }
        $state = Crypto::randomToken(24);
        Session::put('meta_oauth', ['state' => $state, 'org' => Tenant::id(), 'user' => Auth::id(), 'at' => time()]);
        return Response::redirect(MetaClient::loginUrl($state));
    }

    /** Step 2: Facebook redirects back here with ?code&state. */
    public function callback(Request $request): Response
    {
        Auth::authorize('meta.manage');
        $saved = Session::pull('meta_oauth');
        $state = $request->str('state');
        if (!$saved || !hash_equals((string) $saved['state'], $state) || (int) $saved['org'] !== Tenant::id() || time() - (int) $saved['at'] > 900) {
            return $this->redirect('/integrations/meta', 'Facebook login could not be verified (state mismatch or expired). Please try again.', 'error');
        }
        if ($request->str('error') !== '') {
            return $this->redirect('/integrations/meta', 'Facebook authorization was cancelled: ' . $request->str('error_description', $request->str('error')), 'error');
        }
        $code = $request->str('code');
        if ($code === '') {
            return $this->redirect('/integrations/meta', 'No authorization code was returned by Facebook.', 'error');
        }
        try {
            MetaConnection::saveAuthorization($code);
        } catch (MetaApiException $e) {
            return $this->redirect('/integrations/meta', 'Facebook returned an error: ' . $e->getMessage(), 'error');
        }
        return $this->redirect('/integrations/meta#pages', 'Facebook connected. Select the Pages whose leads should flow into this CRM.');
    }

    public function savePages(Request $request): Response
    {
        Auth::authorize('meta.manage');
        $ids = TenantGuard::ids('meta_pages', (array) $request->input('pages', []));
        $messages = MetaConnection::selectPages($ids);
        return $this->redirect('/integrations/meta#pages', $messages ? implode(' · ', $messages) : 'No changes.');
    }

    public function refreshForms(Request $request, int $id): Response
    {
        Auth::authorize('meta.manage');
        TenantGuard::id('meta_pages', $id);
        try {
            $n = MetaConnection::syncForms($id);
            return $this->done($request, "$n lead form(s) synchronised.", '/integrations/meta#forms');
        } catch (MetaApiException $e) {
            $page = DB::first('SELECT * FROM meta_pages WHERE id = ?', [$id]);
            \App\Services\Meta\WebhookProcessor::pageError($page, $e);
            throw new HttpException(422, 'Meta API error: ' . $e->getMessage());
        }
    }

    public function resubscribe(Request $request, int $id): Response
    {
        Auth::authorize('meta.manage');
        TenantGuard::id('meta_pages', $id);
        $page = DB::first('SELECT * FROM meta_pages WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        try {
            $ok = MetaClient::subscribePage($page['page_id'], LeadIngestor::pageToken($page))
                && MetaClient::pageSubscribed($page['page_id'], LeadIngestor::pageToken($page));
            DB::update('meta_pages', ['is_subscribed' => $ok ? 1 : 0, 'subscribed_at' => DB::now(), 'status' => 'active', 'last_error' => $ok ? null : 'Subscription not confirmed'], ['id' => $id]);
            return $this->done($request, $ok ? 'Webhook subscription confirmed for ' . $page['name'] . '.' : 'Meta did not confirm the subscription.', '/integrations/meta#pages');
        } catch (MetaApiException $e) {
            \App\Services\Meta\WebhookProcessor::pageError($page, $e);
            throw new HttpException(422, 'Meta API error: ' . $e->getMessage());
        }
    }

    public function updateForm(Request $request, int $id): Response
    {
        Auth::authorize('meta.manage');
        TenantGuard::id('meta_forms', $id);
        $form = DB::first('SELECT * FROM meta_forms WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        $mapping = [];
        $allowed = array_merge(array_keys(LeadIngestor::MAPPABLE), array_map(fn ($f) => 'custom.' . $f['field_key'], CustomFields::for('lead')), ['__ignore', '']);
        foreach ((array) $request->input('mapping', []) as $q => $target) {
            if (is_string($q) && in_array($target, $allowed, true) && $target !== '') {
                $mapping[mb_substr($q, 0, 100)] = $target;
            }
        }
        $data = [
            'is_enabled' => $request->bool('is_enabled') ? 1 : 0,
            'default_status_id' => TenantGuard::id('lead_statuses', $request->input('default_status_id'), 'default_status_id', 'Status'),
            'default_product_id' => TenantGuard::id('products', $request->input('default_product_id'), 'default_product_id', 'Product'),
            'assignment_rule_id' => TenantGuard::id('lead_assignment_rules', $request->input('assignment_rule_id'), 'assignment_rule_id', 'Assignment rule'),
            'field_mapping' => $mapping,
            'updated_at' => DB::now(),
        ];
        DB::update('meta_forms', $data, ['id' => $id, 'organization_id' => Tenant::id()]);
        Audit::log('meta.form_updated', 'meta_form', $id, 'Updated lead form settings: ' . $form['name']);
        return $this->done($request, 'Form settings saved.', '/integrations/meta#forms');
    }

    public function syncNow(Request $request): Response
    {
        Auth::authorize('meta.manage');
        if (!\App\Core\RateLimiter::attempt('meta-sync:' . Tenant::id(), 6, 600)) {
            throw new HttpException(429, 'Sync was run recently. Please wait a few minutes.');
        }
        $days = max(1, min(90, $request->int('days', 2)));
        @set_time_limit(300);
        $stats = MetaConnection::reconcile(time() - $days * 86400, 'manual');
        Audit::log('meta.sync', null, null, "Manual Meta sync ($days days)", $stats);
        $msg = "Checked {$stats['forms']} form(s): {$stats['fetched']} lead(s) found, {$stats['created']} new, {$stats['duplicates']} already in CRM"
            . ($stats['skipped'] ? ", {$stats['skipped']} skipped" : '') . ($stats['errors'] ? '. Errors: ' . implode('; ', $stats['errors']) : '.');
        if ($request->wantsJson()) {
            return $this->json(['ok' => !$stats['errors'], 'message' => $msg, 'stats' => $stats]);
        }
        return $this->redirect('/integrations/meta', $msg, $stats['errors'] ? 'warning' : 'success');
    }

    public function checkAccount(Request $request, int $id): Response
    {
        Auth::authorize('meta.manage');
        $res = MetaConnection::checkAccount($id);
        try {
            MetaConnection::refreshPages($id);
        } catch (MetaApiException) {
        }
        $msg = $res['valid'] ? 'Connection is healthy' . ($res['expires_at'] ? ' (token valid until ' . fmt_date($res['expires_at']) . ')' : ' (token does not expire)') . '.' : 'Connection problem: ' . $res['error'];
        return $this->done($request, $msg, '/integrations/meta');
    }

    public function disconnect(Request $request, int $id): Response
    {
        Auth::authorize('meta.manage');
        MetaConnection::disconnect($id);
        return $this->redirect('/integrations/meta', 'Facebook account disconnected. Previously imported leads were kept.');
    }

    public function logs(Request $request): Response
    {
        Auth::authorize('meta.view');
        $q = DB::table('meta_lead_sync_logs')->where('organization_id', Tenant::id())->orderBy('id', 'DESC');
        $status = $request->str('status');
        if (in_array($status, ['synced', 'duplicate', 'failed', 'skipped'], true)) {
            $q->where('status', $status);
        }
        $p = $q->paginate($request->int('page', 1), 50);
        $formNames = [];
        foreach (DB::select('SELECT id, name FROM meta_forms WHERE organization_id = ?', [Tenant::id()]) as $f) {
            $formNames[$f['id']] = $f['name'];
        }
        $events = DB::select('SELECT id, leadgen_id, form_id, status, attempts, error, received_at, processed_at FROM meta_webhook_events WHERE organization_id = ? ORDER BY id DESC LIMIT 30', [Tenant::id()]);
        return $this->view('org/meta/logs', ['title' => 'Meta sync log', 'p' => $p, 'formNames' => $formNames, 'events' => $events, 'status' => $status]);
    }
}
