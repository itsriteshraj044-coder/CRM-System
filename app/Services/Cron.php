<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Logger;
use App\Core\Migrator;
use App\Core\Modules;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\Automation\Automation;
use App\Services\Meta\MetaConnection;
use App\Services\Meta\WebhookProcessor;

/**
 * Scheduler for shared hosting. Configure ONE cron job every 5 minutes (hPanel → Advanced → Cron Jobs):
 *   /usr/bin/php /home/<user>/domains/<domain>/public_html/cron/cron.php
 * Each task decides internally whether it is due (interval stored in platform_settings).
 * A MySQL named lock prevents overlapping runs.
 */
final class Cron
{
    /** suspended_reason written by automatic billing suspension (only these are lifted by a payment). */
    public const BILLING_SUSPENSION_REASON = 'Subscription expired';

    /** task => interval in seconds */
    public const TASKS = [
        'meta_webhook_retry' => 60,
        'automation' => 60,
        'task_reminders' => 60,
        'meta_reconcile' => 900,
        'meta_token_check' => 86400,
        'billing' => 3600,
        'cleanup' => 86400,
        'module_jobs' => 60,
    ];

    public static function run(bool $force = false): array
    {
        if (!DB::value("SELECT GET_LOCK('nexacrm_cron', 0)")) {
            return ['skipped' => 'Another cron run is in progress'];
        }
        @set_time_limit(280);
        $results = [];
        try {
            if ($migrated = self::migrate()) {
                $results['migrate'] = $migrated;
            }
            foreach (self::TASKS as $task => $interval) {
                $key = "cron.last.$task";
                $last = (int) Settings::platform($key, 0);
                if (!$force && time() - $last < $interval - 5) {
                    continue;
                }
                Settings::setPlatform($key, (string) time());
                $start = microtime(true);
                try {
                    $out = self::$task();
                    $status = 'ok';
                    $msg = json_encode($out);
                } catch (\Throwable $e) {
                    Logger::exception($e, 'cron');
                    $status = 'error';
                    $msg = $e->getMessage();
                }
                DB::insert('cron_runs', ['task' => $task, 'status' => $status, 'message' => mb_substr((string) $msg, 0, 1000), 'duration_ms' => (int) ((microtime(true) - $start) * 1000), 'created_at' => DB::now()]);
                $results[$task] = $status === 'ok' ? json_decode((string) $msg, true) : ['error' => $msg];
            }
        } finally {
            DB::value("SELECT RELEASE_LOCK('nexacrm_cron')");
            Tenant::set(null);
        }
        return $results;
    }

    /**
     * Applies database migrations shipped by a new deploy (GitHub -> FTP upload). A cheap no-op when nothing
     * is pending; runs before the other tasks so they never see an old schema for longer than one cron run.
     */
    private static function migrate(): ?array
    {
        if (!Migrator::pending() || !Migrator::deployComplete()) {
            return null; // nothing to do, or a deploy is still uploading: try again on the next run
        }
        $start = microtime(true);
        try {
            $out = ['applied' => Migrator::run()];
            $status = 'ok';
            $msg = json_encode($out);
        } catch (\Throwable $e) {
            Logger::exception($e, 'cron');
            $out = ['error' => $e->getMessage()];
            $status = 'error';
            $msg = $e->getMessage();
        }
        DB::insert('cron_runs', ['task' => 'migrate', 'status' => $status, 'message' => mb_substr((string) $msg, 0, 1000), 'duration_ms' => (int) ((microtime(true) - $start) * 1000), 'created_at' => DB::now()]);
        return $out;
    }

    /**
     * Runs one organization's share of a task in its tenant context. A failure is logged and swallowed so that
     * one broken organization (bad data, revoked token...) never blocks the organizations processed after it.
     */
    private static function isolated(string $task, int $orgId, callable $fn): bool
    {
        try {
            Tenant::run($orgId, $fn);
            return true;
        } catch (\Throwable $e) {
            Logger::error("cron $task failed for organization $orgId: " . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()], 'cron');
            return false;
        }
    }

    /**
     * Background jobs of feature modules: every class in app/Jobs exposes a static run(): array, called each minute.
     * One failing job never stops the others.
     */
    private static function module_jobs(): array
    {
        $out = [];
        foreach (glob(BASE_PATH . '/app/Jobs/*.php') ?: [] as $file) {
            $class = 'App\\Jobs\\' . basename($file, '.php');
            if (!class_exists($class) || !method_exists($class, 'run')) {
                continue;
            }
            try {
                $out[basename($file, '.php')] = $class::run();
            } catch (\Throwable $e) {
                Logger::exception($e, 'cron');
                $out[basename($file, '.php')] = ['error' => $e->getMessage()];
            } finally {
                Tenant::set(null);
            }
        }
        return $out;
    }

    private static function meta_webhook_retry(): array
    {
        return WebhookProcessor::retryDue();
    }

    private static function automation(): array
    {
        return Automation::cron();
    }

    /** Task reminders (remind_at) and overdue alerts to assignees. */
    private static function task_reminders(): array
    {
        $sent = 0;
        $rows = DB::select("SELECT t.* FROM tasks t JOIN organizations o ON o.id = t.organization_id AND o.status IN ('active','trial') AND o.deleted_at IS NULL
                            WHERE t.status IN ('pending','in_progress') AND t.assigned_to IS NOT NULL AND t.remind_at IS NOT NULL AND t.reminded_at IS NULL AND t.remind_at <= UTC_TIMESTAMP() LIMIT 300");
        foreach ($rows as $t) {
            self::isolated('task_reminders', (int) $t['organization_id'], function () use ($t, &$sent) {
                Notifier::notify((int) $t['assigned_to'], 'task.reminder', 'Reminder: ' . $t['title'], $t['due_at'] ? 'Due ' . fmt_datetime($t['due_at']) : '', '/tasks?task=' . $t['id']);
                DB::update('tasks', ['reminded_at' => DB::now()], ['id' => $t['id']]);
                $sent++;
            });
        }
        $overdue = DB::select("SELECT t.* FROM tasks t JOIN organizations o ON o.id = t.organization_id AND o.status IN ('active','trial') AND o.deleted_at IS NULL
                               WHERE t.status IN ('pending','in_progress') AND t.assigned_to IS NOT NULL AND t.due_at IS NOT NULL AND t.due_at <= UTC_TIMESTAMP()
                               AND t.overdue_notified_at IS NULL AND t.due_at >= ? LIMIT 300", [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        foreach ($overdue as $t) {
            self::isolated('task_reminders', (int) $t['organization_id'], function () use ($t, &$sent) {
                Notifier::notify((int) $t['assigned_to'], 'task.overdue', 'Overdue: ' . $t['title'], 'This task was due ' . time_ago($t['due_at']) . '.', '/tasks?task=' . $t['id'], false);
                DB::update('tasks', ['overdue_notified_at' => DB::now()], ['id' => $t['id']]);
                $sent++;
            });
        }
        return ['notifications' => $sent];
    }

    /** Backup reconciliation of Meta leads for every organization with selected pages. */
    private static function meta_reconcile(): array
    {
        $out = ['orgs' => 0, 'created' => 0, 'errors' => 0];
        $orgIds = DB::column("SELECT DISTINCT p.organization_id FROM meta_pages p JOIN organizations o ON o.id = p.organization_id
                              WHERE p.is_selected = 1 AND p.status <> 'disconnected' AND o.status IN ('active','trial') AND o.deleted_at IS NULL");
        foreach ($orgIds as $orgId) {
            $ok = self::isolated('meta_reconcile', (int) $orgId, function () use (&$out) {
                if (!Modules::enabled('meta_leads')) {
                    return;
                }
                $s = MetaConnection::reconcile(null, 'reconcile');
                $out['orgs']++;
                $out['created'] += $s['created'];
                $out['errors'] += count($s['errors']);
            });
            $out['errors'] += $ok ? 0 : 1;
        }
        return $out;
    }

    private static function meta_token_check(): array
    {
        $n = 0;
        foreach (DB::select("SELECT id, organization_id FROM meta_accounts WHERE status IN ('active','error')") as $a) {
            self::isolated('meta_token_check', (int) $a['organization_id'], function () use ($a, &$n) {
                MetaConnection::checkAccount((int) $a['id']);
                $n++;
            });
        }
        return ['checked' => $n];
    }

    /** Trials ending, renewals due, suspension after grace period. */
    private static function billing(): array
    {
        $grace = (int) Settings::platform('billing.grace_days', 7);
        $out = ['trial_expired' => 0, 'past_due' => 0, 'suspended' => 0];
        // Trial ended → past_due (org keeps working during the grace period)
        foreach (DB::select("SELECT * FROM subscriptions WHERE status = 'trialing' AND trial_ends_at IS NOT NULL AND trial_ends_at <= UTC_TIMESTAMP()") as $s) {
            DB::update('subscriptions', ['status' => 'past_due', 'updated_at' => DB::now()], ['id' => $s['id']]);
            $out['trial_expired']++;
            Tenant::run((int) $s['organization_id'], fn () => Notifier::notifyAdmins('billing.trial_ended', 'Your trial has ended', "Please contact us to activate your subscription. Your workspace stays available for $grace more day(s).", '/billing'));
        }
        // Active period ended without payment → past_due
        foreach (DB::select("SELECT * FROM subscriptions WHERE status = 'active' AND current_period_end IS NOT NULL AND current_period_end <= UTC_TIMESTAMP()") as $s) {
            DB::update('subscriptions', ['status' => 'past_due', 'updated_at' => DB::now()], ['id' => $s['id']]);
            $out['past_due']++;
            Tenant::run((int) $s['organization_id'], fn () => Notifier::notifyAdmins('billing.past_due', 'Subscription renewal due', 'Your subscription period has ended. Please renew to avoid interruption.', '/billing'));
        }
        // Past due beyond grace → expire + suspend organization
        $cut = gmdate('Y-m-d H:i:s', time() - $grace * 86400);
        foreach (DB::select("SELECT * FROM subscriptions WHERE status = 'past_due' AND COALESCE(current_period_end, trial_ends_at) <= ?", [$cut]) as $s) {
            DB::update('subscriptions', ['status' => 'expired', 'updated_at' => DB::now()], ['id' => $s['id']]);
            $n = DB::query("UPDATE organizations SET status = 'suspended', suspended_reason = ?, updated_at = ? WHERE id = ? AND status IN ('active','trial')", [self::BILLING_SUSPENSION_REASON, DB::now(), $s['organization_id']])->rowCount();
            if ($n) {
                $out['suspended']++;
                Audit::log('org.suspended', 'organization', (int) $s['organization_id'], 'Automatically suspended: subscription expired', [], (int) $s['organization_id']);
            }
        }
        // Trial label cleanup: a trial org whose subscription has been paid (active) is no longer on trial.
        // Unpaid trials stay "trial" through the grace period and are suspended above when it lapses.
        DB::query("UPDATE organizations SET status = 'active' WHERE status = 'trial' AND trial_ends_at IS NOT NULL AND trial_ends_at <= UTC_TIMESTAMP() AND EXISTS (SELECT 1 FROM subscriptions s WHERE s.organization_id = organizations.id AND s.status = 'active')");
        return $out;
    }

    private static function cleanup(): array
    {
        return [
            'rate_limits' => DB::query('DELETE FROM rate_limits WHERE reset_at < ?', [time() - 3600])->rowCount(),
            'api_logs' => DB::query('DELETE FROM meta_api_logs WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])->rowCount(),
            'webhook_events' => DB::query("DELETE FROM meta_webhook_events WHERE status IN ('processed','duplicate','ignored') AND received_at < ?", [gmdate('Y-m-d H:i:s', time() - 90 * 86400)])->rowCount(),
            'notifications' => DB::query('DELETE FROM notifications WHERE read_at IS NOT NULL AND created_at < ?', [gmdate('Y-m-d H:i:s', time() - 120 * 86400)])->rowCount(),
            'queue' => DB::query("DELETE FROM automation_queue WHERE status IN ('done','cancelled') AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])->rowCount(),
            'cron_runs' => DB::query('DELETE FROM cron_runs WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 14 * 86400)])->rowCount(),
            'import_cache' => self::cleanCache(),
            'password_resets' => DB::query('DELETE FROM password_resets WHERE expires_at < UTC_TIMESTAMP()')->rowCount(),
        ];
    }

    private static function cleanCache(): int
    {
        $n = 0;
        foreach (glob(BASE_PATH . '/storage/cache/import-*') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
                $n++;
            }
        }
        return $n;
    }
}
