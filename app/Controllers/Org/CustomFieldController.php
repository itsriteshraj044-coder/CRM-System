<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\CustomField;
use App\Services\Audit;
use App\Services\CustomFields;

final class CustomFieldController extends Controller
{
    public function __construct()
    {
        Auth::authorize('settings.manage');
    }

    public function index(Request $request): Response
    {
        $entity = $request->str('entity', 'lead');
        if (!isset(CustomFields::ENTITIES[$entity])) {
            $entity = 'lead';
        }
        $fields = [];
        foreach (DB::select('SELECT * FROM custom_fields WHERE organization_id = ? ORDER BY entity, sort_order, id', [Tenant::id()]) as $f) {
            $f['options'] = $f['options'] ? (json_decode((string) $f['options'], true) ?: []) : [];
            $fields[$f['entity']][] = $f;
        }
        return $this->view('org/custom_fields/index', ['title' => 'Custom fields', 'entity' => $entity, 'fields' => $fields]);
    }

    public function store(Request $request): Response
    {
        $d = $this->data($request, true);
        $key = slugify($request->str('field_key') ?: $d['label']);
        $key = substr(str_replace('-', '_', $key), 0, 60);
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $key)) {
            $key = 'f_' . $key;
        }
        if (DB::value('SELECT id FROM custom_fields WHERE organization_id = ? AND entity = ? AND field_key = ?', [Tenant::id(), $d['entity'], $key])) {
            throw new ValidationException(['field_key' => 'A field with this key already exists for ' . strtolower(CustomFields::ENTITIES[$d['entity']]) . '.'], $request->all());
        }
        $id = CustomField::create($d + ['field_key' => $key]);
        Audit::log('custom_field.created', 'custom_field', $id, "Added {$d['entity']} field {$d['label']}");
        return $this->redirect('/settings/custom-fields?entity=' . $d['entity'], 'Custom field added.');
    }

    public function update(Request $request, int $id): Response
    {
        $f = CustomField::findOrFail($id);
        $d = $this->data($request, false);
        unset($d['entity']);
        CustomField::update($id, $d);
        Audit::log('custom_field.updated', 'custom_field', $id, "Updated {$f['entity']} field {$d['label']}");
        return $this->redirect('/settings/custom-fields?entity=' . $f['entity'], 'Custom field updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $f = CustomField::findOrFail($id);
        CustomField::delete($id);
        Audit::log('custom_field.deleted', 'custom_field', $id, "Deleted {$f['entity']} field {$f['label']}");
        return $this->redirect('/settings/custom-fields?entity=' . $f['entity'], 'Custom field removed. Existing values are kept on records but no longer shown.');
    }

    private function data(Request $request, bool $new): array
    {
        $d = $this->validate($request, [
            'entity' => ($new ? 'required' : 'nullable') . '|in:' . implode(',', array_keys(CustomFields::ENTITIES)),
            'label' => 'required|max:120', 'type' => 'required|in:' . implode(',', array_keys(CustomFields::TYPES)),
            'options' => 'nullable|max:5000', 'placeholder' => 'nullable|max:190', 'is_required' => 'boolean', 'show_in_list' => 'boolean', 'sort_order' => 'nullable|integer',
        ]);
        $opts = array_values(array_unique(array_filter(array_map(fn ($o) => mb_substr(trim($o), 0, 120), preg_split('/\r?\n/', (string) ($d['options'] ?? ''))), 'strlen')));
        if (in_array($d['type'], ['select', 'multiselect'], true) && !$opts) {
            throw new ValidationException(['options' => 'Add at least one option (one per line).'], $request->all());
        }
        $d['options'] = in_array($d['type'], ['select', 'multiselect'], true) ? $opts : null;
        $d['sort_order'] = (int) ($d['sort_order'] ?? 0);
        $d['placeholder'] ??= null;
        if (!$new) {
            unset($d['entity']);
        }
        return $d;
    }
}
