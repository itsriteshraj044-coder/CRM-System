<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Task;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Automation\Automation;
use App\Services\Billing\PlanLimits;
use App\Services\CustomFields;
use App\Services\LeadService;
use App\Services\TenantGuard;

/**
 * REST API v1. Authenticated by API key (Middleware "api"); the key's employee is Auth::user(),
 * so RBAC permissions and data-visibility scope apply exactly like in the UI.
 */
final class V1Controller extends Controller
{
    private const HIDDEN = ['organization_id', 'deleted_at', 'password', 'calendar_token', 'auth_version', 'preferences'];

    // ------------------------------------------------------------ meta

    public function me(Request $request): Response
    {
        $u = Auth::user();
        $org = Tenant::org();
        return $this->json(['data' => [
            'id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => Auth::role()['name'] ?? null, 'data_scope' => Auth::scope(),
            'organization' => ['name' => $org['name'], 'timezone' => $org['timezone'], 'currency' => $org['currency']],
        ]]);
    }

    public function reference(Request $request): Response
    {
        $org = Tenant::id();
        $stages = DB::select('SELECT id, pipeline_id, name, probability, is_won, is_lost, sort_order FROM pipeline_stages WHERE organization_id = ? ORDER BY sort_order', [$org]);
        $pipelines = array_map(function ($p) use ($stages) {
            $p['stages'] = array_values(array_filter($stages, fn ($s) => (int) $s['pipeline_id'] === (int) $p['id']));
            return $p;
        }, DB::select('SELECT id, name, is_default FROM pipelines WHERE organization_id = ? ORDER BY sort_order', [$org]));
        $fields = [];
        foreach (array_keys(CustomFields::ENTITIES) as $entity) {
            $fields[$entity] = array_map(fn ($f) => ['key' => $f['field_key'], 'label' => $f['label'], 'type' => $f['type'], 'options' => $f['options'], 'required' => (bool) $f['is_required']], CustomFields::for($entity));
        }
        return $this->json(['data' => [
            'lead_statuses' => DB::select('SELECT id, name, slug, is_won, is_lost, is_default FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'lead_sources' => DB::select('SELECT id, name, slug FROM lead_sources WHERE organization_id = ? ORDER BY sort_order', [$org]),
            'pipelines' => $pipelines,
            'users' => DB::select("SELECT id, name, email FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org]),
            'products' => DB::select('SELECT id, name, sku, price FROM products WHERE organization_id = ? AND is_active = 1 ORDER BY name', [$org]),
            'custom_fields' => $fields,
        ]]);
    }

    // ------------------------------------------------------------ leads

    public function leads(Request $request): Response
    {
        $this->need('leads.view', 'leads');
        $q = Lead::query();
        Auth::applyScope($q, 'owner_id');
        foreach (['status_id', 'source_id', 'owner_id', 'product_id'] as $f) {
            if ($request->int($f)) {
                $q->where($f, $request->int($f));
            }
        }
        if ($since = $this->since($request)) {
            $q->where('updated_at', '>=', $since);
        }
        $q->search(['full_name', 'email', 'phone', 'company_name'], $request->str('q'))->orderBy('id', 'DESC');
        return $this->page($q, $request, fn ($r) => $this->lead_out($r));
    }

    public function lead(Request $request, int $id): Response
    {
        $this->need('leads.view', 'leads');
        return $this->json(['data' => $this->lead_out($this->findLead($id))]);
    }

    public function createLead(Request $request): Response
    {
        $this->need('leads.create', 'leads');
        PlanLimits::ensure('leads');
        $data = $this->leadInput($request, true);
        if ($request->bool('dedupe') && ($dups = LeadService::findDuplicates($data['email'] ?? null, $data['phone'] ?? null))) {
            // The duplicate still blocks the create, but its id is only revealed when the key's user may see it.
            $out = ['message' => 'A lead with this email or phone already exists.'];
            foreach ($dups as $d) {
                if (Auth::canSeeOwner($d['owner_id'] !== null ? (int) $d['owner_id'] : null)) { // same rule as GET /leads/{id}
                    $out['existing_id'] = (int) $d['id'];
                    break;
                }
            }
            return $this->json($out, 409);
        }
        $data['source_id'] ??= LeadService::sourceIdBySlug('api');
        $id = LeadService::create($data, ['channel' => 'api', 'auto_assign' => empty($data['owner_id'])]);
        Audit::log('lead.created', 'lead', $id, 'Created via API');
        return $this->json(['data' => $this->lead_out(Lead::find($id))], 201);
    }

    public function updateLead(Request $request, int $id): Response
    {
        $this->need('leads.edit', 'leads');
        $lead = $this->findLead($id);
        $data = $this->leadInput($request, false, $lead);
        if (array_key_exists('owner_id', $data) && (int) $data['owner_id'] !== (int) $lead['owner_id'] && !Auth::can('leads.assign')) {
            throw new HttpException(403, 'Missing permission leads.assign to change the owner.');
        }
        LeadService::update($id, $data);
        return $this->json(['data' => $this->lead_out(Lead::find($id))]);
    }

    public function deleteLead(Request $request, int $id): Response
    {
        $this->need('leads.delete', 'leads');
        $lead = $this->findLead($id);
        Lead::delete($id);
        Audit::log('lead.deleted', 'lead', $id, 'Deleted via API: ' . $lead['full_name']);
        return $this->json(['message' => 'Lead deleted.']);
    }

    public function addLeadNote(Request $request, int $id): Response
    {
        $this->need('leads.edit', 'leads');
        $this->findLead($id);
        $v = Validator::validate($request->all(), ['body' => 'required|max:10000']);
        $nid = DB::insert('notes', ['organization_id' => Tenant::id(), 'user_id' => Auth::id(), 'notable_type' => 'lead', 'notable_id' => $id, 'body' => $v['body'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Activity::log('lead', $id, 'note', 'Note added (API)', $v['body']);
        return $this->json(['data' => ['id' => $nid, 'body' => $v['body']]], 201);
    }

    // ------------------------------------------------------------ contacts

    public function contacts(Request $request): Response
    {
        $this->need('contacts.view', 'contacts');
        $q = Contact::query();
        Auth::applyScope($q, 'owner_id');
        if ($request->int('company_id')) {
            $q->where('company_id', $request->int('company_id'));
        }
        if ($since = $this->since($request)) {
            $q->where('updated_at', '>=', $since);
        }
        $q->search(['first_name', 'last_name', 'email', 'phone'], $request->str('q'))->orderBy('id', 'DESC');
        return $this->page($q, $request, fn ($r) => $this->clean(Contact::cast($r)));
    }

    public function contact(Request $request, int $id): Response
    {
        $this->need('contacts.view', 'contacts');
        $c = Contact::find($id);
        if (!$c || !Auth::canSeeOwner($c['owner_id'] ? (int) $c['owner_id'] : null)) {
            throw new HttpException(404, 'Contact not found.');
        }
        return $this->json(['data' => $this->clean($c)]);
    }

    public function createContact(Request $request): Response
    {
        $this->need('contacts.create', 'contacts');
        $in = $request->all();
        $v = Validator::validate($in, [
            'first_name' => 'required|max:120', 'last_name' => 'nullable|max:120', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|phone',
            'mobile' => 'nullable|phone', 'job_title' => 'nullable|max:120', 'category' => 'nullable|max:80', 'address' => 'nullable|max:500',
            'city' => 'nullable|max:120', 'state' => 'nullable|max:120', 'country' => 'nullable|max:120', 'postal_code' => 'nullable|max:20',
            'company_id' => 'nullable|integer', 'owner_id' => 'nullable|integer', 'consent_marketing' => 'nullable|boolean',
        ]);
        $v['company_id'] = TenantGuard::visibleId('companies', $v['company_id'] ?? null, 'company_id', 'Company');
        $v['owner_id'] = TenantGuard::id('users', $v['owner_id'] ?? null, 'owner_id', 'Owner') ?? Auth::id();
        if ($v['owner_id'] !== Auth::id() && !Auth::isOrgAdmin() && Auth::scope() === 'own') {
            $v['owner_id'] = Auth::id(); // own-scope users cannot create records for others (same rule as the UI)
        }
        $v['phone'] = LeadService::normalizePhone($v['phone'] ?? null);
        $v['custom'] = CustomFields::extract('contact', (array) ($in['custom'] ?? []));
        $v['consent_at'] = !empty($v['consent_marketing']) ? DB::now() : null;
        $v['created_by'] = Auth::id();
        $id = Contact::create(array_filter($v, fn ($x) => $x !== null));
        Activity::log('contact', $id, 'created', 'Contact created via API');
        Automation::fire('contact.created', 'contact', $id);
        return $this->json(['data' => $this->clean(Contact::find($id))], 201);
    }

    // ------------------------------------------------------------ deals

    public function deals(Request $request): Response
    {
        $this->need('deals.view', 'deals');
        $q = Deal::query();
        Auth::applyScope($q, 'owner_id');
        foreach (['pipeline_id', 'stage_id', 'owner_id', 'contact_id', 'company_id'] as $f) {
            if ($request->int($f)) {
                $q->where($f, $request->int($f));
            }
        }
        if (in_array($s = $request->str('status'), ['open', 'won', 'lost'], true)) {
            $q->where('status', $s);
        }
        if ($since = $this->since($request)) {
            $q->where('updated_at', '>=', $since);
        }
        $q->search(['title'], $request->str('q'))->orderBy('id', 'DESC');
        return $this->page($q, $request, fn ($r) => $this->clean(Deal::cast($r)));
    }

    public function deal(Request $request, int $id): Response
    {
        $this->need('deals.view', 'deals');
        return $this->json(['data' => $this->clean($this->findDeal($id))]);
    }

    public function createDeal(Request $request): Response
    {
        $this->need('deals.create', 'deals');
        $in = $request->all();
        $v = Validator::validate($in, [
            'title' => 'required|max:190', 'value' => 'nullable|numeric', 'pipeline_id' => 'nullable|integer', 'stage_id' => 'nullable|integer',
            'expected_close_date' => 'nullable|date', 'owner_id' => 'nullable|integer', 'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer',
            'lead_id' => 'nullable|integer', 'product_id' => 'nullable|integer', 'description' => 'nullable|max:10000',
        ]);
        $pipelineId = TenantGuard::id('pipelines', $v['pipeline_id'] ?? null, 'pipeline_id', 'Pipeline')
            ?? (int) DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order LIMIT 1', [Tenant::id()]);
        if (!$pipelineId) {
            throw new ValidationException(['pipeline_id' => 'No pipeline exists.']);
        }
        $stage = $this->resolveStage($pipelineId, $v['stage_id'] ?? null);
        $data = [
            'pipeline_id' => $pipelineId, 'stage_id' => (int) $stage['id'], 'title' => $v['title'], 'value' => (float) ($v['value'] ?? 0),
            'currency' => Tenant::org()['currency'] ?? 'USD', 'probability' => (int) $stage['probability'],
            'status' => $stage['is_won'] ? 'won' : ($stage['is_lost'] ? 'lost' : 'open'),
            'won_at' => $stage['is_won'] ? DB::now() : null, 'lost_at' => $stage['is_lost'] ? DB::now() : null,
            'expected_close_date' => !empty($v['expected_close_date']) ? date('Y-m-d', strtotime($v['expected_close_date'])) : null,
            'owner_id' => $this->dealOwner($v['owner_id'] ?? null),
            'contact_id' => TenantGuard::visibleId('contacts', $v['contact_id'] ?? null, 'contact_id', 'Contact'),
            'company_id' => TenantGuard::visibleId('companies', $v['company_id'] ?? null, 'company_id', 'Company'),
            'lead_id' => TenantGuard::visibleId('leads', $v['lead_id'] ?? null, 'lead_id', 'Lead'),
            'product_id' => TenantGuard::id('products', $v['product_id'] ?? null, 'product_id', 'Product'),
            'description' => $v['description'] ?? null, 'custom' => CustomFields::extract('deal', (array) ($in['custom'] ?? [])), 'created_by' => Auth::id(),
        ];
        $id = Deal::create($data);
        Activity::log('deal', $id, 'created', 'Deal created via API');
        Automation::fire('deal.created', 'deal', $id);
        return $this->json(['data' => $this->clean(Deal::find($id))], 201);
    }

    public function updateDeal(Request $request, int $id): Response
    {
        $this->need('deals.edit', 'deals');
        $deal = $this->findDeal($id);
        $in = $request->all();
        $v = Validator::validate($in, [
            'title' => 'sometimes|max:190', 'value' => 'nullable|numeric', 'stage_id' => 'nullable|integer', 'expected_close_date' => 'nullable|date',
            'owner_id' => 'nullable|integer', 'description' => 'nullable|max:10000', 'lost_reason' => 'nullable|max:255',
        ]);
        $data = [];
        foreach (['title', 'description', 'lost_reason'] as $k) {
            if (array_key_exists($k, $in) && isset($v[$k])) {
                $data[$k] = $v[$k];
            }
        }
        if (array_key_exists('value', $in)) {
            $data['value'] = (float) ($v['value'] ?? 0);
        }
        if (array_key_exists('expected_close_date', $in)) {
            $data['expected_close_date'] = !empty($v['expected_close_date']) ? date('Y-m-d', strtotime($v['expected_close_date'])) : null;
        }
        if (array_key_exists('owner_id', $in)) {
            if (!Auth::can('deals.assign')) {
                throw new HttpException(403, 'Missing permission deals.assign to change the owner.');
            }
            $data['owner_id'] = TenantGuard::id('users', $v['owner_id'] ?? null, 'owner_id', 'Owner');
        }
        $stageChanged = false;
        if (!empty($v['stage_id']) && (int) $v['stage_id'] !== (int) $deal['stage_id']) {
            $stage = $this->resolveStage((int) $deal['pipeline_id'], $v['stage_id']);
            $stageChanged = true;
            $data += ['stage_id' => (int) $stage['id'], 'probability' => (int) $stage['probability'],
                'status' => $stage['is_won'] ? 'won' : ($stage['is_lost'] ? 'lost' : 'open'),
                'won_at' => $stage['is_won'] ? DB::now() : null, 'lost_at' => $stage['is_lost'] ? DB::now() : null];
        }
        if ($data) {
            Deal::update($id, $data);
        }
        if ($stageChanged) {
            $name = DB::value('SELECT name FROM pipeline_stages WHERE id = ?', [$data['stage_id']]);
            Activity::log('deal', $id, 'stage_change', 'Moved to ' . $name . ' (API)');
            Automation::fire('deal.stage_changed', 'deal', $id);
            if ($data['status'] === 'won') {
                Automation::fire('deal.won', 'deal', $id);
            } elseif ($data['status'] === 'lost') {
                Automation::fire('deal.lost', 'deal', $id);
            }
        }
        return $this->json(['data' => $this->clean(Deal::find($id))]);
    }

    // ------------------------------------------------------------ tasks

    public function tasks(Request $request): Response
    {
        $this->need('tasks.view', 'tasks');
        $q = Task::query();
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $q->whereRaw('(assigned_to IN (' . implode(',', $ids) . ') OR created_by = ?)', [Auth::id()]);
        }
        if (in_array($s = $request->str('status'), ['pending', 'in_progress', 'completed', 'cancelled'], true)) {
            $q->where('status', $s);
        }
        if ($request->int('assigned_to')) {
            $q->where('assigned_to', $request->int('assigned_to'));
        }
        if (in_array($rt = $request->str('related_type'), ['lead', 'contact', 'company', 'customer', 'deal'], true)) {
            $q->where('related_type', $rt);
            if ($request->int('related_id')) {
                $q->where('related_id', $request->int('related_id'));
            }
        }
        $q->orderBy('id', 'DESC');
        return $this->page($q, $request, fn ($r) => $this->clean($r));
    }

    public function createTask(Request $request): Response
    {
        $this->need('tasks.create', 'tasks');
        $v = Validator::validate($request->all(), [
            'title' => 'required|max:190', 'description' => 'nullable|max:5000', 'type' => 'nullable|in:todo,call,email,meeting,follow_up,whatsapp',
            'priority' => 'nullable|in:low,medium,high,urgent', 'due_at' => 'nullable|date', 'assigned_to' => 'nullable|integer',
            'related_type' => 'nullable|in:lead,contact,company,customer,deal', 'related_id' => 'nullable|integer',
        ]);
        $assignee = TenantGuard::id('users', $v['assigned_to'] ?? null, 'assigned_to', 'Assignee') ?? Auth::id();
        if ($assignee !== Auth::id() && !Auth::can('tasks.assign')) {
            throw new HttpException(403, 'Missing permission tasks.assign.');
        }
        $relType = $v['related_type'] ?? null;
        $relId = $relType ? TenantGuard::visibleId(['lead' => 'leads', 'contact' => 'contacts', 'company' => 'companies', 'customer' => 'customers', 'deal' => 'deals'][$relType], $v['related_id'] ?? null, 'related_id', 'Related record') : null;
        $id = Task::create([
            'title' => $v['title'], 'description' => $v['description'] ?? null, 'type' => $v['type'] ?? 'todo', 'priority' => $v['priority'] ?? 'medium',
            'status' => 'pending', 'due_at' => !empty($v['due_at']) ? gmdate('Y-m-d H:i:s', strtotime($v['due_at'])) : null,
            'assigned_to' => $assignee, 'created_by' => Auth::id(), 'related_type' => $relId ? $relType : null, 'related_id' => $relId,
        ]);
        if ($assignee !== Auth::id()) {
            \App\Services\Notifier::notify($assignee, 'task.assigned', 'New task: ' . $v['title'], 'Created via API', '/tasks?task=' . $id);
        }
        return $this->json(['data' => $this->clean(Task::find($id))], 201);
    }

    // ------------------------------------------------------------ helpers

    /** Deal owner from the API: assigning to someone else needs deals.assign (mirrors DealController). */
    private function dealOwner(mixed $ownerId): int
    {
        $owner = TenantGuard::id('users', $ownerId, 'owner_id', 'Owner') ?? (int) Auth::id();
        if ($owner !== Auth::id() && !Auth::can('deals.assign')) {
            throw new HttpException(403, "This API key's user lacks the permission deals.assign.");
        }
        return $owner;
    }

    private function need(string $perm, string $module): void
    {
        if (!Modules::enabled($module)) {
            throw new HttpException(403, "The $module module is not enabled for this organization.");
        }
        // Key scope (on top of the employee's RBAC): "<module>:read" for *.view, "<module>:write" for everything else.
        $scope = $module . ':' . (str_ends_with($perm, '.view') ? 'read' : 'write');
        if (!Auth::apiScopeAllows($scope)) {
            throw new HttpException(403, "This API key does not have the scope $scope required for this endpoint.");
        }
        if (!Auth::can($perm)) {
            throw new HttpException(403, "This API key's user lacks the permission $perm.");
        }
    }

    private function findLead(int $id): array
    {
        $lead = Lead::find($id);
        if (!$lead || !Auth::canSeeOwner($lead['owner_id'] ? (int) $lead['owner_id'] : null)) {
            throw new HttpException(404, 'Lead not found.');
        }
        return $lead;
    }

    private function findDeal(int $id): array
    {
        $deal = Deal::find($id);
        if (!$deal || !Auth::canSeeOwner($deal['owner_id'] ? (int) $deal['owner_id'] : null)) {
            throw new HttpException(404, 'Deal not found.');
        }
        return $deal;
    }

    private function resolveStage(int $pipelineId, mixed $stageId): array
    {
        if ($stageId) {
            $stage = DB::first('SELECT * FROM pipeline_stages WHERE id = ? AND pipeline_id = ? AND organization_id = ?', [(int) $stageId, $pipelineId, Tenant::id()]);
            if (!$stage) {
                throw new ValidationException(['stage_id' => 'Stage does not belong to this pipeline.']);
            }
            return $stage;
        }
        return DB::first('SELECT * FROM pipeline_stages WHERE pipeline_id = ? AND organization_id = ? ORDER BY sort_order LIMIT 1', [$pipelineId, Tenant::id()])
            ?? throw new ValidationException(['stage_id' => 'The pipeline has no stages.']);
    }

    private function leadInput(Request $request, bool $creating, array $existing = []): array
    {
        $in = $request->all();
        $rules = [
            'full_name' => 'nullable|max:190', 'first_name' => 'nullable|max:120', 'last_name' => 'nullable|max:120', 'email' => 'nullable|email|max:190',
            'phone' => 'nullable|phone', 'company_name' => 'nullable|max:190', 'job_title' => 'nullable|max:120', 'address' => 'nullable|max:500',
            'city' => 'nullable|max:120', 'state' => 'nullable|max:120', 'country' => 'nullable|max:120', 'postal_code' => 'nullable|max:20',
            'source_id' => 'nullable|integer', 'status_id' => 'nullable|integer', 'product_id' => 'nullable|integer', 'owner_id' => 'nullable|integer',
            'priority' => 'nullable|in:low,medium,high,urgent', 'value' => 'nullable|numeric', 'description' => 'nullable|max:10000',
            'utm_source' => 'nullable|max:120', 'utm_medium' => 'nullable|max:120', 'utm_campaign' => 'nullable|max:190',
            'consent_marketing' => 'nullable|boolean', 'next_follow_up_at' => 'nullable|date',
        ];
        $present = array_intersect_key($rules, $in);
        $v = Validator::validate($in, $present);
        if ($creating && empty($v['full_name']) && empty($v['first_name']) && empty($v['email']) && empty($v['phone'])) {
            throw new ValidationException(['full_name' => 'Provide at least a name, email or phone.']);
        }
        foreach (['source_id' => 'lead_sources', 'status_id' => 'lead_statuses', 'product_id' => 'products', 'owner_id' => 'users'] as $k => $table) {
            if (array_key_exists($k, $v)) {
                $v[$k] = TenantGuard::id($table, $v[$k], $k, ucfirst(str_replace('_id', '', $k)));
            }
        }
        if (array_key_exists('owner_id', $v) && $creating && $v['owner_id'] && !Auth::can('leads.assign') && $v['owner_id'] !== Auth::id()) {
            throw new HttpException(403, 'Missing permission leads.assign to set the owner.');
        }
        if (array_key_exists('consent_marketing', $v)) {
            $v['consent_marketing'] = (int) $v['consent_marketing'];
            if ($v['consent_marketing'] && empty($existing['consent_at'])) {
                $v['consent_at'] = DB::now();
                $v['consent_source'] = 'api';
            }
        }
        if (array_key_exists('next_follow_up_at', $v)) {
            $v['next_follow_up_at'] = $v['next_follow_up_at'] ? gmdate('Y-m-d H:i:s', strtotime($v['next_follow_up_at'])) : null;
        }
        if (isset($in['custom']) || $creating) {
            $v['custom'] = CustomFields::extract('lead', is_array($in['custom'] ?? null) ? $in['custom'] : [], $existing['custom'] ?? []);
        }
        return $v;
    }

    private function since(Request $request): ?string
    {
        $s = $request->str('updated_since');
        if ($s === '') {
            return null;
        }
        $t = strtotime($s);
        if ($t === false) {
            throw new ValidationException(['updated_since' => 'Use an ISO-8601 date, e.g. 2026-01-01T00:00:00Z.']);
        }
        return gmdate('Y-m-d H:i:s', $t);
    }

    private function page(QueryBuilder $q, Request $request, callable $map): Response
    {
        $per = max(1, min(100, $request->int('per_page', 25)));
        $p = $q->paginate(max(1, $request->int('page', 1)), $per);
        return $this->json(['data' => array_map($map, $p['data']), 'meta' => ['page' => $p['page'], 'per_page' => $p['per_page'], 'total' => $p['total'], 'pages' => $p['pages']]]);
    }

    private function lead_out(array $lead): array
    {
        $lead = Lead::cast($lead);
        $lead['status'] = $lead['status_id'] ? DB::value('SELECT name FROM lead_statuses WHERE id = ?', [$lead['status_id']]) : null;
        $lead['source'] = $lead['source_id'] ? DB::value('SELECT name FROM lead_sources WHERE id = ?', [$lead['source_id']]) : null;
        return $this->clean($lead);
    }

    private function clean(array $row): array
    {
        foreach (self::HIDDEN as $k) {
            unset($row[$k]);
        }
        foreach (['custom', 'meta_answers'] as $k) {
            if (isset($row[$k]) && is_string($row[$k])) {
                $row[$k] = json_decode($row[$k], true);
            }
        }
        foreach ($row as $k => $v) {
            if (is_string($v) && (str_ends_with($k, '_at') || $k === 'meta_created_time') && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $v)) {
                $row[$k] = str_replace(' ', 'T', $v) . 'Z';
            }
        }
        return $row;
    }
}
