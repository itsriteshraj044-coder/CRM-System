<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\DashboardWidgets;
use App\Services\Navigation;
use App\Services\OrgProvisioner;
use App\Services\Templates\TemplateApplier;
use App\Services\Uploads;

/** Super admin management of client organizations (tenants). */
final class OrganizationController extends AdminController
{
    public const TIMEZONES_COMMON = ['UTC', 'Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Asia/Riyadh', 'Asia/Tokyo', 'Europe/London', 'Europe/Berlin', 'Europe/Paris', 'America/New_York', 'America/Chicago', 'America/Los_Angeles', 'America/Sao_Paulo', 'Australia/Sydney', 'Africa/Lagos', 'Africa/Johannesburg'];
    public const DATE_FORMATS = ['M d, Y', 'd/m/Y', 'm/d/Y', 'Y-m-d', 'd M Y'];
    public const CURRENCIES = ['USD', 'EUR', 'GBP', 'INR', 'AED', 'AUD', 'CAD', 'SGD', 'JPY', 'SAR', 'ZAR', 'NGN', 'BRL'];

    private function find(int $id): array
    {
        $org = DB::first('SELECT o.*, p.name AS plan_name, t.name AS template_name FROM organizations o LEFT JOIN plans p ON p.id = o.plan_id LEFT JOIN industry_templates t ON t.id = o.industry_template_id WHERE o.id = ? AND o.deleted_at IS NULL', [$id]);
        if (!$org) {
            throw new HttpException(404, 'Organization not found.');
        }
        return $org;
    }

    public function index(Request $request): Response
    {
        $q = DB::table('organizations', 'o')
            ->select('o.*', 'p.name AS plan_name', 't.name AS template_name',
                '(SELECT COUNT(*) FROM users u WHERE u.organization_id = o.id AND u.deleted_at IS NULL) AS users_count',
                '(SELECT COUNT(*) FROM leads l WHERE l.organization_id = o.id AND l.deleted_at IS NULL) AS leads_count',
                '(SELECT COUNT(*) FROM meta_pages mp WHERE mp.organization_id = o.id AND mp.is_selected = 1) AS pages_count')
            ->join('LEFT JOIN plans p ON p.id = o.plan_id')
            ->join('LEFT JOIN industry_templates t ON t.id = o.industry_template_id')
            ->whereNull('o.deleted_at')
            ->search(['o.name', 'o.slug', 'o.email'], $request->str('q'));
        if (in_array($request->str('status'), ['trial', 'active', 'suspended', 'cancelled'], true)) {
            $q->where('o.status', $request->str('status'));
        }
        if ($request->int('plan')) {
            $q->where('o.plan_id', $request->int('plan'));
        }
        if ($request->int('template')) {
            $q->where('o.industry_template_id', $request->int('template'));
        }
        $sort = in_array($request->str('sort'), ['name', 'created_at'], true) ? $request->str('sort') : 'created_at';
        $q->orderBy('o.' . $sort, $sort === 'name' ? 'ASC' : 'DESC');
        $p = $q->paginate($request->int('page', 1), 20);
        return $this->view('admin/organizations/index', [
            'title' => 'Organizations', 'p' => $p,
            'plans' => DB::select('SELECT id, name FROM plans ORDER BY sort_order'),
            'templates' => DB::select('SELECT id, name FROM industry_templates ORDER BY name'),
            'filters' => $request->only(['q', 'status', 'plan', 'template', 'sort']),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('admin/organizations/create', [
            'title' => 'New organization',
            'plans' => DB::select('SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order'),
            'templates' => DB::select('SELECT id, name, description, icon FROM industry_templates WHERE is_active = 1 ORDER BY name'),
        ]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, [
            'name' => 'required|max:190', 'slug' => 'nullable|slug|max:120', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|max:40',
            'country' => 'nullable|max:80', 'timezone' => 'required|max:64', 'currency' => 'required|in:' . implode(',', self::CURRENCIES),
            'plan_id' => 'nullable|integer', 'billing_cycle' => 'required|in:monthly,yearly', 'industry_template_id' => 'nullable|integer',
            'admin_name' => 'required|max:120', 'admin_email' => 'required|email|max:190', 'admin_password' => 'required|password',
        ], ['admin_password' => 'Admin password', 'admin_email' => 'Admin email']);
        if (!in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Choose a valid timezone.'], $request->all());
        }
        if (DB::value('SELECT id FROM users WHERE email = ?', [$data['admin_email']])) {
            throw new ValidationException(['admin_email' => 'A user with this email already exists.'], $request->all());
        }
        if (!empty($data['slug']) && DB::value('SELECT id FROM organizations WHERE slug = ?', [$data['slug']])) {
            throw new ValidationException(['slug' => 'This slug is already taken.'], $request->all());
        }
        if (!empty($data['plan_id']) && !DB::value('SELECT id FROM plans WHERE id = ?', [$data['plan_id']])) {
            throw new ValidationException(['plan_id' => 'Invalid plan.'], $request->all());
        }
        if (!empty($data['industry_template_id']) && !DB::value('SELECT id FROM industry_templates WHERE id = ?', [$data['industry_template_id']])) {
            throw new ValidationException(['industry_template_id' => 'Invalid template.'], $request->all());
        }
        $res = OrgProvisioner::create($data);
        Audit::log('organization.created', 'organization', $res['organization_id'], 'Created organization ' . $data['name'], [], $res['organization_id']);
        if ($request->bool('send_welcome')) {
            \App\Services\Comm\Mailer::send($data['admin_email'], 'Your CRM workspace is ready', '<p>Hi ' . e($data['admin_name']) . ',</p><p>Your workspace <strong>' . e($data['name']) . '</strong> has been created.</p><p>Sign in at <a href="' . e(url('/login')) . '">' . e(url('/login')) . '</a> with this email address. Your administrator will share your initial password separately.</p>', ['organization_id' => $res['organization_id']]);
        }
        return $this->redirect('/admin/organizations/' . $res['organization_id'], 'Organization created with its own CRM workspace.');
    }

    /** One click: a new organization filled with realistic sample data, for demos and sales calls. */
    public function createDemo(Request $request): Response
    {
        @set_time_limit(120);
        $industry = (string) $request->input('industry', 'real-estate');
        $industry = isset(\App\Services\DemoData::PROFILES[$industry]) ? $industry : 'real-estate';
        $res = \App\Services\DemoData::createWorkspace(null, $industry);
        $n = $res['counts'];
        Audit::log('organization.demo_created', 'organization', $res['organization_id'], 'Created demo workspace', [], $res['organization_id']);
        return $this->redirect('/admin/organizations/' . $res['organization_id'], sprintf(
            'Demo workspace created: %d leads, %d deals, %d contacts, %d tasks. Sign in as %s with password %s (also works for the demo team) or use "Sign in as".',
            $n['leads'], $n['deals'], $n['contacts'], $n['tasks'], $res['admin_email'], $res['password']
        ));
    }

    public function show(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $stats = [
            'users' => (int) DB::value('SELECT COUNT(*) FROM users WHERE organization_id = ? AND deleted_at IS NULL', [$id]),
            'leads' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND deleted_at IS NULL', [$id]),
            'leads_30d' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND created_at >= ?', [$id, gmdate('Y-m-d H:i:s', time() - 30 * 86400)]),
            'converted' => (int) DB::value('SELECT COUNT(*) FROM leads l JOIN lead_statuses s ON s.id = l.status_id WHERE l.organization_id = ? AND l.deleted_at IS NULL AND s.is_won = 1', [$id]),
            'deals_open' => (float) DB::value("SELECT COALESCE(SUM(value),0) FROM deals WHERE organization_id = ? AND deleted_at IS NULL AND status = 'open'", [$id]),
            'meta_pages' => (int) DB::value('SELECT COUNT(*) FROM meta_pages WHERE organization_id = ? AND is_selected = 1', [$id]),
            'meta_leads' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_lead_id IS NOT NULL AND deleted_at IS NULL', [$id]),
        ];
        $stats['conversion'] = $stats['leads'] ? round($stats['converted'] / $stats['leads'] * 100, 1) : 0;
        $bySource = DB::select('SELECT COALESCE(s.name, "Unknown") name, COALESCE(s.color, "#64748b") color, COUNT(*) c FROM leads l LEFT JOIN lead_sources s ON s.id = l.source_id WHERE l.organization_id = ? AND l.deleted_at IS NULL GROUP BY s.id, s.name, s.color ORDER BY c DESC LIMIT 8', [$id]);
        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $days[gmdate('Y-m-d', time() - $i * 86400)] = 0;
        }
        foreach (DB::select('SELECT DATE(created_at) d, COUNT(*) c FROM leads WHERE organization_id = ? AND deleted_at IS NULL AND created_at >= ? GROUP BY DATE(created_at)', [$id, gmdate('Y-m-d 00:00:00', time() - 29 * 86400)]) as $r) {
            if (isset($days[$r['d']])) {
                $days[$r['d']] = (int) $r['c'];
            }
        }
        $users = DB::select('SELECT u.id, u.name, u.email, u.status, u.is_owner, u.last_login_at, r.name AS role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND u.deleted_at IS NULL ORDER BY u.is_owner DESC, u.name LIMIT 50', [$id]);
        $overrides = [];
        foreach (DB::select('SELECT module, is_enabled FROM organization_modules WHERE organization_id = ?', [$id]) as $r) {
            $overrides[$r['module']] = (int) $r['is_enabled'];
        }
        $limitOverrides = [];
        foreach (array_keys(PlanLimits::LABELS) as $k) {
            $limitOverrides[$k] = Settings::org("limits.$k", null, $id);
        }
        $subscription = DB::first('SELECT s.*, p.name AS plan_name FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id WHERE s.organization_id = ? ORDER BY s.id DESC LIMIT 1', [$id]);
        $invoices = DB::select('SELECT * FROM invoices WHERE organization_id = ? ORDER BY id DESC LIMIT 10', [$id]);
        $audit = DB::select('SELECT * FROM audit_logs WHERE organization_id = ? ORDER BY id DESC LIMIT 15', [$id]);
        $owner = DB::first('SELECT id, name, email FROM users WHERE id = ?', [$org['owner_user_id']]);

        return $this->view('admin/organizations/show', [
            'title' => $org['name'], 'org' => $org, 'stats' => $stats, 'bySource' => $bySource, 'days' => $days, 'users' => $users,
            'features' => Config::get('modules.features'), 'overrides' => $overrides, 'enabled' => Modules::enabledFor($id),
            'usage' => PlanLimits::summary($id), 'limitOverrides' => $limitOverrides, 'subscription' => $subscription, 'invoices' => $invoices,
            'audit' => $audit, 'owner' => $owner,
            'plans' => DB::select('SELECT id, name, price_monthly, price_yearly, currency FROM plans ORDER BY sort_order'),
            'templates' => DB::select('SELECT id, name FROM industry_templates WHERE is_active = 1 ORDER BY name'),
            'navItems' => Navigation::orgItems(),
            'menuHidden' => (array) Settings::org('menu.hidden', [], $id), 'menuLabels' => (array) Settings::org('menu.labels', [], $id),
            'menuOrder' => (array) Settings::org('menu.order', [], $id),
            'widgets' => DashboardWidgets::WIDGETS, 'activeWidgets' => (array) Settings::org('dashboard.widgets', DashboardWidgets::DEFAULT, $id),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        return $this->view('admin/organizations/edit', ['title' => 'Edit organization', 'org' => $this->find($id)]);
    }

    public function update(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $data = $this->validate($request, [
            'name' => 'required|max:190', 'slug' => 'required|slug|max:120', 'email' => 'nullable|email|max:190', 'phone' => 'nullable|max:40',
            'website' => 'nullable|url|max:255', 'address' => 'nullable|max:500', 'country' => 'nullable|max:80', 'timezone' => 'required|max:64',
            'currency' => 'required|in:' . implode(',', self::CURRENCIES), 'date_format' => 'required|max:20',
        ]);
        if (!in_array($data['date_format'], self::DATE_FORMATS, true)) {
            throw new ValidationException(['date_format' => 'Choose a valid date format.'], $request->all());
        }
        if (!in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Choose a valid timezone.'], $request->all());
        }
        if (DB::value('SELECT id FROM organizations WHERE slug = ? AND id <> ?', [$data['slug'], $id])) {
            throw new ValidationException(['slug' => 'This slug is already taken.'], $request->all());
        }
        $data['updated_at'] = DB::now();
        DB::update('organizations', $data, ['id' => $id]);
        Audit::log('organization.updated', 'organization', $id, 'Updated organization profile', Audit::diff($org, $data), $id);
        return $this->redirect('/admin/organizations/' . $id, 'Organization updated.');
    }

    public function setStatus(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $data = $this->validate($request, ['status' => 'required|in:active,trial,suspended,cancelled', 'reason' => 'nullable|max:255']);
        DB::update('organizations', [
            'status' => $data['status'], 'suspended_reason' => $data['status'] === 'suspended' ? ($data['reason'] ?: 'Suspended by platform administrator') : null,
            'updated_at' => DB::now(),
        ], ['id' => $id]);
        Audit::log('organization.status', 'organization', $id, "Status changed from {$org['status']} to {$data['status']}" . (!empty($data['reason']) ? ': ' . $data['reason'] : ''), [], $id);
        return $this->redirect('/admin/organizations/' . $id, 'Organization status set to ' . $data['status'] . '.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $org = $this->find($id);
        if ($request->str('confirm_slug') !== $org['slug']) {
            return $this->redirect('/admin/organizations/' . $id, 'Type the organization slug exactly to confirm deletion.', 'error');
        }
        DB::update('organizations', ['deleted_at' => DB::now(), 'status' => 'cancelled', 'updated_at' => DB::now()], ['id' => $id]);
        // Deactivate Meta pages so incoming webhooks are no longer routed to this tenant.
        DB::update('meta_pages', ['is_selected' => 0, 'status' => 'disconnected', 'updated_at' => DB::now()], ['organization_id' => $id]);
        Audit::log('organization.deleted', 'organization', $id, 'Deleted organization ' . $org['name'], [], $id);
        return $this->redirect('/admin/organizations', 'Organization deleted. Its users can no longer sign in.');
    }

    public function updateModules(Request $request, int $id): Response
    {
        $this->find($id);
        $posted = (array) $request->input('modules', []);
        $planDefault = $request->input('mode', []);
        $changes = [];
        foreach (Config::get('modules.features') as $key => [$label, $desc, $core]) {
            if ($core) {
                continue;
            }
            $mode = is_array($planDefault) ? ($planDefault[$key] ?? 'custom') : 'custom';
            if ($mode === 'plan') {
                DB::delete('organization_modules', ['organization_id' => $id, 'module' => $key]);
                continue;
            }
            $on = !empty($posted[$key]) ? 1 : 0;
            DB::upsert('organization_modules', ['organization_id' => $id, 'module' => $key, 'is_enabled' => $on], ['is_enabled']);
            $changes[$key] = $on;
        }
        Modules::flush();
        Audit::log('organization.modules', 'organization', $id, 'Updated enabled modules', $changes, $id);
        return $this->redirect('/admin/organizations/' . $id . '#modules', 'Modules updated.');
    }

    public function updateLimits(Request $request, int $id): Response
    {
        $this->find($id);
        $limits = (array) $request->input('limits', []);
        $changes = [];
        foreach (array_keys(PlanLimits::LABELS) as $k) {
            $v = trim((string) ($limits[$k] ?? ''));
            if ($v === '') {
                DB::delete('organization_settings', ['organization_id' => $id, 'key' => "limits.$k"]);
                continue;
            }
            if (!preg_match('/^-?\d+$/', $v)) {
                throw new ValidationException(["limits.$k" => ucfirst(PlanLimits::LABELS[$k]) . ' limit must be a whole number (-1 = unlimited).'], $request->all());
            }
            Settings::setOrg("limits.$k", (string) (int) $v, $id);
            $changes[$k] = (int) $v;
        }
        Audit::log('organization.limits', 'organization', $id, 'Updated plan limit overrides', $changes, $id);
        return $this->redirect('/admin/organizations/' . $id . '#limits', 'Limits updated.');
    }

    public function updateBranding(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $data = $this->validate($request, ['custom_crm_name' => 'nullable|max:120', 'primary_color' => 'nullable|color']);
        $update = ['custom_crm_name' => $data['custom_crm_name'] ?? null, 'primary_color' => $data['primary_color'] ?? null, 'updated_at' => DB::now()];
        $images = Uploads::BRANDING_IMAGES; // no SVG (script-capable) and no GIF
        if ($f = $request->file('logo')) {
            $up = Uploads::store($f, 'branding', $images, 2);
            Uploads::delete($org['logo_path']);
            $update['logo_path'] = $up['path'];
        } elseif ($request->bool('remove_logo')) {
            Uploads::delete($org['logo_path']);
            $update['logo_path'] = null;
        }
        if ($f = $request->file('favicon')) {
            $up = Uploads::store($f, 'branding', [...$images, 'ico'], 1);
            Uploads::delete($org['favicon_path']);
            $update['favicon_path'] = $up['path'];
        } elseif ($request->bool('remove_favicon')) {
            Uploads::delete($org['favicon_path']);
            $update['favicon_path'] = null;
        }
        DB::update('organizations', $update, ['id' => $id]);
        Audit::log('organization.branding', 'organization', $id, 'Updated branding', Audit::diff($org, $update), $id);
        return $this->redirect('/admin/organizations/' . $id . '#branding', 'Branding updated.');
    }

    public function updateMenu(Request $request, int $id): Response
    {
        $this->find($id);
        $items = Navigation::orgItems();
        $visible = (array) $request->input('visible', []);
        $labels = (array) $request->input('labels', []);
        $order = (array) $request->input('order', []);
        $hidden = [];
        $cleanLabels = [];
        foreach ($items as $key => $item) {
            if (empty($visible[$key]) && !in_array($key, ['dashboard', 'settings'], true)) {
                $hidden[] = $key;
            }
            $l = trim((string) ($labels[$key] ?? ''));
            if ($l !== '' && $l !== $item[0]) {
                $cleanLabels[$key] = mb_substr($l, 0, 40);
            }
        }
        uksort($items, fn ($a, $b) => ((int) ($order[$a] ?? 999)) <=> ((int) ($order[$b] ?? 999)));
        Settings::setOrg('menu.hidden', $hidden, $id);
        Settings::setOrg('menu.labels', $cleanLabels, $id);
        Settings::setOrg('menu.order', array_keys($items), $id);
        Audit::log('organization.menu', 'organization', $id, 'Customized sidebar menu', ['hidden' => $hidden, 'labels' => $cleanLabels], $id);
        return $this->redirect('/admin/organizations/' . $id . '#customize', 'Sidebar menu updated.');
    }

    public function updateWidgets(Request $request, int $id): Response
    {
        $this->find($id);
        $selected = array_values(array_intersect(array_keys((array) $request->input('widgets', [])), array_keys(DashboardWidgets::WIDGETS)));
        Settings::setOrg('dashboard.widgets', $selected, $id);
        Audit::log('organization.widgets', 'organization', $id, 'Updated dashboard widgets', ['widgets' => $selected], $id);
        return $this->redirect('/admin/organizations/' . $id . '#customize', 'Dashboard widgets updated.');
    }

    public function applyTemplate(Request $request, int $id): Response
    {
        $this->find($id);
        $tplId = $request->int('template_id');
        $tpl = DB::first('SELECT * FROM industry_templates WHERE id = ?', [$tplId]);
        if (!$tpl) {
            return $this->redirect('/admin/organizations/' . $id, 'Choose a template.', 'error');
        }
        $summary = TemplateApplier::apply($id, json_decode((string) $tpl['config'], true) ?: [], $tplId);
        Audit::log('organization.template', 'organization', $id, 'Applied industry template ' . $tpl['name'], $summary, $id);
        $parts = [];
        foreach ($summary as $k => $v) {
            if ($v) {
                $parts[] = "$v $k";
            }
        }
        return $this->redirect('/admin/organizations/' . $id, 'Template "' . $tpl['name'] . '" applied' . ($parts ? ' (added ' . implode(', ', $parts) . ').' : ' (nothing new to add).'));
    }

    public function updateSubscription(Request $request, int $id): Response
    {
        $this->find($id);
        $data = $this->validate($request, [
            'plan_id' => 'required|integer', 'billing_cycle' => 'required|in:monthly,yearly',
            'status' => 'required|in:trialing,active,past_due,expired,cancelled', 'current_period_end' => 'nullable|date', 'amount' => 'nullable|numeric',
        ]);
        $plan = DB::first('SELECT * FROM plans WHERE id = ?', [$data['plan_id']]);
        if (!$plan) {
            throw new ValidationException(['plan_id' => 'Invalid plan.'], $request->all());
        }
        $amount = $data['amount'] ?? null;
        $amount = $amount === null ? (float) ($data['billing_cycle'] === 'yearly' ? $plan['price_yearly'] : $plan['price_monthly']) : $amount;
        $end = !empty($data['current_period_end']) ? gmdate('Y-m-d 23:59:59', strtotime($data['current_period_end'])) : gmdate('Y-m-d H:i:s', strtotime($data['billing_cycle'] === 'yearly' ? '+1 year' : '+1 month'));
        $sub = DB::first('SELECT * FROM subscriptions WHERE organization_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        $row = [
            'plan_id' => $plan['id'], 'billing_cycle' => $data['billing_cycle'], 'status' => $data['status'], 'amount' => $amount,
            'currency' => $plan['currency'], 'current_period_end' => $end, 'updated_at' => DB::now(),
            'trial_ends_at' => $data['status'] === 'trialing' ? $end : null,
            'cancelled_at' => $data['status'] === 'cancelled' ? DB::now() : null,
        ];
        if ($sub && (int) $sub['plan_id'] === (int) $plan['id'] && $sub['billing_cycle'] === $data['billing_cycle']) {
            DB::update('subscriptions', $row, ['id' => $sub['id']]);
        } else {
            if ($sub && in_array($sub['status'], ['trialing', 'active', 'past_due'], true)) {
                DB::update('subscriptions', ['status' => 'cancelled', 'cancelled_at' => DB::now(), 'notes' => 'Replaced by plan change', 'updated_at' => DB::now()], ['id' => $sub['id']]);
            }
            DB::insert('subscriptions', $row + ['organization_id' => $id, 'current_period_start' => DB::now(), 'created_at' => DB::now()]);
        }
        $orgUpdate = ['plan_id' => $plan['id'], 'updated_at' => DB::now()];
        if ($data['status'] === 'trialing') {
            $orgUpdate += ['status' => 'trial', 'trial_ends_at' => $end];
        } elseif ($data['status'] === 'active') {
            $orgUpdate += ['status' => 'active', 'suspended_reason' => null];
        }
        DB::update('organizations', $orgUpdate, ['id' => $id]);
        Modules::flush();
        Audit::log('organization.subscription', 'organization', $id, "Subscription set to {$plan['name']} ({$data['billing_cycle']}, {$data['status']})", [], $id);
        return $this->redirect('/admin/organizations/' . $id . '#billing', 'Subscription updated.');
    }

    public function impersonate(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $admin = Auth::admin();
        $user = DB::first("SELECT * FROM users WHERE id = ? AND organization_id = ? AND deleted_at IS NULL AND status = 'active'", [$org['owner_user_id'], $id])
            ?? DB::first("SELECT u.* FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND u.deleted_at IS NULL AND u.status = 'active' ORDER BY u.is_owner DESC, r.is_admin DESC, u.id LIMIT 1", [$id]);
        if (!$user) {
            return $this->redirect('/admin/organizations/' . $id, 'This organization has no active user to sign in as.', 'error');
        }
        Audit::log('organization.impersonate', 'user', (int) $user['id'], 'Super admin ' . $admin['name'] . ' started a support session as ' . $user['email'], [], $id);
        Auth::login($user);
        // Auth::login() updates last_login_at; keep the owner's real value intact.
        DB::update('users', ['last_login_at' => $user['last_login_at']], ['id' => $user['id']]);
        Session::put('impersonator_admin_id', (int) $admin['id']);
        Session::put('impersonated_org_id', $id);
        return Response::redirect('/dashboard');
    }

    public function stopImpersonation(Request $request): Response
    {
        $adminId = (int) Session::get('impersonator_admin_id');
        $orgId = (int) Session::get('impersonated_org_id');
        if (!$adminId) {
            throw new HttpException(403, 'No active support session.');
        }
        $user = Auth::user();
        Tenant::set($orgId ?: null);
        Audit::log('organization.impersonate_end', 'user', $user ? (int) $user['id'] : null, 'Super admin support session ended', [], $orgId ?: null);
        Auth::logout();
        Session::forget('impersonator_admin_id');
        Session::forget('impersonated_org_id');
        $admin = DB::first("SELECT * FROM super_admins WHERE id = ? AND status = 'active'", [$adminId]);
        if (!$admin) {
            return Response::redirect('/admin/login');
        }
        if (!Auth::admin()) {
            Auth::loginAdmin($admin);
        }
        return Response::redirect($orgId ? '/admin/organizations/' . $orgId : '/admin');
    }

    public function resetAdminPassword(Request $request, int $id): Response
    {
        $org = $this->find($id);
        $user = DB::first('SELECT id, email FROM users WHERE id = ? AND organization_id = ?', [$org['owner_user_id'], $id]);
        if (!$user) {
            return $this->redirect('/admin/organizations/' . $id, 'Organization owner not found.', 'error');
        }
        $password = substr(Crypto::randomToken(12), 0, 12) . random_int(10, 99);
        DB::query('UPDATE users SET password = ?, auth_version = auth_version + 1, updated_at = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), DB::now(), $user['id']]);
        Audit::log('organization.reset_admin_password', 'user', (int) $user['id'], 'Reset owner password for ' . $user['email'], [], $id);
        return $this->redirect('/admin/organizations/' . $id, "Temporary password for {$user['email']}: $password — share it securely; it will not be shown again.", 'warning');
    }
}
