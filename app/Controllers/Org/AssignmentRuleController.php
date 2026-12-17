<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\AssignmentRule;
use App\Services\AssignmentEngine;
use App\Services\Audit;
use App\Services\Conditions;
use App\Services\CustomFields;
use App\Services\TenantGuard;

/** Automatic lead assignment rules (round-robin, team, specific user, least loaded, by source/campaign/location/product). */
final class AssignmentRuleController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('leads.assign');
        $org = Tenant::id();
        $rules = array_map([AssignmentRule::class, 'cast'], DB::select('SELECT r.*, t.name AS team_name FROM lead_assignment_rules r LEFT JOIN teams t ON t.id = r.team_id WHERE r.organization_id = ? ORDER BY r.priority, r.id', [$org]));
        $users = DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org]);
        $refs = [
            'source' => DB::select('SELECT id, name FROM lead_sources WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'status' => DB::select('SELECT id, name FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'product' => DB::select('SELECT id, name FROM products WHERE organization_id = ? ORDER BY name', [$org]),
            'team' => DB::select('SELECT id, name FROM teams WHERE organization_id = ? ORDER BY name', [$org]),
            'owner' => $users,
            'priority' => [['id' => 'low', 'name' => 'Low'], ['id' => 'medium', 'name' => 'Medium'], ['id' => 'high', 'name' => 'High'], ['id' => 'urgent', 'name' => 'Urgent']],
            'platform' => [['id' => 'fb', 'name' => 'Facebook'], ['id' => 'ig', 'name' => 'Instagram']],
            'form_id' => DB::select('SELECT form_id AS id, name FROM meta_forms WHERE organization_id = ? ORDER BY name', [$org]),
            'page_id' => DB::select('SELECT page_id AS id, name FROM meta_pages WHERE organization_id = ? ORDER BY name', [$org]),
        ];
        $fields = Conditions::LEAD_FIELDS;
        foreach (CustomFields::for('lead') as $f) {
            $fields['custom.' . $f['field_key']] = $f['label'] . ' (custom)';
        }
        $userNames = array_column($users, 'name', 'id');
        return $this->view('org/assignment/index', [
            'title' => 'Lead assignment', 'rules' => $rules, 'users' => $users, 'userNames' => $userNames, 'teams' => $refs['team'], 'refs' => $refs,
            'fields' => $fields, 'operators' => Conditions::OPERATORS, 'methods' => AssignmentEngine::METHODS,
            'fallback' => (int) Settings::org('leads.default_owner', 0),
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('leads.assign');
        $data = $this->payload($request);
        if (!$request->has('priority')) {
            $data['priority'] = (int) DB::value('SELECT COALESCE(MAX(priority), 0) + 10 FROM lead_assignment_rules WHERE organization_id = ?', [Tenant::id()]);
        }
        $id = AssignmentRule::create($data);
        Audit::log('assignment_rule.created', 'assignment_rule', $id, $data['name']);
        return $this->done($request, 'Assignment rule created.', '/assignment-rules', ['id' => $id]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('leads.assign');
        $rule = AssignmentRule::findOrFail($id);
        $data = $this->payload($request);
        if (json_encode($data['user_ids']) !== json_encode($rule['user_ids']) || (int) $data['team_id'] !== (int) $rule['team_id']) {
            $data['last_user_id'] = null;
        }
        AssignmentRule::update($id, $data);
        Audit::log('assignment_rule.updated', 'assignment_rule', $id, $data['name']);
        return $this->done($request, 'Assignment rule saved.', '/assignment-rules');
    }

    public function toggle(Request $request, int $id): Response
    {
        Auth::authorize('leads.assign');
        $rule = AssignmentRule::findOrFail($id);
        AssignmentRule::update($id, ['is_active' => $rule['is_active'] ? 0 : 1]);
        return $this->done($request, $rule['is_active'] ? 'Rule paused.' : 'Rule activated.', '/assignment-rules');
    }

    public function reorder(Request $request): Response
    {
        Auth::authorize('leads.assign');
        $ids = $request->input('ids', []);
        if (is_string($ids)) {
            $ids = json_decode($ids, true) ?: [];
        }
        $valid = TenantGuard::ids('lead_assignment_rules', (array) $ids);
        $p = 10;
        foreach ((array) $ids as $id) {
            if (in_array((int) $id, $valid, true)) {
                AssignmentRule::update((int) $id, ['priority' => $p]);
                $p += 10;
            }
        }
        return $this->done($request, 'Order saved.', '/assignment-rules');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('leads.assign');
        $rule = AssignmentRule::findOrFail($id);
        DB::query('UPDATE meta_forms SET assignment_rule_id = NULL WHERE organization_id = ? AND assignment_rule_id = ?', [Tenant::id(), $id]);
        AssignmentRule::delete($id);
        Audit::log('assignment_rule.deleted', 'assignment_rule', $id, $rule['name']);
        return $this->done($request, 'Assignment rule deleted.', '/assignment-rules');
    }

    /** Dry-run: which rule / employee would receive a lead with these attributes? Nothing is saved. */
    public function test(Request $request): Response
    {
        Auth::authorize('leads.assign');
        if ($request->has('fallback_owner')) {
            $uid = TenantGuard::id('users', $request->input('fallback_owner'), 'fallback_owner', 'Employee');
            Settings::setOrg('leads.default_owner', (string) ($uid ?? ''));
            return $this->done($request, 'Fallback owner saved.', '/assignment-rules');
        }
        $lead = [];
        $sample = $request->input('lead', []);
        $sample = is_array($sample) ? $sample : [];
        $map = ['source' => 'source_id', 'status' => 'status_id', 'platform' => 'meta_platform', 'campaign_id' => 'meta_campaign_id', 'campaign_name' => 'meta_campaign_name',
            'adset_name' => 'meta_adset_name', 'ad_name' => 'meta_ad_name', 'form_id' => 'meta_form_id', 'page_id' => 'meta_page_id', 'product' => 'product_id', 'owner' => 'owner_id', 'team' => 'team_id'];
        foreach ($sample as $k => $v) {
            if (!is_scalar($v)) {
                continue;
            }
            if (str_starts_with((string) $k, 'custom.')) {
                $lead['custom'][substr((string) $k, 7)] = $v;
            } else {
                $lead[$map[$k] ?? $k] = $v;
            }
        }
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            $res = AssignmentEngine::resolve($lead);
        } finally {
            $pdo->rollBack();
        }
        $name = $res['user_id'] ? DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [$res['user_id'], Tenant::id()]) : null;
        return $this->json([
            'ok' => true, 'rule' => $res['rule_name'], 'user_id' => $res['user_id'], 'user' => $name,
            'message' => $res['rule_name'] ? ('Matched "' . $res['rule_name'] . '" → ' . ($name ?? 'left unassigned')) : 'No rule matched – lead stays unassigned.',
        ]);
    }

    private function payload(Request $request): array
    {
        $v = $this->validate($request, [
            'name' => 'required|max:120', 'priority' => 'nullable|integer',
            'method' => 'required|in:' . implode(',', array_keys(AssignmentEngine::METHODS)), 'team_id' => 'nullable|integer',
        ]);
        $userIds = $request->input('user_ids', []);
        $userIds = TenantGuard::ids('users', is_array($userIds) ? $userIds : []);
        $teamId = TenantGuard::id('teams', $v['team_id'] ?? null, 'team_id', 'Team');
        if (in_array($v['method'], ['round_robin', 'least_loaded', 'specific_user'], true) && !$userIds) {
            throw new ValidationException(['user_ids' => 'Select at least one employee.']);
        }
        if ($v['method'] === 'team_round_robin' && !$teamId) {
            throw new ValidationException(['team_id' => 'Select a team.']);
        }
        $raw = $request->input('conditions', []);
        if (is_string($raw)) {
            $raw = json_decode($raw, true) ?: [];
        }
        $conditions = [];
        foreach ((array) $raw as $c) {
            if (!is_array($c) || empty($c['field'])) {
                continue;
            }
            $field = (string) $c['field'];
            if (!isset(Conditions::LEAD_FIELDS[$field]) && !str_starts_with($field, 'custom.')) {
                throw new ValidationException(['conditions' => 'Invalid condition field.']);
            }
            if (!isset(Conditions::OPERATORS[$c['operator'] ?? ''])) {
                throw new ValidationException(['conditions' => 'Invalid condition operator.']);
            }
            $conditions[] = ['field' => $field, 'operator' => $c['operator'], 'value' => mb_substr((string) ($c['value'] ?? ''), 0, 500)];
        }
        return ($request->has('priority') && $v['priority'] !== null ? ['priority' => (int) $v['priority']] : []) + [
            'name' => $v['name'], 'method' => $v['method'], 'conditions' => $conditions,
            'user_ids' => $v['method'] === 'specific_user' ? array_slice($userIds, 0, 1) : $userIds,
            'team_id' => $v['method'] === 'team_round_robin' ? $teamId : null,
        ] + ($request->has('is_active') ? ['is_active' => $request->bool('is_active') ? 1 : 0] : []);
    }
}
