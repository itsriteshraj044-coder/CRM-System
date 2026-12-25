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
use App\Core\Tenant;
use App\Core\Validator;
use App\Models\Lead;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\CustomFields;
use App\Services\Exporter;
use App\Services\LeadScoring;
use App\Services\LeadService;
use App\Services\TenantGuard;

final class LeadController extends Controller
{
    private const SORTS = ['created_at', 'full_name', 'score', 'value', 'next_follow_up_at', 'last_contacted_at', 'updated_at'];

    /** Base query with joins, tenant + visibility scope and filters from the request. */
    private function query(Request $request): QueryBuilder
    {
        $q = Lead::query('l')
            ->select('l.*', 's.name AS status_name', 's.color AS status_color', 's.is_won', 's.is_lost', 'src.name AS source_name', 'src.color AS source_color', 'u.name AS owner_name', 'p.name AS product_name')
            ->join('LEFT JOIN lead_statuses s ON s.id = l.status_id')
            ->join('LEFT JOIN lead_sources src ON src.id = l.source_id')
            ->join('LEFT JOIN users u ON u.id = l.owner_id')
            ->join('LEFT JOIN products p ON p.id = l.product_id');
        Auth::applyScope($q, 'l.owner_id', Auth::can('leads.assign'));
        $q->search(['l.full_name', 'l.email', 'l.phone', 'l.company_name', 'l.city', 'l.meta_campaign_name'], $request->str('q'));
        foreach (['status_id' => 'l.status_id', 'source_id' => 'l.source_id', 'product_id' => 'l.product_id', 'team_id' => 'l.team_id'] as $param => $col) {
            if ($request->int($param) > 0) {
                $q->where($col, $request->int($param));
            }
        }
        $owner = $request->str('owner');
        if ($owner === 'me') {
            $q->where('l.owner_id', Auth::id());
        } elseif ($owner === 'none') {
            $q->whereNull('l.owner_id');
        } elseif (ctype_digit($owner)) {
            $q->where('l.owner_id', (int) $owner);
        }
        if (in_array($request->str('priority'), ['low', 'medium', 'high', 'urgent'], true)) {
            $q->where('l.priority', $request->str('priority'));
        }
        if (in_array($request->str('platform'), ['fb', 'ig'], true)) {
            $q->where('l.meta_platform', $request->str('platform'));
        }
        if ($request->str('campaign') !== '') {
            $q->where('l.meta_campaign_name', $request->str('campaign'));
        }
        if ($request->str('form') !== '') {
            $q->where('l.meta_form_id', $request->str('form'));
        }
        match ($request->str('temp')) {
            'hot' => $q->where('l.score', '>=', 70),
            'warm' => $q->whereRaw('l.score BETWEEN 40 AND 69'),
            'cold' => $q->where('l.score', '<', 40),
            default => null,
        };
        match ($request->str('view')) {
            'open' => $q->whereRaw('COALESCE(s.is_won,0) = 0 AND COALESCE(s.is_lost,0) = 0'),
            'followup_today' => $q->whereRaw('l.next_follow_up_at IS NOT NULL AND l.next_follow_up_at <= ?', [gmdate('Y-m-d 23:59:59')]),
            'uncontacted' => $q->whereRaw('l.last_contacted_at IS NULL AND COALESCE(s.is_won,0) = 0 AND COALESCE(s.is_lost,0) = 0'),
            'converted' => $q->whereRaw('(s.is_won = 1 OR l.converted_at IS NOT NULL)'),
            'lost' => $q->whereRaw('s.is_lost = 1'),
            'meta' => $q->whereNotNull('l.meta_lead_id'),
            default => null,
        };
        if ($from = $request->str('from')) {
            $q->where('l.created_at', '>=', to_utc($from . ' 00:00:00') ?? $from);
        }
        if ($to = $request->str('to')) {
            $q->where('l.created_at', '<=', to_utc($to . ' 23:59:59') ?? $to);
        }
        return $q;
    }

    public function index(Request $request): Response
    {
        Auth::authorize('leads.view');
        $sort = in_array($request->str('sort'), self::SORTS, true) ? $request->str('sort') : 'created_at';
        $dir = $request->str('dir') === 'asc' ? 'ASC' : 'DESC';
        $p = $this->query($request)->orderBy('l.' . $sort, $dir)->orderBy('l.id', 'DESC')->paginate($request->int('page', 1), min(100, max(10, $request->int('per_page', 25))));
        $org = Tenant::id();
        $counts = DB::first(
            'SELECT COUNT(*) total, SUM(l.created_at >= ?) today, SUM(l.owner_id IS NULL) unassigned, SUM(l.last_contacted_at IS NULL AND COALESCE(s.is_won,0)=0 AND COALESCE(s.is_lost,0)=0) uncontacted
             FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE l.organization_id = ? AND l.deleted_at IS NULL' . $this->scopeSql(),
            array_merge([to_utc(fmt_date(gmdate('Y-m-d H:i:s'), 'Y-m-d') . ' 00:00:00') ?? gmdate('Y-m-d'), $org], Auth::visibleUserIds())
        );
        return $this->view('org/leads/index', [
            'title' => 'Leads', 'p' => $p, 'sort' => $sort, 'dir' => $dir, 'counts' => $counts,
            'listFields' => array_filter(CustomFields::for('lead'), fn ($f) => (int) $f['show_in_list'] === 1),
        ] + $this->lookups());
    }

    private function scopeSql(): string
    {
        $ids = Auth::visibleUserIds();
        return $ids ? ' AND l.owner_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '';
    }

    private function lookups(): array
    {
        $org = Tenant::id();
        return [
            'statuses' => DB::select('SELECT * FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order, id', [$org]),
            'sources' => DB::select('SELECT * FROM lead_sources WHERE organization_id = ? ORDER BY sort_order, name', [$org]),
            'users' => DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org]),
            'products' => Modules::enabled('products') ? DB::select('SELECT id, name FROM products WHERE organization_id = ? AND is_active = 1 ORDER BY name', [$org]) : [],
            'teams' => DB::select('SELECT id, name FROM teams WHERE organization_id = ? ORDER BY name', [$org]),
            'campaigns' => DB::column('SELECT DISTINCT meta_campaign_name FROM leads WHERE organization_id = ? AND meta_campaign_name IS NOT NULL AND deleted_at IS NULL ORDER BY meta_campaign_name LIMIT 200', [$org]),
        ];
    }

    /** Kanban by lead status. */
    public function board(Request $request): Response
    {
        Auth::authorize('leads.view');
        $leads = $this->query($request)->orderBy('l.score', 'DESC')->orderBy('l.id', 'DESC')->limit(600)->get();
        $byStatus = [];
        foreach ($leads as $l) {
            $byStatus[(int) $l['status_id']][] = $l;
        }
        return $this->view('org/leads/board', ['title' => 'Lead board', 'byStatus' => $byStatus, 'truncated' => count($leads) >= 600] + $this->lookups());
    }

    public function boardMove(Request $request): Response
    {
        Auth::authorize('leads.edit');
        $id = $request->int('id');
        $lead = $this->findVisible($id);
        $statusId = TenantGuard::id('lead_statuses', $request->input('stage_id'), 'stage_id', 'Status');
        if ($statusId && $statusId !== (int) $lead['status_id']) {
            LeadService::update($id, ['status_id' => $statusId]);
        }
        $columns = [];
        $q = Lead::query('l')->select('l.status_id', 'COUNT(*) c', 'COALESCE(SUM(l.value),0) v')->groupBy('l.status_id');
        Auth::applyScope($q, 'l.owner_id', Auth::can('leads.assign'));
        foreach ($q->get() as $r) {
            $columns[(int) $r['status_id']] = ['count' => (int) $r['c'], 'sum' => money($r['v'])];
        }
        return $this->json(['ok' => true, 'message' => 'Moved to ' . LeadService::statusName($statusId), 'columns' => $columns]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('leads.create');
        $defaults = ['status_id' => LeadService::defaultStatusId(), 'source_id' => LeadService::sourceIdBySlug('manual-entry'), 'priority' => 'medium', 'owner_id' => Auth::can('leads.assign') ? null : Auth::id()];
        return $this->view('org/leads/form', ['title' => 'New lead', 'lead' => $defaults, 'isNew' => true] + $this->lookups());
    }

    private function rules(): array
    {
        return [
            'first_name' => 'nullable|max:120', 'last_name' => 'nullable|max:120', 'full_name' => 'nullable|max:190',
            'email' => 'nullable|email|max:190', 'phone' => 'nullable|phone', 'company_name' => 'nullable|max:190', 'job_title' => 'nullable|max:120',
            'address' => 'nullable|max:500', 'city' => 'nullable|max:120', 'state' => 'nullable|max:120', 'country' => 'nullable|max:120', 'postal_code' => 'nullable|max:20',
            'status_id' => 'nullable|integer', 'source_id' => 'nullable|integer', 'product_id' => 'nullable|integer', 'owner_id' => 'nullable|integer',
            'priority' => 'required|in:low,medium,high,urgent', 'value' => 'nullable|numeric', 'description' => 'nullable|max:10000',
            'next_follow_up_at' => 'nullable|date', 'consent_marketing' => 'boolean', 'lost_reason' => 'nullable|max:255',
        ];
    }

    private function payload(Request $request, array $existing = []): array
    {
        $data = Validator::validate($request->all(), $this->rules());
        if (empty($data['first_name']) && empty($data['last_name']) && empty($data['full_name']) && empty($data['email']) && empty($data['phone']) && !$existing) {
            throw new \App\Core\ValidationException(['first_name' => 'Enter at least a name, email or phone number.'], $request->all());
        }
        $data['status_id'] = TenantGuard::id('lead_statuses', $data['status_id'] ?? null, 'status_id', 'Status');
        $data['source_id'] = TenantGuard::id('lead_sources', $data['source_id'] ?? null, 'source_id', 'Source');
        $data['product_id'] = TenantGuard::id('products', $data['product_id'] ?? null, 'product_id', 'Product');
        $data['owner_id'] = TenantGuard::id('users', $data['owner_id'] ?? null, 'owner_id', 'Owner');
        if (!Auth::can('leads.assign')) {
            // Without assign permission a user can only keep the current owner or take the lead themselves.
            $data['owner_id'] = $existing ? ($existing['owner_id'] ? (int) $existing['owner_id'] : null) : Auth::id();
        }
        $data['next_follow_up_at'] = !empty($data['next_follow_up_at']) ? to_utc($data['next_follow_up_at']) : null;
        if (!empty($data['consent_marketing']) && empty($existing['consent_marketing'])) {
            $data['consent_at'] = DB::now();
            $data['consent_source'] = 'Recorded by ' . Auth::user()['name'];
        }
        $data['custom'] = CustomFields::extract('lead', (array) $request->input('custom', []), $existing['custom'] ?? []);
        if (empty($data['full_name']) && (!empty($data['first_name']) || !empty($data['last_name']))) {
            $data['full_name'] = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
        }
        return $data;
    }

    public function store(Request $request): Response
    {
        Auth::authorize('leads.create');
        PlanLimits::ensure('leads');
        $data = $this->payload($request);
        $data['source_id'] ??= LeadService::sourceIdBySlug('manual-entry');
        $autoAssign = empty($data['owner_id']) && $request->bool('auto_assign');
        $id = LeadService::create($data, ['channel' => 'manual', 'auto_assign' => $autoAssign]);
        Audit::log('lead.created', 'lead', $id, 'Created lead ' . ($data['full_name'] ?? ''));
        [$visible, $hidden] = $this->splitDuplicates(LeadService::findDuplicates($data['email'] ?? null, $data['phone'] ?? null, $id));
        $dupes = $visible || $hidden;
        // Only leads the user may see are counted; matches outside their scope are mentioned without id or count.
        $msg = 'Lead created.' . ($visible
            ? ' Possible duplicate of ' . count($visible) . ' existing lead(s) — review on the lead page.'
            : ($hidden ? ' A matching lead already exists (email or phone).' : ''));
        if ($request->str('after') === 'new') {
            return $this->redirect('/leads/create', $msg);
        }
        return $this->redirect('/leads/' . $id, $msg, $dupes ? 'warning' : 'success');
    }

    /** Load a lead the current user is allowed to see (404 otherwise, never 403, to avoid leaking existence). */
    private function findVisible(int $id): array
    {
        $lead = Lead::find($id);
        if (!$lead || !Auth::canSeeOwner($lead['owner_id'] ? (int) $lead['owner_id'] : null, Auth::can('leads.assign'))) {
            throw new HttpException(404, 'Lead not found.');
        }
        return $lead;
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('leads.view');
        $lead = $this->findVisible($id);
        $org = Tenant::id();
        $extra = DB::first(
            'SELECT s.name status_name, s.color status_color, s.is_won, s.is_lost, src.name source_name, u.name owner_name, u.email owner_email, p.name product_name, t.name team_name, cb.name created_by_name
             FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id LEFT JOIN lead_sources src ON src.id = l.source_id LEFT JOIN users u ON u.id = l.owner_id
             LEFT JOIN products p ON p.id = l.product_id LEFT JOIN teams t ON t.id = l.team_id LEFT JOIN users cb ON cb.id = l.created_by WHERE l.id = ? AND l.organization_id = ?',
            [$id, $org]
        );
        $form = $lead['meta_form_id'] ? DB::first('SELECT f.name, p.name page_name FROM meta_forms f JOIN meta_pages p ON p.id = f.meta_page_id WHERE f.organization_id = ? AND f.form_id = ?', [$org, $lead['meta_form_id']]) : null;
        return $this->view('org/leads/show', [
            'title' => $lead['full_name'], 'lead' => $lead + $extra, 'form' => $form,
            'timeline' => Activity::timeline('lead', $id),
            'notes' => DB::select('SELECT n.*, u.name user_name FROM notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.organization_id = ? AND n.notable_type = ? AND n.notable_id = ? ORDER BY n.is_pinned DESC, n.id DESC', [$org, 'lead', $id]),
            'attachments' => DB::select('SELECT a.*, u.name user_name FROM attachments a LEFT JOIN users u ON u.id = a.user_id WHERE a.organization_id = ? AND a.attachable_type = ? AND a.attachable_id = ? ORDER BY a.id DESC', [$org, 'lead', $id]),
            'tasks' => Modules::enabled('tasks') ? DB::select("SELECT t.*, u.name assignee FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.organization_id = ? AND t.related_type = 'lead' AND t.related_id = ? ORDER BY t.status = 'completed', t.due_at", [$org, $id]) : [],
            'messages' => DB::select("SELECT * FROM message_logs WHERE organization_id = ? AND related_type = 'lead' AND related_id = ? ORDER BY id DESC LIMIT 30", [$org, $id]),
            'duplicates' => array_values(array_filter(
                LeadService::findDuplicates($lead['email'], $lead['phone'], $id),
                fn ($d) => Auth::canSeeOwner($d['owner_id'] !== null ? (int) $d['owner_id'] : null, Auth::can('leads.assign'))
            )),
            'customFields' => CustomFields::for('lead'),
            'temperature' => LeadScoring::label((int) $lead['score']),
        ] + $this->lookups());
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $lead = $this->findVisible($id);
        return $this->view('org/leads/form', ['title' => 'Edit ' . $lead['full_name'], 'lead' => $lead, 'isNew' => false] + $this->lookups());
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $lead = $this->findVisible($id);
        $data = $this->payload($request, $lead);
        $diff = LeadService::update($id, $data);
        if ($diff) {
            Audit::log('lead.updated', 'lead', $id, 'Updated lead ' . $lead['full_name'], $diff);
        }
        return $this->redirect('/leads/' . $id, 'Lead updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('leads.delete');
        $lead = $this->findVisible($id);
        Lead::delete($id);
        Audit::log('lead.deleted', 'lead', $id, 'Deleted lead ' . $lead['full_name']);
        return $this->redirect('/leads', 'Lead deleted.');
    }

    /** Quick status change (AJAX or form). */
    public function status(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $this->findVisible($id);
        $statusId = TenantGuard::id('lead_statuses', $request->input('status_id'), 'status_id', 'Status') ?? throw new HttpException(422, 'Choose a status.');
        $data = ['status_id' => $statusId];
        if ($request->str('lost_reason') !== '') {
            $data['lost_reason'] = mb_substr($request->str('lost_reason'), 0, 255);
        }
        LeadService::update($id, $data);
        return $this->done($request, 'Status updated to ' . LeadService::statusName($statusId) . '.', '/leads/' . $id);
    }

    public function assign(Request $request, int $id): Response
    {
        Auth::authorize('leads.assign');
        $lead = $this->findVisible($id);
        if ($request->str('mode') === 'auto') {
            $res = \App\Services\AssignmentEngine::resolve($lead);
            $owner = $res['user_id'];
            if (!$owner) {
                return $this->done($request, 'No assignment rule matched this lead.', '/leads/' . $id);
            }
        } else {
            $owner = TenantGuard::id('users', $request->input('owner_id'), 'owner_id', 'Owner');
        }
        LeadService::update($id, ['owner_id' => $owner]);
        Audit::log('lead.assigned', 'lead', $id, 'Assigned lead to ' . LeadService::userName($owner));
        return $this->done($request, $owner ? 'Assigned to ' . LeadService::userName($owner) . '.' : 'Lead unassigned.', '/leads/' . $id);
    }

    public function followUp(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $this->findVisible($id);
        $data = Validator::validate($request->all(), ['next_follow_up_at' => 'nullable|date', 'note' => 'nullable|max:1000']);
        $at = !empty($data['next_follow_up_at']) ? to_utc($data['next_follow_up_at']) : null;
        LeadService::update($id, ['next_follow_up_at' => $at]);
        Activity::log('lead', $id, 'task', $at ? 'Follow-up scheduled for ' . fmt_datetime($at) : 'Follow-up cleared', $data['note'] ?? null);
        if ($at && Modules::enabled('tasks') && $request->bool('create_task')) {
            $lead = Lead::find($id);
            DB::insert('tasks', [
                'organization_id' => Tenant::id(), 'title' => 'Follow up with ' . $lead['full_name'], 'description' => $data['note'] ?? null, 'type' => 'follow_up',
                'priority' => $lead['priority'], 'status' => 'pending', 'due_at' => $at, 'remind_at' => gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') - 900),
                'assigned_to' => $lead['owner_id'] ?: Auth::id(), 'created_by' => Auth::id(), 'related_type' => 'lead', 'related_id' => $id,
                'created_at' => DB::now(), 'updated_at' => DB::now(),
            ]);
        }
        return $this->done($request, $at ? 'Follow-up scheduled.' : 'Follow-up cleared.', '/leads/' . $id);
    }

    /** Log a call / email / meeting / WhatsApp interaction (history), marking the lead as contacted. */
    public function logInteraction(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $this->findVisible($id);
        $data = Validator::validate($request->all(), [
            'type' => 'required|in:call,email,meeting,whatsapp,sms', 'outcome' => 'nullable|max:60', 'direction' => 'nullable|in:outbound,inbound',
            'duration' => 'nullable|integer', 'body' => 'nullable|max:5000',
        ]);
        $labels = ['call' => 'Call', 'email' => 'Email', 'meeting' => 'Meeting', 'whatsapp' => 'WhatsApp', 'sms' => 'SMS'];
        $title = $labels[$data['type']] . ' logged' . (!empty($data['outcome']) ? ' — ' . $data['outcome'] : '');
        Activity::log('lead', $id, $data['type'], $title, $data['body'] ?? null, array_filter([
            'outcome' => $data['outcome'] ?? null, 'direction' => $data['direction'] ?? 'outbound', 'duration_min' => $data['duration'] ?? null,
        ]));
        LeadService::touch($id);
        // Re-score (engagement counts)
        $lead = Lead::find($id);
        Lead::update($id, ['score' => LeadScoring::score($lead, $id)]);
        return $this->done($request, $labels[$data['type']] . ' logged.', '/leads/' . $id);
    }

    public function convert(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        $lead = $this->findVisible($id);
        if (!Modules::enabled('customers') && !Modules::enabled('contacts')) {
            throw new HttpException(403, 'Customer/contact modules are not enabled for your organization.');
        }
        $createDeal = $request->bool('create_deal') && Modules::enabled('deals') && Auth::can('deals.create');
        $res = LeadService::convert($id, [
            'create_deal' => $createDeal, 'deal_title' => $request->str('deal_title') ?: null,
            'deal_value' => $request->has('deal_value') && is_numeric($request->input('deal_value')) ? (float) $request->input('deal_value') : null,
            'pipeline_id' => $createDeal ? TenantGuard::id('pipelines', $request->input('pipeline_id'), 'pipeline_id', 'Pipeline') : null,
        ]);
        $to = Modules::enabled('customers') ? '/customers/' . $res['customer_id'] : '/leads/' . $id;
        return $this->redirect($to, $lead['full_name'] . ' converted to a customer' . ($res['deal_id'] ? ' and a deal was created.' : '.'));
    }

    /** Merge another (duplicate) lead into this one: fills empty fields, moves notes/activities/tasks/files, deletes the duplicate. */
    public function merge(Request $request, int $id): Response
    {
        Auth::authorize('leads.edit');
        Auth::authorize('leads.delete');
        $primary = $this->findVisible($id);
        $otherId = (int) $request->input('duplicate_id');
        $other = $this->findVisible($otherId);
        if ($otherId === $id) {
            throw new HttpException(422, 'Cannot merge a lead into itself.');
        }
        DB::transaction(function () use ($primary, $other, $id, $otherId) {
            $fill = [];
            foreach (['first_name', 'last_name', 'email', 'phone', 'company_name', 'job_title', 'address', 'city', 'state', 'country', 'postal_code', 'value', 'product_id', 'owner_id'] as $f) {
                if (empty($primary[$f]) && !empty($other[$f])) {
                    $fill[$f] = $other[$f];
                }
            }
            $fill['custom'] = array_merge((array) $other['custom'], array_filter((array) $primary['custom'], fn ($v) => $v !== null && $v !== ''));
            if ($fill) {
                Lead::update($id, $fill);
            }
            $org = Tenant::id();
            DB::query("UPDATE notes SET notable_id = ? WHERE organization_id = ? AND notable_type = 'lead' AND notable_id = ?", [$id, $org, $otherId]);
            DB::query("UPDATE activities SET subject_id = ? WHERE organization_id = ? AND subject_type = 'lead' AND subject_id = ?", [$id, $org, $otherId]);
            DB::query("UPDATE attachments SET attachable_id = ? WHERE organization_id = ? AND attachable_type = 'lead' AND attachable_id = ?", [$id, $org, $otherId]);
            DB::query("UPDATE tasks SET related_id = ? WHERE organization_id = ? AND related_type = 'lead' AND related_id = ?", [$id, $org, $otherId]);
            DB::query("UPDATE message_logs SET related_id = ? WHERE organization_id = ? AND related_type = 'lead' AND related_id = ?", [$id, $org, $otherId]);
            Lead::delete($otherId);
            Activity::log('lead', $id, 'updated', 'Merged duplicate lead #' . $otherId . ' (' . $other['full_name'] . ')');
        });
        Audit::log('lead.merged', 'lead', $id, "Merged lead #$otherId into #$id");
        return $this->redirect('/leads/' . $id, 'Duplicate merged into this lead.');
    }

    /** JSON duplicate check used by the lead form. */
    public function checkDuplicates(Request $request): Response
    {
        Auth::authorize('leads.view');
        [$visible, $hidden] = $this->splitDuplicates(LeadService::findDuplicates($request->str('email') ?: null, $request->str('phone') ?: null, $request->int('except') ?: null));
        return $this->json([
            'count' => count($visible), // never counts leads outside the user's data scope
            'exists' => $visible || $hidden,
            'message' => $visible ? null : ($hidden ? 'A matching lead already exists.' : null),
            'items' => array_map(fn ($d) => ['id' => (int) $d['id'], 'name' => $d['full_name'], 'url' => url('/leads/' . $d['id'])], $visible),
        ]);
    }

    /** @return array{0: array, 1: bool} duplicates the user may see, and whether any others exist */
    private function splitDuplicates(array $dupes): array
    {
        $assign = Auth::can('leads.assign');
        $visible = array_values(array_filter($dupes, fn ($d) => Auth::canSeeOwner($d['owner_id'] !== null ? (int) $d['owner_id'] : null, $assign)));
        return [$visible, count($visible) < count($dupes)];
    }

    public function bulk(Request $request): Response
    {
        $ids = TenantGuard::ids('leads', (array) $request->input('ids', []));
        $ids = array_values(array_filter($ids, function ($id) {
            $owner = DB::value('SELECT owner_id FROM leads WHERE id = ?', [$id]);
            return Auth::canSeeOwner($owner ? (int) $owner : null, Auth::can('leads.assign'));
        }));
        if (!$ids) {
            return $this->back($request, 'Select at least one lead.', 'warning', '/leads');
        }
        $action = $request->str('action');
        switch ($action) {
            case 'assign':
                Auth::authorize('leads.assign');
                $owner = TenantGuard::id('users', $request->input('owner_id'), 'owner_id', 'Owner');
                foreach ($ids as $id) {
                    LeadService::update($id, ['owner_id' => $owner]);
                }
                $msg = count($ids) . ' lead(s) assigned to ' . LeadService::userName($owner) . '.';
                break;
            case 'auto_assign':
                Auth::authorize('leads.assign');
                $n = 0;
                foreach ($ids as $id) {
                    $lead = Lead::find($id);
                    $res = \App\Services\AssignmentEngine::resolve($lead);
                    if ($res['user_id']) {
                        LeadService::update($id, ['owner_id' => $res['user_id']]);
                        $n++;
                    }
                }
                $msg = "$n lead(s) assigned by your assignment rules.";
                break;
            case 'status':
                Auth::authorize('leads.edit');
                $status = TenantGuard::id('lead_statuses', $request->input('status_id'), 'status_id', 'Status') ?? throw new HttpException(422, 'Choose a status.');
                foreach ($ids as $id) {
                    LeadService::update($id, ['status_id' => $status]);
                }
                $msg = count($ids) . ' lead(s) moved to ' . LeadService::statusName($status) . '.';
                break;
            case 'delete':
                Auth::authorize('leads.delete');
                foreach ($ids as $id) {
                    Lead::delete($id);
                }
                $msg = count($ids) . ' lead(s) deleted.';
                break;
            default:
                throw new HttpException(422, 'Unknown bulk action.');
        }
        Audit::log('lead.bulk_' . $action, 'lead', null, $msg, ['ids' => $ids]);
        return $this->back($request, $msg, 'success', '/leads');
    }

    public function export(Request $request): Response
    {
        Auth::authorize('leads.export');
        if (!Modules::enabled('import_export')) {
            throw new HttpException(403, 'Import / export is not enabled for your plan.');
        }
        $fields = CustomFields::for('lead');
        $headers = [
            'id' => 'ID', 'full_name' => 'Full name', 'first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone',
            'company_name' => 'Company', 'job_title' => 'Job title', 'city' => 'City', 'state' => 'State', 'country' => 'Country', 'postal_code' => 'Postal code',
            'status_name' => 'Status', 'source_name' => 'Source', 'owner_name' => 'Owner', 'priority' => 'Priority', 'score' => 'Score', 'value' => 'Value',
            'product_name' => 'Product', 'meta_platform' => 'Meta platform', 'meta_campaign_name' => 'Campaign', 'meta_adset_name' => 'Ad set', 'meta_ad_name' => 'Ad',
            'meta_form_id' => 'Form ID', 'meta_lead_id' => 'Meta lead ID', 'consent_marketing' => 'Marketing consent', 'next_follow_up_at' => 'Next follow-up (UTC)',
            'last_contacted_at' => 'Last contacted (UTC)', 'created_at' => 'Created (UTC)',
        ];
        foreach ($fields as $f) {
            $headers['custom.' . $f['field_key']] = $f['label'];
        }
        $rows = (function () use ($request, $fields) {
            foreach ($this->query($request)->orderBy('l.id', 'DESC')->limit(50000)->get() as $r) {
                $custom = json_decode((string) $r['custom'], true) ?: [];
                foreach ($fields as $f) {
                    $v = $custom[$f['field_key']] ?? '';
                    $r['custom.' . $f['field_key']] = is_array($v) ? implode(', ', $v) : $v;
                }
                $r['meta_platform'] = ['fb' => 'Facebook', 'ig' => 'Instagram'][$r['meta_platform'] ?? ''] ?? '';
                $r['consent_marketing'] = $r['consent_marketing'] ? 'Yes' : 'No';
                yield $r;
            }
        })();
        Audit::log('lead.exported', 'lead', null, 'Exported leads (' . $request->str('format', 'csv') . ')');
        return Exporter::download($request->str('format', 'csv'), 'leads', $headers, $rows);
    }
}
