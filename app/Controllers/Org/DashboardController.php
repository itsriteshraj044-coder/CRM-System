<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\DashboardWidgets;

final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('dashboard.view');
        $days = in_array($request->int('days', 30), [7, 30, 90], true) ? $request->int('days', 30) : 30;
        $range = DashboardWidgets::range($days);
        $selected = DashboardWidgets::selected();
        $widgets = [];
        foreach ($selected as $key) {
            $widgets[$key] = DashboardWidgets::data($key, $range);
        }
        return $this->view('org/dashboard/index', [
            'title' => 'Dashboard', 'days' => $days, 'widgets' => $widgets, 'selected' => $selected,
            'available' => DashboardWidgets::available(),
        ]);
    }

    public function saveWidgets(Request $request): Response
    {
        Auth::authorize('dashboard.view');
        $avail = DashboardWidgets::available();
        $keys = array_values(array_unique(array_filter((array) $request->input('widgets', []), fn ($k) => is_string($k) && isset($avail[$k]))));
        $user = Auth::user();
        $prefs = $user['preferences'] ? (json_decode((string) $user['preferences'], true) ?: []) : [];
        if ($request->bool('reset')) {
            unset($prefs['widgets']);
            $msg = 'Dashboard reset to the organization default.';
        } else {
            $prefs['widgets'] = $keys;
            $msg = 'Dashboard layout saved.';
            if ($request->bool('org_default') && Auth::isOrgAdmin()) {
                Settings::setOrg('dashboard.widgets', $keys);
                unset($prefs['widgets']);
                Audit::log('settings.dashboard_widgets', 'organization', Tenant::id(), 'Updated organization default dashboard');
                $msg = 'Saved as the organization default dashboard.';
            }
        }
        DB::update('users', ['preferences' => $prefs ?: null], ['id' => $user['id'], 'organization_id' => Tenant::id()]);
        return $this->done($request, $msg, '/dashboard');
    }

    public function search(Request $request): Response
    {
        $q = mb_substr($request->str('q'), 0, 100);
        $groups = ['Leads' => [], 'Contacts' => [], 'Companies' => [], 'Deals' => [], 'Customers' => []];
        if (mb_strlen($q) < 2) {
            return $this->json(['groups' => $groups]);
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $org = Tenant::id();
        $scope = function (string $col): array {
            $ids = Auth::visibleUserIds();
            return $ids ? [' AND ' . $col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids] : ['', []];
        };
        if (Modules::enabled('leads') && Auth::can('leads.view')) {
            [$s, $p] = $scope('owner_id');
            foreach (DB::select("SELECT id, full_name, email, phone, company_name FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND (full_name LIKE ? OR email LIKE ? OR phone LIKE ? OR company_name LIKE ?)$s ORDER BY id DESC LIMIT 5", [$org, $like, $like, $like, $like, ...$p]) as $r) {
                $groups['Leads'][] = ['title' => $r['full_name'], 'sub' => implode(' · ', array_filter([$r['email'], $r['phone'], $r['company_name']])), 'url' => url('/leads/' . $r['id'])];
            }
        }
        if (Modules::enabled('contacts') && Auth::can('contacts.view')) {
            [$s, $p] = $scope('owner_id');
            foreach (DB::select("SELECT id, first_name, last_name, email, phone FROM contacts WHERE organization_id = ? AND deleted_at IS NULL AND (CONCAT_WS(' ', first_name, last_name) LIKE ? OR email LIKE ? OR phone LIKE ?)$s ORDER BY id DESC LIMIT 5", [$org, $like, $like, $like, ...$p]) as $r) {
                $groups['Contacts'][] = ['title' => trim($r['first_name'] . ' ' . $r['last_name']), 'sub' => implode(' · ', array_filter([$r['email'], $r['phone']])), 'url' => url('/contacts/' . $r['id'])];
            }
        }
        if (Modules::enabled('companies') && Auth::can('companies.view')) {
            [$s, $p] = $scope('owner_id');
            foreach (DB::select("SELECT id, name, email, phone FROM companies WHERE organization_id = ? AND deleted_at IS NULL AND (name LIKE ? OR email LIKE ? OR phone LIKE ?)$s ORDER BY id DESC LIMIT 5", [$org, $like, $like, $like, ...$p]) as $r) {
                $groups['Companies'][] = ['title' => $r['name'], 'sub' => implode(' · ', array_filter([$r['email'], $r['phone']])), 'url' => url('/companies/' . $r['id'])];
            }
        }
        if (Modules::enabled('deals') && Auth::can('deals.view')) {
            [$s, $p] = $scope('owner_id');
            foreach (DB::select("SELECT id, title, value, currency, status FROM deals WHERE organization_id = ? AND deleted_at IS NULL AND title LIKE ?$s ORDER BY id DESC LIMIT 5", [$org, $like, ...$p]) as $r) {
                $groups['Deals'][] = ['title' => $r['title'], 'sub' => money($r['value'], $r['currency']) . ' · ' . ucfirst($r['status']), 'url' => url('/deals/' . $r['id'])];
            }
        }
        if (Modules::enabled('customers') && Auth::can('customers.view')) {
            [$s, $p] = $scope('owner_id');
            foreach (DB::select("SELECT id, name, email, phone FROM customers WHERE organization_id = ? AND deleted_at IS NULL AND (name LIKE ? OR email LIKE ? OR phone LIKE ?)$s ORDER BY id DESC LIMIT 5", [$org, $like, $like, $like, ...$p]) as $r) {
                $groups['Customers'][] = ['title' => $r['name'], 'sub' => implode(' · ', array_filter([$r['email'], $r['phone']])), 'url' => url('/customers/' . $r['id'])];
            }
        }
        return $this->json(['groups' => $groups]);
    }

    public function suspended(Request $request): Response
    {
        $org = Tenant::org();
        if (!in_array($org['status'], ['suspended', 'cancelled'], true)) {
            return Response::redirect('/dashboard');
        }
        return Response::html(\App\Core\View::render('org/dashboard/suspended', ['title' => 'Account suspended', 'org' => $org, 'isAdmin' => Auth::isOrgAdmin()], 'layouts/auth'));
    }
}
