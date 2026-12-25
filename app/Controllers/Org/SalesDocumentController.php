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
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\Services\Audit;
use App\Services\Comm\Mailer;
use App\Services\SalesDocs;
use App\Services\TenantGuard;

/**
 * Quotations and invoices share one implementation; QuoteController / InvoiceController only fix the type.
 * Permission module = URL segment ("quotes" / "invoices"). Records are owned (owner_id) and follow the data scope;
 * a document outside the scope or another organization answers 404.
 */
abstract class SalesDocumentController extends Controller
{
    /** 'quote' | 'invoice' */
    protected string $type;

    protected function seg(): string
    {
        return SalesDocs::SEGMENT[$this->type];
    }

    protected function perm(string $action): string
    {
        return $this->seg() . '.' . $action;
    }

    protected function label(): string
    {
        return SalesDocs::LABEL[$this->type];
    }

    /** The date column specific to the type: invoices are due, quotes expire. */
    protected function dateCol(): string
    {
        return $this->type === 'invoice' ? 'due_date' : 'valid_until';
    }

    // ------------------------------------------------------------------ queries

    private function scoped(): QueryBuilder
    {
        $q = SalesDocument::query('sd')->where('sd.type', $this->type);
        Auth::applyScope($q, 'sd.owner_id');
        return $q;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->scoped()
            ->select('sd.*', 'cu.name AS customer_name', 'co.name AS company_name', "CONCAT_WS(' ', ct.first_name, ct.last_name) AS contact_name",
                'u.name AS owner_name', 'dl.title AS deal_title')
            ->join('LEFT JOIN customers cu ON cu.id = sd.customer_id')
            ->join('LEFT JOIN companies co ON co.id = sd.company_id')
            ->join('LEFT JOIN contacts ct ON ct.id = sd.contact_id')
            ->join('LEFT JOIN users u ON u.id = sd.owner_id')
            ->join('LEFT JOIN deals dl ON dl.id = sd.deal_id');
    }

    /** Status tabs: key => label ('unpaid', 'overdue', 'expired' are computed filters). */
    protected function tabs(): array
    {
        return $this->type === 'invoice'
            ? ['' => 'All', 'draft' => 'Draft', 'unpaid' => 'Unpaid', 'overdue' => 'Overdue', 'partially_paid' => 'Partially paid', 'paid' => 'Paid', 'void' => 'Void']
            : ['' => 'All', 'draft' => 'Draft', 'sent' => 'Sent', 'expired' => 'Expired', 'accepted' => 'Accepted', 'declined' => 'Declined', 'converted' => 'Invoiced', 'void' => 'Void'];
    }

    private function applyStatus(QueryBuilder $q, string $status): QueryBuilder
    {
        $today = SalesDocs::today();
        switch ($status) {
            case 'unpaid':
                return $q->whereIn('sd.status', ['sent', 'partially_paid']);
            case 'overdue':
                return $q->whereIn('sd.status', ['sent', 'partially_paid'])->where('sd.due_date', '<', $today);
            case 'expired':
                return $q->where('sd.status', 'sent')->where('sd.valid_until', '<', $today);
            default:
                return isset(SalesDocs::STATUSES[$this->type][$status]) ? $q->where('sd.status', $status) : $q;
        }
    }

    private function filtered(Request $request, bool $withStatus = true): QueryBuilder
    {
        $q = $this->baseQuery()->search(['sd.number', 'cu.name', 'co.name', 'ct.first_name', 'ct.last_name', 'dl.title'], $request->str('q'));
        foreach (['owner_id' => 'sd.owner_id', 'customer_id' => 'sd.customer_id'] as $k => $col) {
            if ($request->int($k) > 0) {
                $q->where($col, $request->int($k));
            }
        }
        return $withStatus ? $this->applyStatus($q, $request->str('status')) : $q;
    }

    protected function findVisible(int $id): array
    {
        $doc = SalesDocument::find($id);
        if (!$doc || $doc['type'] !== $this->type || !Auth::canSeeOwner($doc['owner_id'] !== null ? (int) $doc['owner_id'] : null)) {
            throw new HttpException(404, $this->label() . ' not found.');
        }
        return $doc;
    }

    /** Lock the row for the rest of the transaction and return its fresh state. */
    protected function lock(int $id): array
    {
        $row = DB::first('SELECT * FROM sales_documents WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, Tenant::id()]);
        if (!$row) {
            throw new HttpException(404, $this->label() . ' not found.');
        }
        return $row;
    }

    private function stats(): array
    {
        $monthStart = SalesDocs::today();
        $monthStart = substr($monthStart, 0, 8) . '01';
        $agg = ['COUNT(*) AS n', 'COALESCE(SUM(sd.total), 0) AS v'];
        if ($this->type === 'quote') {
            $open = $this->scoped()->whereIn('sd.status', ['draft', 'sent'])->select(...$agg)->first();
            $accepted = $this->scoped()->whereIn('sd.status', ['accepted', 'converted'])->where('sd.accepted_at', '>=', $monthStart . ' 00:00:00')->select(...$agg)->first();
            $rate = $this->scoped()->select("COALESCE(SUM(sd.status IN ('accepted','converted')), 0) AS won", "COALESCE(SUM(sd.status NOT IN ('draft','void')), 0) AS sent")->first();
            $sent = (int) $rate['sent'];
            return [
                ['Open quotes', 'file-text', money($open['v']), number_format((int) $open['n']) . ' draft or sent', ''],
                ['Accepted this month', 'badge-check', money($accepted['v']), number_format((int) $accepted['n']) . ' accepted since ' . SalesDocs::date($monthStart), 'lime'],
                ['Conversion rate', 'trending-up', ($sent ? (int) round((int) $rate['won'] / $sent * 100) : 0) . '%', number_format((int) $rate['won']) . ' of ' . number_format($sent) . ' sent quotes won', 'dark'],
            ];
        }
        $unpaid = ['COUNT(*) AS n', 'COALESCE(SUM(sd.total - sd.amount_paid), 0) AS v'];
        $outstanding = $this->scoped()->whereIn('sd.status', ['sent', 'partially_paid'])->select(...$unpaid)->first();
        $overdue = $this->scoped()->whereIn('sd.status', ['sent', 'partially_paid'])->where('sd.due_date', '<', SalesDocs::today())->select(...$unpaid)->first();
        $pq = Payment::query('p')->join('JOIN sales_documents sd ON sd.id = p.document_id AND sd.deleted_at IS NULL')
            ->where('p.paid_at', '>=', $monthStart)->select('COUNT(*) AS n', 'COALESCE(SUM(p.amount), 0) AS v');
        Auth::applyScope($pq, 'sd.owner_id');
        $paid = $pq->first();
        return [
            ['Outstanding', 'wallet', money($outstanding['v']), number_format((int) $outstanding['n']) . ' unpaid invoices', ''],
            ['Overdue', 'alarm-clock', money($overdue['v']), number_format((int) $overdue['n']) . ' past due date', 'dark'],
            ['Paid this month', 'badge-check', money($paid['v']), number_format((int) $paid['n']) . ' payments since ' . SalesDocs::date($monthStart), 'lime'],
        ];
    }

    private function tabCounts(Request $request): array
    {
        $counts = ['' => 0];
        foreach ((clone $this->filtered($request, false))->select('sd.status', 'COUNT(*) AS n')->groupBy('sd.status')->get() as $r) {
            $counts[$r['status']] = (int) $r['n'];
            $counts[''] += (int) $r['n'];
        }
        foreach (['unpaid', 'overdue', 'expired'] as $k) {
            if (isset($this->tabs()[$k])) {
                $counts[$k] = $this->applyStatus($this->filtered($request, false), $k)->count();
            }
        }
        return $counts;
    }

    // ------------------------------------------------------------------ pickers

    private function owners(): array
    {
        $q = \App\Models\User::query()->where('status', 'active')->orderBy('name')->select('id', 'name');
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $q->whereIn('id', $ids);
        }
        return array_column($q->get(), 'name', 'id');
    }

    /** Linked-record options limited to what the user may see (module permission + data scope). */
    private function pickers(): array
    {
        $scoped = function (string $model, array $cols, string $order) {
            $q = $model::query()->select(...$cols)->orderBy($order)->limit(2000);
            Auth::applyScope($q, 'owner_id');
            return $q->get();
        };
        $out = ['customers' => [], 'contacts' => [], 'companies' => [], 'deals' => [], 'products' => []];
        if (can('customers.view')) {
            foreach ($scoped(\App\Models\Customer::class, ['id', 'name', 'contact_id', 'company_id'], 'name') as $r) {
                $out['customers'][$r['id']] = $r;
            }
        }
        if (can('contacts.view')) {
            foreach ($scoped(\App\Models\Contact::class, ['id', 'first_name', 'last_name', 'company_id'], 'first_name') as $r) {
                $out['contacts'][$r['id']] = ['id' => $r['id'], 'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'company_id' => $r['company_id']];
            }
        }
        if (can('companies.view')) {
            foreach ($scoped(\App\Models\Company::class, ['id', 'name'], 'name') as $r) {
                $out['companies'][$r['id']] = $r;
            }
        }
        if (can('deals.view')) {
            foreach ($scoped(\App\Models\Deal::class, ['id', 'title', 'customer_id', 'contact_id', 'company_id'], 'title') as $r) {
                $out['deals'][$r['id']] = $r;
            }
        }
        if (\App\Core\Modules::enabled('products')) {
            $out['products'] = \App\Models\Product::query()->select('id', 'name', 'price', 'sku')->where('is_active', 1)->orderBy('name')->limit(2000)->get();
        }
        return $out;
    }

    /** Fetch a linked record for prefilling, only when it exists in this organization and is visible. */
    private function visibleRow(string $table, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            TenantGuard::visibleId($table, $id);
        } catch (ValidationException) {
            return null;
        }
        return DB::first("SELECT * FROM `$table` WHERE id = ? AND organization_id = ?", [$id, Tenant::id()]);
    }

    private function formView(string $title, array $doc, array $items): Response
    {
        return $this->view('org/sales_docs/form', [
            'title' => $title, 'type' => $this->type, 'seg' => $this->seg(), 'label' => $this->label(), 'dateCol' => $this->dateCol(),
            'doc' => $doc, 'items' => $items, 'owners' => $this->owners(), 'canPickOwner' => Auth::scope() !== 'own',
        ] + $this->pickers());
    }

    // ------------------------------------------------------------------ pages

    public function index(Request $request): Response
    {
        Auth::authorize($this->perm('view'));
        $q = $this->filtered($request);
        $sorts = ['number' => 'sd.id', 'date' => 'sd.issue_date', 'total' => 'sd.total', 'due' => 'sd.' . $this->dateCol()];
        $q->orderBy($sorts[$request->str('sort')] ?? 'sd.issue_date', $request->str('dir') === 'asc' ? 'ASC' : 'DESC')->orderBy('sd.id', 'DESC');
        $customers = [];
        if (can('customers.view')) {
            $cq = \App\Models\Customer::query()->select('id', 'name')->orderBy('name')->limit(1000);
            Auth::applyScope($cq, 'owner_id');
            $customers = array_column($cq->get(), 'name', 'id');
        }
        return $this->view('org/sales_docs/index', [
            'title' => $this->label() . 's', 'type' => $this->type, 'seg' => $this->seg(), 'label' => $this->label(), 'dateCol' => $this->dateCol(),
            'p' => $q->paginate(max(1, $request->int('page', 1)), 25), 'request' => $request, 'stats' => $this->stats(),
            'tabs' => $this->tabs(), 'counts' => $this->tabCounts($request), 'owners' => $this->owners(), 'customers' => $customers,
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize($this->perm('create'));
        $today = SalesDocs::today();
        $doc = [
            'owner_id' => Auth::id(), 'currency' => Tenant::org()['currency'] ?? 'USD', 'issue_date' => $today,
            $this->dateCol() => SalesDocs::addDays($today, $this->type === 'invoice' ? SalesDocs::paymentDays() : 30),
            'terms' => SalesDocs::defaultTerms($this->type),
        ];
        $items = [];
        if ($deal = $this->visibleRow('deals', $request->int('deal_id'))) {
            $doc['deal_id'] = (int) $deal['id'];
            $doc['currency'] = $deal['currency'] ?: $doc['currency'];
            foreach (['customer_id', 'contact_id', 'company_id'] as $k) {
                $doc[$k] = $deal[$k];
            }
            $product = $deal['product_id'] ? DB::first('SELECT id, name FROM products WHERE id = ? AND organization_id = ?', [$deal['product_id'], Tenant::id()]) : null;
            $items[] = ['product_id' => $product['id'] ?? null, 'description' => $product ? $product['name'] : $deal['title'], 'quantity' => 1,
                'unit_price' => (float) $deal['value'], 'discount_pct' => 0, 'tax_pct' => 0];
        }
        if ($customer = $this->visibleRow('customers', $request->int('customer_id'))) {
            $doc['customer_id'] = (int) $customer['id'];
            $doc['contact_id'] ??= $customer['contact_id'];
            $doc['company_id'] ??= $customer['company_id'];
        }
        foreach (['contact_id' => 'contacts', 'company_id' => 'companies'] as $k => $t) {
            if (empty($doc[$k]) && ($row = $this->visibleRow($t, $request->int($k)))) {
                $doc[$k] = (int) $row['id'];
            }
        }
        return $this->formView('New ' . strtolower($this->label()), $doc, $items);
    }

    /** @return array{0: array, 1: array} [document columns, computed lines] */
    private function validated(Request $request, array $existing = []): array
    {
        $dateCol = $this->dateCol();
        $data = Validator::validate($request->all(), [
            'customer_id' => 'nullable|integer', 'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer', 'deal_id' => 'nullable|integer',
            'owner_id' => 'nullable|integer', 'issue_date' => 'required|date', $dateCol => 'nullable|date',
            'currency' => 'nullable|regex:/^[A-Za-z]{3}$/', 'notes' => 'nullable|max:5000', 'terms' => 'nullable|max:5000',
        ], ['issue_date' => 'Issue date', 'due_date' => 'Due date', 'valid_until' => 'Valid until']);
        foreach (['customer_id' => 'customers', 'contact_id' => 'contacts', 'company_id' => 'companies', 'deal_id' => 'deals'] as $k => $t) {
            $label = ucfirst(str_replace('_id', '', $k));
            $unchanged = $existing && (int) ($existing[$k] ?? 0) === (int) ($data[$k] ?? 0);
            // Linked records must be inside the user's data scope; an existing link may be kept as-is.
            $data[$k] = $unchanged ? TenantGuard::id($t, $data[$k] ?? null, $k, $label) : TenantGuard::visibleId($t, $data[$k] ?? null, $k, $label);
        }
        if (Auth::scope() === 'own') {
            unset($data['owner_id']);
        } else {
            $owner = TenantGuard::id('users', $data['owner_id'] ?? null, 'owner_id', 'Owner') ?? ($existing ? ($existing['owner_id'] !== null ? (int) $existing['owner_id'] : null) : Auth::id());
            $keeps = $existing && $owner === ($existing['owner_id'] !== null ? (int) $existing['owner_id'] : null);
            if ($owner !== null && !$keeps && !Auth::canSeeOwner($owner)) {
                throw new ValidationException(['owner_id' => 'Owner is invalid.'], $request->all());
            }
            $data['owner_id'] = $owner;
        }
        $data['issue_date'] = date('Y-m-d', strtotime((string) $data['issue_date']));
        $data[$dateCol] = !empty($data[$dateCol]) ? date('Y-m-d', strtotime((string) $data[$dateCol])) : null;
        if ($data[$dateCol] !== null && $data[$dateCol] < $data['issue_date']) {
            throw new ValidationException([$dateCol => ($this->type === 'invoice' ? 'Due date' : 'Valid until') . ' cannot be before the issue date.'], $request->all());
        }
        $data['currency'] = strtoupper((string) ($data['currency'] ?: (Tenant::org()['currency'] ?? 'USD')));
        try {
            $lines = SalesDocs::computeLines(is_array($request->input('items')) ? $request->input('items') : []);
        } catch (ValidationException $e) {
            throw new ValidationException($e->errors, $request->all());
        }
        if (!$lines['items']) {
            throw new ValidationException(['items' => 'Add at least one line item.'], $request->all());
        }
        return [$data, $lines];
    }

    public function store(Request $request): Response
    {
        Auth::authorize($this->perm('create'));
        [$data, $lines] = $this->validated($request);
        $data['owner_id'] ??= Auth::id();
        $id = DB::transaction(function () use ($data, $lines) {
            $id = SalesDocument::create($data + $lines['totals'] + [
                'type' => $this->type, 'number' => SalesDocs::nextNumber($this->type), 'status' => 'draft',
                'public_token' => SalesDocs::token(), 'created_by' => Auth::id(),
            ]);
            SalesDocs::saveItems($id, $lines['items']);
            return $id;
        });
        $doc = SalesDocument::find($id);
        Audit::log($this->type . '.created', $this->type, $id, $doc['number'] . ' · ' . money($doc['total'], $doc['currency']));
        SalesDocs::logRelated($doc, 'created', SalesDocs::title($doc) . ' created (' . money($doc['total'], $doc['currency']) . ')');
        return $this->redirect('/' . $this->seg() . '/' . $id, $this->label() . ' ' . $doc['number'] . ' created.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('view'));
        $this->findVisible($id);
        $doc = $this->baseQuery()->where('sd.id', $id)->first();
        $payments = $this->type === 'invoice'
            ? Payment::query('p')->select('p.*', 'u.name AS user_name')->join('LEFT JOIN users u ON u.id = p.created_by')
                ->where('p.document_id', $id)->orderBy('p.paid_at', 'DESC')->orderBy('p.id', 'DESC')->get()
            : [];
        $linked = [];
        foreach (['converted_from_id' => 'quote', 'converted_invoice_id' => 'invoice'] as $col => $t) {
            if ($doc[$col] && ($row = SalesDocument::find((int) $doc[$col])) && $row['type'] === $t) {
                $visible = can(SalesDocs::SEGMENT[$t] . '.view') && Auth::canSeeOwner($row['owner_id'] !== null ? (int) $row['owner_id'] : null);
                $linked[$col] = ['number' => $row['number'], 'url' => $visible ? '/' . SalesDocs::SEGMENT[$t] . '/' . $row['id'] : null];
            }
        }
        $history = DB::select('SELECT actor_name, action, description, created_at FROM audit_logs WHERE organization_id = ? AND entity_type = ? AND entity_id = ? ORDER BY id DESC LIMIT 30',
            [Tenant::id(), $this->type, $id]);
        return $this->view('org/sales_docs/show', [
            'title' => SalesDocs::title($doc), 'type' => $this->type, 'seg' => $this->seg(), 'label' => $this->label(), 'dateCol' => $this->dateCol(),
            'doc' => $doc, 'items' => SalesDocs::items($id), 'payments' => $payments, 'linked' => $linked, 'history' => $history,
            'billTo' => SalesDocs::billTo($doc), 'org' => Tenant::org(), 'shareUrl' => SalesDocs::shareUrl($doc),
            'transitions' => SalesDocs::TRANSITIONS[$this->type][$doc['status']] ?? [],
            'editable' => in_array($doc['status'], SalesDocs::EDITABLE[$this->type], true),
        ]);
    }

    /** Download the quotation / invoice as a PDF (same permission and visibility as the show page). */
    public function pdf(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('view'));
        $this->findVisible($id);
        $doc = $this->baseQuery()->where('sd.id', $id)->first();
        $pdf = \App\Services\Pdf\SalesDocPdf::render($doc, SalesDocs::items($id), SalesDocs::billTo($doc), Tenant::org());
        return Response::download($pdf, $doc['number'] . '.pdf', 'application/pdf');
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('edit'));
        $doc = $this->findVisible($id);
        if (!in_array($doc['status'], SalesDocs::EDITABLE[$this->type], true)) {
            return $this->redirect('/' . $this->seg() . '/' . $id, $this->label() . ' ' . $doc['number'] . ' is ' . strtolower(SalesDocs::statusLabel($this->type, $doc['status'])) . ' and can no longer be edited.', 'warning');
        }
        return $this->formView('Edit ' . $doc['number'], $doc, SalesDocs::items($id));
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('edit'));
        $before = $this->findVisible($id);
        if (!in_array($before['status'], SalesDocs::EDITABLE[$this->type], true)) {
            throw new HttpException(422, 'This ' . strtolower($this->label()) . ' can no longer be edited.');
        }
        [$data, $lines] = $this->validated($request, $before);
        DB::transaction(function () use ($id, $data, $lines) {
            SalesDocument::update($id, $data + $lines['totals']);
            SalesDocs::saveItems($id, $lines['items']);
        });
        if ($this->type === 'invoice') {
            SalesDocs::refreshPayments($id);
        }
        $after = SalesDocument::find($id);
        $diff = Audit::diff($before, $after);
        Audit::log($this->type . '.updated', $this->type, $id, $after['number'] . ' · ' . money($after['total'], $after['currency']), $diff);
        return $this->redirect('/' . $this->seg() . '/' . $id, $this->label() . ' updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('delete'));
        $doc = $this->findVisible($id);
        if ($this->type === 'invoice' && Payment::count(['document_id' => $id]) > 0) {
            return $this->redirect('/invoices/' . $id, 'Delete the recorded payments before deleting this invoice, or void it instead.', 'error');
        }
        DB::transaction(function () use ($id, $doc) {
            SalesDocument::delete($id);
            if ($this->type === 'invoice' && $doc['converted_from_id']) {
                // The quote is no longer invoiced: it can be converted again.
                DB::query("UPDATE sales_documents SET status = 'accepted', converted_invoice_id = NULL, updated_at = ? WHERE id = ? AND organization_id = ? AND converted_invoice_id = ?",
                    [DB::now(), (int) $doc['converted_from_id'], Tenant::id(), $id]);
            }
        });
        Audit::log($this->type . '.deleted', $this->type, $id, $doc['number']);
        return $this->redirect('/' . $this->seg(), $this->label() . ' ' . $doc['number'] . ' deleted.');
    }

    /** Manual status change: mark sent, accept / decline (quotes), void, restore a voided document to draft. */
    public function status(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('edit'));
        $this->findVisible($id);
        $to = $request->str('status');
        [$doc, $from] = DB::transaction(function () use ($id, $to) {
            $doc = $this->lock($id);
            if (!in_array($to, SalesDocs::TRANSITIONS[$this->type][$doc['status']] ?? [], true)) {
                throw new HttpException(422, 'This ' . strtolower($this->label()) . ' is ' . strtolower(SalesDocs::statusLabel($this->type, $doc['status']))
                    . ' and cannot be marked as ' . strtolower(SalesDocs::statusLabel($this->type, $to)) . '.');
            }
            $upd = ['status' => $to];
            if ($to === 'sent') {
                $upd['sent_at'] = $doc['sent_at'] ?: DB::now();
            } elseif ($to === 'accepted') {
                $upd += ['accepted_at' => DB::now(), 'declined_at' => null];
            } elseif ($to === 'declined') {
                $upd += ['declined_at' => DB::now(), 'accepted_at' => null];
            }
            SalesDocument::update($id, $upd);
            if ($this->type === 'invoice' && $to === 'draft') {
                SalesDocs::refreshPayments($id);
            }
            return [SalesDocument::find($id), $doc['status']];
        });
        $fromLabel = SalesDocs::statusLabel($this->type, $from);
        $toLabel = SalesDocs::statusLabel($this->type, $doc['status']);
        Audit::log($this->type . '.status_changed', $this->type, $id, "{$doc['number']}: $fromLabel → $toLabel", ['status' => ['from' => $from, 'to' => $doc['status']]]);
        SalesDocs::logRelated($doc, 'status_change', SalesDocs::title($doc) . " marked as $toLabel");
        return $this->done($request, $this->label() . ' marked as ' . strtolower($toLabel) . '.', '/' . $this->seg() . '/' . $id);
    }

    /** Email the share link to the client. */
    public function send(Request $request, int $id): Response
    {
        Auth::authorize($this->perm('send'));
        $doc = $this->findVisible($id);
        if ($doc['status'] === 'void') {
            throw new HttpException(422, 'A void ' . strtolower($this->label()) . ' cannot be sent.');
        }
        $data = Validator::validate($request->all(), ['to' => 'required|email|max:190', 'message' => 'nullable|max:5000'], ['to' => 'Recipient email']);
        $org = Tenant::org();
        $orgName = $org['custom_crm_name'] ?: $org['name'];
        $link = SalesDocs::shareUrl($doc);
        $title = SalesDocs::title($doc);
        $dateLine = $this->type === 'invoice'
            ? ($doc['due_date'] ? 'Due ' . SalesDocs::date($doc['due_date']) : '')
            : ($doc['valid_until'] ? 'Valid until ' . SalesDocs::date($doc['valid_until']) : '');
        $amount = $this->type === 'invoice' && (float) $doc['amount_paid'] > 0 ? SalesDocs::balance($doc) : (float) $doc['total'];
        $html = ($data['message'] ? '<p>' . nl2br(e($data['message'])) . '</p>' : '<p>Hello,</p><p>Please find ' . e(strtolower($title)) . ' from ' . e($orgName) . ' below.</p>')
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:16px 0;border-collapse:collapse">'
            . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">' . e($this->label()) . '</td><td style="padding:4px 0;font-weight:bold">' . e($doc['number']) . '</td></tr>'
            . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">' . ($this->type === 'invoice' && (float) $doc['amount_paid'] > 0 ? 'Balance due' : 'Total') . '</td><td style="padding:4px 0;font-weight:bold">' . e(money($amount, $doc['currency'])) . '</td></tr>'
            . ($dateLine !== '' ? '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Date</td><td style="padding:4px 0">' . e($dateLine) . '</td></tr>' : '')
            . '</table>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;padding:11px 20px;background:#151618;color:#ffffff;border-radius:999px;text-decoration:none;font-weight:bold">View ' . e(strtolower($this->label())) . '</a></p>'
            . '<p style="color:#64748b;font-size:12px">Or open this link: ' . e($link) . '</p>';
        $me = Auth::user();
        $res = Mailer::send($data['to'], "$title from $orgName", $html, [
            'related_type' => $this->type, 'related_id' => $id, 'user_id' => Auth::id(), 'reply_to' => $me['email'] ?? null,
        ]);
        if (!$res['ok']) {
            return $this->redirect('/' . $this->seg() . '/' . $id, 'The email could not be sent: ' . $res['error'], 'error');
        }
        $upd = ['sent_at' => $doc['sent_at'] ?: DB::now()];
        if ($doc['status'] === 'draft') {
            $upd['status'] = 'sent';
        }
        SalesDocument::update($id, $upd);
        Audit::log($this->type . '.sent', $this->type, $id, $doc['number'] . ' emailed to ' . $data['to']);
        SalesDocs::logRelated($doc, 'email', $title . ' emailed to ' . $data['to']);
        return $this->redirect('/' . $this->seg() . '/' . $id, $title . ' sent to ' . $data['to'] . '.');
    }
}
