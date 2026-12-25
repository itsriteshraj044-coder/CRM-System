<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Core\DB;
use App\Core\QueryBuilder;
use App\Core\Request;
use App\Core\Tenant;
use App\Models\Contact;
use App\Services\Automation\Automation;

final class ContactController extends EntityController
{
    protected string $module = 'contacts';
    protected string $type = 'contact';
    protected string $modelClass = Contact::class;
    protected string $singular = 'Contact';
    protected string $plural = 'Contacts';
    protected string $icon = 'contact';

    protected function fields(): array
    {
        $companies = can('companies.view') ? \App\Models\Company::options('name') : [];
        $sources = \App\Models\LeadSource::options('name', 'sort_order');
        $owners = array_column($this->ownerOptions(), 'name', 'id');
        return [
            'first_name' => ['label' => 'First name', 'type' => 'text', 'rules' => 'required|max:120'],
            'last_name' => ['label' => 'Last name', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'email' => ['label' => 'Email', 'type' => 'email', 'rules' => 'nullable|email|max:190'],
            'phone' => ['label' => 'Phone', 'type' => 'tel', 'rules' => 'nullable|phone'],
            'mobile' => ['label' => 'Mobile / WhatsApp', 'type' => 'tel', 'rules' => 'nullable|phone'],
            'job_title' => ['label' => 'Job title', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'company_id' => ['label' => 'Company', 'type' => 'select', 'options' => $companies, 'ref' => 'companies', 'rules' => 'nullable|integer'],
            'category' => ['label' => 'Category', 'type' => 'text', 'rules' => 'nullable|max:80', 'help' => 'e.g. Decision maker, Partner, Vendor'],
            'source_id' => ['label' => 'Source', 'type' => 'select', 'options' => $sources, 'ref' => 'lead_sources', 'rules' => 'nullable|integer'],
            'owner_id' => ['label' => 'Owner', 'type' => 'select', 'options' => $owners, 'ref' => 'users', 'rules' => 'nullable|integer'],
            'address' => ['label' => 'Address', 'type' => 'text', 'rules' => 'nullable|max:500', 'span' => 2],
            'city' => ['label' => 'City', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'state' => ['label' => 'State / region', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'country' => ['label' => 'Country', 'type' => 'text', 'rules' => 'nullable|max:120'],
            'postal_code' => ['label' => 'Postal code', 'type' => 'text', 'rules' => 'nullable|max:20'],
            'consent_marketing' => ['label' => 'Consented to marketing communication', 'type' => 'checkbox', 'rules' => 'nullable|boolean', 'span' => 2],
        ];
    }

    protected function validated(Request $request, array $existing = []): array
    {
        $data = parent::validated($request, $existing);
        if (!empty($data['consent_marketing']) && empty($existing['consent_marketing'])) {
            $data['consent_at'] = DB::now();
        } elseif (empty($data['consent_marketing'])) {
            $data['consent_at'] = null;
        }
        return $data;
    }

    protected function listQuery(): QueryBuilder
    {
        return Contact::query('r')
            ->select('r.*', 'u.name AS owner_name', 'co.name AS company_name')
            ->join('LEFT JOIN users u ON u.id = r.owner_id')
            ->join('LEFT JOIN companies co ON co.id = r.company_id AND co.deleted_at IS NULL');
    }

    protected function searchCols(): array
    {
        return ['r.first_name', 'r.last_name', 'r.email', 'r.phone', 'r.mobile', 'co.name'];
    }

    protected function sortable(): array
    {
        return ['name' => 'r.first_name', 'company' => 'co.name', 'created' => 'r.created_at', 'updated' => 'r.updated_at'];
    }

    protected function filterDefs(): array
    {
        $cats = DB::column('SELECT DISTINCT category FROM contacts WHERE organization_id = ? AND category IS NOT NULL AND category <> "" AND deleted_at IS NULL ORDER BY category LIMIT 100', [Tenant::id()]);
        $f = ['category' => ['All categories', array_combine($cats, $cats) ?: []]];
        if (can('companies.view')) {
            $f['company_id'] = ['All companies', \App\Models\Company::options('name')];
        }
        return $f;
    }

    protected function applyFilters(QueryBuilder $q, Request $request): void
    {
        if ($request->str('category') !== '') {
            $q->where('r.category', $request->str('category'));
        }
        if ($request->int('company_id')) {
            $q->where('r.company_id', $request->int('company_id'));
        }
    }

    protected function columns(): array
    {
        return [
            'Name' => fn ($r) => '<div class="cell-main"><span class="avatar sm">' . e(initials($r['first_name'] . ' ' . $r['last_name'])) . '</span><div><a href="' . e(url('/contacts/' . $r['id'])) . '">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</a><div class="sub">' . e($r['job_title'] ?? '') . '</div></div></div>',
            'Company' => fn ($r) => $r['company_id'] ? '<a href="' . e(url('/companies/' . $r['company_id'])) . '">' . e($r['company_name']) . '</a>' : '<span class="subtle">—</span>',
            'Email' => fn ($r) => $r['email'] ? '<a href="mailto:' . e($r['email']) . '">' . e($r['email']) . '</a>' : '—',
            'Phone' => fn ($r) => e($r['phone'] ?: ($r['mobile'] ?: '—')),
            'Category' => fn ($r) => $r['category'] ? '<span class="pill">' . e($r['category']) . '</span>' : '—',
            'Owner' => fn ($r) => e($r['owner_name'] ?? 'Unassigned'),
            'Created' => fn ($r) => '<span class="small muted">' . e(fmt_date($r['created_at'])) . '</span>',
        ];
    }

    protected function exportHeaders(): array
    {
        return ['id' => 'ID', 'first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone', 'mobile' => 'Mobile',
            'job_title' => 'Job title', 'company_name' => 'Company', 'category' => 'Category', 'city' => 'City', 'state' => 'State', 'country' => 'Country',
            'owner_name' => 'Owner', 'consent_marketing' => 'Marketing consent', 'created_at' => 'Created (UTC)'];
    }

    protected function displayName(array $r): string
    {
        return trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: 'Contact';
    }

    protected function subtitle(array $r): string
    {
        $company = $r['company_id'] ? DB::value('SELECT name FROM companies WHERE id = ? AND organization_id = ?', [$r['company_id'], Tenant::id()]) : null;
        return trim(($r['job_title'] ?? '') . ($company ? ' · ' . $company : ''), ' ·');
    }

    protected function afterCreate(int $id, array $data): void
    {
        Automation::fire('contact.created', 'contact', $id);
    }

    protected function related(array $r): string
    {
        [$ds, $dp] = self::ownerScope('d.owner_id');
        [$ls, $lp] = self::ownerScope('owner_id', can('leads.assign'));
        $deals = DB::select('SELECT d.id, d.title, d.value, d.status, s.name AS stage FROM deals d JOIN pipeline_stages s ON s.id = d.stage_id WHERE d.organization_id = ? AND d.contact_id = ? AND d.deleted_at IS NULL' . $ds . ' ORDER BY d.created_at DESC LIMIT 20', [Tenant::id(), $r['id'], ...$dp]);
        $leads = DB::select('SELECT id, full_name, created_at FROM leads WHERE organization_id = ? AND contact_id = ? AND deleted_at IS NULL' . $ls . ' LIMIT 10', [Tenant::id(), $r['id'], ...$lp]);
        return \App\Core\View::partial('org/entity/_related', ['deals' => $deals, 'leads' => $leads]);
    }
}
