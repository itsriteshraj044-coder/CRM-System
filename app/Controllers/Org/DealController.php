<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\Validator;
use App\Models\Deal;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Automation\Automation;
use App\Services\CustomFields;
use App\Services\Exporter;
use App\Services\TenantGuard;

/** Deals / opportunities with Kanban pipeline boards. */
final class DealController extends Controller
{
    private function pipelines(): array
    {
        return \App\Models\Pipeline::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    private function stages(?int $pipelineId = null): array
    {
        $q = \App\Models\PipelineStage::query()->orderBy('sort_order')->orderBy('id');
        if ($pipelineId) {
            $q->where('pipeline_id', $pipelineId);
        }
        return $q->get();
    }

    private function defaultPipelineId(): ?int
    {
        $id = DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order, id LIMIT 1', [Tenant::id()]);
        return $id ? (int) $id : null;
    }

    private function baseQuery(): QueryBuilder
    {
        $q = Deal::query('d')
            ->select('d.*', 's.name AS stage_name', 's.color AS stage_color', 'p.name AS pipeline_name', 'u.name AS owner_name',
                "CONCAT_WS(' ', c.first_name, c.last_name) AS contact_name", 'co.name AS company_name')
            ->join('JOIN pipeline_stages s ON s.id = d.stage_id')
            ->join('JOIN pipelines p ON p.id = d.pipeline_id')
            ->join('LEFT JOIN users u ON u.id = d.owner_id')
            ->join('LEFT JOIN contacts c ON c.id = d.contact_id')
            ->join('LEFT JOIN companies co ON co.id = d.company_id');
        Auth::applyScope($q, 'd.owner_id');
        return $q;
    }

    private function filtered(Request $request): QueryBuilder
    {
        $q = $this->baseQuery()->search(['d.title', 'c.first_name', 'c.last_name', 'co.name'], $request->str('q'));
        foreach (['pipeline_id' => 'd.pipeline_id', 'stage_id' => 'd.stage_id', 'owner_id' => 'd.owner_id'] as $k => $col) {
            if ($request->int($k)) {
                $q->where($col, $request->int($k));
            }
        }
        if (in_array($request->str('status'), ['open', 'won', 'lost'], true)) {
            $q->where('d.status', $request->str('status'));
        }
        return $q;
    }

    private function findVisible(int $id): array
    {
        $d = Deal::find($id);
        if (!$d || !Auth::canSeeOwner($d['owner_id'] !== null ? (int) $d['owner_id'] : null)) {
            throw new HttpException(404, 'Deal not found.');
        }
        return $d;
    }

    private function owners(): array
    {
        return \App\Models\User::query()->where('status', 'active')->orderBy('name')->select('id', 'name')->get();
    }

    public function index(Request $request): Response
    {
        Auth::authorize('deals.view');
        $q = $this->filtered($request);
        $sorts = ['value' => 'd.value', 'close' => 'd.expected_close_date', 'created' => 'd.created_at', 'title' => 'd.title'];
        $q->orderBy($sorts[$request->str('sort')] ?? 'd.created_at', $request->str('dir') === 'asc' ? 'ASC' : 'DESC');
        $totals = DB::first('SELECT COUNT(*) n, COALESCE(SUM(value),0) total, COALESCE(SUM(value * probability / 100),0) weighted FROM (' . (clone $this->filtered($request))->select('d.value', 'd.probability')->where('d.status', 'open')->toSql() . ') t', (clone $this->filtered($request))->where('d.status', 'open')->params());
        return $this->view('org/deals/index', [
            'title' => 'Deals', 'p' => $q->paginate(max(1, $request->int('page', 1)), 25), 'request' => $request,
            'pipelines' => $this->pipelines(), 'stages' => $this->stages($request->int('pipeline_id') ?: null), 'owners' => $this->owners(), 'totals' => $totals,
        ]);
    }

    public function board(Request $request): Response
    {
        Auth::authorize('deals.view');
        $pipelines = $this->pipelines();
        $pid = $request->int('pipeline_id') ?: $this->defaultPipelineId();
        if ($pid && !array_filter($pipelines, fn ($p) => (int) $p['id'] === $pid)) {
            throw new HttpException(404, 'Pipeline not found.');
        }
        $stages = $pid ? $this->stages($pid) : [];
        $q = $this->baseQuery()->where('d.pipeline_id', (int) $pid);
        if ($request->int('owner_id')) {
            $q->where('d.owner_id', $request->int('owner_id'));
        }
        $q->search(['d.title', 'c.first_name', 'c.last_name', 'co.name'], $request->str('q'));
        $deals = $q->orderBy('d.position')->orderBy('d.id', 'DESC')->limit(2000)->get();
        $byStage = [];
        foreach ($deals as $d) {
            $byStage[$d['stage_id']][] = $d;
        }
        return $this->view('org/deals/board', [
            'title' => 'Pipeline', 'pipelines' => $pipelines, 'pipelineId' => $pid, 'stages' => $stages, 'byStage' => $byStage,
            'owners' => $this->owners(), 'request' => $request,
        ]);
    }

    /** Apply a stage to a deal: status, probability, won/lost timestamps, automation. Returns new row. */
    private function moveToStage(array $deal, array $stage, ?string $lostReason = null): void
    {
        $status = $stage['is_won'] ? 'won' : ($stage['is_lost'] ? 'lost' : 'open');
        $update = ['stage_id' => (int) $stage['id'], 'probability' => (int) $stage['probability'], 'status' => $status];
        if ($status === 'won' && $deal['status'] !== 'won') {
            $update['won_at'] = DB::now();
            $update['probability'] = 100;
        }
        if ($status === 'lost' && $deal['status'] !== 'lost') {
            $update['lost_at'] = DB::now();
            $update['probability'] = 0;
            if ($lostReason !== null) {
                $update['lost_reason'] = $lostReason;
            }
        }
        if ($status === 'open') {
            $update['won_at'] = null;
            $update['lost_at'] = null;
        }
        Deal::update((int) $deal['id'], $update);
        $this->syncCustomerValue($deal, $status);
        if ((int) $deal['stage_id'] !== (int) $stage['id']) {
            $from = DB::value('SELECT name FROM pipeline_stages WHERE id = ? AND organization_id = ?', [$deal['stage_id'], Tenant::id()]);
            Activity::log('deal', (int) $deal['id'], 'stage_change', "Stage changed from $from to {$stage['name']}", $lostReason ?: null);
            Automation::fire('deal.stage_changed', 'deal', (int) $deal['id'], ['from_stage_id' => (int) $deal['stage_id']]);
        }
        if ($status === 'won' && $deal['status'] !== 'won') {
            Automation::fire('deal.won', 'deal', (int) $deal['id']);
        } elseif ($status === 'lost' && $deal['status'] !== 'lost') {
            Automation::fire('deal.lost', 'deal', (int) $deal['id']);
        }
    }

    /** Keep the linked customer's lifetime value in step with won deals. */
    private function syncCustomerValue(array $deal, string $newStatus): void
    {
        if (!$deal['customer_id'] || $deal['status'] === $newStatus) {
            return;
        }
        $delta = 0.0;
        if ($newStatus === 'won') {
            $delta = (float) $deal['value'];
        } elseif ($deal['status'] === 'won') {
            $delta = -(float) $deal['value'];
        }
        if ($delta != 0.0) {
            DB::query('UPDATE customers SET lifetime_value = GREATEST(0, lifetime_value + ?), updated_at = ? WHERE id = ? AND organization_id = ?', [$delta, DB::now(), $deal['customer_id'], Tenant::id()]);
        }
    }

    public function move(Request $request): Response
    {
        Auth::authorize('deals.edit');
        $deal = $this->findVisible($request->int('id'));
        $stage = DB::first('SELECT * FROM pipeline_stages WHERE id = ? AND organization_id = ?', [$request->int('stage_id'), Tenant::id()]);
        if (!$stage || (int) $stage['pipeline_id'] !== (int) $deal['pipeline_id']) {
            throw new HttpException(422, 'Invalid stage for this pipeline.');
        }
        DB::transaction(function () use ($deal, $stage, $request) {
            $this->moveToStage($deal, $stage);
            $order = TenantGuard::ids('deals', (array) $request->input('order', []));
            $pos = 0;
            foreach ((array) $request->input('order', []) as $oid) {
                if (in_array((int) $oid, $order, true)) {
                    DB::update('deals', ['position' => $pos++], ['id' => (int) $oid, 'organization_id' => Tenant::id(), 'stage_id' => (int) $stage['id']]);
                }
            }
        });
        $msg = 'Moved to ' . $stage['name'];
        if (!$request->wantsJson()) {
            return $this->back($request, $msg, 'success', '/deals/' . $deal['id']);
        }
        $cols = [];
        $q = $this->baseQuery()->select('d.stage_id', 'COUNT(*) AS n', 'COALESCE(SUM(d.value),0) AS total')->where('d.pipeline_id', (int) $deal['pipeline_id'])->groupBy('d.stage_id');
        foreach ($q->get() as $r) {
            $cols[$r['stage_id']] = ['count' => (int) $r['n'], 'sum' => money($r['total'])];
        }
        foreach ($this->stages((int) $deal['pipeline_id']) as $s) {
            $cols[$s['id']] ??= ['count' => 0, 'sum' => money(0)];
        }
        return $this->json(['ok' => true, 'message' => $msg, 'columns' => $cols]);
    }

    private function formData(array $deal): array
    {
        $contacts = [];
        if (can('contacts.view')) {
            foreach (\App\Models\Contact::query()->select('id', 'first_name', 'last_name')->orderBy('first_name')->limit(2000)->get() as $c) {
                $contacts[$c['id']] = trim($c['first_name'] . ' ' . $c['last_name']);
            }
        }
        $stageOpts = [];
        $pipes = array_column($this->pipelines(), 'name', 'id');
        foreach ($this->stages() as $s) {
            $stageOpts[$pipes[$s['pipeline_id']] ?? 'Pipeline'][$s['id']] = $s['name'] . ' (' . $s['probability'] . '%)';
        }
        return [
            'deal' => $deal, 'stageOpts' => $stageOpts, 'contacts' => $contacts, 'owners' => $this->owners(),
            'companies' => can('companies.view') ? \App\Models\Company::options('name') : [],
            'customers' => can('customers.view') ? \App\Models\Customer::options('name') : [],
            'products' => \App\Core\Modules::enabled('products') ? \App\Models\Product::options('name') : [],
        ];
    }

    public function create(Request $request): Response
    {
        Auth::authorize('deals.create');
        $pid = $request->int('pipeline_id') ?: $this->defaultPipelineId();
        if (!$pid) {
            return $this->redirect('/pipelines', 'Create a pipeline first.', 'warning');
        }
        $firstStage = DB::value('SELECT id FROM pipeline_stages WHERE organization_id = ? AND pipeline_id = ? ORDER BY sort_order, id LIMIT 1', [Tenant::id(), $pid]);
        $deal = ['stage_id' => $request->int('stage_id') ?: $firstStage, 'owner_id' => Auth::id(), 'currency' => Tenant::org()['currency'] ?? 'USD'];
        foreach (['contact_id', 'company_id', 'customer_id', 'lead_id'] as $k) {
            if ($request->int($k)) {
                $deal[$k] = $request->int($k);
            }
        }
        if (!empty($deal['lead_id'])) {
            // Prefill only from a lead the user may see; any other id is silently ignored (no existence oracle).
            $lead = \App\Models\Lead::find($deal['lead_id']);
            if ($lead && Auth::canSeeOwner($lead['owner_id'] !== null ? (int) $lead['owner_id'] : null, Auth::can('leads.assign'))) {
                $deal['title'] = $lead['full_name'] . ' – Deal';
                $deal['value'] = $lead['value'];
            } else {
                unset($deal['lead_id']);
            }
        }
        return $this->view('org/deals/form', ['title' => 'New deal'] + $this->formData($deal));
    }

    private function validated(Request $request, array $existing = []): array
    {
        $data = Validator::validate($request->all(), [
            'title' => 'required|max:190', 'value' => 'nullable|numeric', 'currency' => 'nullable|max:3', 'stage_id' => 'required|integer',
            'probability' => 'nullable|integer', 'expected_close_date' => 'nullable|date', 'owner_id' => 'nullable|integer',
            'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer', 'customer_id' => 'nullable|integer', 'lead_id' => 'nullable|integer',
            'product_id' => 'nullable|integer', 'description' => 'nullable|max:10000',
        ], ['stage_id' => 'Stage']);
        $stageId = TenantGuard::id('pipeline_stages', $data['stage_id'], 'stage_id', 'Stage');
        $data['pipeline_id'] = (int) DB::value('SELECT pipeline_id FROM pipeline_stages WHERE id = ?', [$stageId]);
        foreach (['owner_id' => 'users', 'contact_id' => 'contacts', 'company_id' => 'companies', 'customer_id' => 'customers', 'lead_id' => 'leads', 'product_id' => 'products'] as $k => $t) {
            if (array_key_exists($k, $data)) {
                $label = ucfirst(str_replace('_id', '', $k));
                $unchanged = $existing && (int) ($existing[$k] ?? 0) === (int) $data[$k];
                // Linked records must be visible to the user (data scope); an existing link may be kept as-is.
                $data[$k] = in_array($t, ['users', 'products'], true) || $unchanged
                    ? TenantGuard::id($t, $data[$k], $k, $label)
                    : TenantGuard::visibleId($t, $data[$k], $k, $label);
            }
        }
        $data['value'] = (float) ($data['value'] ?? 0);
        $data['currency'] = strtoupper($data['currency'] ?: (Tenant::org()['currency'] ?? 'USD'));
        $data['probability'] = max(0, min(100, (int) ($data['probability'] ?? DB::value('SELECT probability FROM pipeline_stages WHERE id = ?', [$stageId]))));
        $ownerChanging = array_key_exists('owner_id', $data) && (int) $data['owner_id'] !== (int) ($existing['owner_id'] ?? Auth::id());
        if ($ownerChanging && !Auth::can('deals.assign')) {
            if ($existing) {
                unset($data['owner_id']);
            } else {
                $data['owner_id'] = Auth::id();
            }
        }
        $custom = $request->input('custom', []);
        $data['custom'] = CustomFields::extract('deal', is_array($custom) ? $custom : [], $existing['custom'] ?? []);
        return $data;
    }

    public function store(Request $request): Response
    {
        Auth::authorize('deals.create');
        $data = $this->validated($request);
        $data['owner_id'] ??= Auth::id();
        $data['created_by'] = Auth::id();
        $stage = DB::first('SELECT * FROM pipeline_stages WHERE id = ?', [$data['stage_id']]);
        $data['status'] = $stage['is_won'] ? 'won' : ($stage['is_lost'] ? 'lost' : 'open');
        if ($data['status'] === 'won') {
            $data['won_at'] = DB::now();
        } elseif ($data['status'] === 'lost') {
            $data['lost_at'] = DB::now();
        }
        $data['position'] = (int) DB::value('SELECT COALESCE(MIN(position), 0) - 1 FROM deals WHERE organization_id = ? AND stage_id = ?', [Tenant::id(), $data['stage_id']]);
        $id = Deal::create($data);
        if ($data['status'] === 'won' && !empty($data['customer_id'])) {
            $this->syncCustomerValue(['customer_id' => $data['customer_id'], 'status' => 'open', 'value' => $data['value']], 'won');
        }
        if (!empty($data['lead_id'])) {
            DB::query('UPDATE leads SET deal_id = ? WHERE id = ? AND organization_id = ? AND deal_id IS NULL', [$id, $data['lead_id'], Tenant::id()]);
            Activity::log('lead', (int) $data['lead_id'], 'updated', 'Deal created: ' . $data['title']);
        }
        Activity::log('deal', $id, 'created', 'Deal created in ' . $stage['name']);
        Audit::log('deal.created', 'deal', $id, $data['title']);
        Automation::fire('deal.created', 'deal', $id);
        return $this->redirect('/deals/' . $id, 'Deal created.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('deals.view');
        $this->findVisible($id);
        $deal = Deal::cast($this->baseQuery()->where('d.id', $id)->first());
        $refs = [];
        foreach (['customer_id' => ['customers', 'name', '/customers/'], 'lead_id' => ['leads', 'full_name', '/leads/'], 'product_id' => ['products', 'name', null]] as $k => [$t, $col, $u]) {
            if ($deal[$k]) {
                $refs[$k] = [DB::value("SELECT `$col` FROM `$t` WHERE id = ? AND organization_id = ?", [$deal[$k], Tenant::id()]), $u ? $u . $deal[$k] : null];
            }
        }
        return $this->view('org/deals/show', [
            'title' => $deal['title'], 'deal' => $deal, 'stages' => $this->stages((int) $deal['pipeline_id']), 'refs' => $refs,
            'tasks' => DB::select("SELECT t.*, u.name AS assignee FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.organization_id = ? AND t.related_type = 'deal' AND t.related_id = ? ORDER BY t.status = 'completed', t.due_at LIMIT 20", [Tenant::id(), $id]),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('deals.edit');
        return $this->view('org/deals/form', ['title' => 'Edit deal'] + $this->formData($this->findVisible($id)));
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('deals.edit');
        $before = $this->findVisible($id);
        $data = $this->validated($request, $before);
        $stageId = (int) $data['stage_id'];
        unset($data['stage_id']);
        Deal::update($id, $data);
        $current = Deal::find($id);
        if ($stageId !== (int) $before['stage_id']) {
            $stage = DB::first('SELECT * FROM pipeline_stages WHERE id = ? AND organization_id = ?', [$stageId, Tenant::id()]);
            if ((int) $stage['pipeline_id'] !== (int) $before['pipeline_id']) {
                Deal::update($id, ['pipeline_id' => (int) $stage['pipeline_id']]);
            }
            $this->moveToStage($current, $stage);
        } elseif ($before['status'] === 'won' && $before['customer_id'] && (float) $before['value'] !== (float) $current['value']) {
            DB::query('UPDATE customers SET lifetime_value = GREATEST(0, lifetime_value + ?) WHERE id = ? AND organization_id = ?', [(float) $current['value'] - (float) $before['value'], $before['customer_id'], Tenant::id()]);
        }
        $diff = Audit::diff($before, Deal::find($id));
        unset($diff['stage_id'], $diff['status'], $diff['probability'], $diff['won_at'], $diff['lost_at']);
        if ($diff) {
            Activity::log('deal', $id, 'updated', 'Updated ' . implode(', ', array_map(fn ($k) => str_replace(['_id', '_'], ['', ' '], $k), array_keys($diff))));
            Audit::log('deal.updated', 'deal', $id, $current['title'], $diff);
        }
        return $this->redirect('/deals/' . $id, 'Deal updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('deals.delete');
        $deal = $this->findVisible($id);
        Deal::delete($id);
        Audit::log('deal.deleted', 'deal', $id, $deal['title']);
        return $this->redirect('/deals', 'Deal deleted.');
    }

    public function outcome(Request $request, int $id): Response
    {
        Auth::authorize('deals.edit');
        $deal = $this->findVisible($id);
        $data = Validator::validate($request->all(), ['outcome' => 'required|in:won,lost,open', 'lost_reason' => 'nullable|max:255']);
        $flag = ['won' => 'is_won = 1', 'lost' => 'is_lost = 1', 'open' => 'is_won = 0 AND is_lost = 0'][$data['outcome']];
        $stage = DB::first("SELECT * FROM pipeline_stages WHERE organization_id = ? AND pipeline_id = ? AND $flag ORDER BY sort_order LIMIT 1", [Tenant::id(), $deal['pipeline_id']]);
        if ($stage) {
            $this->moveToStage($deal, $stage, $data['lost_reason'] ?? null);
        } else {
            $upd = ['status' => $data['outcome'], 'won_at' => $data['outcome'] === 'won' ? DB::now() : null, 'lost_at' => $data['outcome'] === 'lost' ? DB::now() : null,
                'lost_reason' => $data['outcome'] === 'lost' ? ($data['lost_reason'] ?? null) : null];
            Deal::update($id, $upd);
            $this->syncCustomerValue($deal, $data['outcome']);
            Activity::log('deal', $id, 'stage_change', 'Marked as ' . $data['outcome'], $data['lost_reason'] ?? null);
            if ($data['outcome'] !== 'open') {
                Automation::fire('deal.' . $data['outcome'], 'deal', $id);
            }
        }
        if ($data['outcome'] === 'lost' && !empty($data['lost_reason'])) {
            Deal::update($id, ['lost_reason' => $data['lost_reason']]);
        }
        return $this->done($request, $data['outcome'] === 'open' ? 'Deal reopened.' : 'Deal marked as ' . $data['outcome'] . '.', '/deals/' . $id);
    }

    public function export(Request $request): Response
    {
        Auth::authorize('deals.export');
        $rows = $this->filtered($request)->orderBy('d.id')->limit(50000)->get();
        Audit::log('deal.exported', 'deal', null, count($rows) . ' rows exported');
        return Exporter::download($request->str('format', 'csv'), 'deals', [
            'id' => 'ID', 'title' => 'Title', 'pipeline_name' => 'Pipeline', 'stage_name' => 'Stage', 'status' => 'Status', 'value' => 'Value',
            'currency' => 'Currency', 'probability' => 'Probability %', 'expected_close_date' => 'Expected close', 'owner_name' => 'Owner',
            'contact_name' => 'Contact', 'company_name' => 'Company', 'won_at' => 'Won at (UTC)', 'lost_reason' => 'Lost reason', 'created_at' => 'Created (UTC)',
        ], $rows);
    }
}
