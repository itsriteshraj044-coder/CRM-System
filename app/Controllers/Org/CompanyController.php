<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Core\DB;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Tenant;
use App\Models\Company;

final class CompanyController extends EntityController
{
    protected string $module = 'companies';
    protected string $type = 'company';
    protected string $modelClass = Company::class;
    protected string $singular = 'Company';
    protected string $plural = 'Companies';
    protected string $icon = 'building-2';

    protected function fields(): array
    {
        $owners = array_column($this->ownerOptions(), 'name', 'id');
        return [
            'name' => ['label' => 'Company name', 'type' => 'text', 'rules' => 'required|max:190'],
            'industry' => ['label' => 'Industry', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'website' => ['label' => 'Website', 'type' => 'url', 'rules' => 'nullable|url|max:255'],
            'email' => ['label' => 'Email', 'type' => 'email', 'rules' => 'nullable|email|max:190'],
            'phone' => ['label' => 'Phone', 'type' => 'tel', 'rules' => 'nullable|phone'],
            'employees' => ['label' => 'Employees', 'type' => 'number', 'rules' => 'nullable|integer'],
            'annual_revenue' => ['label' => 'Annual revenue', 'type' => 'number', 'rules' => 'nullable|numeric'],
            'owner_id' => ['label' => 'Owner', 'type' => 'select', 'options' => $owners, 'ref' => 'users', 'rules' => 'nullable|integer'],
            'address' => ['label' => 'Address', 'type' => 'text', 'rules' => 'nullable|max:500', 'span' => 2],
            'city' => ['label' => 'City', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'state' => ['label' => 'State / region', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'country' => ['label' => 'Country', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'postal_code' => ['label' => 'Postal code', 'type' => 'text', 'rules' => 'nullable|max:20'],
        ];
    }

    protected function listQuery(): QueryBuilder
    {
        return Company::query('r')
            ->select('r.*', 'u.name AS owner_name', '(SELECT COUNT(*) FROM contacts c WHERE c.company_id = r.id AND c.deleted_at IS NULL) AS contacts_count')
            ->join('LEFT JOIN users u ON u.id = r.owner_id');
    }

    protected function searchCols(): array
    {
        return ['r.name', 'r.email', 'r.phone', 'r.website', 'r.industry', 'r.city'];
    }

    protected function sortable(): array
    {
        return ['name' => 'r.name', 'created' => 'r.created_at', 'revenue' => 'r.annual_revenue'];
    }

    protected function filterDefs(): array
    {
        $ind = DB::column('SELECT DISTINCT industry FROM companies WHERE organization_id = ? AND industry IS NOT NULL AND industry <> "" AND deleted_at IS NULL ORDER BY industry LIMIT 100', [Tenant::id()]);
        return ['industry' => ['All industries', array_combine($ind, $ind) ?: []]];
    }

    protected function applyFilters(QueryBuilder $q, Request $request): void
    {
        if ($request->str('industry') !== '') {
            $q->where('r.industry', $request->str('industry'));
        }
    }

    protected function columns(): array
    {
        return [
            'Company' => fn ($r) => '<div class="cell-main"><span class="avatar sm" style="border-radius:8px">' . e(initials($r['name'])) . '</span><div><a href="' . e(url('/companies/' . $r['id'])) . '">' . e($r['name']) . '</a><div class="sub">' . e($r['website'] ?? '') . '</div></div></div>',
            'Industry' => fn ($r) => e($r['industry'] ?: '—'),
            'Location' => fn ($r) => e(trim(($r['city'] ?? '') . ', ' . ($r['country'] ?? ''), ', ') ?: '—'),
            'Contacts' => fn ($r) => (int) $r['contacts_count'],
            'Revenue' => fn ($r) => $r['annual_revenue'] !== null ? e(money($r['annual_revenue'])) : '—',
            'Owner' => fn ($r) => e($r['owner_name'] ?? 'Unassigned'),
        ];
    }

    protected function exportHeaders(): array
    {
        return ['id' => 'ID', 'name' => 'Name', 'industry' => 'Industry', 'website' => 'Website', 'email' => 'Email', 'phone' => 'Phone',
            'city' => 'City', 'state' => 'State', 'country' => 'Country', 'employees' => 'Employees', 'annual_revenue' => 'Annual revenue',
            'contacts_count' => 'Contacts', 'owner_name' => 'Owner', 'created_at' => 'Created (UTC)'];
    }

    protected function displayName(array $r): string
    {
        return (string) ($r['name'] ?? 'Company');
    }

    protected function subtitle(array $r): string
    {
        return trim(($r['industry'] ?? '') . (!empty($r['city']) ? ' · ' . $r['city'] : ''), ' ·');
    }

    protected function related(array $r): string
    {
        $org = Tenant::id();
        [$cs, $cp] = self::ownerScope('owner_id');
        [$ds, $dp] = self::ownerScope('d.owner_id');
        return \App\Core\View::partial('org/entity/_related', [
            'contacts' => DB::select('SELECT id, first_name, last_name, email, job_title FROM contacts WHERE organization_id = ? AND company_id = ? AND deleted_at IS NULL' . $cs . ' ORDER BY first_name LIMIT 50', [$org, $r['id'], ...$cp]),
            'deals' => DB::select('SELECT d.id, d.title, d.value, d.status, s.name AS stage FROM deals d JOIN pipeline_stages s ON s.id = d.stage_id WHERE d.organization_id = ? AND d.company_id = ? AND d.deleted_at IS NULL' . $ds . ' ORDER BY d.created_at DESC LIMIT 20', [$org, $r['id'], ...$dp]),
            'addContactUrl' => can('contacts.create') ? '/contacts/create?company_id=' . $r['id'] : null,
        ]);
    }
}
