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
use App\Models\Workflow;
use App\Services\Audit;
use App\Services\Automation\Actions;
use App\Services\Automation\Automation;
use App\Services\Automation\Context;
use App\Services\Billing\PlanLimits;
use App\Services\Comm\Channels;
use App\Services\Comm\Mailer;
use App\Services\Conditions;
use App\Services\CustomFields;
use App\Services\TenantGuard;

/** Visual workflow automation builder (trigger → conditions → actions). */
final class AutomationController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('automation.view');
        $workflows = DB::select('SELECT w.*, (SELECT COUNT(*) FROM automation_logs l WHERE l.workflow_id = w.id AND l.status = \'failed\') AS failures
            FROM automation_workflows w WHERE w.organization_id = ? ORDER BY w.is_active DESC, w.name', [Tenant::id()]);
        $usage = ['used' => PlanLimits::usage('workflows'), 'limit' => PlanLimits::limit('workflows')];
        return $this->view('org/automation/index', ['title' => 'Automation', 'workflows' => $workflows, 'usage' => $usage]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('automation.create');
        $wf = ['id' => null, 'name' => '', 'description' => '', 'trigger_event' => 'lead.created', 'trigger_config' => [], 'conditions' => [], 'actions' => [], 'is_active' => 1];
        return $this->builder($wf);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('automation.edit');
        return $this->builder(Workflow::findOrFail($id));
    }

    private function builder(array $wf): Response
    {
        $org = Tenant::id();
        $refs = [
            'statuses' => DB::select('SELECT id, name FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'sources' => DB::select('SELECT id, name FROM lead_sources WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'products' => DB::select('SELECT id, name FROM products WHERE organization_id = ? AND is_active = 1 ORDER BY name', [$org]),
            'users' => DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org]),
            'teams' => DB::select('SELECT id, name FROM teams WHERE organization_id = ? ORDER BY name', [$org]),
            'roles' => DB::select('SELECT slug AS id, name FROM roles WHERE organization_id = ? ORDER BY name', [$org]),
            'pipelines' => DB::select('SELECT id, name FROM pipelines WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'stages' => DB::select('SELECT s.id, CONCAT(p.name, " › ", s.name) AS name FROM pipeline_stages s JOIN pipelines p ON p.id = s.pipeline_id WHERE s.organization_id = ? ORDER BY p.sort_order, s.sort_order', [$org]),
            'customFields' => array_map(fn ($f) => ['key' => 'custom.' . $f['field_key'], 'label' => $f['label'] . ' (custom)'], CustomFields::for('lead')),
        ];
        $warnings = [];
        if (!Mailer::config($org)) {
            $warnings['send_email'] = 'Email is not configured — "Send email" actions will fail until SMTP is set up under Integrations.';
        }
        if (!Channels::isActive('whatsapp')) {
            $warnings['send_whatsapp'] = 'WhatsApp Business is not connected — "Send WhatsApp" actions will fail until it is configured under Integrations.';
        }
        if (!Channels::isActive('sms')) {
            $warnings['send_sms'] = 'No SMS gateway is connected — "Send SMS" actions will fail until it is configured under Integrations.';
        }
        $old = \App\Core\Session::getFlash('_old', []);
        foreach (['trigger_event', 'trigger_config', 'conditions', 'actions'] as $k) {
            if (isset($old[$k]) && $old[$k] !== '') {
                $wf[$k] = $old[$k];
            }
        }
        if (!isset(Automation::TRIGGERS[$wf['trigger_event']])) {
            $wf['trigger_event'] = 'lead.created';
        }
        foreach (['trigger_config', 'conditions', 'actions'] as $k) {
            if (!is_array($wf[$k])) {
                $wf[$k] = json_decode((string) $wf[$k], true) ?: [];
            }
        }
        return $this->view('org/automation/builder', [
            'title' => $wf['id'] ? 'Edit workflow' : 'New workflow', 'wf' => $wf, 'refs' => $refs, 'warnings' => $warnings,
            'triggers' => Automation::TRIGGERS, 'actions' => Automation::ACTIONS, 'operators' => Conditions::OPERATORS,
            'leadFields' => Conditions::LEAD_FIELDS, 'mergeTags' => Context::MERGE_TAGS,
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('automation.create');
        PlanLimits::ensure('workflows');
        $data = $this->payload($request);
        $data['created_by'] = Auth::id();
        $id = Workflow::create($data);
        Audit::log('automation.created', 'workflow', $id, $data['name']);
        return $this->done($request, 'Workflow created.', '/automation', ['id' => $id]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('automation.edit');
        Workflow::findOrFail($id);
        $data = $this->payload($request);
        Workflow::update($id, $data);
        Audit::log('automation.updated', 'workflow', $id, $data['name']);
        return $this->done($request, 'Workflow saved.', '/automation', ['id' => $id]);
    }

    public function toggle(Request $request, int $id): Response
    {
        Auth::authorize('automation.edit');
        $wf = Workflow::findOrFail($id);
        Workflow::update($id, ['is_active' => $wf['is_active'] ? 0 : 1]);
        Audit::log('automation.toggled', 'workflow', $id, ($wf['is_active'] ? 'Paused ' : 'Activated ') . $wf['name']);
        return $this->done($request, $wf['is_active'] ? 'Workflow paused.' : 'Workflow activated.', '/automation', ['active' => !$wf['is_active']]);
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('automation.delete');
        $wf = Workflow::findOrFail($id);
        Workflow::delete($id);
        Audit::log('automation.deleted', 'workflow', $id, $wf['name']);
        return $this->done($request, 'Workflow deleted.', '/automation');
    }

    /** Run a workflow immediately against a chosen record (ignores is_active). */
    public function test(Request $request, int $id): Response
    {
        Auth::authorize('automation.edit');
        $wf = Workflow::findOrFail($id);
        $type = Automation::TRIGGERS[$wf['trigger_event']][1] ?? 'lead';
        $table = ['lead' => 'leads', 'deal' => 'deals', 'task' => 'tasks', 'contact' => 'contacts'][$type];
        // A test run performs the real actions, so it is limited to records inside the user's data scope.
        $subjectId = TenantGuard::visibleId($table, $request->input('subject_id'), 'subject_id', ucfirst($type));
        if (!$subjectId) {
            throw new ValidationException(['subject_id' => "Enter a $type ID to test with."]);
        }
        $raw = DB::first('SELECT * FROM automation_workflows WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        $ran = Automation::runWorkflow($raw, $type, $subjectId, ['event' => $wf['trigger_event'], 'test' => true]);
        $log = DB::first('SELECT status, message, details FROM automation_logs WHERE organization_id = ? AND workflow_id = ? ORDER BY id DESC LIMIT 1', [Tenant::id(), $id]);
        return $this->json([
            'ok' => true, 'ran' => $ran,
            'message' => $ran ? ('Ran: ' . ($log['message'] ?? 'done')) : 'Conditions did not match this record, nothing was executed.',
            'log' => $ran && $log ? ['status' => $log['status'], 'steps' => json_decode((string) $log['details'], true)] : null,
        ]);
    }

    public function logs(Request $request): Response
    {
        Auth::authorize('automation.view');
        $q = DB::table('automation_logs')->select('automation_logs.*', 'w.name AS workflow_name')
            ->join('LEFT JOIN automation_workflows w ON w.id = automation_logs.workflow_id')
            ->where('automation_logs.organization_id', Tenant::id());
        if ($wid = $request->int('workflow')) {
            $q->where('automation_logs.workflow_id', $wid);
        }
        if (in_array($s = $request->str('status'), ['success', 'partial', 'failed', 'skipped'], true)) {
            $q->where('automation_logs.status', $s);
        }
        $q->orderBy('automation_logs.id', 'DESC');
        return $this->view('org/automation/logs', [
            'title' => 'Automation logs', 'p' => $q->paginate($request->int('page', 1), 30),
            'workflows' => DB::select('SELECT id, name FROM automation_workflows WHERE organization_id = ? ORDER BY name', [Tenant::id()]),
            'filters' => $request->query,
            'pending' => (int) DB::value("SELECT COUNT(*) FROM automation_queue WHERE organization_id = ? AND status = 'pending'", [Tenant::id()]),
        ]);
    }

    // ------------------------------------------------------------------
    // Validation of the builder payload
    // ------------------------------------------------------------------

    private function payload(Request $request): array
    {
        $v = $this->validate($request, ['name' => 'required|max:190', 'description' => 'nullable|max:500', 'trigger_event' => 'required|max:60']);
        $trigger = $v['trigger_event'];
        if (!isset(Automation::TRIGGERS[$trigger])) {
            throw new ValidationException(['trigger_event' => 'Unknown trigger.']);
        }
        $subjectType = Automation::TRIGGERS[$trigger][1];
        $cfg = self::jsonInput($request, 'trigger_config');
        $triggerConfig = [];
        if ($trigger === 'lead.not_contacted') {
            $m = (int) ($cfg['minutes'] ?? 30);
            if ($m < 1 || $m > 43200) {
                throw new ValidationException(['trigger_config' => 'Minutes must be between 1 and 43200.']);
            }
            $triggerConfig['minutes'] = $m;
        }

        $conditions = [];
        foreach (self::jsonInput($request, 'conditions') as $c) {
            if (!is_array($c) || empty($c['field'])) {
                continue;
            }
            $field = (string) $c['field'];
            $op = (string) ($c['operator'] ?? '');
            if (!isset(Conditions::OPERATORS[$op])) {
                throw new ValidationException(['conditions' => 'Invalid condition operator.']);
            }
            $allowed = $subjectType === 'lead'
                ? array_merge(array_keys(Conditions::LEAD_FIELDS), array_map(fn ($f) => 'custom.' . $f['field_key'], CustomFields::for('lead')))
                : ['stage', 'pipeline', 'owner', 'value', 'title', 'status', 'priority', 'type', 'probability'];
            if (!in_array($field, $allowed, true)) {
                throw new ValidationException(['conditions' => "Condition field '$field' is not available for this trigger."]);
            }
            $conditions[] = ['field' => $field, 'operator' => $op, 'value' => mb_substr(is_scalar($c['value'] ?? '') ? (string) ($c['value'] ?? '') : '', 0, 500)];
        }

        $actions = [];
        foreach (self::jsonInput($request, 'actions') as $i => $a) {
            $actions[] = $this->cleanAction(is_array($a) ? $a : [], $subjectType, $i + 1);
        }
        if (!$actions) {
            throw new ValidationException(['actions' => 'Add at least one action.']);
        }
        if (end($actions)['type'] === 'wait') {
            throw new ValidationException(['actions' => 'A workflow cannot end with a wait step.']);
        }
        return [
            'name' => $v['name'], 'description' => $v['description'] ?? null, 'trigger_event' => $trigger, 'trigger_config' => $triggerConfig,
            'conditions' => $conditions, 'actions' => $actions, 'is_active' => $request->has('is_active') ? ($request->bool('is_active') ? 1 : 0) : 1,
        ];
    }

    private static function jsonInput(Request $request, string $key): array
    {
        $raw = $request->input($key, '[]');
        if (is_array($raw)) {
            return $raw;
        }
        $d = json_decode((string) $raw, true);
        if (!is_array($d)) {
            throw new ValidationException([$key => 'Invalid workflow data.']);
        }
        return $d;
    }

    private function cleanAction(array $a, string $subjectType, int $n): array
    {
        $type = (string) ($a['type'] ?? '');
        if (!isset(Automation::ACTIONS[$type])) {
            throw new ValidationException(['actions' => "Step $n: unknown action type."]);
        }
        $only = Automation::ACTIONS[$type][2];
        if ($only && $only !== $subjectType) {
            throw new ValidationException(['actions' => "Step $n: \"" . Automation::ACTIONS[$type][0] . "\" only works with $only triggers."]);
        }
        $s = fn (string $k, int $max = 1000) => mb_substr(trim((string) ($a[$k] ?? '')), 0, $max);
        $req = function (string $k, string $label, int $max = 1000) use ($s, $n) {
            $v = $s($k, $max);
            if ($v === '') {
                throw new ValidationException(['actions' => "Step $n: $label is required."]);
            }
            return $v;
        };
        $in = function (string $k, array $opts, string $default) use ($a) {
            $v = (string) ($a[$k] ?? $default);
            return in_array($v, $opts, true) ? $v : $default;
        };
        $user = fn (string $k) => TenantGuard::id('users', $a[$k] ?? null, 'actions', "Step $n: employee");
        return match ($type) {
            'assign_lead' => ['type' => $type, 'method' => $m = $in('method', ['rules', 'user'], 'rules')] + ($m === 'user' ? ['user_id' => $user('user_id') ?? throw new ValidationException(['actions' => "Step $n: choose an employee."])] : []),
            'notify_owner' => ['type' => $type, 'title' => $req('title', 'Title', 255), 'body' => $s('body')],
            'notify_user' => ['type' => $type, 'user_id' => $user('user_id') ?? throw new ValidationException(['actions' => "Step $n: choose an employee."]), 'title' => $req('title', 'Title', 255), 'body' => $s('body')],
            'notify_role' => ['type' => $type, 'role' => (function () use ($s, $n) {
                $r = $s('role', 120);
                if (!DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [Tenant::id(), $r])) {
                    throw new ValidationException(['actions' => "Step $n: choose a role."]);
                }
                return $r;
            })(), 'title' => $req('title', 'Title', 255), 'body' => $s('body')],
            'send_email' => ['type' => $type, 'to' => $to = $in('to', ['record', 'owner', 'custom'], 'record'),
                'email' => $to === 'custom' ? (filter_var($s('email', 190), FILTER_VALIDATE_EMAIL) ?: throw new ValidationException(['actions' => "Step $n: enter a valid email address."])) : '',
                'subject' => $req('subject', 'Subject', 255), 'body' => $req('body', 'Message', 10000)],
            'send_whatsapp' => ['type' => $type, 'to' => $in('to', ['record', 'owner'], 'record'), 'template' => $tpl = preg_replace('/[^a-z0-9_]/', '', strtolower($s('template', 120))),
                'language' => preg_replace('/[^A-Za-z_]/', '', $s('language', 10)) ?: 'en_US', 'params' => $s('params', 1000),
                'text' => $tpl === '' ? $req('text', 'Message text (or a template name)', 4096) : $s('text', 4096)],
            'send_sms' => ['type' => $type, 'text' => $req('text', 'Message', 1000)],
            'create_task' => ['type' => $type, 'title' => $req('title', 'Task title', 190), 'description' => $s('description', 2000),
                'task_type' => $in('task_type', ['todo', 'call', 'email', 'meeting', 'follow_up', 'whatsapp'], 'todo'), 'priority' => $in('priority', ['low', 'medium', 'high', 'urgent'], 'medium'),
                'due_minutes' => max(0, min(525600, (int) ($a['due_minutes'] ?? 60))), 'assign_to' => $at = $in('assign_to', ['owner', 'user'], 'owner')]
                + ($at === 'user' ? ['user_id' => $user('user_id') ?? throw new ValidationException(['actions' => "Step $n: choose an employee."])] : []),
            'update_lead' => $this->cleanUpdateLead($a, $n),
            'add_note' => ['type' => $type, 'body' => $req('body', 'Note', 5000)],
            'convert_lead' => ['type' => $type, 'create_deal' => !empty($a['create_deal'])],
            'webhook' => ['type' => $type, 'url' => (function () use ($req, $n) {
                $url = $req('url', 'URL', 500);
                try {
                    Actions::assertPublicUrl($url);
                } catch (\RuntimeException $e) {
                    throw new ValidationException(['actions' => "Step $n: " . $e->getMessage()]);
                }
                return $url;
            })()],
            'wait' => (function () use ($a, $n, $type) {
                $m = max(0, (int) ($a['minutes'] ?? 0));
                $h = max(0, (int) ($a['hours'] ?? 0));
                $d = max(0, (int) ($a['days'] ?? 0));
                if ($m + $h + $d === 0 || $m + 60 * $h + 1440 * $d > 525600) {
                    throw new ValidationException(['actions' => "Step $n: wait between 1 minute and 365 days."]);
                }
                return ['type' => $type, 'minutes' => $m, 'hours' => $h, 'days' => $d];
            })(),
        };
    }

    private function cleanUpdateLead(array $a, int $n): array
    {
        $field = (string) ($a['field'] ?? '');
        $value = $a['value'] ?? '';
        $err = fn (string $m) => new ValidationException(['actions' => "Step $n: $m"]);
        switch ($field) {
            case 'status_id':
                $value = (string) (TenantGuard::id('lead_statuses', $value, 'actions', "Step $n: status") ?? throw $err('choose a status.'));
                break;
            case 'owner_id':
                $value = (string) (TenantGuard::id('users', $value, 'actions', "Step $n: owner") ?? throw $err('choose an owner.'));
                break;
            case 'product_id':
                $value = (string) (TenantGuard::id('products', $value, 'actions', "Step $n: product") ?? throw $err('choose a product.'));
                break;
            case 'priority':
                if (!in_array($value, ['low', 'medium', 'high', 'urgent'], true)) {
                    throw $err('choose a priority.');
                }
                break;
            case 'next_follow_up_minutes':
            case 'score_add':
                if (!is_numeric($value)) {
                    throw $err('enter a number.');
                }
                $value = (string) (int) $value;
                break;
            default:
                throw $err('choose a field to update.');
        }
        return ['type' => 'update_lead', 'field' => $field, 'value' => $value];
    }
}
