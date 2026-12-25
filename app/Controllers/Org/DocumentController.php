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
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Services\Audit;
use App\Services\Comm\Mailer;
use App\Services\DocMarkdown;
use App\Services\Documents;
use App\Services\TenantGuard;

/**
 * Documents & E-Signature (/documents). Permission module "documents" (view, create, edit, delete, send).
 * Documents are owned (owner_id) and follow the data scope; a document outside the scope or another organization
 * answers 404. The body can only be edited while the document is a draft; sending merges the placeholders, freezes
 * the body and stores its SHA-256 (content_hash), which the signing page re-verifies.
 */
final class DocumentController extends Controller
{
    private const TABS = [
        '' => 'All', 'draft' => 'Draft', 'awaiting' => 'Awaiting signature', 'signed' => 'Signed',
        'declined' => 'Declined', 'expired' => 'Expired', 'void' => 'Void',
    ];

    // ------------------------------------------------------------------ queries

    private function scoped(): QueryBuilder
    {
        $q = Document::query('d');
        Auth::applyScope($q, 'd.owner_id');
        return $q;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->scoped()
            ->select('d.*', 'cu.name AS customer_name', 'co.name AS company_name', "CONCAT_WS(' ', ct.first_name, ct.last_name) AS contact_name",
                'u.name AS owner_name', 'dl.title AS deal_title')
            ->join('LEFT JOIN customers cu ON cu.id = d.customer_id')
            ->join('LEFT JOIN companies co ON co.id = d.company_id')
            ->join('LEFT JOIN contacts ct ON ct.id = d.contact_id')
            ->join('LEFT JOIN users u ON u.id = d.owner_id')
            ->join('LEFT JOIN deals dl ON dl.id = d.deal_id');
    }

    private function applyStatus(QueryBuilder $q, string $status): QueryBuilder
    {
        $now = DB::now();
        return match ($status) {
            'awaiting' => $q->whereIn('d.status', Documents::OPEN)->whereRaw('(d.expires_at IS NULL OR d.expires_at >= ?)', [$now]),
            'expired' => $q->whereIn('d.status', Documents::OPEN)->where('d.expires_at', '<', $now),
            default => isset(Documents::STATUSES[$status]) ? $q->where('d.status', $status) : $q,
        };
    }

    private function filtered(Request $request, bool $withStatus = true): QueryBuilder
    {
        $q = $this->baseQuery()->search(['d.number', 'd.title', 'd.signer_name', 'd.signer_email', 'cu.name', 'co.name', 'ct.first_name', 'ct.last_name', 'dl.title'], $request->str('q'));
        if ($request->int('owner_id') > 0) {
            $q->where('d.owner_id', $request->int('owner_id'));
        }
        return $withStatus ? $this->applyStatus($q, $request->str('status')) : $q;
    }

    private function findVisible(int $id): array
    {
        $doc = Document::find($id);
        if (!$doc || !Auth::canSeeOwner($doc['owner_id'] !== null ? (int) $doc['owner_id'] : null)) {
            throw new HttpException(404, 'Document not found.');
        }
        return $doc;
    }

    /** Lock the row for the rest of the transaction and return its fresh state. */
    private function lock(int $id): array
    {
        $row = DB::first('SELECT * FROM documents WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, Tenant::id()]);
        if (!$row) {
            throw new HttpException(404, 'Document not found.');
        }
        return $row;
    }

    private function tabCounts(Request $request): array
    {
        $counts = ['' => 0];
        foreach ((clone $this->filtered($request, false))->select('d.status', 'COUNT(*) AS n')->groupBy('d.status')->get() as $r) {
            $counts[$r['status']] = (int) $r['n'];
            $counts[''] += (int) $r['n'];
        }
        foreach (['awaiting', 'expired'] as $k) {
            $counts[$k] = $this->applyStatus($this->filtered($request, false), $k)->count();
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
        $out = ['customers' => [], 'contacts' => [], 'companies' => [], 'deals' => []];
        if (can('customers.view')) {
            foreach ($scoped(\App\Models\Customer::class, ['id', 'name', 'email', 'contact_id', 'company_id'], 'name') as $r) {
                $out['customers'][$r['id']] = $r;
            }
        }
        if (can('contacts.view')) {
            foreach ($scoped(\App\Models\Contact::class, ['id', 'first_name', 'last_name', 'email', 'company_id'], 'first_name') as $r) {
                $out['contacts'][$r['id']] = ['id' => $r['id'], 'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'email' => $r['email'], 'company_id' => $r['company_id']];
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

    private function templates(): array
    {
        return DocumentTemplate::query()->select('id', 'name', 'category')->orderBy('name')->limit(500)->get();
    }

    private function formView(string $title, array $doc): Response
    {
        return $this->view('org/documents/form', [
            'title' => $title, 'doc' => $doc, 'owners' => $this->owners(), 'canPickOwner' => Auth::scope() !== 'own',
            'templates' => empty($doc['id']) ? $this->templates() : [],
        ] + $this->pickers());
    }

    // ------------------------------------------------------------------ pages

    public function index(Request $request): Response
    {
        Auth::authorize('documents.view');
        $q = $this->filtered($request);
        $sorts = ['created' => 'd.created_at', 'number' => 'd.id', 'title' => 'd.title', 'sent' => 'd.sent_at', 'signed' => 'd.signed_at'];
        $q->orderBy($sorts[$request->str('sort')] ?? 'd.created_at', $request->str('dir') === 'asc' ? 'ASC' : 'DESC')->orderBy('d.id', 'DESC');
        $total = $this->scoped()->count();
        return $this->view('org/documents/index', [
            'title' => 'Documents', 'p' => $q->paginate(max(1, $request->int('page', 1)), 25), 'request' => $request,
            'tabs' => self::TABS, 'counts' => $this->tabCounts($request), 'owners' => $this->owners(),
            'isEmpty' => $total === 0, 'templates' => $total === 0 ? $this->templates() : [],
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('documents.create');
        $doc = ['owner_id' => Auth::id(), 'title' => '', 'body' => ''];
        if ($request->int('template_id') > 0 && ($tpl = DocumentTemplate::find($request->int('template_id')))) {
            $doc = ['template_id' => (int) $tpl['id'], 'title' => $tpl['name'], 'body' => $tpl['body']] + $doc;
        } elseif (isset(Documents::STARTERS[$request->str('starter')])) {
            [$name, , $body] = Documents::STARTERS[$request->str('starter')];
            $doc = ['title' => $name, 'body' => $body] + $doc;
        }
        if ($deal = $this->visibleRow('deals', $request->int('deal_id'))) {
            $doc['deal_id'] = (int) $deal['id'];
            foreach (['customer_id', 'contact_id', 'company_id'] as $k) {
                $doc[$k] = $deal[$k];
            }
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
        return $this->formView('New document', $doc);
    }

    private function validated(Request $request, array $existing = []): array
    {
        $data = Validator::validate($request->all(), [
            'title' => 'required|max:190', 'body' => 'nullable|max:' . Documents::MAX_BODY, 'template_id' => 'nullable|integer',
            'customer_id' => 'nullable|integer', 'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer', 'deal_id' => 'nullable|integer',
            'owner_id' => 'nullable|integer', 'signer_name' => 'nullable|max:120', 'signer_email' => 'nullable|email|max:190',
        ], ['body' => 'Document text', 'signer_email' => 'Signer email', 'signer_name' => 'Signer name']);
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
        $template = null;
        if (!$existing && !empty($data['template_id'])) {
            $template = DocumentTemplate::find((int) $data['template_id']);
            if (!$template) {
                throw new ValidationException(['template_id' => 'Template is invalid.'], $request->all());
            }
        }
        if ($existing) {
            unset($data['template_id']);
        } else {
            $data['template_id'] = $template ? (int) $template['id'] : null;
        }
        $body = str_replace("\r\n", "\n", (string) ($data['body'] ?? ''));
        if (trim($body) === '' && $template) {
            $body = (string) $template['body'];
        }
        if (trim($body) === '') {
            throw new ValidationException(['body' => 'Document text is required.'], $request->all());
        }
        $data['body'] = $body;
        return $data;
    }

    public function store(Request $request): Response
    {
        Auth::authorize('documents.create');
        $data = $this->validated($request);
        $data['owner_id'] ??= Auth::id();
        $id = DB::transaction(fn () => Document::create($data + [
            'number' => Documents::nextNumber(), 'status' => 'draft', 'public_token' => Documents::token(), 'created_by' => Auth::id(),
        ]));
        $doc = Document::find($id);
        Audit::log('document.created', 'document', $id, Documents::title($doc));
        Documents::logRelated($doc, 'created', 'Document ' . Documents::title($doc) . ' created');
        return $this->redirect('/documents/' . $id, 'Document ' . $doc['number'] . ' created.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('documents.view');
        $this->findVisible($id);
        $doc = $this->baseQuery()->where('d.id', $id)->first();
        $isDraft = $doc['status'] === 'draft';
        $html = $isDraft
            ? DocMarkdown::render(Documents::merge((string) $doc['body'], Documents::values($doc)), true)
            : DocMarkdown::render((string) $doc['body']);
        $history = DB::select('SELECT actor_name, action, description, created_at FROM audit_logs WHERE organization_id = ? AND entity_type = ? AND entity_id = ? ORDER BY id DESC LIMIT 40',
            [Tenant::id(), 'document', $id]);
        return $this->view('org/documents/show', [
            'title' => Documents::title($doc), 'doc' => $doc, 'html' => $html, 'history' => $history, 'org' => Tenant::org(),
            'signUrl' => Documents::signUrl($doc), 'signer' => Documents::defaultSigner($doc),
            'integrityOk' => $isDraft || empty($doc['content_hash']) || Documents::integrityOk($doc),
            'signatureUrl' => Documents::signatureFile($doc) ? url('/documents/' . $id . '/signature') : null,
        ]);
    }

    /** Download the document (with its signature certificate once signed) as a PDF. */
    public function pdf(Request $request, int $id): Response
    {
        Auth::authorize('documents.view');
        $doc = $this->findVisible($id);
        $body = $doc['status'] === 'draft' ? Documents::merge((string) $doc['body'], Documents::values($doc)) : (string) $doc['body'];
        $pdf = \App\Services\Pdf\DocumentPdf::render($doc, $body, Tenant::org(), Documents::signatureFile($doc));
        return Response::download($pdf, $doc['number'] . '.pdf', 'application/pdf');
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $doc = $this->findVisible($id);
        if ($doc['status'] !== 'draft') {
            return $this->redirect('/documents/' . $id, 'Document ' . $doc['number'] . ' has been sent and can no longer be edited.', 'warning');
        }
        return $this->formView('Edit ' . $doc['number'], $doc);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $before = $this->findVisible($id);
        if ($before['status'] !== 'draft') {
            throw new HttpException(422, 'This document has been sent and can no longer be edited.');
        }
        $data = $this->validated($request, $before);
        DB::transaction(function () use ($id, $data) {
            $row = $this->lock($id);
            if ($row['status'] !== 'draft') {
                throw new HttpException(422, 'This document has been sent and can no longer be edited.');
            }
            Document::update($id, $data);
        });
        $after = Document::find($id);
        $diff = Audit::diff($before, $after);
        if (isset($diff['body'])) {
            $diff['body'] = ['from' => '(previous text)', 'to' => '(edited text)'];
        }
        Audit::log('document.updated', 'document', $id, Documents::title($after), $diff);
        return $this->redirect('/documents/' . $id, 'Document updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('documents.delete');
        $doc = $this->findVisible($id);
        Document::delete($id);
        Audit::log('document.deleted', 'document', $id, Documents::title($doc));
        return $this->redirect('/documents', 'Document ' . $doc['number'] . ' deleted.');
    }

    /**
     * Send for signature. A draft is finalized first: placeholders merged, body frozen, content_hash stored.
     * mode=email emails the signing link to the signer; mode=link only finalizes so the link can be shared manually.
     * Sent / viewed documents can be re-sent (the frozen body is never changed).
     */
    public function send(Request $request, int $id): Response
    {
        Auth::authorize('documents.send');
        $this->findVisible($id);
        $data = Validator::validate($request->all(), [
            'mode' => 'nullable|in:email,link', 'signer_name' => 'nullable|max:120', 'signer_email' => 'nullable|email|max:190',
            'message' => 'nullable|max:5000', 'expires_days' => 'nullable|integer|minval:0|maxval:365',
        ], ['signer_email' => 'Signer email', 'signer_name' => 'Signer name', 'expires_days' => 'Expires after (days)']);
        $mode = $data['mode'] ?? 'email';
        if ($mode === 'email' && empty($data['signer_email'])) {
            throw new ValidationException(['signer_email' => 'Signer email is required to send by email.'], $request->all());
        }
        [$doc, $finalized] = DB::transaction(function () use ($id, $data) {
            $row = $this->lock($id);
            if (!in_array($row['status'], ['draft', 'sent', 'viewed'], true)) {
                throw new HttpException(422, 'A ' . strtolower(Documents::statusLabel($row['status'])) . ' document cannot be sent.');
            }
            $upd = [];
            foreach (['signer_name', 'signer_email'] as $k) {
                if (!empty($data[$k])) {
                    $upd[$k] = $data[$k];
                }
            }
            if (array_key_exists('expires_days', $data) && $data['expires_days'] !== null) {
                $upd['expires_at'] = (int) $data['expires_days'] > 0 ? gmdate('Y-m-d H:i:s', time() + (int) $data['expires_days'] * 86400) : null;
            }
            $finalized = $row['status'] === 'draft';
            if ($finalized) {
                $merged = Documents::merge((string) $row['body'], Documents::values($upd + $row));
                $upd += ['body' => $merged, 'content_hash' => Documents::hash($merged), 'status' => 'sent', 'sent_at' => DB::now()];
                $signer = Documents::defaultSigner($upd + $row);
                $upd['signer_name'] ??= $signer['name'] !== '' ? mb_substr($signer['name'], 0, 120) : null;
                $upd['signer_email'] ??= $signer['email'] !== '' ? $signer['email'] : null;
            } elseif (!Documents::integrityOk($row)) {
                throw new HttpException(422, 'The document text no longer matches its fingerprint and cannot be sent again. Duplicate it to start over.');
            }
            if ($upd) {
                Document::update($id, $upd);
            }
            return [Document::find($id), $finalized];
        });
        if ($finalized) {
            Audit::log('document.finalized', 'document', $id, $doc['number'] . ' finalized for signature · SHA-256 ' . $doc['content_hash'], ['status' => ['from' => 'draft', 'to' => 'sent']]);
        }
        $link = Documents::signUrl($doc);
        if ($mode === 'link') {
            return $this->redirect('/documents/' . $id, 'Document ' . $doc['number'] . ' is ready for signature. Copy the signing link and share it with your client.');
        }
        $org = Tenant::org();
        $orgName = $org['custom_crm_name'] ?: $org['name'];
        $html = ($data['message'] ? '<p>' . nl2br(e($data['message'])) . '</p>' : '<p>Hello' . ($doc['signer_name'] ? ' ' . e($doc['signer_name']) : '') . ',</p><p>' . e($orgName) . ' has sent you a document to review and sign.</p>')
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:16px 0;border-collapse:collapse">'
            . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Document</td><td style="padding:4px 0;font-weight:bold">' . e($doc['title']) . '</td></tr>'
            . '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Reference</td><td style="padding:4px 0">' . e($doc['number']) . '</td></tr>'
            . ($doc['expires_at'] ? '<tr><td style="padding:4px 16px 4px 0;color:#64748b">Sign by</td><td style="padding:4px 0">' . e(fmt_date($doc['expires_at'])) . '</td></tr>' : '')
            . '</table>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;padding:11px 20px;background:#151618;color:#ffffff;border-radius:999px;text-decoration:none;font-weight:bold">Review &amp; sign</a></p>'
            . '<p style="color:#64748b;font-size:12px">Or open this link: ' . e($link) . '</p>';
        $me = Auth::user();
        $to = (string) $data['signer_email'];
        $res = Mailer::send($to, 'Please sign: ' . $doc['title'] . ' (' . $orgName . ')', $html, [
            'related_type' => 'document', 'related_id' => $id, 'user_id' => Auth::id(), 'reply_to' => $me['email'] ?? null,
        ]);
        if (!$res['ok']) {
            return $this->redirect('/documents/' . $id, 'The email could not be sent: ' . $res['error'] . ($finalized ? ' The document is ready for signature; you can copy the signing link instead.' : ''), 'error');
        }
        Audit::log('document.sent', 'document', $id, $doc['number'] . ' emailed to ' . $to . ' for signature');
        Documents::logRelated($doc, 'email', 'Document ' . Documents::title($doc) . ' sent to ' . $to . ' for signature');
        return $this->redirect('/documents/' . $id, 'Document sent to ' . $to . ' for signature.');
    }

    public function void(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $this->findVisible($id);
        [$doc, $from] = DB::transaction(function () use ($id) {
            $row = $this->lock($id);
            if (!in_array($row['status'], ['draft', 'sent', 'viewed', 'declined'], true)) {
                throw new HttpException(422, 'A ' . strtolower(Documents::statusLabel($row['status'])) . ' document cannot be voided.');
            }
            Document::update($id, ['status' => 'void']);
            return [Document::find($id), $row['status']];
        });
        Audit::log('document.voided', 'document', $id, $doc['number'] . ' voided · the signing link no longer works', ['status' => ['from' => $from, 'to' => 'void']]);
        Documents::logRelated($doc, 'status_change', 'Document ' . Documents::title($doc) . ' voided');
        return $this->done($request, 'Document voided.', '/documents/' . $id);
    }

    /** Copy the document (title, text, links) into a new draft, e.g. to revise a declined or voided document. */
    public function duplicate(Request $request, int $id): Response
    {
        Auth::authorize('documents.create');
        $src = $this->findVisible($id);
        $copy = array_intersect_key($src, array_flip(['body', 'template_id', 'customer_id', 'contact_id', 'company_id', 'deal_id', 'signer_name', 'signer_email']));
        $owner = Auth::scope() === 'own' ? Auth::id() : ($src['owner_id'] !== null ? (int) $src['owner_id'] : Auth::id());
        $newId = DB::transaction(fn () => Document::create($copy + [
            'title' => mb_substr($src['title'] . ' (copy)', 0, 190), 'owner_id' => $owner,
            'number' => Documents::nextNumber(), 'status' => 'draft', 'public_token' => Documents::token(), 'created_by' => Auth::id(),
        ]));
        $doc = Document::find($newId);
        Audit::log('document.created', 'document', $newId, Documents::title($doc) . ' · copy of ' . $src['number']);
        return $this->redirect('/documents/' . $newId, 'Document ' . $doc['number'] . ' created as a copy of ' . $src['number'] . '.');
    }

    /** The signer's drawn signature (PNG), for users who may see the document. Never served from a public path. */
    public function signature(Request $request, int $id): Response
    {
        Auth::authorize('documents.view');
        $doc = $this->findVisible($id);
        $file = Documents::signatureFile($doc);
        if (!$file) {
            throw new HttpException(404, 'No signature image.');
        }
        return Response::file($file, $doc['number'] . '-signature.png', 'image/png', true)
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
