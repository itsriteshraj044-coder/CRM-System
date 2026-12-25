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
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Services\Notifier;
use App\Services\Projects;
use App\Services\TenantGuard;

/**
 * Work inside a project: team members, milestones, board tasks (incl. drag & drop moves) and time logs.
 *
 * Permissions: projects.edit manages everything. Without it, a project member may still move the tasks assigned
 * to them on the board and log (and remove) their own time; everything else is 403.
 */
final class ProjectWorkController extends Controller
{
    // ---------------- team ----------------

    public function addMember(Request $request, int $id): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $v = Validator::validate($request->all(), ['user_id' => 'required|integer', 'role' => 'nullable|max:60'], ['user_id' => 'Team member']);
        $uid = TenantGuard::id('users', $v['user_id'], 'user_id', 'Team member');
        if (!DB::value("SELECT 1 FROM users WHERE id = ? AND status = 'active' AND deleted_at IS NULL", [$uid])) {
            throw new ValidationException(['user_id' => 'Team member is invalid.'], $request->all());
        }
        $role = ($v['role'] ?? '') !== '' ? $v['role'] : 'Member';
        if (Projects::isMember($id, $uid)) {
            DB::update('project_members', ['role' => $role], ['project_id' => $id, 'user_id' => $uid, 'organization_id' => Tenant::id()]);
            return $this->done($request, 'Role updated.', $this->tabUrl($id, 'team'));
        }
        Projects::addMember($id, $uid, $role);
        $name = (string) DB::value('SELECT name FROM users WHERE id = ?', [$uid]);
        Projects::audit('member_added', $project, "Added $name to the team ($role)");
        if ($uid !== Auth::id()) {
            Notifier::notify($uid, 'project.member_added', 'You were added to project ' . $project['code'], $project['name'] . ' · role: ' . $role, '/projects/' . $id, false);
        }
        return $this->done($request, "$name added to the team.", $this->tabUrl($id, 'team'));
    }

    public function removeMember(Request $request, int $id, int $userId): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        if (!Projects::isMember($id, $userId)) {
            throw new HttpException(404, 'Team member not found.');
        }
        if ((int) $project['owner_id'] === $userId) {
            throw new ValidationException(['user_id' => 'The project owner cannot be removed from the team. Change the owner first.']);
        }
        DB::transaction(function () use ($id, $userId) {
            DB::delete('project_members', ['project_id' => $id, 'user_id' => $userId, 'organization_id' => Tenant::id()]);
            // open tasks of a former member go back to "unassigned" (tasks are assigned to members only)
            DB::query("UPDATE project_tasks SET assigned_to = NULL, updated_at = ? WHERE organization_id = ? AND project_id = ? AND assigned_to = ? AND status <> 'done'", [DB::now(), Tenant::id(), $id, $userId]);
        });
        $name = (string) DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$userId, Tenant::id()]);
        Projects::audit('member_removed', $project, "Removed $name from the team");
        return $this->done($request, "$name removed from the team.", $this->tabUrl($id, 'team'));
    }

    // ---------------- milestones ----------------

    public function storeMilestone(Request $request, int $id): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $v = Validator::validate($request->all(), ['name' => 'required|max:190', 'due_date' => 'nullable|date'], ['name' => 'Milestone']);
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM project_milestones WHERE organization_id = ? AND project_id = ?', [Tenant::id(), $id]);
        $mid = ProjectMilestone::create(['project_id' => $id, 'name' => $v['name'], 'due_date' => $this->date($v['due_date'] ?? null), 'sort_order' => $sort]);
        Projects::audit('milestone_created', $project, 'Milestone added: ' . $v['name']);
        return $this->done($request, 'Milestone added.', $this->tabUrl($id, 'milestones'), ['id' => $mid]);
    }

    /** Toggle a milestone between completed and open. */
    public function completeMilestone(Request $request, int $id, int $milestoneId): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $m = $this->milestone($id, $milestoneId);
        $reopen = $m['completed_at'] !== null;
        ProjectMilestone::update($milestoneId, ['completed_at' => $reopen ? null : DB::now()]);
        Projects::audit($reopen ? 'milestone_reopened' : 'milestone_completed', $project, ($reopen ? 'Milestone reopened: ' : 'Milestone completed: ') . $m['name']);
        return $this->done($request, $reopen ? 'Milestone reopened.' : 'Milestone completed.', $this->tabUrl($id, 'milestones'), ['completed' => !$reopen]);
    }

    public function destroyMilestone(Request $request, int $id, int $milestoneId): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $m = $this->milestone($id, $milestoneId);
        ProjectMilestone::delete($milestoneId); // tasks keep existing (milestone_id → NULL by FK)
        Projects::audit('milestone_deleted', $project, 'Milestone deleted: ' . $m['name']);
        return $this->done($request, 'Milestone deleted.', $this->tabUrl($id, 'milestones'));
    }

    // ---------------- tasks ----------------

    public function storeTask(Request $request, int $id): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $data = $this->taskPayload($request, $project);
        $data['project_id'] = $id;
        $data['created_by'] = Auth::id();
        $data['completed_at'] = $data['status'] === 'done' ? DB::now() : null;
        $data['sort_order'] = $this->nextSort($id, $data['status']);
        $tid = ProjectTask::create($data);
        $task = ProjectTask::find($tid);
        Projects::audit('task_created', $project, 'Task added: ' . $task['title']);
        $this->notifyAssignee($project, $task, null);
        return $this->done($request, 'Task added.', $this->tabUrl($id, $request->str('_tab') === 'list' ? 'list' : 'board'), ['id' => $tid]);
    }

    public function updateTask(Request $request, int $id, int $taskId): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $before = $this->task($id, $taskId);
        $data = $this->taskPayload($request, $project, $before);
        if ($data['status'] !== $before['status']) {
            $data['completed_at'] = $data['status'] === 'done' ? DB::now() : null;
            $data['sort_order'] = $this->nextSort($id, $data['status']);
        }
        ProjectTask::update($taskId, $data);
        $after = ProjectTask::find($taskId);
        $diff = \App\Services\Audit::diff($before, $after);
        unset($diff['completed_at'], $diff['sort_order']);
        if ($diff) {
            Projects::audit('task_updated', $project, 'Task updated: ' . $after['title'], $diff);
        }
        $this->notifyAssignee($project, $after, $before['assigned_to'] !== null ? (int) $before['assigned_to'] : null);
        return $this->done($request, 'Task updated.', $this->tabUrl($id, $request->str('_tab') === 'list' ? 'list' : 'board'));
    }

    public function destroyTask(Request $request, int $id, int $taskId): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $task = $this->task($id, $taskId);
        ProjectTask::delete($taskId);
        Projects::audit('task_deleted', $project, 'Task deleted: ' . $task['title']);
        return $this->done($request, 'Task deleted.', $this->tabUrl($id, $request->str('_tab') === 'list' ? 'list' : 'board'));
    }

    /** Board drag & drop: {id, stage_id: status, order: [ids of the target column]} (same contract as the deal board). */
    public function moveTask(Request $request, int $id): Response
    {
        Auth::authorize('projects.view');
        $project = Projects::findVisible($id);
        $task = $this->task($id, $request->int('id'));
        if (!Auth::can('projects.edit') && ((int) $task['assigned_to'] !== Auth::id() || !Projects::isMember($id, Auth::id()))) {
            throw new HttpException(403, 'You can only move tasks assigned to you.');
        }
        $status = $request->str('stage_id') ?: $request->str('status');
        if (!isset(Projects::TASK_STATUSES[$status])) {
            throw new HttpException(422, 'Invalid status.');
        }
        $changed = $status !== $task['status'];
        DB::transaction(function () use ($id, $task, $status, $changed, $request) {
            if ($changed) {
                ProjectTask::update((int) $task['id'], ['status' => $status, 'completed_at' => $status === 'done' ? DB::now() : null]);
            }
            $order = $request->input('order', []);
            if (is_array($order) && $order) {
                $pos = 0;
                foreach ($order as $oid) {
                    if (is_scalar($oid) && ctype_digit((string) $oid)) {
                        DB::update('project_tasks', ['sort_order' => $pos++], ['id' => (int) $oid, 'organization_id' => Tenant::id(), 'project_id' => $id, 'status' => $status]);
                    }
                }
            } elseif ($changed) {
                ProjectTask::update((int) $task['id'], ['sort_order' => $this->nextSort($id, $status)]);
            }
        });
        $label = Projects::TASK_STATUSES[$status][0];
        if ($changed) {
            Projects::audit('task_moved', $project, 'Task "' . $task['title'] . '" moved to ' . $label, ['status' => ['from' => $task['status'], 'to' => $status]]);
        }
        $msg = 'Moved to ' . $label;
        if (!$request->wantsJson()) {
            return $this->back($request, $msg, 'success', '/projects/' . $id);
        }
        return $this->json(['ok' => true, 'message' => $msg, 'columns' => $this->columns($id), 'stats' => Projects::stats($id)]);
    }

    // ---------------- time ----------------

    public function logTime(Request $request, int $id): Response
    {
        Auth::authorize('projects.view');
        $project = Projects::findVisible($id);
        if (!Auth::can('projects.edit') && !Projects::isMember($id, Auth::id())) {
            throw new HttpException(403, 'Only team members can log time on this project.');
        }
        $v = Validator::validate($request->all(), [
            'project_task_id' => 'required|integer', 'minutes' => 'nullable|integer', 'hours' => 'nullable|numeric',
            'logged_on' => 'nullable|date', 'note' => 'nullable|max:500',
        ], ['project_task_id' => 'Task']);
        $task = ProjectTask::find($v['project_task_id']);
        if (!$task || (int) $task['project_id'] !== $id) {
            throw new ValidationException(['project_task_id' => 'Task is invalid.'], $request->all());
        }
        $minutes = isset($v['minutes']) ? (int) $v['minutes'] : (isset($v['hours']) ? (int) round((float) $v['hours'] * 60) : 0);
        if ($minutes < 1 || $minutes > Projects::MAX_MINUTES) {
            throw new ValidationException(['minutes' => 'Time must be between 1 minute and 24 hours.'], $request->all());
        }
        $loggedOn = $this->date($v['logged_on'] ?? null) ?? Projects::today();
        if ($loggedOn > date('Y-m-d', strtotime(Projects::today() . ' +1 day'))) {
            throw new ValidationException(['logged_on' => 'Time cannot be logged in the future.'], $request->all());
        }
        $lid = DB::insert('project_time_logs', [
            'organization_id' => Tenant::id(), 'project_id' => $id, 'project_task_id' => (int) $task['id'], 'user_id' => Auth::id(),
            'minutes' => $minutes, 'note' => ($v['note'] ?? '') !== '' ? $v['note'] : null, 'logged_on' => $loggedOn, 'created_at' => DB::now(),
        ]);
        Projects::audit('time_logged', $project, Projects::duration($minutes) . ' logged on "' . $task['title'] . '"');
        return $this->done($request, Projects::duration($minutes) . ' logged.', $this->tabUrl($id, 'time'), ['id' => $lid, 'minutes' => $minutes]);
    }

    public function destroyTime(Request $request, int $id, int $logId): Response
    {
        Auth::authorize('projects.view');
        $project = Projects::findVisible($id);
        $log = DB::first('SELECT * FROM project_time_logs WHERE id = ? AND organization_id = ? AND project_id = ?', [$logId, Tenant::id(), $id]);
        if (!$log) {
            throw new HttpException(404, 'Time entry not found.');
        }
        if (!Auth::can('projects.edit') && (int) $log['user_id'] !== Auth::id()) {
            throw new HttpException(403, 'You can only remove your own time entries.');
        }
        DB::delete('project_time_logs', ['id' => $logId, 'organization_id' => Tenant::id()]);
        Projects::audit('time_deleted', $project, 'Time entry of ' . Projects::duration((int) $log['minutes']) . ' removed');
        return $this->done($request, 'Time entry removed.', $this->tabUrl($id, 'time'));
    }

    // ---------------------------------------------------------------

    private function taskPayload(Request $request, array $project, ?array $existing = null): array
    {
        $v = Validator::validate($request->all(), [
            'title' => 'required|max:190', 'description' => 'nullable|max:10000',
            'status' => 'nullable|in:' . implode(',', array_keys(Projects::TASK_STATUSES)),
            'priority' => 'nullable|in:' . implode(',', array_keys(Projects::PRIORITIES)),
            'assigned_to' => 'nullable|integer', 'milestone_id' => 'nullable|integer', 'due_date' => 'nullable|date',
            'estimate_hours' => 'nullable|numeric|minval:0|maxval:9999',
        ], ['assigned_to' => 'Assignee', 'milestone_id' => 'Milestone', 'estimate_hours' => 'Estimate']);
        $assignee = TenantGuard::id('users', $v['assigned_to'] ?? null, 'assigned_to', 'Assignee');
        $keep = $existing && $assignee !== null && (int) $existing['assigned_to'] === $assignee;
        if ($assignee !== null && !$keep && !Projects::isMember((int) $project['id'], $assignee)) {
            throw new ValidationException(['assigned_to' => 'Tasks can only be assigned to members of the project team.'], $request->all());
        }
        $milestone = null;
        if (!empty($v['milestone_id'])) {
            $milestone = (int) DB::value('SELECT id FROM project_milestones WHERE id = ? AND organization_id = ? AND project_id = ?', [(int) $v['milestone_id'], Tenant::id(), (int) $project['id']]) ?: null;
            if ($milestone === null) {
                throw new ValidationException(['milestone_id' => 'Milestone is invalid.'], $request->all());
            }
        }
        return [
            'title' => $v['title'], 'description' => ($v['description'] ?? '') !== '' ? $v['description'] : null,
            'status' => $v['status'] ?? ($existing['status'] ?? 'todo'), 'priority' => $v['priority'] ?? ($existing['priority'] ?? 'medium'),
            'assigned_to' => $assignee, 'milestone_id' => $milestone, 'due_date' => $this->date($v['due_date'] ?? null),
            'estimate_hours' => isset($v['estimate_hours']) ? round((float) $v['estimate_hours'], 2) : null,
        ];
    }

    private function notifyAssignee(array $project, array $task, ?int $previous): void
    {
        $to = $task['assigned_to'] !== null ? (int) $task['assigned_to'] : null;
        if ($to && $to !== Auth::id() && $to !== $previous) {
            Notifier::notify($to, 'project.task_assigned', 'Task assigned: ' . $task['title'],
                $project['code'] . ' · ' . $project['name'] . ($task['due_date'] ? '. Due ' . $task['due_date'] : '') . '. Assigned by ' . (user()['name'] ?? ''),
                '/projects/' . $project['id'] . '#board');
        }
    }

    /** Board column counters for the JS (count + estimate per status). */
    private function columns(int $projectId): array
    {
        $cols = [];
        foreach (Projects::TASK_STATUSES as $k => $_) {
            $cols[$k] = ['count' => 0, 'sum' => Projects::hours(0) . ' est.'];
        }
        foreach (DB::select('SELECT status, COUNT(*) AS n, COALESCE(SUM(estimate_hours), 0) AS est FROM project_tasks WHERE organization_id = ? AND project_id = ? GROUP BY status', [Tenant::id(), $projectId]) as $r) {
            $cols[$r['status']] = ['count' => (int) $r['n'], 'sum' => Projects::hours((float) $r['est']) . ' est.'];
        }
        return $cols;
    }

    private function task(int $projectId, int $taskId): array
    {
        $t = ProjectTask::find($taskId);
        if (!$t || (int) $t['project_id'] !== $projectId) {
            throw new HttpException(404, 'Task not found.');
        }
        return $t;
    }

    private function milestone(int $projectId, int $milestoneId): array
    {
        $m = ProjectMilestone::find($milestoneId);
        if (!$m || (int) $m['project_id'] !== $projectId) {
            throw new HttpException(404, 'Milestone not found.');
        }
        return $m;
    }

    private function nextSort(int $projectId, string $status): int
    {
        return (int) DB::value('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM project_tasks WHERE organization_id = ? AND project_id = ? AND status = ?', [Tenant::id(), $projectId, $status]);
    }

    private function date(?string $value): ?string
    {
        return $value ? date('Y-m-d', strtotime($value)) : null;
    }

    private function tabUrl(int $projectId, string $tab): string
    {
        return '/projects/' . $projectId . '#' . $tab;
    }
}
