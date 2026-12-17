<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Core\DB;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Tenant;
use App\Models\Customer;

final class CustomerController extends EntityController
{
    protected string $module = 'customers';
    protected string $type = 'customer';
    protected string $modelClass = Customer::class;
    protected string $singular = 'Customer';
    protected string $plural = 'Customers';
    protected string $icon = 'badge-check';

    protected function fields(): array
    {
        $owners = array_column($this->ownerOptions(), 'name', 'id');
        $contacts = [];
        if (can('contacts.view')) {
            foreach (\App\Models\Contact::query()->select('id', 'first_name', 'last_name')->orderBy('first_name')->limit(1000)->get() as $c) {
                $contacts[$c['id']] = trim($c['first_name'] . ' ' . $c['last_name']);
            }
        }
        return [
            'name' => ['label' => 'Customer name', 'type' => 'text', 'rules' => 'required|max:190'],
            'type' => ['label' => 'Type', 'type' => 'select', 'options' => ['individual' => 'Individual', 'company' => 'Company'], 'rules' => 'required|in:individual,company', 'noblank' => true],
            'email' => ['label' => 'Email', 'type' => 'email', 'rules' => 'nullable|email|max:190'],
            'phone' => ['label' => 'Phone', 'type' => 'tel', 'rules' => 'nullable|phone'],
            'category' => ['label' => 'Category / segment', 'type' => 'text', 'rules' => 'nullable|max:80', 'help' => 'e.g. VIP, Wholesale, Retail'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['active' => 'Active', 'inactive' => 'Inactive', 'churned' => 'Churned'], 'rules' => 'required|in:active,inactive,churned', 'noblank' => true],
            'lifetime_value' => ['label' => 'Lifetime value', 'type' => 'number', 'rules' => 'nullable|numeric'],
            'customer_since' => ['label' => 'Customer since', 'type' => 'date', 'rules' => 'nullable|date'],
            'contact_id' => ['label' => 'Primary contact', 'type' => 'select', 'options' => $contacts, 'ref' => 'contacts', 'rules' => 'nullable|integer'],
            'company_id' => ['label' => 'Company', 'type' => 'select', 'options' => can('companies.view') ? \App\Models\Company::options('name') : [], 'ref' => 'companies', 'rules' => 'nullable|integer'],
            'owner_id' => ['label' => 'Account owner', 'type' => 'select', 'options' => $owners, 'ref' => 'users', 'rules' => 'nullable|integer'],
        ];
    }

    protected function validated(Request $request, array $existing = []): array
    {
        $data = parent::validated($request, $existing);
        $data['lifetime_value'] = (float) ($data['lifetime_value'] ?? 0);
        return $data;
    }

    protected function listQuery(): QueryBuilder
    {
        return Customer::query('r')
            ->select('r.*', 'u.name AS owner_name', 'co.name AS company_name')
            ->join('LEFT JOIN users u ON u.id = r.owner_id')
            ->join('LEFT JOIN companies co ON co.id = r.company_id');
    }

    protected function searchCols(): array
    {
        return ['r.name', 'r.email', 'r.phone', 'r.category'];
    }

    protected function sortable(): array
    {
        return ['name' => 'r.name', 'value' => 'r.lifetime_value', 'since' => 'r.customer_since', 'created' => 'r.created_at'];
    }

    protected function filterDefs(): array
    {
        $cats = DB::column('SELECT DISTINCT category FROM customers WHERE organization_id = ? AND category IS NOT NULL AND category <> "" AND deleted_at IS NULL ORDER BY category LIMIT 100', [Tenant::id()]);
        return [
            'status' => ['All statuses', ['active' => 'Active', 'inactive' => 'Inactive', 'churned' => 'Churned']],
            'type' => ['All types', ['individual' => 'Individual', 'company' => 'Company']],
            'category' => ['All categories', array_combine($cats, $cats) ?: []],
        ];
    }

    protected function applyFilters(QueryBuilder $q, Request $request): void
    {
        foreach (['status', 'type', 'category'] as $f) {
            if ($request->str($f) !== '') {
                $q->where('r.' . $f, $request->str($f));
            }
        }
    }

    protected function columns(): array
    {
        $colors = ['active' => '#10b981', 'inactive' => '#64748b', 'churned' => '#ef4444'];
        return [
            'Customer' => fn ($r) => '<div class="cell-main"><span class="avatar sm">' . e(initials($r['name'])) . '</span><div><a href="' . e(url('/customers/' . $r['id'])) . '">' . e($r['name']) . '</a><div class="sub">' . e($r['email'] ?? '') . '</div></div></div>',
            'Type' => fn ($r) => '<span class="pill">' . e(ucfirst($r['type'])) . '</span>',
            'Category' => fn ($r) => e($r['category'] ?: '—'),
            'Status' => fn ($r) => badge(ucfirst($r['status']), $colors[$r['status']] ?? '#64748b'),
            'Lifetime value' => fn ($r) => '<strong>' . e(money($r['lifetime_value'])) . '</strong>',
            'Since' => fn ($r) => e($r['customer_since'] ? fmt_date($r['customer_since'] . ' 00:00:00') : '—'),
            'Owner' => fn ($r) => e($r['owner_name'] ?? 'Unassigned'),
        ];
    }

    protected function exportHeaders(): array
    {
        return ['id' => 'ID', 'name' => 'Name', 'type' => 'Type', 'email' => 'Email', 'phone' => 'Phone', 'category' => 'Category', 'status' => 'Status',
            'lifetime_value' => 'Lifetime value', 'customer_since' => 'Customer since', 'company_name' => 'Company', 'owner_name' => 'Owner', 'created_at' => 'Created (UTC)'];
    }

    protected function displayName(array $r): string
    {
        return (string) ($r['name'] ?? 'Customer');
    }

    protected function subtitle(array $r): string
    {
        return ucfirst((string) ($r['type'] ?? '')) . ' customer' . (!empty($r['category']) ? ' · ' . $r['category'] : '');
    }

    protected function related(array $r): string
    {
        $org = Tenant::id();
        $scope = '';
        $params = [$org, $r['id'], $r['contact_id'], $r['contact_id']];
        if ($ids = \App\Core\Auth::visibleUserIds()) {
            // only deals the viewer may see under their data scope
            $scope = ' AND d.owner_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = [...$params, ...$ids];
        }
        $deals = DB::select(
            'SELECT d.id, d.title, d.value, d.status, s.name AS stage FROM deals d JOIN pipeline_stages s ON s.id = d.stage_id
             WHERE d.organization_id = ? AND d.deleted_at IS NULL AND (d.customer_id = ? OR (? IS NOT NULL AND d.contact_id = ?))' . $scope . ' ORDER BY d.created_at DESC LIMIT 30',
            $params
        );
        $won = array_sum(array_map(fn ($d) => $d['status'] === 'won' ? (float) $d['value'] : 0, $deals));
        $messages = DB::select(
            "SELECT channel, recipient, subject, status, error, created_at FROM message_logs WHERE organization_id = ?
             AND ((related_type = 'customer' AND related_id = ?) OR (related_type = 'contact' AND related_id = ?)) ORDER BY id DESC LIMIT 30",
            [$org, $r['id'], $r['contact_id'] ?? 0]
        );
        return \App\Core\View::partial('org/entity/_related', [
            'deals' => $deals, 'messages' => $messages,
            'stats' => ['Lifetime value' => money($r['lifetime_value']), 'Won deal value' => money($won), 'Deals' => count($deals)],
            'leadLink' => $r['lead_id'] ? '/leads/' . $r['lead_id'] : null,
            'contactLink' => $r['contact_id'] ? '/contacts/' . $r['contact_id'] : null,
        ]);
    }
}
