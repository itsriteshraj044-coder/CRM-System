<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;
use App\Core\Tenant;

/** Helpdesk helpers: ticket numbering, SLA targets and the status / priority / channel catalogues. */
final class Helpdesk
{
    public const STATUSES = [
        'open' => ['Open', '#2f80d1'],
        'pending' => ['Pending', '#d98a0b'],
        'on_hold' => ['On hold', '#8f948c'],
        'resolved' => ['Resolved', '#1f9d6b'],
        'closed' => ['Closed', '#5c605a'],
    ];
    /** Statuses in which the SLA clock is running. */
    public const OPEN_STATUSES = ['open', 'pending', 'on_hold'];
    public const DONE_STATUSES = ['resolved', 'closed'];
    public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'];
    public const CHANNELS = ['email' => 'Email', 'phone' => 'Phone', 'web' => 'Web', 'whatsapp' => 'WhatsApp', 'chat' => 'Chat', 'other' => 'Other'];
    /** Default resolution targets in hours per priority (overridable per organization: helpdesk.sla_hours). */
    public const DEFAULT_SLA = ['urgent' => 4, 'high' => 8, 'medium' => 24, 'low' => 72];
    public const DEFAULT_CATEGORIES = ['General', 'Billing', 'Technical', 'Account', 'Feature request', 'Complaint'];
    public const MAX_SLA_HOURS = 2160; // 90 days

    /**
     * Next ticket number of the current organization (TK-0001, TK-0002 ...). The counter row is incremented with
     * a single atomic statement (row lock), so two concurrent requests can never receive the same number.
     * Call inside the transaction that inserts the ticket so a failed insert does not burn the number.
     */
    public static function nextNumber(): string
    {
        $org = Tenant::id();
        DB::query(
            'INSERT INTO ticket_counters (organization_id, last_number) VALUES (?, LAST_INSERT_ID(1 + COALESCE((SELECT MAX(CAST(SUBSTRING(number, 4) AS UNSIGNED)) FROM tickets WHERE organization_id = ?), 0)))
             ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)',
            [$org, $org]
        );
        $n = (int) DB::value('SELECT LAST_INSERT_ID()');
        return 'TK-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /** SLA hours per priority for the current organization. */
    public static function slaHours(): array
    {
        $custom = Settings::org('helpdesk.sla_hours', []);
        $out = self::DEFAULT_SLA;
        if (is_array($custom)) {
            foreach (self::DEFAULT_SLA as $p => $_) {
                $h = $custom[$p] ?? null;
                if (is_numeric($h) && (int) $h >= 1 && (int) $h <= self::MAX_SLA_HOURS) {
                    $out[$p] = (int) $h;
                }
            }
        }
        return $out;
    }

    /** SLA due time (UTC) for a priority, counted from $from (UTC, default now). */
    public static function dueAt(string $priority, ?string $from = null): string
    {
        $hours = self::slaHours()[$priority] ?? self::DEFAULT_SLA['medium'];
        $base = $from ? strtotime($from . ' UTC') : time();
        return gmdate('Y-m-d H:i:s', ($base ?: time()) + $hours * 3600);
    }

    public static function isOverdue(array $t): bool
    {
        return in_array($t['status'], self::OPEN_STATUSES, true) && !empty($t['due_at']) && strtotime($t['due_at'] . ' UTC') < time();
    }

    /**
     * Timestamp columns implied by moving a ticket from $from to $to: resolving stamps resolved_at, closing stamps
     * closed_at (and resolved_at when it was never resolved), reopening clears both.
     */
    public static function statusChanges(array $ticket, string $to): array
    {
        $now = DB::now();
        return match (true) {
            $to === 'resolved' => ['status' => $to, 'resolved_at' => $ticket['resolved_at'] ?: $now, 'closed_at' => null],
            $to === 'closed' => ['status' => $to, 'resolved_at' => $ticket['resolved_at'] ?: $now, 'closed_at' => $ticket['closed_at'] ?: $now],
            default => ['status' => $to, 'resolved_at' => null, 'closed_at' => null],
        };
    }

    /** Categories offered in the forms: defaults plus everything already used in this organization. */
    public static function categories(): array
    {
        $used = DB::column('SELECT DISTINCT category FROM tickets WHERE organization_id = ? AND category IS NOT NULL AND category <> \'\' AND deleted_at IS NULL ORDER BY category LIMIT 100', [Tenant::id()]);
        $all = array_values(array_unique(array_merge(self::DEFAULT_CATEGORIES, $used)));
        natcasesort($all);
        return array_values($all);
    }

    /** "2h 15m" style duration from minutes. */
    public static function duration(?float $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }
        $m = (int) round($minutes);
        if ($m < 60) {
            return $m . 'm';
        }
        if ($m < 1440) {
            return intdiv($m, 60) . 'h' . ($m % 60 ? ' ' . ($m % 60) . 'm' : '');
        }
        return intdiv($m, 1440) . 'd' . (intdiv($m % 1440, 60) ? ' ' . intdiv($m % 1440, 60) . 'h' : '');
    }

    /** Human SLA label: "Due in 3h" / "Overdue by 2h" / "Met" for done tickets. */
    public static function slaLabel(array $t): array
    {
        if (in_array($t['status'], self::DONE_STATUSES, true)) {
            $met = $t['due_at'] && $t['resolved_at'] && strtotime($t['resolved_at'] . ' UTC') <= strtotime($t['due_at'] . ' UTC');
            return [$t['due_at'] ? ($met ? 'SLA met' : 'SLA missed') : 'No SLA', $met ? 'var(--success)' : 'var(--text-3)'];
        }
        if (!$t['due_at']) {
            return ['No SLA', 'var(--text-3)'];
        }
        $diff = (strtotime($t['due_at'] . ' UTC') - time()) / 60;
        if ($diff < 0) {
            return ['Overdue by ' . self::duration(-$diff), 'var(--danger)'];
        }
        return ['Due in ' . self::duration($diff), $diff < 60 ? 'var(--warning)' : 'var(--text-2)'];
    }
}
