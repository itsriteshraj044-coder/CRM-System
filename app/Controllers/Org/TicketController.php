<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\Validator;
use App\Models\Ticket;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Comm\Mailer;
use App\Services\Helpdesk;
use App\Services\Notifier;
use App\Services\TenantGuard;

/**
 * Helpdesk: support tickets with per-organization numbering, SLA due times, assignment and a conversation of
 * public replies (optionally emailed to the requester) and internal notes (never emailed).
 * Data scope: assigned_to is the owner column; users who may assign tickets also see unassigned ones.
 */
final class TicketController extends Controller
{
    private const VIEWS = ['' => 'All open', 'mine' => 'Assigned to me', 'unassigned' => 'Unassigned', 'overdue' => 'Overdue', 'done' => 'Resolved / closed'];

    private static function canAssign(): bool
    {
        return Auth::can('tickets.assign');
    }

    /** Tickets of the current organization the current user may see. */
    private function scoped(): QueryBuilder
    {
        return Auth::applyScope(Ticket::query('t'), 't.assigned_to', self::canAssign());
    }

    /** Load a ticket the current user is allowed to see (404 otherwise, never 403, to avoid leaking existence). */
    private function findVisible(int $id): array
    {
        $t = Ticket::find($id);
        if (!$t || !Auth::canSeeOwner($t['assigned_to'] ? (int) $t['assigned_to'] : null, self::canAssign())) {
            throw new HttpException(404, 'Ticket not found.');
        }
        return $t;
    }

    public function index(Request $request): Response
    {
        Auth::authorize('tickets.view');
        $view = array_key_exists($request->str('view'), self::VIEWS) ? $request->str('view') : '';
        if ($view === 'unassigned' && !self::canAssign() && Auth::visibleUserIds()) {
            $view = '';
        }
        $status = isset(Helpdesk::STATUSES[$request->str('status')]) ? $request->str('status') : '';
        $now = DB::now();

        $q = $this->scoped()->select('t.*', 'u.name AS assignee_name')->join('LEFT JOIN users u ON u.id = t.assigned_to');
        switch ($view) {
            case 'mine':
                $q->where('t.assigned_to', Auth::id());
                break;
            case 'unassigned':
                $q->whereNull('t.assigned_to');
                break;
            case 'overdue':
                $q->whereIn('t.status', Helpdesk::OPEN_STATUSES)->where('t.due_at', '<', $now);
                break;
            case 'done':
                $q->whereIn('t.status', Helpdesk::DONE_STATUSES);
                break;
        }
        if ($status !== '') {
            $q->where('t.status', $status);
        } elseif (in_array($view, ['', 'mine', 'unassigned'], true)) {
            $q->whereIn('t.status', Helpdesk::OPEN_STATUSES);
        }
        if (isset(Helpdesk::PRIORITIES[$request->str('priority')])) {
            $q->where('t.priority', $request->str('priority'));
        }
        $assignee = $request->str('assignee');
        if ($assignee === 'me') {
            $q->where('t.assigned_to', Auth::id());
        } elseif ($assignee === 'none') {
            $q->whereNull('t.assigned_to');
        } elseif (ctype_digit($assignee) && $assignee !== '0') {
            $q->where('t.assigned_to', (int) $assignee);
        }
        if ($request->str('category') !== '') {
            $q->where('t.category', mb_substr($request->str('category'), 0, 80));
        }
        $q->search(['t.number', 't.subject', 't.requester_name', 't.requester_email'], $request->str('q'));
        if ($view === 'done') {
            $q->orderByRaw('COALESCE(t.closed_at, t.resolved_at, t.updated_at) DESC, t.id DESC');
        } else {
            $q->orderByRaw("FIELD(t.priority, 'urgent', 'high', 'medium', 'low'), t.due_at IS NULL, t.due_at ASC, t.id DESC");
        }
        $p = $q->paginate($request->int('page', 1), 25);

        // Summary cards and tab counters (within the user's data scope)
        $open = fn () => $this->scoped()->whereIn('t.status', Helpdesk::OPEN_STATUSES);
        $weekStart = (new \DateTime('monday this week', new \DateTimeZone(org_tz())))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $avg = $this->scoped()->whereNotNull('t.first_response_at')->where('t.created_at', '>=', gmdate('Y-m-d H:i:s', time() - 30 * 86400))
            ->select('AVG(TIMESTAMPDIFF(MINUTE, t.created_at, t.first_response_at)) AS m')->first();
        $stats = [
            'open' => $open()->count(),
            'mine' => $open()->where('t.assigned_to', Auth::id())->count(),
            'unassigned' => $open()->whereNull('t.assigned_to')->count(),
            'overdue' => $open()->where('t.due_at', '<', $now)->count(),
            'resolved_week' => $this->scoped()->whereIn('t.status', Helpdesk::DONE_STATUSES)->where('t.resolved_at', '>=', $weekStart)->count(),
            'avg_first_response' => $avg && $avg['m'] !== null ? (float) $avg['m'] : null,
        ];

        return $this->view('org/tickets/index', [
            'title' => 'Support tickets', 'p' => $p, 'view' => $view, 'views' => self::VIEWS, 'stats' => $stats,
            'filters' => $request->query, 'users' => $this->users(), 'categories' => Helpdesk::categories(),
            'sla' => Helpdesk::slaHours(), 'canAssign' => self::canAssign(),
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('tickets.create');
        $ticket = [
            'priority' => 'medium', 'channel' => 'web', 'assigned_to' => self::canAssign() ? null : Auth::id(),
            'contact_id' => $request->int('contact_id') ?: null, 'customer_id' => $request->int('customer_id') ?: null,
        ];
        return $this->view('org/tickets/create', [
            'title' => 'New ticket', 'ticket' => $ticket, 'users' => $this->users(), 'categories' => Helpdesk::categories(),
            'contacts' => $this->requesterOptions('contacts'), 'customers' => $this->requesterOptions('customers'),
            'sla' => Helpdesk::slaHours(), 'canAssign' => self::canAssign(),
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('tickets.create');
        $v = Validator::validate($request->all(), [
            'subject' => 'required|max:190', 'description' => 'nullable|max:20000',
            'contact_id' => 'nullable|integer', 'customer_id' => 'nullable|integer',
            'requester_name' => 'nullable|max:190', 'requester_email' => 'nullable|email|max:190',
            'priority' => 'required|in:' . implode(',', array_keys(Helpdesk::PRIORITIES)),
            'channel' => 'nullable|in:' . implode(',', array_keys(Helpdesk::CHANNELS)),
            'category' => 'nullable|max:80', 'assigned_to' => 'nullable|integer',
        ]);
        $contactId = $this->linkable('contacts') ? TenantGuard::visibleId('contacts', $v['contact_id'] ?? null, 'contact_id', 'Contact') : null;
        $customerId = $this->linkable('customers') ? TenantGuard::visibleId('customers', $v['customer_id'] ?? null, 'customer_id', 'Customer') : null;
        $name = $v['requester_name'] ?? null;
        $email = $v['requester_email'] ?? null;
        $companyId = null;
        $org = Tenant::id();
        if ($contactId) {
            $co = DB::first("SELECT CONCAT_WS(' ', first_name, last_name) AS name, email, company_id FROM contacts WHERE id = ? AND organization_id = ?", [$contactId, $org]);
            $name ??= $co['name'] ?: null;
            $email ??= $co['email'] ?: null;
            $companyId = $co['company_id'] ? (int) $co['company_id'] : null;
        }
        if ($customerId) {
            $cu = DB::first('SELECT name, email, contact_id, company_id FROM customers WHERE id = ? AND organization_id = ?', [$customerId, $org]);
            $name ??= $cu['name'] ?: null;
            $email ??= $cu['email'] ?: null;
            $companyId ??= $cu['company_id'] ? (int) $cu['company_id'] : null;
            $contactId ??= $cu['contact_id'] ? (int) $cu['contact_id'] : null;
        }

        $assignee = TenantGuard::id('users', $v['assigned_to'] ?? null, 'assigned_to', 'Assignee');
        if (!self::canAssign()) {
            // Without assign permission the creator owns the ticket (and so keeps seeing it).
            $assignee = Auth::id();
        }
        $priority = $v['priority'];
        $data = [
            'subject' => $v['subject'], 'description' => $v['description'] ?? null,
            'contact_id' => $contactId, 'customer_id' => $customerId, 'company_id' => $companyId,
            'requester_name' => $name !== null ? mb_substr($name, 0, 190) : null, 'requester_email' => $email ? strtolower($email) : null,
            'priority' => $priority, 'status' => 'open', 'category' => $v['category'] ?? null, 'channel' => $v['channel'] ?? 'web',
            'assigned_to' => $assignee, 'team_id' => $this->teamOf($assignee), 'due_at' => Helpdesk::dueAt($priority),
            'created_by' => Auth::id(),
        ];
        [$id, $number] = DB::transaction(function () use ($data) {
            $number = Helpdesk::nextNumber();
            return [Ticket::create($data + ['number' => $number]), $number];
        });
        Audit::log('ticket.created', 'ticket', $id, "Created ticket $number: " . $data['subject']);
        if ($assignee) {
            Audit::log('ticket.assigned', 'ticket', $id, "Ticket $number assigned to " . $this->userName($assignee), ['assigned_to' => ['from' => null, 'to' => $assignee]]);
        }
        if ($customerId && Modules::enabled('customers')) {
            Activity::log('customer', $customerId, 'note', "Support ticket $number opened: " . $data['subject']);
        } elseif ($contactId && Modules::enabled('contacts')) {
            Activity::log('contact', $contactId, 'note', "Support ticket $number opened: " . $data['subject']);
        }
        $this->notifyAssignee($id, $number, $data['subject'], $assignee, null, $data['due_at']);
        return $this->redirect('/tickets/' . $id, "Ticket $number created.");
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('tickets.view');
        $t = $this->findVisible($id);
        $org = Tenant::id();
        $extra = DB::first(
            "SELECT u.name assignee_name, u.email assignee_email, cb.name created_by_name, tm.name team_name,
                    CONCAT_WS(' ', c.first_name, c.last_name) contact_name, c.email contact_email, c.phone contact_phone, c.owner_id contact_owner,
                    cu.name customer_name, cu.email customer_email, cu.phone customer_phone, cu.owner_id customer_owner, co.name company_name, co.owner_id company_owner
             FROM tickets t LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN users cb ON cb.id = t.created_by LEFT JOIN teams tm ON tm.id = t.team_id
             LEFT JOIN contacts c ON c.id = t.contact_id AND c.deleted_at IS NULL LEFT JOIN customers cu ON cu.id = t.customer_id AND cu.deleted_at IS NULL
             LEFT JOIN companies co ON co.id = t.company_id AND co.deleted_at IS NULL
             WHERE t.id = ? AND t.organization_id = ?",
            [$id, $org]
        ) ?? [];
        $replies = DB::select('SELECT r.*, u.name user_name FROM ticket_replies r LEFT JOIN users u ON u.id = r.user_id WHERE r.organization_id = ? AND r.ticket_id = ? ORDER BY r.id', [$org, $id]);
        $events = DB::select(
            "SELECT action, description, actor_name, created_at FROM audit_logs WHERE organization_id = ? AND entity_type = 'ticket' AND entity_id = ? AND action IN ('ticket.status_changed', 'ticket.assigned') ORDER BY id",
            [$org, $id]
        );
        // Merge replies and system events into one chronological thread
        $thread = [];
        foreach ($replies as $r) {
            $thread[] = ['kind' => 'reply', 'at' => $r['created_at'], 'row' => $r];
        }
        foreach ($events as $ev) {
            $thread[] = ['kind' => 'event', 'at' => $ev['created_at'], 'row' => $ev];
        }
        usort($thread, fn ($a, $b) => [$a['at'], $a['kind'] === 'event' ? 1 : 0] <=> [$b['at'], $b['kind'] === 'event' ? 1 : 0]);

        $links = [
            'contact' => $t['contact_id'] && !empty($extra['contact_name']) && Modules::enabled('contacts') && Auth::can('contacts.view') && Auth::canSeeOwner($extra['contact_owner'] !== null ? (int) $extra['contact_owner'] : null),
            'customer' => $t['customer_id'] && !empty($extra['customer_name']) && Modules::enabled('customers') && Auth::can('customers.view') && Auth::canSeeOwner($extra['customer_owner'] !== null ? (int) $extra['customer_owner'] : null),
            'company' => $t['company_id'] && !empty($extra['company_name']) && Modules::enabled('companies') && Auth::can('companies.view') && Auth::canSeeOwner($extra['company_owner'] !== null ? (int) $extra['company_owner'] : null),
        ];
        return $this->view('org/tickets/show', [
            'title' => $t['number'] . ' · ' . $t['subject'], 'ticket' => $t + $extra, 'thread' => $thread, 'links' => $links,
            'users' => $this->users(), 'categories' => Helpdesk::categories(), 'canAssign' => self::canAssign(),
            'canEmail' => $this->canEmailRequester($t), 'publicReplies' => count(array_filter($replies, fn ($r) => !(int) $r['is_internal'])),
        ]);
    }

    /** Partial update: only the fields present in the request are changed (sidebar properties, quick status buttons, edit modal). */
    public function update(Request $request, int $id): Response
    {
        Auth::authorize('tickets.edit');
        $t = $this->findVisible($id);
        $rules = [
            'subject' => 'required|max:190', 'description' => 'nullable|max:20000',
            'requester_name' => 'nullable|max:190', 'requester_email' => 'nullable|email|max:190',
            'status' => 'required|in:' . implode(',', array_keys(Helpdesk::STATUSES)),
            'priority' => 'required|in:' . implode(',', array_keys(Helpdesk::PRIORITIES)),
            'channel' => 'required|in:' . implode(',', array_keys(Helpdesk::CHANNELS)),
            'category' => 'nullable|max:80', 'assigned_to' => 'nullable|integer',
        ];
        $input = $request->all();
        $v = Validator::validate($input, array_intersect_key($rules, $input));

        $changes = [];
        foreach (['subject', 'description', 'requester_name', 'requester_email', 'category', 'channel'] as $f) {
            if (array_key_exists($f, $v) && (string) $v[$f] !== (string) $t[$f]) {
                $changes[$f] = $v[$f];
            }
        }
        if (isset($v['priority']) && $v['priority'] !== $t['priority']) {
            $changes['priority'] = $v['priority'];
            $changes['due_at'] = Helpdesk::dueAt($v['priority'], $t['created_at']);
        }
        $statusFrom = $t['status'];
        if (isset($v['status']) && $v['status'] !== $t['status']) {
            $changes += Helpdesk::statusChanges($t, $v['status']);
        }
        $previousAssignee = $t['assigned_to'] ? (int) $t['assigned_to'] : null;
        $assignee = $previousAssignee;
        if (array_key_exists('assigned_to', $v)) {
            $assignee = TenantGuard::id('users', $v['assigned_to'], 'assigned_to', 'Assignee');
            if ($assignee !== $previousAssignee) {
                if (!self::canAssign()) {
                    throw new HttpException(403, 'You do not have permission to assign tickets.');
                }
                $changes['assigned_to'] = $assignee;
                $changes['team_id'] = $this->teamOf($assignee);
            }
        }
        if (!$changes) {
            return $this->done($request, 'Nothing changed.', '/tickets/' . $id);
        }
        Ticket::update($id, $changes);

        $diff = Audit::diff($t, array_diff_key($changes, array_flip(['status', 'resolved_at', 'closed_at', 'assigned_to', 'team_id'])));
        if ($diff) {
            Audit::log('ticket.updated', 'ticket', $id, 'Updated ticket ' . $t['number'], $diff);
        }
        if (isset($changes['status'])) {
            Audit::log('ticket.status_changed', 'ticket', $id, 'Status changed from ' . Helpdesk::STATUSES[$statusFrom][0] . ' to ' . Helpdesk::STATUSES[$changes['status']][0], ['status' => ['from' => $statusFrom, 'to' => $changes['status']]]);
            if ($assignee && $assignee !== Auth::id() && !array_key_exists('assigned_to', $changes)) {
                Notifier::notify($assignee, 'ticket.updated', $t['number'] . ' is now ' . Helpdesk::STATUSES[$changes['status']][0], user()['name'] . ' changed the status of "' . $t['subject'] . '".', '/tickets/' . $id, false);
            }
        }
        if (array_key_exists('assigned_to', $changes)) {
            Audit::log('ticket.assigned', 'ticket', $id, $assignee ? 'Assigned to ' . $this->userName($assignee) : 'Unassigned', ['assigned_to' => ['from' => $previousAssignee, 'to' => $assignee]]);
            $this->notifyAssignee($id, $t['number'], $changes['subject'] ?? $t['subject'], $assignee, $previousAssignee, $changes['due_at'] ?? $t['due_at']);
        }
        $msg = isset($changes['status']) ? 'Ticket ' . strtolower(Helpdesk::STATUSES[$changes['status']][0]) . '.' : 'Ticket updated.';
        if (isset($changes['status']) && in_array($statusFrom, Helpdesk::DONE_STATUSES, true) && in_array($changes['status'], Helpdesk::OPEN_STATUSES, true)) {
            $msg = 'Ticket reopened.';
        }
        // The user may have assigned the ticket away from themselves and can no longer see it.
        $stillVisible = Auth::canSeeOwner($assignee, self::canAssign());
        return $this->done($request, $msg, $stillVisible ? '/tickets/' . $id : '/tickets');
    }

    /** Post a public reply or an internal note. */
    public function reply(Request $request, int $id): Response
    {
        Auth::authorize('tickets.edit');
        $t = $this->findVisible($id);
        $v = Validator::validate($request->all(), [
            'body' => 'required|max:20000', 'is_internal' => 'boolean', 'notify_requester' => 'boolean',
            'set_status' => 'nullable|in:' . implode(',', array_keys(Helpdesk::STATUSES)),
        ], ['body' => 'Message']);
        $internal = (int) $v['is_internal'] === 1;
        $now = DB::now();
        $changes = ['updated_at' => $now];
        if (!$internal && !$t['first_response_at']) {
            $changes['first_response_at'] = $now;
        }
        $newStatus = $v['set_status'] ?? null;
        if ($newStatus && $newStatus !== $t['status']) {
            $changes += Helpdesk::statusChanges($t, $newStatus);
        }
        DB::transaction(function () use ($id, $v, $internal, $now, $changes) {
            DB::insert('ticket_replies', [
                'organization_id' => Tenant::id(), 'ticket_id' => $id, 'user_id' => Auth::id(),
                'body' => $v['body'], 'is_internal' => $internal ? 1 : 0, 'created_at' => $now,
            ]);
            Ticket::update($id, $changes);
        });
        if (isset($changes['status'])) {
            Audit::log('ticket.status_changed', 'ticket', $id, 'Status changed from ' . Helpdesk::STATUSES[$t['status']][0] . ' to ' . Helpdesk::STATUSES[$changes['status']][0], ['status' => ['from' => $t['status'], 'to' => $changes['status']]]);
        }

        $emailed = false;
        $emailError = null;
        // Internal notes are never emailed.
        if (!$internal && (int) $v['notify_requester'] === 1 && $this->canEmailRequester($t)) {
            $html = '<p>' . nl2br(e($v['body'])) . '</p>'
                . '<p style="color:#5c605a;font-size:13px">— ' . e(user()['name']) . '<br>' . e(Tenant::org()['name'] ?? '') . '</p>'
                . '<p style="color:#8f948c;font-size:12px">Ticket ' . e($t['number']) . ': ' . e($t['subject']) . '. Reply to this email to respond.</p>';
            $res = Mailer::send($t['requester_email'], '[' . $t['number'] . '] Re: ' . $t['subject'], $html, [
                'related_type' => 'ticket', 'related_id' => $id, 'user_id' => Auth::id(), 'reply_to' => user()['email'] ?? null,
            ]);
            $emailed = $res['ok'];
            $emailError = $res['ok'] ? null : $res['error'];
        }

        // Tell the assignee about requester-facing activity by someone else.
        $assignee = $t['assigned_to'] ? (int) $t['assigned_to'] : null;
        if ($assignee && $assignee !== Auth::id()) {
            Notifier::notify(
                $assignee, 'ticket.reply', ($internal ? 'Internal note on ' : 'New reply on ') . $t['number'],
                user()['name'] . ': ' . str_limit($v['body'], 200), '/tickets/' . $id, !$internal
            );
        }

        $msg = $internal ? 'Internal note added.' : ($emailed ? 'Reply sent to ' . $t['requester_email'] . '.' : 'Reply added.');
        if ($emailError) {
            return $this->redirect('/tickets/' . $id, 'Reply saved, but the email could not be sent: ' . $emailError, 'warning');
        }
        return $this->done($request, $msg, '/tickets/' . $id);
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('tickets.delete');
        $t = $this->findVisible($id);
        Ticket::delete($id);
        Audit::log('ticket.deleted', 'ticket', $id, 'Deleted ticket ' . $t['number'] . ': ' . $t['subject']);
        return $this->redirect('/tickets', 'Ticket ' . $t['number'] . ' deleted.');
    }

    /** SLA targets per priority (hours). */
    public function settings(Request $request): Response
    {
        Auth::authorize('tickets.edit');
        $rules = [];
        foreach (Helpdesk::PRIORITIES as $p => $label) {
            $rules['sla_' . $p] = 'required|integer|minval:1|maxval:' . Helpdesk::MAX_SLA_HOURS;
        }
        $v = Validator::validate($request->all(), $rules, array_combine(array_keys($rules), array_map(fn ($l) => "$l SLA (hours)", Helpdesk::PRIORITIES)));
        $before = Helpdesk::slaHours();
        $hours = [];
        foreach (Helpdesk::PRIORITIES as $p => $_) {
            $hours[$p] = (int) $v['sla_' . $p];
        }
        Settings::setOrg('helpdesk.sla_hours', $hours);
        Audit::log('ticket.sla_updated', 'settings', null, 'Updated helpdesk SLA targets', Audit::diff($before, $hours));
        return $this->redirect('/tickets', 'SLA targets saved. They apply to new tickets and priority changes.');
    }

    // ---------------------------------------------------------------

    private function canEmailRequester(array $t): bool
    {
        return !empty($t['requester_email']) && Modules::enabled('email') && Auth::can('communication.send');
    }

    private function linkable(string $table): bool
    {
        return Modules::enabled($table) && Auth::can($table . '.view');
    }

    /** Contacts / customers the user may link a ticket to (data scope applied). */
    private function requesterOptions(string $table): array
    {
        if (!$this->linkable($table)) {
            return [];
        }
        $label = $table === 'contacts' ? "CONCAT_WS(' ', x.first_name, x.last_name)" : 'x.name';
        $q = DB::table($table, 'x')->select('x.id', "$label AS name", 'x.email')
            ->where('x.organization_id', Tenant::id())->whereNull('x.deleted_at');
        Auth::applyScope($q, 'x.owner_id');
        return $q->orderByRaw("$label ASC")->limit(500)->get();
    }

    private function users(): array
    {
        return DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [Tenant::id()]);
    }

    private function teamOf(?int $userId): ?int
    {
        if (!$userId) {
            return null;
        }
        $team = DB::value('SELECT team_id FROM users WHERE id = ? AND organization_id = ?', [$userId, Tenant::id()]);
        return $team ? (int) $team : null;
    }

    private function userName(?int $userId): string
    {
        if (!$userId) {
            return 'nobody';
        }
        return (string) (DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$userId, Tenant::id()]) ?? 'user #' . $userId);
    }

    private function notifyAssignee(int $id, string $number, string $subject, ?int $to, ?int $previous, ?string $dueAt): void
    {
        if ($to && $to !== Auth::id() && $to !== $previous) {
            Notifier::notify($to, 'ticket.assigned', "Ticket $number assigned to you", $subject . ($dueAt ? ' — SLA due ' . fmt_datetime($dueAt) : '') . '. Assigned by ' . user()['name'] . '.', '/tickets/' . $id);
        }
    }
}
