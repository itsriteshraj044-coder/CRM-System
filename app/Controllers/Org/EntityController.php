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
use App\Services\Activity;
use App\Services\Audit;
use App\Services\CustomFields;
use App\Services\Exporter;
use App\Services\TenantGuard;

/**
 * Shared CRUD for simple CRM entities (contacts, companies, customers): list with search,
 * filters, sorting, bulk actions and export; create/edit forms with custom fields; detail page
 * with timeline, notes, files and messaging. Subclasses describe fields, columns and relations.
 */
abstract class EntityController extends Controller
{
    protected string $module;      // permission + URL segment, e.g. contacts
    protected string $type;        // polymorphic type, e.g. contact
    protected string $modelClass;
    protected string $singular;
    protected string $plural;
    protected string $icon = 'circle';

    /** name => [label, type, rules, options?, ref?, span?, help?] (assoc) */
    abstract protected function fields(): array;

    /** Base list query, alias "r", with any joins/selects. */
    abstract protected function listQuery(): QueryBuilder;

    /** heading => fn(array $row): string (HTML) */
    abstract protected function columns(): array;

    /** key => heading */
    abstract protected function exportHeaders(): array;

    abstract protected function displayName(array $r): string;

    protected function searchCols(): array
    {
        return ['r.email', 'r.phone'];
    }

    /** sort key => column */
    protected function sortable(): array
    {
        return ['created' => 'r.created_at', 'updated' => 'r.updated_at'];
    }

    /** Extra filters: name => [label, options] (applied by applyFilters). */
    protected function filterDefs(): array
    {
        return [];
    }

    protected function applyFilters(QueryBuilder $q, Request $request): void
    {
    }

    /** HTML for related records shown on the detail page sidebar / body. */
    protected function related(array $r): string
    {
        return '';
    }

    /**
     * SQL fragment + params limiting related rows to owners the viewer may see (data scope own/team/all),
     * e.g. [' AND d.owner_id IN (?,?)', [3, 7]]. Empty for unrestricted roles.
     */
    protected static function ownerScope(string $col, bool $includeUnassigned = false): array
    {
        $ids = \App\Core\Auth::visibleUserIds();
        if (!$ids) {
            return ['', []];
        }
        $col = DB::ident($col);
        $in = $col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        return [' AND (' . $in . ($includeUnassigned ? " OR $col IS NULL" : '') . ')', $ids];
    }

    protected function afterCreate(int $id, array $data): void
    {
    }

    protected function subtitle(array $r): string
    {
        return '';
    }

    protected function config(): array
    {
        return [
            'module' => $this->module, 'type' => $this->type, 'singular' => $this->singular, 'plural' => $this->plural, 'icon' => $this->icon,
        ];
    }

    protected function ownerOptions(): array
    {
        return \App\Models\User::query()->where('status', 'active')->orderBy('name')->select('id', 'name')->get();
    }

    // ------------------------------------------------------------------

    public function index(Request $request): Response
    {
        Auth::authorize($this->module . '.view');
        $q = $this->scoped($request);
        $sort = $this->sortable()[$request->str('sort')] ?? 'r.created_at';
        $q->orderBy($sort, $request->str('dir') === 'asc' ? 'ASC' : 'DESC');
        $page = $q->paginate(max(1, $request->int('page', 1)), 25);
        return $this->view('org/entity/index', [
            'title' => $this->plural, 'cfg' => $this->config(), 'p' => $page, 'columns' => $this->columns(),
            'filters' => $this->filterDefs(), 'owners' => $this->ownerOptions(), 'request' => $request,
            'sortable' => array_keys($this->sortable()),
        ]);
    }

    /** List query + scope + search + filters (shared by index/export). */
    protected function scoped(Request $request): QueryBuilder
    {
        $q = $this->listQuery();
        Auth::applyScope($q, 'r.owner_id');
        $q->search($this->searchCols(), $request->str('q'));
        if ($request->int('owner_id')) {
            $q->where('r.owner_id', $request->int('owner_id'));
        }
        $this->applyFilters($q, $request);
        return $q;
    }

    public function create(Request $request): Response
    {
        Auth::authorize($this->module . '.create');
        $prefill = [];
        foreach (array_keys($this->fields()) as $k) {
            if ($request->has($k)) {
                $prefill[$k] = $request->str($k);
            }
        }
        return $this->view('org/entity/form', [
            'title' => 'New ' . strtolower($this->singular), 'cfg' => $this->config(), 'fields' => $this->fields(),
            'record' => $prefill + ['owner_id' => Auth::id()], 'action' => '/' . $this->module,
        ]);
    }

    /** Validate the form, enforce tenant references and custom fields. */
    protected function validated(Request $request, array $existing = []): array
    {
        $rules = [];
        $labels = [];
        foreach ($this->fields() as $k => $f) {
            $rules[$k] = $f['rules'] ?? 'nullable|max:255';
            $labels[$k] = $f['label'];
        }
        $data = Validator::validate($request->all(), $rules, $labels);
        foreach ($this->fields() as $k => $f) {
            if (!empty($f['ref']) && array_key_exists($k, $data)) {
                // Linked owned records (company, contact, ...) must be inside the user's data scope,
                // so a link cannot be used to probe or attach records they may not see; an existing link may be kept.
                $unchanged = $existing && (int) ($existing[$k] ?? 0) === (int) $data[$k];
                $data[$k] = in_array($f['ref'], ['companies', 'contacts', 'customers', 'leads', 'deals'], true) && !$unchanged
                    ? TenantGuard::visibleId($f['ref'], $data[$k], $k, $f['label'])
                    : TenantGuard::id($f['ref'], $data[$k], $k, $f['label']);
            }
            if (($f['type'] ?? '') === 'checkbox') {
                $data[$k] = $request->bool($k) ? 1 : 0;
            }
        }
        if (array_key_exists('owner_id', $data) && $existing && (int) $data['owner_id'] !== (int) ($existing['owner_id'] ?? 0) && !Auth::isOrgAdmin() && Auth::scope() === 'own') {
            unset($data['owner_id']); // own-scope users cannot hand records away
        }
        $custom = $request->input('custom', []);
        $data['custom'] = CustomFields::extract($this->type, is_array($custom) ? $custom : [], $existing['custom'] ?? []);
        return $data;
    }

    public function store(Request $request): Response
    {
        Auth::authorize($this->module . '.create');
        $data = $this->validated($request);
        $data['owner_id'] = $data['owner_id'] ?? Auth::id();
        if ((int) $data['owner_id'] !== Auth::id() && $this->mustOwnNewRecords()) {
            $data['owner_id'] = Auth::id(); // own-scope users cannot create records for someone else (same rule as the API)
        }
        $data['created_by'] = Auth::id();
        $id = $this->modelClass::create($data);
        Activity::log($this->type, $id, 'created', $this->singular . ' created');
        Audit::log($this->type . '.created', $this->type, $id, $this->displayName($data));
        $this->afterCreate($id, $data);
        return $this->redirect('/' . $this->module . '/' . $id, $this->singular . ' created.');
    }

    /** Own-scope users without "<module>.assign" (where it exists) always own what they create. */
    protected function mustOwnNewRecords(): bool
    {
        return !Auth::isOrgAdmin() && Auth::scope() === 'own' && !Auth::can($this->module . '.assign');
    }

    protected function findVisible(int $id): array
    {
        $r = $this->modelClass::find($id);
        if (!$r || !Auth::canSeeOwner($r['owner_id'] !== null ? (int) $r['owner_id'] : null)) {
            throw new HttpException(404, $this->singular . ' not found.');
        }
        return $r;
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize($this->module . '.view');
        $r = $this->findVisible($id);
        $owner = $r['owner_id'] ? DB::first('SELECT id, name, email FROM users WHERE id = ? AND organization_id = ?', [$r['owner_id'], Tenant::id()]) : null;
        return $this->view('org/entity/show', [
            'title' => $this->displayName($r), 'cfg' => $this->config(), 'record' => $r, 'fields' => $this->fields(), 'owner' => $owner,
            'name' => $this->displayName($r), 'subtitle' => $this->subtitle($r), 'related' => $this->related($r),
            'tasks' => DB::select("SELECT t.*, u.name AS assignee FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.organization_id = ? AND t.related_type = ? AND t.related_id = ? ORDER BY t.status = 'completed', t.due_at LIMIT 20", [Tenant::id(), $this->type, $id]),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize($this->module . '.edit');
        $r = $this->findVisible($id);
        return $this->view('org/entity/form', [
            'title' => 'Edit ' . $this->displayName($r), 'cfg' => $this->config(), 'fields' => $this->fields(), 'record' => $r,
            'action' => '/' . $this->module . '/' . $id,
        ]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize($this->module . '.edit');
        $before = $this->findVisible($id);
        $data = $this->validated($request, $before);
        $this->modelClass::update($id, $data);
        $after = $this->modelClass::find($id);
        $diff = Audit::diff($before, $after);
        if ($diff) {
            Activity::log($this->type, $id, 'updated', 'Updated ' . implode(', ', array_map(fn ($k) => str_replace(['_id', '_'], ['', ' '], $k), array_keys($diff))));
            Audit::log($this->type . '.updated', $this->type, $id, $this->displayName($after), $diff);
        }
        return $this->redirect('/' . $this->module . '/' . $id, $this->singular . ' updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize($this->module . '.delete');
        $r = $this->findVisible($id);
        $this->modelClass::delete($id);
        Audit::log($this->type . '.deleted', $this->type, $id, $this->displayName($r));
        return $this->redirect('/' . $this->module, $this->singular . ' deleted.');
    }

    public function bulk(Request $request): Response
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        $action = $request->str('action');
        if (!$ids) {
            return $this->back($request, 'Select at least one record.', 'error', '/' . $this->module);
        }
        $q = $this->listQuery()->select('r.id');
        Auth::applyScope($q, 'r.owner_id');
        $visible = array_map('intval', DB::column($q->whereIn('r.id', $ids)->toSql(), $q->params()));
        if ($action === 'delete') {
            Auth::authorize($this->module . '.delete');
            foreach ($visible as $id) {
                $this->modelClass::delete($id);
            }
            Audit::log($this->type . '.bulk_deleted', $this->type, null, count($visible) . ' records deleted', ['ids' => $visible]);
            return $this->back($request, count($visible) . ' record(s) deleted.', 'success', '/' . $this->module);
        }
        if ($action === 'assign') {
            Auth::authorize($this->module . '.edit');
            if (!Auth::isOrgAdmin() && Auth::scope() === 'own') {
                throw new \App\Core\HttpException(403, 'Your role can only manage its own records and cannot hand them to someone else.');
            }
            $owner = TenantGuard::id('users', $request->input('owner_id'), 'owner_id', 'Owner');
            if (!$owner) {
                return $this->back($request, 'Choose an owner.', 'error', '/' . $this->module);
            }
            foreach ($visible as $id) {
                $this->modelClass::update($id, ['owner_id' => $owner]);
                Activity::log($this->type, $id, 'assignment', 'Owner changed to ' . \App\Services\LeadService::userName($owner));
            }
            return $this->back($request, count($visible) . ' record(s) reassigned.', 'success', '/' . $this->module);
        }
        return $this->back($request, 'Unknown bulk action.', 'error', '/' . $this->module);
    }

    public function export(Request $request): Response
    {
        Auth::authorize($this->module . '.export');
        $q = $this->scoped($request)->orderBy('r.id', 'ASC')->limit(50000);
        $headers = $this->exportHeaders();
        $cfs = CustomFields::for($this->type);
        foreach ($cfs as $f) {
            $headers['custom.' . $f['field_key']] = $f['label'];
        }
        $rows = [];
        foreach ($q->get() as $row) {
            $custom = json_decode((string) ($row['custom'] ?? ''), true) ?: [];
            foreach ($cfs as $f) {
                $v = $custom[$f['field_key']] ?? '';
                $row['custom.' . $f['field_key']] = is_array($v) ? implode(', ', $v) : $v;
            }
            $rows[] = $row;
        }
        Audit::log($this->type . '.exported', $this->type, null, count($rows) . ' rows exported');
        return Exporter::download($request->str('format', 'csv'), $this->module, $headers, $rows);
    }
}
