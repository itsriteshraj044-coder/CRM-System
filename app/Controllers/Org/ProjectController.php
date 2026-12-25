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
use App\Models\Deal;
use App\Models\Project;
use App\Services\Audit;
use App\Services\Projects;
use App\Services\TenantGuard;

/**
 * Projects: list, create/edit (optionally from a won deal) and the project page with board, list, milestones,
 * team, time and activity tabs. Work inside a project (tasks, milestones, members, time) is in ProjectWorkController.
 */
final class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('projects.view');
        $status = $request->str('status');
        if ($status !== 'open' && !isset(Projects::STATUSES[$status])) {
            $status = '';
        }

        $base = function () use ($request) {
            $q = Project::query('p')
                ->join('LEFT JOIN customers cu ON cu.id = p.customer_id')
                ->join('LEFT JOIN users u ON u.id = p.owner_id');
            Projects::applyScope($q, 'p');
            $q->search(['p.name', 'p.code', 'cu.name'], $request->str('q'));
            if ($request->int('owner_id')) {
                $q->where('p.owner_id', $request->int('owner_id'));
            }
            if ($request->int('customer_id')) {
                $q->where('p.customer_id', $request->int('customer_id'));
            }
            return $q;
        };

        $counts = array_fill_keys(array_keys(Projects::STATUSES), 0);
        foreach ($base()->select('p.status', 'COUNT(*) AS n')->groupBy('p.status')->get() as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $counts['open'] = $counts['planning'] + $counts['active'] + $counts['on_hold'];
        $counts[''] = array_sum(array_intersect_key($counts, Projects::STATUSES));

        $q = $base()->select(
            'p.*', 'cu.name AS customer_name', 'u.name AS owner_name',
            '(SELECT COUNT(*) FROM project_tasks t WHERE t.project_id = p.id) AS task_total',
            "(SELECT COUNT(*) FROM project_tasks t WHERE t.project_id = p.id AND t.status = 'done') AS task_done",
            '(SELECT COUNT(*) FROM project_members m WHERE m.project_id = p.id) AS member_count'
        );
        if ($status === 'open') {
            $q->whereIn('p.status', ['planning', 'active', 'on_hold']);
        } elseif ($status !== '') {
            $q->where('p.status', $status);
        }
        $q->orderByRaw("FIELD(p.status, 'active', 'planning', 'on_hold', 'completed', 'cancelled'), p.due_date IS NULL, p.due_date ASC, p.id DESC");

        $customers = [];
        if (can('customers.view')) {
            $cq = DB::table('customers', 'c')->select('c.id', 'c.name')->where('c.organization_id', Tenant::id())->whereNull('c.deleted_at')
                ->whereRaw('c.id IN (SELECT customer_id FROM projects WHERE organization_id = ? AND deleted_at IS NULL AND customer_id IS NOT NULL)', [Tenant::id()]);
            Auth::applyScope($cq, 'c.owner_id');
            foreach ($cq->orderBy('c.name')->limit(500)->get() as $c) {
                $customers[(int) $c['id']] = $c['name'];
            }
        }

        return $this->view('org/projects/index', [
            'title' => 'Projects', 'p' => $q->paginate(max(1, $request->int('page', 1)), 24), 'status' => $status, 'counts' => $counts,
            'owners' => Projects::activeUsers(), 'customers' => $customers, 'filters' => $request->query,
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('projects.create');
        $project = ['status' => 'planning', 'priority' => 'medium', 'owner_id' => Auth::id(), 'currency' => Tenant::org()['currency'] ?? 'USD', 'members' => []];
        if ($request->int('deal_id')) {
            $deal = Deal::find($request->int('deal_id'));
            if (!$deal || !Auth::canSeeOwner($deal['owner_id'] !== null ? (int) $deal['owner_id'] : null)) {
                throw new HttpException(404, 'Deal not found.');
            }
            $project = array_merge($project, [
                'name' => $deal['title'], 'deal_id' => (int) $deal['id'], 'customer_id' => $deal['customer_id'], 'contact_id' => $deal['contact_id'],
                'company_id' => $deal['company_id'], 'budget' => $deal['value'], 'currency' => $deal['currency'], 'description' => $deal['description'],
                'start_date' => Projects::today(),
            ]);
            if ($deal['owner_id'] && (int) $deal['owner_id'] !== Auth::id()) {
                $project['members'] = [(int) $deal['owner_id']];
            }
            $notice = $deal['status'] !== 'won' ? 'This deal is not marked as won yet.' : null;
        }
        return $this->view('org/projects/form', ['title' => 'New project', 'notice' => $notice ?? null] + $this->formData($project));
    }

    public function store(Request $request): Response
    {
        Auth::authorize('projects.create');
        $data = $this->validated($request);
        $members = $this->memberIds($request);
        $data['owner_id'] ??= Auth::id();
        $data['created_by'] = Auth::id();
        $data['completed_at'] = $data['status'] === 'completed' ? DB::now() : null;

        $project = DB::transaction(function () use ($data, $members) {
            $data['code'] = Projects::nextCode();
            $id = Project::create($data);
            if ($data['owner_id']) {
                Projects::addMember($id, (int) $data['owner_id'], 'Owner');
            }
            foreach ($members as $uid) {
                Projects::addMember($id, $uid, 'Member');
            }
            // a creator with a restricted data scope must still be able to open the project they just created
            if (Auth::visibleUserIds() && (int) $data['owner_id'] !== (int) Auth::id()) {
                Projects::addMember($id, (int) Auth::id(), 'Member');
            }
            return Project::find($id);
        });
        Projects::audit('created', $project, 'Project created: ' . $project['name'], $project['deal_id'] ? ['deal_id' => ['from' => null, 'to' => (int) $project['deal_id']]] : []);
        if ($project['deal_id']) {
            \App\Services\Activity::log('deal', (int) $project['deal_id'], 'updated', 'Project ' . $project['code'] . ' created: ' . $project['name']);
        }
        return $this->redirect('/projects/' . $project['id'], 'Project ' . $project['code'] . ' created.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('projects.view');
        $project = Projects::findVisible($id);
        $org = Tenant::id();
        $refs = [];
        foreach (['customer_id' => ['customers', 'name', '/customers/'], 'contact_id' => ['contacts', "CONCAT_WS(' ', first_name, last_name)", '/contacts/'],
            'company_id' => ['companies', 'name', '/companies/'], 'deal_id' => ['deals', 'title', '/deals/'], 'owner_id' => ['users', 'name', null]] as $k => [$t, $col, $u]) {
            if ($project[$k]) {
                $name = DB::value("SELECT $col FROM `$t` WHERE id = ? AND organization_id = ?", [$project[$k], $org]);
                if ($name !== null) {
                    $refs[$k] = [$name, $u ? $u . $project[$k] : null];
                }
            }
        }

        $tasks = DB::select(
            'SELECT t.*, u.name AS assignee_name, m.name AS milestone_name,
                    (SELECT COALESCE(SUM(l.minutes), 0) FROM project_time_logs l WHERE l.project_task_id = t.id) AS logged_minutes
             FROM project_tasks t LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN project_milestones m ON m.id = t.milestone_id
             WHERE t.organization_id = ? AND t.project_id = ? ORDER BY t.sort_order, t.id',
            [$org, $id]
        );
        $byStatus = array_fill_keys(array_keys(Projects::TASK_STATUSES), []);
        foreach ($tasks as $t) {
            $byStatus[$t['status']][] = $t;
        }
        $milestones = DB::select(
            "SELECT m.*, (SELECT COUNT(*) FROM project_tasks t WHERE t.milestone_id = m.id) AS task_total,
                    (SELECT COUNT(*) FROM project_tasks t WHERE t.milestone_id = m.id AND t.status = 'done') AS task_done
             FROM project_milestones m WHERE m.organization_id = ? AND m.project_id = ? ORDER BY m.completed_at IS NOT NULL, m.sort_order, m.due_date IS NULL, m.due_date, m.id",
            [$org, $id]
        );
        $members = Projects::members($id);
        $memberStats = [];
        foreach (DB::select(
            "SELECT assigned_to, COUNT(*) AS total, SUM(status = 'done') AS done FROM project_tasks WHERE organization_id = ? AND project_id = ? AND assigned_to IS NOT NULL GROUP BY assigned_to",
            [$org, $id]
        ) as $r) {
            $memberStats[(int) $r['assigned_to']] = ['total' => (int) $r['total'], 'done' => (int) $r['done'], 'minutes' => 0];
        }
        $timeByUser = [];
        foreach (DB::select(
            'SELECT l.user_id, u.name, SUM(l.minutes) AS minutes, COUNT(*) AS entries FROM project_time_logs l JOIN users u ON u.id = l.user_id
             WHERE l.organization_id = ? AND l.project_id = ? GROUP BY l.user_id, u.name ORDER BY minutes DESC',
            [$org, $id]
        ) as $r) {
            $timeByUser[(int) $r['user_id']] = ['name' => $r['name'], 'minutes' => (int) $r['minutes'], 'entries' => (int) $r['entries']];
        }
        $timeLogs = DB::select(
            'SELECT l.*, u.name AS user_name, t.title AS task_title FROM project_time_logs l JOIN users u ON u.id = l.user_id JOIN project_tasks t ON t.id = l.project_task_id
             WHERE l.organization_id = ? AND l.project_id = ? ORDER BY l.logged_on DESC, l.id DESC LIMIT 100',
            [$org, $id]
        );
        $activity = DB::select(
            "SELECT * FROM audit_logs WHERE organization_id = ? AND entity_type = 'project' AND entity_id = ? ORDER BY created_at DESC, id DESC LIMIT 100",
            [$org, $id]
        );

        $me = (int) Auth::id();
        return $this->view('org/projects/show', [
            'title' => $project['code'] . ' · ' . $project['name'], 'project' => $project, 'refs' => $refs, 'stats' => Projects::stats($id),
            'tasks' => $tasks, 'byStatus' => $byStatus, 'milestones' => $milestones, 'members' => $members, 'memberStats' => $memberStats,
            'timeByUser' => $timeByUser, 'timeLogs' => $timeLogs, 'activity' => $activity, 'users' => Projects::activeUsers(),
            'canEdit' => Auth::can('projects.edit'), 'isMember' => isset($members[$me]), 'meId' => $me,
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('projects.edit');
        $project = Projects::findVisible($id);
        $project['members'] = array_keys(Projects::members($id));
        return $this->view('org/projects/form', ['title' => 'Edit ' . $project['code']] + $this->formData($project));
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('projects.edit');
        $before = Projects::findVisible($id);
        $data = $this->validated($request, $before);
        if ($data['status'] === 'completed') {
            $data['completed_at'] = $before['completed_at'] ?: DB::now();
        } else {
            $data['completed_at'] = null;
        }
        Project::update($id, $data);
        if (!empty($data['owner_id'])) {
            Projects::addMember($id, (int) $data['owner_id'], 'Owner');
        }
        $after = Project::find($id);
        $diff = Audit::diff($before, $after);
        unset($diff['completed_at']);
        if ($diff) {
            Projects::audit('updated', $after, 'Updated ' . implode(', ', array_map(fn ($k) => str_replace(['_id', '_'], ['', ' '], $k), array_keys($diff))), $diff);
        }
        return $this->redirect('/projects/' . $id, 'Project updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('projects.delete');
        $project = Projects::findVisible($id);
        Project::delete($id);
        Projects::audit('deleted', $project, 'Project deleted: ' . $project['name']);
        return $this->redirect('/projects', 'Project ' . $project['code'] . ' deleted.');
    }

    // ---------------------------------------------------------------

    private function formData(array $project): array
    {
        $opts = function (string $table, string $label, string $model) use ($project): array {
            $q = $model::query('x')->select('x.id', $label . ' AS label');
            Auth::applyScope($q, 'x.owner_id');
            $out = [];
            foreach ($q->orderBy('x.id', 'DESC')->limit(1000)->get() as $r) {
                $out[(int) $r['id']] = (string) $r['label'];
            }
            // keep an existing link selectable even when it is outside the user's scope
            $current = (int) ($project[$table] ?? 0);
            if ($current && !isset($out[$current])) {
                $tbl = ['customer_id' => 'customers', 'contact_id' => 'contacts', 'company_id' => 'companies', 'deal_id' => 'deals'][$table];
                $name = DB::value("SELECT $label FROM `$tbl` x WHERE x.id = ? AND x.organization_id = ?", [$current, Tenant::id()]);
                if ($name !== null) {
                    $out[$current] = (string) $name;
                }
            }
            asort($out, SORT_NATURAL | SORT_FLAG_CASE);
            return $out;
        };
        $deals = [];
        if (can('deals.view')) {
            $dq = Deal::query('x')->select('x.id', 'x.title', 'x.status')->whereRaw("x.status = 'won' OR x.id = ?", [(int) ($project['deal_id'] ?? 0)]);
            Auth::applyScope($dq, 'x.owner_id');
            foreach ($dq->orderBy('x.won_at', 'DESC')->limit(500)->get() as $d) {
                $deals[(int) $d['id']] = $d['title'] . ($d['status'] !== 'won' ? ' (' . $d['status'] . ')' : '');
            }
        }
        return [
            'project' => $project,
            'users' => Projects::activeUsers(),
            'customers' => can('customers.view') ? $opts('customer_id', 'x.name', \App\Models\Customer::class) : [],
            'contacts' => can('contacts.view') ? $opts('contact_id', "CONCAT_WS(' ', x.first_name, x.last_name)", \App\Models\Contact::class) : [],
            'companies' => can('companies.view') ? $opts('company_id', 'x.name', \App\Models\Company::class) : [],
            'deals' => $deals,
        ];
    }

    private function validated(Request $request, array $existing = []): array
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|max:190',
            'status' => 'required|in:' . implode(',', array_keys(Projects::STATUSES)),
            'priority' => 'required|in:' . implode(',', array_keys(Projects::PRIORITIES)),
            'owner_id' => 'nullable|integer', 'customer_id' => 'nullable|integer', 'contact_id' => 'nullable|integer',
            'company_id' => 'nullable|integer', 'deal_id' => 'nullable|integer',
            'start_date' => 'nullable|date', 'due_date' => 'nullable|date',
            'budget' => 'nullable|numeric|minval:0|maxval:99999999999999', 'currency' => 'nullable|regex:/^[A-Za-z]{3}$/',
            'description' => 'nullable|max:20000',
        ], ['owner_id' => 'Owner', 'deal_id' => 'Deal']);

        $data['owner_id'] = TenantGuard::id('users', $data['owner_id'] ?? null, 'owner_id', 'Owner');
        if ($data['owner_id'] && !DB::value("SELECT 1 FROM users WHERE id = ? AND status = 'active'", [$data['owner_id']]) && (int) ($existing['owner_id'] ?? 0) !== $data['owner_id']) {
            throw new ValidationException(['owner_id' => 'Owner is invalid.'], $request->all());
        }
        foreach (['customer_id' => 'customers', 'contact_id' => 'contacts', 'company_id' => 'companies', 'deal_id' => 'deals'] as $k => $t) {
            $label = ucfirst(str_replace('_id', '', $k));
            $unchanged = $existing && (int) ($existing[$k] ?? 0) === (int) ($data[$k] ?? 0);
            // a new link must be inside the user's data scope; an existing link may be kept as it is
            $data[$k] = $unchanged
                ? TenantGuard::id($t, $data[$k] ?? null, $k, $label)
                : TenantGuard::visibleId($t, $data[$k] ?? null, $k, $label);
        }
        foreach (['start_date', 'due_date'] as $k) {
            $data[$k] = !empty($data[$k]) ? date('Y-m-d', strtotime((string) $data[$k])) : null;
        }
        if ($data['start_date'] && $data['due_date'] && $data['due_date'] < $data['start_date']) {
            throw new ValidationException(['due_date' => 'Due date cannot be before the start date.'], $request->all());
        }
        $data['budget'] = isset($data['budget']) ? round((float) $data['budget'], 2) : null;
        $data['currency'] = strtoupper((string) ($data['currency'] ?: (Tenant::org()['currency'] ?? 'USD')));
        $data['description'] = ($data['description'] ?? '') !== '' ? $data['description'] : null;
        return $data;
    }

    /** members[] from the create form: active users of this organization only. */
    private function memberIds(Request $request): array
    {
        $raw = $request->input('members', []);
        if (!is_array($raw) || !$raw) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => is_scalar($v) && ctype_digit((string) $v) ? (int) $v : 0, $raw))));
        if (!$ids) {
            return [];
        }
        $valid = array_map('intval', TenantGuard::ids('users', $ids));
        if (count($valid) !== count($ids)) {
            throw new ValidationException(['members' => 'One of the selected team members is invalid.'], $request->all());
        }
        $in = implode(',', array_fill(0, count($valid), '?'));
        return array_map('intval', DB::column("SELECT id FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL AND id IN ($in)", [Tenant::id(), ...$valid]));
    }
}
