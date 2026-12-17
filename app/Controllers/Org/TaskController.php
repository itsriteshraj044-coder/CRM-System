<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Models\Task;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Notifier;
use App\Services\TenantGuard;

/** Tasks, follow-ups and reminders with a daily task dashboard. */
final class TaskController extends Controller
{
    public const TYPES = ['todo' => 'To-do', 'call' => 'Call', 'email' => 'Email', 'meeting' => 'Meeting', 'follow_up' => 'Follow-up', 'whatsapp' => 'WhatsApp'];
    public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'];
    public const STATUSES = ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    public const RELATED = ['lead' => 'leads', 'contact' => 'contacts', 'company' => 'companies', 'customer' => 'customers', 'deal' => 'deals'];

    public function index(Request $request): Response
    {
        Auth::authorize('tasks.view');
        $view = $request->str('view', 'mine');
        $scopeIds = Auth::visibleUserIds();
        if ($scopeIds === [] && $view === 'team' && user()['team_id']) {
            $scopeIds = array_map('intval', DB::column('SELECT id FROM users WHERE organization_id = ? AND team_id = ?', [Tenant::id(), user()['team_id']]));
        }

        $q = Task::query('t')->select('t.*', 'u.name AS assignee_name')
            ->join('LEFT JOIN users u ON u.id = t.assigned_to');
        if ($view === 'mine') {
            $q->where('t.assigned_to', Auth::id());
        } elseif ($scopeIds) {
            $q->whereRaw('(t.assigned_to IN (' . implode(',', array_map('intval', $scopeIds)) . ') OR t.created_by = ?)', [Auth::id()]);
        }
        $status = $request->str('status', 'open');
        if ($status === 'open') {
            $q->whereIn('t.status', ['pending', 'in_progress']);
        } elseif (isset(self::STATUSES[$status])) {
            $q->where('t.status', $status);
        }
        if (isset(self::PRIORITIES[$p = $request->str('priority')])) {
            $q->where('t.priority', $p);
        }
        if (isset(self::TYPES[$t = $request->str('type')])) {
            $q->where('t.type', $t);
        }
        [$todayStart, $todayEnd] = self::todayRange();
        switch ($request->str('due')) {
            case 'overdue':
                $q->whereRaw('t.due_at < ? AND t.status IN (\'pending\',\'in_progress\')', [DB::now()]);
                break;
            case 'today':
                $q->whereRaw('t.due_at >= ? AND t.due_at < ?', [$todayStart, $todayEnd]);
                break;
            case 'week':
                $q->whereRaw('t.due_at >= ? AND t.due_at < ?', [$todayStart, gmdate('Y-m-d H:i:s', strtotime($todayStart . ' UTC') + 7 * 86400)]);
                break;
        }
        $q->search(['t.title', 't.description'], $request->str('q'));
        $q->orderByRaw('t.due_at IS NULL, t.due_at ASC, t.id DESC');
        $p = $q->paginate($request->int('page', 1), 30);

        // Daily dashboard (always "mine")
        $me = Auth::id();
        $stats = [
            'today' => (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') AND due_at >= ? AND due_at < ?", [Tenant::id(), $me, $todayStart, $todayEnd]),
            'overdue' => (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') AND due_at < ?", [Tenant::id(), $me, DB::now()]),
            'done_today' => (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status = 'completed' AND completed_at >= ? AND completed_at < ?", [Tenant::id(), $me, $todayStart, $todayEnd]),
            'open' => (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress')", [Tenant::id(), $me]),
        ];

        $related = self::relatedLabels($p['data']);
        $focus = $request->int('task') ? Task::find($request->int('task')) : null;
        if ($focus && !self::canSee($focus)) {
            $focus = null;
        }
        return $this->view('org/tasks/index', [
            'title' => 'Tasks', 'p' => $p, 'stats' => $stats, 'view' => $view, 'related' => $related, 'focus' => $focus,
            'users' => self::assignableUsers(), 'filters' => $request->query,
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('tasks.create');
        $data = $this->payload($request);
        $data['created_by'] = Auth::id();
        $data['status'] = 'pending';
        $id = Task::create($data);
        $task = Task::find($id);
        if ($task['related_type']) {
            Activity::log($task['related_type'], (int) $task['related_id'], 'task', 'Task created: ' . $task['title']);
        }
        $this->notifyAssignee($task, null);
        Audit::log('task.created', 'task', $id, $task['title']);
        return $this->done($request, 'Task created.', local_path($request->str('_back'), '/tasks'), ['id' => $id]);
    }

    public function update(Request $request, int $id): Response
    {
        $task = Task::findOrFail($id);
        if (!self::canSee($task) || !Auth::can('tasks.edit')) {
            throw new HttpException(403, 'You cannot edit this task.');
        }
        $data = $this->payload($request, $task);
        if ($request->has('status') && isset(self::STATUSES[$request->str('status')])) {
            $data['status'] = $request->str('status');
            $data['completed_at'] = $data['status'] === 'completed' ? ($task['completed_at'] ?: DB::now()) : null;
        }
        if (array_key_exists('remind_at', $data) && $data['remind_at'] !== $task['remind_at']) {
            $data['reminded_at'] = null;
        }
        if (array_key_exists('due_at', $data) && $data['due_at'] !== $task['due_at']) {
            $data['overdue_notified_at'] = null;
        }
        Task::update($id, $data);
        $this->notifyAssignee(Task::find($id), $task['assigned_to'] ? (int) $task['assigned_to'] : null);
        Audit::log('task.updated', 'task', $id, $task['title']);
        return $this->done($request, 'Task updated.', local_path($request->str('_back'), '/tasks'));
    }

    public function complete(Request $request, int $id): Response
    {
        $task = Task::findOrFail($id);
        if (!self::canSee($task) || !Auth::can('tasks.edit') && (int) $task['assigned_to'] !== Auth::id()) {
            throw new HttpException(403, 'You cannot complete this task.');
        }
        $reopen = $task['status'] === 'completed';
        Task::update($id, ['status' => $reopen ? 'pending' : 'completed', 'completed_at' => $reopen ? null : DB::now()]);
        if (!$reopen && $task['related_type']) {
            Activity::log($task['related_type'], (int) $task['related_id'], 'task', 'Task completed: ' . $task['title']);
            if ($task['related_type'] === 'lead' && in_array($task['type'], ['call', 'email', 'meeting', 'whatsapp', 'follow_up'], true)) {
                \App\Services\LeadService::touch((int) $task['related_id']);
            }
        }
        return $this->done($request, $reopen ? 'Task reopened.' : 'Task completed.', local_path($request->str('_back'), '/tasks'), ['status' => $reopen ? 'pending' : 'completed']);
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('tasks.delete');
        $task = Task::findOrFail($id);
        if (!self::canSee($task)) {
            throw new HttpException(403);
        }
        Task::delete($id);
        Audit::log('task.deleted', 'task', $id, $task['title']);
        return $this->done($request, 'Task deleted.', local_path($request->str('_back'), '/tasks'));
    }

    // ---------------------------------------------------------------

    private function payload(Request $request, ?array $existing = null): array
    {
        $v = $this->validate($request, [
            'title' => 'required|max:190', 'description' => 'nullable|max:5000',
            'type' => 'required|in:' . implode(',', array_keys(self::TYPES)),
            'priority' => 'required|in:' . implode(',', array_keys(self::PRIORITIES)),
            'due_at' => 'nullable|date', 'remind_at' => 'nullable|date', 'assigned_to' => 'nullable|integer',
            'related_type' => 'nullable|in:' . implode(',', array_keys(self::RELATED)), 'related_id' => 'nullable|integer',
        ]);
        $assignee = TenantGuard::id('users', $v['assigned_to'] ?? null, 'assigned_to', 'Assignee') ?? Auth::id();
        if ($assignee !== Auth::id() && $assignee !== ($existing ? (int) $existing['assigned_to'] : null) && !Auth::can('tasks.assign')) {
            throw new HttpException(403, 'You do not have permission to assign tasks to other employees.');
        }
        $relType = $v['related_type'] ?? null;
        $relId = null;
        if ($relType && !empty($v['related_id'])) {
            $keep = $existing && $existing['related_type'] === $relType && (int) $existing['related_id'] === (int) $v['related_id'];
            $relId = $keep
                ? TenantGuard::id(self::RELATED[$relType], $v['related_id'], 'related_id', 'Related record')
                : TenantGuard::visibleId(self::RELATED[$relType], $v['related_id'], 'related_id', 'Related record');
        } else {
            $relType = null;
        }
        return [
            'title' => $v['title'], 'description' => $v['description'] ?? null, 'type' => $v['type'], 'priority' => $v['priority'],
            'due_at' => to_utc($v['due_at'] ?? null), 'remind_at' => to_utc($v['remind_at'] ?? null),
            'assigned_to' => $assignee, 'related_type' => $relType, 'related_id' => $relId,
        ];
    }

    private function notifyAssignee(array $task, ?int $previous): void
    {
        $to = $task['assigned_to'] ? (int) $task['assigned_to'] : null;
        if ($to && $to !== Auth::id() && $to !== $previous) {
            Notifier::notify($to, 'task.assigned', 'New task assigned: ' . $task['title'],
                ($task['due_at'] ? 'Due ' . fmt_datetime($task['due_at']) . '. ' : '') . 'Assigned by ' . user()['name'], '/tasks?task=' . $task['id']);
        }
    }

    public static function canSee(array $task): bool
    {
        $ids = Auth::visibleUserIds();
        return !$ids || in_array((int) $task['assigned_to'], $ids, true) || (int) $task['created_by'] === Auth::id();
    }

    public static function assignableUsers(): array
    {
        $q = 'SELECT id, name FROM users WHERE organization_id = ? AND status = \'active\' AND deleted_at IS NULL';
        if (!Auth::can('tasks.assign')) {
            $q .= ' AND id = ' . (int) Auth::id();
        }
        return DB::select($q . ' ORDER BY name', [Tenant::id()]);
    }

    /** [start, end) of "today" in the viewer's timezone, as UTC strings. */
    public static function todayRange(): array
    {
        $tz = new \DateTimeZone(org_tz());
        $start = new \DateTime('today', $tz);
        $end = (clone $start)->modify('+1 day');
        $utc = new \DateTimeZone('UTC');
        return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** Resolve "related record" labels for a list of tasks: key "type:id" => [label, url]. */
    public static function relatedLabels(array $tasks): array
    {
        $byType = [];
        foreach ($tasks as $t) {
            if ($t['related_type'] && $t['related_id']) {
                $byType[$t['related_type']][] = (int) $t['related_id'];
            }
        }
        $out = [];
        $labelSql = [
            'lead' => 'full_name', 'contact' => "CONCAT_WS(' ', first_name, last_name)", 'company' => 'name', 'customer' => 'name', 'deal' => 'title',
        ];
        foreach ($byType as $type => $ids) {
            $ids = array_values(array_unique($ids));
            $in = implode(',', array_fill(0, count($ids), '?'));
            $table = self::RELATED[$type];
            foreach (DB::select("SELECT id, {$labelSql[$type]} AS label FROM `$table` WHERE organization_id = ? AND id IN ($in)", [Tenant::id(), ...$ids]) as $r) {
                $out["$type:{$r['id']}"] = [$r['label'], "/$table/{$r['id']}"];
            }
        }
        return $out;
    }
}
