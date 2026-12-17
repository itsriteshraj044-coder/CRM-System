<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Audit;
use App\Services\Meta\WebhookProcessor;

/** Super admin: Meta API usage, webhook event processing and per-organization connection health. */
final class IntegrationHealthController extends Controller
{
    protected string $layout = 'layouts/admin';

    public function index(Request $request): Response
    {
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $api = DB::first(
            'SELECT COUNT(*) total, SUM(status_code >= 400 OR status_code = 0) errors, ROUND(AVG(duration_ms)) avg_ms FROM meta_api_logs WHERE created_at >= ?',
            [$since]
        );
        $events = [];
        foreach (DB::select('SELECT status, COUNT(*) c FROM meta_webhook_events WHERE received_at >= ? GROUP BY status', [$since]) as $r) {
            $events[$r['status']] = (int) $r['c'];
        }
        $hourly = DB::select(
            "SELECT DATE_FORMAT(received_at, '%Y-%m-%d %H:00') h, COUNT(*) c, SUM(status = 'failed') f FROM meta_webhook_events WHERE received_at >= ? GROUP BY h ORDER BY h",
            [$since]
        );
        $labels = $ok = $fail = [];
        $map = [];
        foreach ($hourly as $h) {
            $map[$h['h']] = $h;
        }
        for ($i = 23; $i >= 0; $i--) {
            $k = gmdate('Y-m-d H:00', time() - $i * 3600);
            $labels[] = gmdate('H:00', time() - $i * 3600);
            $ok[] = (int) ($map[$k]['c'] ?? 0) - (int) ($map[$k]['f'] ?? 0);
            $fail[] = (int) ($map[$k]['f'] ?? 0);
        }
        $orgs = DB::select(
            "SELECT o.id, o.name, o.status AS org_status,
                    (SELECT COUNT(*) FROM meta_accounts a WHERE a.organization_id = o.id) accounts,
                    (SELECT COUNT(*) FROM meta_accounts a WHERE a.organization_id = o.id AND a.status <> 'active') bad_accounts,
                    (SELECT MIN(a.token_expires_at) FROM meta_accounts a WHERE a.organization_id = o.id) token_expires,
                    (SELECT COUNT(*) FROM meta_pages p WHERE p.organization_id = o.id AND p.is_selected = 1) pages,
                    (SELECT COUNT(*) FROM meta_pages p WHERE p.organization_id = o.id AND p.is_selected = 1 AND (p.status = 'error' OR p.is_subscribed = 0)) bad_pages,
                    (SELECT MAX(l.created_at) FROM meta_lead_sync_logs l WHERE l.organization_id = o.id AND l.status = 'synced') last_lead,
                    (SELECT COUNT(*) FROM meta_lead_sync_logs l WHERE l.organization_id = o.id AND l.status = 'failed' AND l.created_at >= ?) failed_24h
             FROM organizations o WHERE o.deleted_at IS NULL AND EXISTS (SELECT 1 FROM meta_accounts a WHERE a.organization_id = o.id)
             ORDER BY bad_pages DESC, bad_accounts DESC, o.name",
            [$since]
        );
        $statusFilter = $request->str('status');
        $q = DB::table('meta_webhook_events', 'e')
            ->select('e.id', 'e.organization_id', 'e.page_id', 'e.leadgen_id', 'e.status', 'e.attempts', 'e.error', 'e.signature_valid', 'e.received_at', 'e.next_attempt_at', 'o.name AS org_name')
            ->join('LEFT JOIN organizations o ON o.id = e.organization_id')
            ->orderBy('e.id', 'DESC');
        if (in_array($statusFilter, ['pending', 'processing', 'processed', 'failed', 'ignored', 'duplicate'], true)) {
            $q->where('e.status', $statusFilter);
        }
        $p = $q->paginate($request->int('page', 1), 30);
        $apiErrors = DB::select('SELECT l.*, o.name org_name FROM meta_api_logs l LEFT JOIN organizations o ON o.id = l.organization_id WHERE l.status_code >= 400 OR l.status_code = 0 ORDER BY l.id DESC LIMIT 15');
        $topEndpoints = DB::select('SELECT endpoint, COUNT(*) c, ROUND(AVG(duration_ms)) ms FROM meta_api_logs WHERE created_at >= ? GROUP BY endpoint ORDER BY c DESC LIMIT 8', [$since]);
        $cron = DB::first("SELECT created_at, status FROM cron_runs ORDER BY id DESC LIMIT 1");

        return $this->view('admin/health/index', [
            'title' => 'Integration health', 'api' => $api, 'events' => $events, 'labels' => $labels, 'ok' => $ok, 'fail' => $fail,
            'orgs' => $orgs, 'p' => $p, 'apiErrors' => $apiErrors, 'topEndpoints' => $topEndpoints, 'statusFilter' => $statusFilter, 'cron' => $cron,
        ]);
    }

    public function retryEvent(Request $request, int $id): Response
    {
        $ev = DB::first('SELECT * FROM meta_webhook_events WHERE id = ?', [$id]) ?? throw new HttpException(404);
        if (!(int) $ev['signature_valid'] || !$ev['leadgen_id']) {
            throw new HttpException(422, 'Only valid leadgen events can be retried.');
        }
        DB::update('meta_webhook_events', ['status' => 'failed', 'attempts' => 0, 'next_attempt_at' => null], ['id' => $id]);
        $res = WebhookProcessor::process($id);
        Audit::log('platform.meta_event_retry', 'meta_webhook_event', $id, "Retried webhook event: $res");
        return $this->done($request, "Event #$id processed: $res", '/admin/integration-health');
    }

    public function retryFailed(Request $request): Response
    {
        DB::query("UPDATE meta_webhook_events SET next_attempt_at = UTC_TIMESTAMP(), attempts = LEAST(attempts, ?) WHERE status = 'failed' AND signature_valid = 1 AND leadgen_id IS NOT NULL", [WebhookProcessor::MAX_ATTEMPTS - 1]);
        $res = WebhookProcessor::retryDue(200);
        Audit::log('platform.meta_retry_failed', null, null, 'Retried failed webhook events', $res);
        return $this->redirect('/admin/integration-health', "Retried: {$res['processed']} processed, {$res['failed']} still failing.");
    }
}
