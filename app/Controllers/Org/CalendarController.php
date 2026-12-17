<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;

/** Month calendar of tasks, lead follow-ups and expected deal closes + private ICS feed per user. */
final class CalendarController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('tasks.view');
        $tz = new \DateTimeZone(org_tz());
        $month = preg_match('/^\d{4}-\d{2}$/', $request->str('month')) ? $request->str('month') : (new \DateTime('now', $tz))->format('Y-m');
        $first = new \DateTime($month . '-01', $tz);
        $gridStart = (clone $first)->modify('-' . (int) $first->format('w') . ' days');
        $gridEnd = (clone $gridStart)->modify('+42 days');
        $utc = new \DateTimeZone('UTC');
        $from = (clone $gridStart)->setTimezone($utc)->format('Y-m-d H:i:s');
        $to = (clone $gridEnd)->setTimezone($utc)->format('Y-m-d H:i:s');

        $mine = $request->str('scope', 'mine') !== 'team';
        $ids = $mine ? [Auth::id()] : Auth::visibleUserIds();
        $ownerFilter = fn (string $col) => $ids ? " AND $col IN (" . implode(',', array_map('intval', $ids)) . ')' : '';

        $events = [];
        $add = function (?string $utcDt, array $ev) use (&$events, $tz) {
            if (!$utcDt) {
                return;
            }
            $d = (new \DateTime($utcDt, new \DateTimeZone('UTC')))->setTimezone($tz);
            $ev['time'] = $d->format('g:i A');
            $events[$d->format('Y-m-d')][] = $ev;
        };
        foreach (DB::select('SELECT id, title, due_at, status FROM tasks WHERE organization_id = ? AND due_at >= ? AND due_at < ? AND status <> \'cancelled\'' . $ownerFilter('assigned_to') . ' ORDER BY due_at', [Tenant::id(), $from, $to]) as $t) {
            $add($t['due_at'], ['title' => $t['title'], 'url' => '/tasks?task=' . $t['id'] . '&status=any', 'kind' => 'task',
                'done' => $t['status'] === 'completed', 'overdue' => $t['status'] !== 'completed' && strtotime($t['due_at'] . ' UTC') < time()]);
        }
        if (Modules::enabled('leads') && Auth::can('leads.view')) {
            foreach (DB::select('SELECT id, full_name, next_follow_up_at FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND next_follow_up_at >= ? AND next_follow_up_at < ?' . $ownerFilter('owner_id'), [Tenant::id(), $from, $to]) as $l) {
                $add($l['next_follow_up_at'], ['title' => 'Follow up: ' . $l['full_name'], 'url' => '/leads/' . $l['id'], 'kind' => 'followup', 'done' => false,
                    'overdue' => strtotime($l['next_follow_up_at'] . ' UTC') < time()]);
            }
        }
        if (Modules::enabled('deals') && Auth::can('deals.view')) {
            foreach (DB::select("SELECT id, title, expected_close_date FROM deals WHERE organization_id = ? AND deleted_at IS NULL AND status = 'open' AND expected_close_date >= ? AND expected_close_date < ?" . $ownerFilter('owner_id'), [Tenant::id(), $gridStart->format('Y-m-d'), $gridEnd->format('Y-m-d')]) as $d) {
                $events[$d['expected_close_date']][] = ['title' => 'Close: ' . $d['title'], 'url' => '/deals/' . $d['id'], 'kind' => 'deal', 'done' => false, 'overdue' => false, 'time' => ''];
            }
        }
        $token = DB::value('SELECT calendar_token FROM users WHERE id = ?', [Auth::id()]);
        return $this->view('org/tasks/calendar', [
            'title' => 'Calendar', 'first' => $first, 'gridStart' => $gridStart, 'events' => $events, 'mine' => $mine,
            'prev' => (clone $first)->modify('-1 month')->format('Y-m'), 'next' => (clone $first)->modify('+1 month')->format('Y-m'),
            'today' => (new \DateTime('now', $tz))->format('Y-m-d'), 'feedUrl' => $token ? url('/calendar/feed/' . $token . '.ics') : null,
        ]);
    }

    /** Public, token-authenticated iCalendar feed (subscribe from Google Calendar / Outlook / Apple Calendar). */
    public function feed(Request $request, string $token): Response
    {
        if (strlen($token) < 16) {
            throw new HttpException(404);
        }
        $user = DB::first("SELECT u.id, u.name, u.organization_id, o.name AS org_name FROM users u JOIN organizations o ON o.id = u.organization_id
            WHERE u.calendar_token = ? AND u.status = 'active' AND u.deleted_at IS NULL AND o.deleted_at IS NULL AND o.status IN ('active','trial')", [$token]);
        if (!$user) {
            throw new HttpException(404, 'Calendar not found.');
        }
        $org = (int) $user['organization_id'];
        $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//NexaCRM//Tasks//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::esc($user['org_name'] . ' – ' . $user['name']), 'X-PUBLISHED-TTL:PT30M'];
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'crm';
        $stamp = gmdate('Ymd\THis\Z');
        foreach (DB::select("SELECT id, title, description, due_at, type, priority, updated_at FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') AND due_at IS NOT NULL AND due_at >= ? ORDER BY due_at LIMIT 500", [$org, $user['id'], $since]) as $t) {
            $start = strtotime($t['due_at'] . ' UTC');
            $lines = array_merge($lines, ['BEGIN:VEVENT', "UID:task-{$t['id']}@$host", "DTSTAMP:$stamp",
                'DTSTART:' . gmdate('Ymd\THis\Z', $start), 'DTEND:' . gmdate('Ymd\THis\Z', $start + 1800),
                'SUMMARY:' . self::esc($t['title']), 'DESCRIPTION:' . self::esc(trim(ucfirst(str_replace('_', ' ', $t['type'])) . ' · ' . ucfirst($t['priority']) . " priority\n" . ($t['description'] ?? ''))),
                'URL:' . url('/tasks?task=' . $t['id']), 'END:VEVENT']);
        }
        foreach (DB::select('SELECT id, full_name, phone, next_follow_up_at FROM leads WHERE organization_id = ? AND owner_id = ? AND deleted_at IS NULL AND next_follow_up_at IS NOT NULL AND next_follow_up_at >= ? LIMIT 500', [$org, $user['id'], $since]) as $l) {
            $start = strtotime($l['next_follow_up_at'] . ' UTC');
            $lines = array_merge($lines, ['BEGIN:VEVENT', "UID:lead-followup-{$l['id']}-$start@$host", "DTSTAMP:$stamp",
                'DTSTART:' . gmdate('Ymd\THis\Z', $start), 'DTEND:' . gmdate('Ymd\THis\Z', $start + 1800),
                'SUMMARY:' . self::esc('Follow up: ' . $l['full_name']), 'DESCRIPTION:' . self::esc('Phone: ' . ($l['phone'] ?? '—')),
                'URL:' . url('/leads/' . $l['id']), 'END:VEVENT']);
        }
        $lines[] = 'END:VCALENDAR';
        $body = implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
        return new Response($body, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'inline; filename="crm-calendar.ics"', 'Cache-Control' => 'private, max-age=900']);
    }

    public static function esc(string $s): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', ''], $s);
    }

    /** Fold lines longer than 75 octets (RFC 5545). */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $cur = '';
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            if (strlen($cur . $ch) > ($out === '' ? 75 : 74)) {
                $out .= ($out === '' ? '' : "\r\n ") . $cur;
                $cur = '';
            }
            $cur .= $ch;
        }
        return $out . "\r\n " . $cur;
    }
}
