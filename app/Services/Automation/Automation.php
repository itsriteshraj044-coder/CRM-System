<?php
declare(strict_types=1);

namespace App\Services\Automation;

use App\Core\DB;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Tenant;
use App\Services\Conditions;

/**
 * Workflow engine.
 *  - Event triggers fire synchronously via Automation::fire().
 *  - Time-based triggers (lead.not_contacted, lead.follow_up_due, task.overdue) are scanned by cron.
 *  - A "wait" action pauses the workflow; the remaining steps go to automation_queue and run from cron.
 *  - Loop protection: $depth limits synchronous nesting; $chain counts how many wait/resume cycles have
 *    re-triggered workflows, so "status changed -> wait -> change status" cannot run forever.
 */
final class Automation
{
    public const TRIGGERS = [
        'lead.created' => ['New lead created', 'lead'],
        'lead.meta_received' => ['New Facebook / Instagram lead received', 'lead'],
        'lead.status_changed' => ['Lead status changed', 'lead'],
        'lead.assigned' => ['Lead assigned / reassigned', 'lead'],
        'lead.not_contacted' => ['Lead not contacted within X minutes', 'lead'],
        'lead.follow_up_due' => ['Lead follow-up date reached', 'lead'],
        'lead.converted' => ['Lead converted to customer', 'lead'],
        'deal.created' => ['Deal created', 'deal'],
        'deal.stage_changed' => ['Deal moved to another stage', 'deal'],
        'deal.won' => ['Deal won', 'deal'],
        'deal.lost' => ['Deal lost', 'deal'],
        'task.overdue' => ['Task became overdue', 'task'],
        'contact.created' => ['Contact created', 'contact'],
    ];

    public const ACTIONS = [
        'assign_lead' => ['Assign lead', 'user-check', 'lead'],
        'notify_owner' => ['Notify record owner', 'bell', null],
        'notify_user' => ['Notify a specific employee', 'bell-ring', null],
        'notify_role' => ['Notify everyone with a role', 'users', null],
        'send_email' => ['Send email', 'mail', null],
        'send_whatsapp' => ['Send WhatsApp message', 'message-circle', null],
        'send_sms' => ['Send SMS', 'smartphone', null],
        'create_task' => ['Create task', 'check-square', null],
        'update_lead' => ['Update lead field', 'pencil', 'lead'],
        'add_note' => ['Add note to timeline', 'sticky-note', null],
        'convert_lead' => ['Convert lead to customer', 'badge-check', 'lead'],
        'webhook' => ['Send webhook (HTTP POST)', 'webhook', null],
        'wait' => ['Wait / delay', 'timer', null],
    ];

    private static int $depth = 0;
    private static int $chain = 0;
    public const MAX_CHAIN = 5;
    /** A claimed queue job still "running" after this many minutes was orphaned by a crashed worker. */
    private const STUCK_MINUTES = 30;

    /** Fire an event for the current tenant. Never throws: failures are logged. */
    public static function fire(string $event, string $subjectType, int $subjectId, array $context = []): int
    {
        if (!Tenant::has() || !Modules::enabled('automation') || self::$depth >= 3) {
            return 0;
        }
        if (self::$chain >= self::MAX_CHAIN) {
            Logger::error('Automation chain limit reached; event not fired', ['event' => $event, 'subject' => "$subjectType#$subjectId"], 'automation');
            return 0;
        }
        $workflows = DB::select('SELECT * FROM automation_workflows WHERE organization_id = ? AND trigger_event = ? AND is_active = 1 ORDER BY id', [Tenant::id(), $event]);
        $ran = 0;
        foreach ($workflows as $wf) {
            if (self::runWorkflow($wf, $subjectType, $subjectId, $context)) {
                $ran++;
            }
        }
        return $ran;
    }

    /** Evaluate conditions and execute a workflow. Returns true if it ran. */
    public static function runWorkflow(array $wf, string $subjectType, int $subjectId, array $context = [], ?string $dedupeKey = null): bool
    {
        $subject = Context::load($subjectType, $subjectId);
        if (!$subject) {
            return false;
        }
        $conditions = json_decode((string) $wf['conditions'], true) ?: [];
        if ($conditions && !Conditions::matchAll($conditions, fn ($f) => Context::fieldValue($subjectType, $subject, $f))) {
            return false;
        }
        if ($dedupeKey) {
            try {
                $logId = DB::insert('automation_logs', [
                    'organization_id' => Tenant::id(), 'workflow_id' => $wf['id'], 'subject_type' => $subjectType, 'subject_id' => $subjectId,
                    'dedupe_key' => $dedupeKey, 'status' => 'success', 'message' => 'Started', 'created_at' => DB::now(),
                ]);
            } catch (\PDOException) {
                return false; // already fired for this occurrence
            }
        }
        $actions = json_decode((string) $wf['actions'], true) ?: [];
        self::$depth++;
        try {
            $result = self::runSteps($wf, $actions, 0, $subjectType, $subjectId, $context);
        } finally {
            self::$depth--;
        }
        $status = $result['failed'] ? ($result['ok'] ? 'partial' : 'failed') : 'success';
        $data = [
            'organization_id' => Tenant::id(), 'workflow_id' => $wf['id'], 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'status' => $status, 'message' => mb_substr(implode(' · ', $result['messages']), 0, 1000), 'details' => $result['steps'], 'created_at' => DB::now(),
        ];
        if (isset($logId)) {
            DB::update('automation_logs', array_diff_key($data, ['organization_id' => 1, 'created_at' => 1]), ['id' => $logId]);
        } else {
            DB::insert('automation_logs', $data);
        }
        DB::query('UPDATE automation_workflows SET run_count = run_count + 1, last_run_at = ? WHERE id = ?', [DB::now(), $wf['id']]);
        return true;
    }

    /** Execute actions from $start. A "wait" action schedules the rest via automation_queue. */
    public static function runSteps(array $wf, array $actions, int $start, string $subjectType, int $subjectId, array $context): array
    {
        $out = ['ok' => 0, 'failed' => 0, 'messages' => [], 'steps' => []];
        for ($i = $start; $i < count($actions); $i++) {
            $action = $actions[$i];
            if (($action['type'] ?? '') === 'wait') {
                $minutes = max(1, (int) ($action['minutes'] ?? 0) + 60 * (int) ($action['hours'] ?? 0) + 1440 * (int) ($action['days'] ?? 0));
                DB::insert('automation_queue', [
                    'organization_id' => Tenant::id(), 'workflow_id' => $wf['id'], 'subject_type' => $subjectType, 'subject_id' => $subjectId,
                    'step_index' => $i + 1, 'context' => ['_chain' => max(self::$chain, (int) ($context['_chain'] ?? 0))] + $context, 'run_at' => gmdate('Y-m-d H:i:s', time() + $minutes * 60), 'status' => 'pending', 'created_at' => DB::now(),
                ]);
                $out['messages'][] = "Waiting $minutes min";
                $out['steps'][] = ['type' => 'wait', 'ok' => true, 'message' => "Scheduled remaining steps in $minutes minutes"];
                break;
            }
            try {
                $msg = Actions::run($action, $subjectType, $subjectId, $context);
                $out['ok']++;
                $out['messages'][] = $msg;
                $out['steps'][] = ['type' => $action['type'] ?? '?', 'ok' => true, 'message' => $msg];
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['messages'][] = 'Failed: ' . $e->getMessage();
                $out['steps'][] = ['type' => $action['type'] ?? '?', 'ok' => false, 'message' => $e->getMessage()];
                Logger::error('Automation step failed', ['workflow' => $wf['id'], 'step' => $i, 'error' => $e->getMessage()], 'automation');
            }
        }
        return $out;
    }

    /** Cron: run due queued steps and time-based triggers for every organization. */
    public static function cron(): array
    {
        $stats = ['queued' => 0, 'time_triggers' => 0, 'recovered' => 0];
        // 0) jobs left "running" by a worker that died. Not retried automatically: the steps may have
        //    partially executed (an email sent twice is worse than one reported failure).
        $stats['recovered'] = DB::query(
            "UPDATE automation_queue SET status = 'failed', last_error = 'Interrupted: the cron worker stopped while running this step.'
             WHERE status = 'running' AND (started_at IS NULL OR started_at < ?)",
            [gmdate('Y-m-d H:i:s', time() - self::STUCK_MINUTES * 60)]
        )->rowCount();
        // 1) queued (delayed) steps
        // Suspended / cancelled / deleted organizations send nothing; their delayed steps wait until reactivation.
        $due = DB::select("SELECT q.* FROM automation_queue q JOIN organizations o ON o.id = q.organization_id AND o.status IN ('active','trial') AND o.deleted_at IS NULL
                           WHERE q.status = 'pending' AND q.run_at <= UTC_TIMESTAMP() ORDER BY q.run_at LIMIT 200");
        foreach ($due as $job) {
            $claimed = DB::query("UPDATE automation_queue SET status = 'running', attempts = attempts + 1, started_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [$job['id']])->rowCount();
            if (!$claimed) {
                continue;
            }
            Tenant::run((int) $job['organization_id'], function () use ($job, &$stats) {
                $wf = DB::first('SELECT * FROM automation_workflows WHERE id = ? AND organization_id = ?', [$job['workflow_id'], Tenant::id()]);
                if (!$wf || !$wf['is_active'] || !Modules::enabled('automation')) {
                    DB::update('automation_queue', ['status' => 'cancelled'], ['id' => $job['id']]);
                    return;
                }
                $ctx = json_decode((string) $job['context'], true) ?: [];
                // Events fired by resumed steps belong to the next link of the chain.
                $prevChain = self::$chain;
                self::$chain = (int) ($ctx['_chain'] ?? 0) + 1;
                try {
                    $res = self::runSteps($wf, json_decode((string) $wf['actions'], true) ?: [], (int) $job['step_index'], $job['subject_type'], (int) $job['subject_id'], $ctx);
                } finally {
                    self::$chain = $prevChain;
                }
                DB::update('automation_queue', ['status' => $res['failed'] && !$res['ok'] ? 'failed' : 'done', 'last_error' => $res['failed'] ? mb_substr(implode('; ', $res['messages']), 0, 1000) : null], ['id' => $job['id']]);
                DB::insert('automation_logs', [
                    'organization_id' => Tenant::id(), 'workflow_id' => $wf['id'], 'subject_type' => $job['subject_type'], 'subject_id' => $job['subject_id'],
                    'status' => $res['failed'] ? ($res['ok'] ? 'partial' : 'failed') : 'success', 'message' => mb_substr('(resumed) ' . implode(' · ', $res['messages']), 0, 1000),
                    'details' => $res['steps'], 'created_at' => DB::now(),
                ]);
                $stats['queued']++;
            });
        }

        // 2) time-based triggers
        $wfs = DB::select("SELECT w.* FROM automation_workflows w JOIN organizations o ON o.id = w.organization_id AND o.status IN ('active','trial') AND o.deleted_at IS NULL
                           WHERE w.is_active = 1 AND w.trigger_event IN ('lead.not_contacted','lead.follow_up_due','task.overdue')");
        foreach ($wfs as $wf) {
            Tenant::run((int) $wf['organization_id'], function () use ($wf, &$stats) {
                if (!Modules::enabled('automation')) {
                    return;
                }
                $cfg = json_decode((string) $wf['trigger_config'], true) ?: [];
                switch ($wf['trigger_event']) {
                    case 'lead.not_contacted':
                        $minutes = max(1, (int) ($cfg['minutes'] ?? 30));
                        $rows = DB::select(
                            "SELECT l.id, COALESCE(l.assigned_at, l.created_at) AS since FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id
                             WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.last_contacted_at IS NULL
                               AND COALESCE(s.is_won,0) = 0 AND COALESCE(s.is_lost,0) = 0
                               AND COALESCE(l.assigned_at, l.created_at) <= ? AND COALESCE(l.assigned_at, l.created_at) >= ?
                               AND NOT EXISTS (SELECT 1 FROM automation_logs al WHERE al.workflow_id = ?
                                               AND al.dedupe_key = CONCAT('nc:', l.id, ':', COALESCE(l.assigned_at, l.created_at)))
                             ORDER BY since LIMIT 200",
                            [Tenant::id(), gmdate('Y-m-d H:i:s', time() - $minutes * 60), gmdate('Y-m-d H:i:s', time() - 7 * 86400), $wf['id']]
                        );
                        foreach ($rows as $r) {
                            if (self::runWorkflow($wf, 'lead', (int) $r['id'], [], 'nc:' . $r['id'] . ':' . $r['since'])) {
                                $stats['time_triggers']++;
                            }
                        }
                        break;
                    case 'lead.follow_up_due':
                        $rows = DB::select(
                            "SELECT id, next_follow_up_at FROM leads l WHERE organization_id = ? AND deleted_at IS NULL AND next_follow_up_at IS NOT NULL
                             AND next_follow_up_at <= UTC_TIMESTAMP() AND next_follow_up_at >= ?
                             AND NOT EXISTS (SELECT 1 FROM automation_logs al WHERE al.workflow_id = ? AND al.dedupe_key = CONCAT('fu:', l.id, ':', l.next_follow_up_at))
                             ORDER BY next_follow_up_at LIMIT 200",
                            [Tenant::id(), gmdate('Y-m-d H:i:s', time() - 86400), $wf['id']]
                        );
                        foreach ($rows as $r) {
                            if (self::runWorkflow($wf, 'lead', (int) $r['id'], [], 'fu:' . $r['id'] . ':' . $r['next_follow_up_at'])) {
                                $stats['time_triggers']++;
                            }
                        }
                        break;
                    case 'task.overdue':
                        $rows = DB::select(
                            "SELECT id, due_at FROM tasks t WHERE organization_id = ? AND status IN ('pending','in_progress') AND due_at IS NOT NULL
                             AND due_at <= UTC_TIMESTAMP() AND due_at >= ?
                             AND NOT EXISTS (SELECT 1 FROM automation_logs al WHERE al.workflow_id = ? AND al.dedupe_key = CONCAT('od:', t.id, ':', t.due_at))
                             ORDER BY due_at LIMIT 200",
                            [Tenant::id(), gmdate('Y-m-d H:i:s', time() - 3 * 86400), $wf['id']]
                        );
                        foreach ($rows as $r) {
                            if (self::runWorkflow($wf, 'task', (int) $r['id'], [], 'od:' . $r['id'] . ':' . $r['due_at'])) {
                                $stats['time_triggers']++;
                            }
                        }
                        break;
                }
            });
        }
        return $stats;
    }
}
