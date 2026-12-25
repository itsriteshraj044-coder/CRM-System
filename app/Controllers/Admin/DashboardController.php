<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Config;
use App\Core\DB;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Services\Audit;
use App\Services\DemoData;

/** Platform-wide KPIs for the super admin. */
final class DashboardController extends AdminController
{
    /** Feature modules added after the first release, shown in the "What's new" card. */
    public const NEW_MODULES = [
        'sales_docs' => ['file-text', '/quotes'], 'helpdesk' => ['life-buoy', '/tickets'], 'targets' => ['target', '/targets'],
        'inbox' => ['inbox', '/inbox'], 'campaigns' => ['megaphone', '/campaigns'], 'documents' => ['file-signature', '/documents'],
        'projects' => ['folder-kanban', '/projects'], 'online_payments' => ['credit-card', '/payment-gateways'], 'portal' => ['globe', '/portal-settings'],
    ];

    public function index(Request $request): Response
    {
        // A deploy uploads new database migrations; apply them the moment a super admin opens the dashboard so new
        // features work right away even when the server cron job is not set up yet.
        $migration = null;
        try {
            if (Migrator::pending() && Migrator::deployComplete()) {
                $applied = Migrator::run();
                if ($applied) {
                    Audit::log('system.migrate', 'system', null, 'Applied migrations from dashboard: ' . implode(', ', $applied));
                    $migration = ['success', 'Database updated: ' . count($applied) . ' new migration(s) applied (' . implode(', ', $applied) . '). New features are ready.'];
                }
            }
        } catch (\Throwable $e) {
            \App\Core\Logger::exception($e);
            $migration = ['error', 'Database update failed: ' . $e->getMessage() . ' — see System Status.'];
        }
        $features = Config::get('modules.features');
        $whatsNew = [];
        foreach (self::NEW_MODULES as $key => [$icon, $path]) {
            if (isset($features[$key])) {
                $whatsNew[] = ['label' => $features[$key][0], 'desc' => $features[$key][1], 'icon' => $icon, 'path' => $path];
            }
        }
        $demos = DB::select("SELECT id, name, slug, created_at FROM organizations WHERE deleted_at IS NULL AND slug LIKE 'demo-%' ORDER BY id DESC LIMIT 4");

        $byStatus = ['trial' => 0, 'active' => 0, 'suspended' => 0, 'cancelled' => 0];
        foreach (DB::select('SELECT status, COUNT(*) c FROM organizations WHERE deleted_at IS NULL GROUP BY status') as $r) {
            $byStatus[$r['status']] = (int) $r['c'];
        }
        $mrr = (float) DB::value(
            "SELECT COALESCE(SUM(CASE WHEN billing_cycle = 'yearly' THEN amount / 12 ELSE amount END), 0)
             FROM subscriptions s JOIN organizations o ON o.id = s.organization_id AND o.deleted_at IS NULL WHERE s.status = 'active'"
        );
        $kpi = [
            'orgs' => array_sum($byStatus),
            'users' => (int) DB::value('SELECT COUNT(*) FROM users u JOIN organizations o ON o.id = u.organization_id AND o.deleted_at IS NULL WHERE u.deleted_at IS NULL'),
            'leads_today' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE deleted_at IS NULL AND created_at >= ?', [gmdate('Y-m-d 00:00:00')]),
            'leads_30d' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE deleted_at IS NULL AND created_at >= ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]),
            'mrr' => $mrr,
            'open_invoices' => (int) DB::value("SELECT COUNT(*) FROM invoices WHERE status = 'open'"),
        ];

        // Leads per day (30 days)
        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $days[gmdate('Y-m-d', time() - $i * 86400)] = 0;
        }
        foreach (DB::select('SELECT DATE(created_at) d, COUNT(*) c FROM leads WHERE deleted_at IS NULL AND created_at >= ? GROUP BY DATE(created_at)', [gmdate('Y-m-d 00:00:00', time() - 29 * 86400)]) as $r) {
            if (isset($days[$r['d']])) {
                $days[$r['d']] = (int) $r['c'];
            }
        }
        // New organizations per month (6 months)
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[gmdate('Y-m', strtotime("first day of -$i month"))] = 0;
        }
        foreach (DB::select("SELECT DATE_FORMAT(created_at, '%Y-%m') m, COUNT(*) c FROM organizations WHERE created_at >= ? GROUP BY m", [gmdate('Y-m-01 00:00:00', strtotime('first day of -5 month'))]) as $r) {
            if (isset($months[$r['m']])) {
                $months[$r['m']] = (int) $r['c'];
            }
        }
        $byPlan = DB::select('SELECT COALESCE(p.name, "No plan") name, COUNT(*) c FROM organizations o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.deleted_at IS NULL GROUP BY p.name ORDER BY c DESC');

        $webhooks = ['processed' => 0, 'failed' => 0, 'pending' => 0, 'duplicate' => 0, 'ignored' => 0, 'processing' => 0];
        foreach (DB::select('SELECT status, COUNT(*) c FROM meta_webhook_events WHERE received_at >= ? GROUP BY status', [gmdate('Y-m-d H:i:s', time() - 86400)]) as $r) {
            $webhooks[$r['status']] = (int) $r['c'];
        }
        $metaAccounts = DB::first("SELECT SUM(status = 'active') ok, SUM(status <> 'active') bad FROM meta_accounts") ?: ['ok' => 0, 'bad' => 0];

        $recent = DB::select(
            'SELECT o.*, p.name AS plan_name, t.name AS template_name,
                    (SELECT COUNT(*) FROM users u WHERE u.organization_id = o.id AND u.deleted_at IS NULL) AS users_count,
                    (SELECT COUNT(*) FROM leads l WHERE l.organization_id = o.id AND l.deleted_at IS NULL) AS leads_count
             FROM organizations o LEFT JOIN plans p ON p.id = o.plan_id LEFT JOIN industry_templates t ON t.id = o.industry_template_id
             WHERE o.deleted_at IS NULL ORDER BY o.created_at DESC LIMIT 8'
        );
        $topOrgs = DB::select(
            'SELECT o.id, o.name, COUNT(l.id) c FROM organizations o JOIN leads l ON l.organization_id = o.id AND l.deleted_at IS NULL AND l.created_at >= ?
             WHERE o.deleted_at IS NULL GROUP BY o.id, o.name ORDER BY c DESC LIMIT 5',
            [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]
        );

        return $this->view('admin/dashboard/index', [
            'title' => 'Dashboard', 'kpi' => $kpi, 'byStatus' => $byStatus, 'days' => $days, 'months' => $months,
            'byPlan' => $byPlan, 'webhooks' => $webhooks, 'metaAccounts' => $metaAccounts, 'recent' => $recent, 'topOrgs' => $topOrgs,
            'migration' => $migration, 'whatsNew' => $whatsNew, 'demos' => $demos, 'profiles' => DemoData::PROFILES,
            'pendingMigrations' => count(Migrator::pending()),
        ]);
    }
}
