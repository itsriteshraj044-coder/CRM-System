<?php
use App\Core\DB;
use App\Core\Modules;
use App\Core\Session;

return [
    'dashboard renders for super admin' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $r = $c->get('/admin');
        Assert::status(200, $r);
        Assert::contains('Platform overview', $r->body);
        Assert::contains('Org A', $r->body);
    },
    'org user is forbidden from admin panel' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::redirectTo('/admin/login', $c->get('/admin/organizations'));
        Assert::redirectTo('/admin/login', $c->post('/admin/plans', ['name' => 'Hack', 'slug' => 'hack']));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM plans WHERE slug='hack'"));
    },
    'organization list, search and show pages render' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $r = $c->get('/admin/organizations', ['q' => 'Org A']);
        Assert::status(200, $r);
        Assert::contains('Org A', $r->body);
        Assert::notContains('Org B</a>', $r->body);
        $r = $c->get('/admin/organizations/' . $fx['orgA']);
        Assert::status(200, $r);
        Assert::contains('Plan usage', $r->body);
        Assert::contains('Sidebar menu', $r->body);
        Assert::status(200, $c->get('/admin/organizations/create'));
        Assert::status(200, $c->get('/admin/organizations/' . $fx['orgA'] . '/edit'));
        Assert::status(404, $c->get('/admin/organizations/99999'));
    },
    'create organization end-to-end and its admin can log in' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $tpl = (int) DB::value("SELECT id FROM industry_templates WHERE slug='education'");
        $plan = (int) DB::value("SELECT id FROM plans WHERE slug='growth'");
        $r = $c->post('/admin/organizations', [
            'name' => 'Gamma Institute', 'slug' => '', 'email' => 'hello@gamma.test', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'plan_id' => $plan, 'billing_cycle' => 'monthly', 'industry_template_id' => $tpl,
            'admin_name' => 'Gina Admin', 'admin_email' => 'gina@gamma.test', 'admin_password' => 'Welcome123',
        ]);
        $org = DB::first("SELECT * FROM organizations WHERE name='Gamma Institute'");
        Assert::true($org !== null, 'org created');
        Assert::redirectTo('/admin/organizations/' . $org['id'], $r);
        Assert::equals('trial', $org['status']);
        Assert::equals($tpl, (int) $org['industry_template_id']);
        Assert::equals(6, (int) DB::value('SELECT COUNT(*) FROM roles WHERE organization_id=?', [$org['id']]));
        Assert::true((int) DB::value('SELECT COUNT(*) FROM lead_statuses WHERE organization_id=?', [$org['id']]) >= 5, 'statuses');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM custom_fields WHERE organization_id=? AND field_key='course'", [$org['id']]) === 1, 'template fields');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM subscriptions WHERE organization_id=?', [$org['id']]));
        // duplicate admin email rejected
        $c->post('/admin/organizations', ['name' => 'Dup', 'timezone' => 'UTC', 'currency' => 'USD', 'billing_cycle' => 'monthly', 'admin_name' => 'X', 'admin_email' => 'gina@gamma.test', 'admin_password' => 'Welcome123']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM organizations WHERE name='Dup'"));
        // new admin can sign in
        $c->logout();
        $r = $c->post('/login', ['email' => 'gina@gamma.test', 'password' => 'Welcome123']);
        Assert::redirectTo('/dashboard', $r);
    },
    'update organization profile' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $org = DB::first('SELECT * FROM organizations WHERE id=?', [$fx['orgB']]);
        $r = $c->post('/admin/organizations/' . $fx['orgB'], [
            'name' => 'Org B Renamed', 'slug' => $org['slug'], 'email' => 'b@b.test', 'timezone' => 'Europe/London', 'currency' => 'GBP', 'date_format' => 'd/m/Y',
        ]);
        Assert::redirectTo('/admin/organizations/' . $fx['orgB'], $r);
        $org = DB::first('SELECT * FROM organizations WHERE id=?', [$fx['orgB']]);
        Assert::equals('Org B Renamed', $org['name']);
        Assert::equals('GBP', $org['currency']);
        Assert::equals('d/m/Y', $org['date_format']);
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action='organization.updated' AND organization_id=?", [$fx['orgB']]) === 1, 'audited');
        DB::update('organizations', ['name' => 'Org B'], ['id' => $fx['orgB']]);
    },
    'suspend blocks org users and activate restores' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $c->post('/admin/organizations/' . $fx['orgB'] . '/status', ['status' => 'suspended', 'reason' => 'Payment overdue']);
        Assert::equals('suspended', DB::value('SELECT status FROM organizations WHERE id=?', [$fx['orgB']]));
        $c->loginAs($fx['adminB']);
        Assert::redirectTo('/account-suspended', $c->get('/leads'));
        Assert::status(200, $c->get('/billing'));
        $c->loginAdmin($fx['admin_id']);
        $c->post('/admin/organizations/' . $fx['orgB'] . '/status', ['status' => 'active']);
        Assert::equals('active', DB::value('SELECT status FROM organizations WHERE id=?', [$fx['orgB']]));
    },
    'module toggle overrides plan' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::true(Modules::enabled('automation', $fx['orgB']), 'enabled by plan');
        $modules = [];
        foreach (array_keys(config('modules.features')) as $k) {
            if ($k !== 'automation') {
                $modules[$k] = 1;
            }
        }
        $mode = ['automation' => 'custom'];
        $c->post('/admin/organizations/' . $fx['orgB'] . '/modules', ['modules' => $modules, 'mode' => $mode]);
        Modules::flush();
        Assert::true(!Modules::enabled('automation', $fx['orgB']), 'automation disabled');
        Assert::true(Modules::enabled('deals', $fx['orgB']), 'deals still enabled');
        // reset to plan default
        $c->post('/admin/organizations/' . $fx['orgB'] . '/modules', ['modules' => [], 'mode' => array_fill_keys(array_keys(config('modules.features')), 'plan')]);
        Modules::flush();
        Assert::true(Modules::enabled('automation', $fx['orgB']), 're-enabled by plan default');
    },
    'limits override applies' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $c->post('/admin/organizations/' . $fx['orgB'] . '/limits', ['limits' => ['users' => '2', 'leads' => '-1', 'storage_mb' => '']]);
        Assert::equals(2, App\Services\Billing\PlanLimits::limit('users', $fx['orgB']));
        Assert::equals(null, App\Services\Billing\PlanLimits::limit('leads', $fx['orgB']));
        $c->post('/admin/organizations/' . $fx['orgB'] . '/limits', ['limits' => ['users' => 'abc']]);
        Assert::equals(2, App\Services\Billing\PlanLimits::limit('users', $fx['orgB']), 'invalid value ignored');
        $c->post('/admin/organizations/' . $fx['orgB'] . '/limits', ['limits' => []]);
        Assert::equals(30, App\Services\Billing\PlanLimits::limit('users', $fx['orgB']), 'back to business plan');
    },
    'branding, menu and widgets customization' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $widgetsOrig = DB::value("SELECT value FROM organization_settings WHERE organization_id = ? AND `key` = 'dashboard.widgets'", [$fx['orgA']]);
        $png = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $r = $c->request('POST', '/admin/organizations/' . $fx['orgA'] . '/branding', ['custom_crm_name' => 'Acme CRM', 'primary_color' => '#ff5500'], [], null,
            ['logo' => ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png)]]);
        Assert::true($r->isRedirect());
        $org = DB::first('SELECT * FROM organizations WHERE id=?', [$fx['orgA']]);
        Assert::equals('Acme CRM', $org['custom_crm_name']);
        Assert::equals('#ff5500', $org['primary_color']);
        Assert::true($org['logo_path'] && is_file(App\Services\Uploads::absolute($org['logo_path'])), 'logo stored');
        Assert::status(200, $c->get('/media/' . $org['logo_path']));
        DB::update('organizations', ['custom_crm_name' => null, 'primary_color' => null], ['id' => $fx['orgA']]);
        $c->post('/admin/organizations/' . $fx['orgA'] . '/menu', ['visible' => ['leads' => 1, 'contacts' => 1], 'labels' => ['leads' => 'Enquiries'], 'order' => ['leads' => 1, 'dashboard' => 2]]);
        Assert::equals(['leads' => 'Enquiries'], App\Core\Settings::org('menu.labels', [], $fx['orgA']));
        Assert::true(in_array('reports', App\Core\Settings::org('menu.hidden', [], $fx['orgA']), true), 'reports hidden');
        Assert::true(!in_array('dashboard', App\Core\Settings::org('menu.hidden', [], $fx['orgA']), true), 'dashboard never hidden');
        Assert::equals('leads', App\Core\Settings::org('menu.order', [], $fx['orgA'])[0]);
        $c->post('/admin/organizations/' . $fx['orgA'] . '/widgets', ['widgets' => ['kpi_total_leads' => 1, 'bogus' => 1]]);
        Assert::equals(['kpi_total_leads'], App\Core\Settings::org('dashboard.widgets', [], $fx['orgA']));
        // reset menu for other tests
        DB::query("DELETE FROM organization_settings WHERE organization_id = ? AND `key` IN ('menu.hidden','menu.labels','menu.order')", [$fx['orgA']]);
        if ($widgetsOrig !== null) {
            DB::update('organization_settings', ['value' => $widgetsOrig], ['organization_id' => $fx['orgA'], 'key' => 'dashboard.widgets']);
        } else {
            DB::delete('organization_settings', ['organization_id' => $fx['orgA'], 'key' => 'dashboard.widgets']);
        }
    },
    'apply template to organization' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $tpl = (int) DB::value("SELECT id FROM industry_templates WHERE slug='automobile'");
        $r = $c->post('/admin/organizations/' . $fx['orgB'] . '/template', ['template_id' => $tpl]);
        Assert::redirectTo('/admin/organizations/' . $fx['orgB'], $r);
        Assert::equals($tpl, (int) DB::value('SELECT industry_template_id FROM organizations WHERE id=?', [$fx['orgB']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM custom_fields WHERE organization_id=? AND field_key='fuel_type'", [$fx['orgB']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM pipelines WHERE organization_id=? AND name='Vehicle Sales'", [$fx['orgB']]));
    },
    'plans CRUD with in-use protection' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin/plans'));
        Assert::status(200, $c->get('/admin/plans/create'));
        $r = $c->post('/admin/plans', ['name' => 'Agency', 'slug' => 'agency', 'description' => 'For agencies', 'price_monthly' => '79', 'price_yearly' => '790',
            'currency' => 'USD', 'trial_days' => '7', 'max_users' => '15', 'max_leads' => '', 'is_active' => '1', 'is_public' => '1',
            'modules' => ['deals' => 1, 'meta_leads' => 1], 'features_text' => "Priority support\nOnboarding call"]);
        Assert::redirectTo('/admin/plans', $r);
        $p = DB::first("SELECT * FROM plans WHERE slug='agency'");
        Assert::equals(15, (int) $p['max_users']);
        Assert::equals(null, $p['max_leads']);
        $mods = json_decode($p['modules'], true);
        Assert::true(in_array('leads', $mods, true) && in_array('deals', $mods, true) && !in_array('automation', $mods, true), 'modules saved');
        Assert::status(200, $c->get('/admin/plans/' . $p['id'] . '/edit'));
        $c->post('/admin/plans/' . $p['id'], ['name' => 'Agency Pro', 'slug' => 'agency', 'price_monthly' => '89', 'price_yearly' => '890', 'currency' => 'USD', 'trial_days' => '7', 'is_active' => '1', 'is_public' => '0', 'modules' => []]);
        Assert::equals('Agency Pro', DB::value('SELECT name FROM plans WHERE id=?', [$p['id']]));
        // duplicate slug
        $c->post('/admin/plans', ['name' => 'X', 'slug' => 'agency', 'price_monthly' => '1', 'price_yearly' => '1', 'currency' => 'USD', 'trial_days' => '0']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM plans WHERE slug='agency'"));
        // in-use plan cannot be deleted
        $business = (int) DB::value("SELECT id FROM plans WHERE slug='business'");
        $c->post('/admin/plans/' . $business . '/delete');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM plans WHERE id=?', [$business]));
        $c->post('/admin/plans/' . $p['id'] . '/delete');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM plans WHERE id=?', [$p['id']]));
    },
    'template CRUD, validation, clone and delete' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin/templates'));
        Assert::status(200, $c->get('/admin/templates/create'));
        $cfg = ['statuses' => [['New', '#3b82f6', ['default' => true]], ['Won', '#10b981', ['won' => true]]], 'sources' => ['Website'],
            'pipelines' => [['name' => 'Solar Sales', 'stages' => [['Survey', 20], ['Installed', 100, 'won']]]],
            'custom_fields' => ['lead' => [['Roof Type', 'roof_type', 'select', ['Flat', 'Sloped']]]],
            'workflows' => [['name' => 'Solar notify', 'trigger' => 'lead.created', 'actions' => [['type' => 'notify_owner', 'title' => 'Hi']]]]];
        $r = $c->post('/admin/templates', ['name' => 'Solar CRM', 'slug' => 'solar', 'icon' => 'sun', 'is_active' => '1', 'config' => json_encode($cfg)]);
        Assert::redirectTo('/admin/templates', $r);
        $id = (int) DB::value("SELECT id FROM industry_templates WHERE slug='solar'");
        Assert::true($id > 0, 'created');
        // invalid structure rejected
        $bad = $cfg;
        $bad['pipelines'][0]['stages'][0][1] = 500;
        $bad['widgets'] = ['nope'];
        $c->post('/admin/templates/' . $id, ['name' => 'Solar CRM', 'slug' => 'solar', 'config' => json_encode($bad)]);
        Assert::equals(20, json_decode(DB::value('SELECT config FROM industry_templates WHERE id=?', [$id]), true)['pipelines'][0]['stages'][0][1]);
        $c->post('/admin/templates', ['name' => 'Broken', 'slug' => 'broken', 'config' => '{not json']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM industry_templates WHERE slug='broken'"));
        Assert::status(200, $c->get('/admin/templates/' . $id . '/edit'));
        // apply to org A
        $c->post('/admin/organizations/' . $fx['orgA'] . '/template', ['template_id' => $id]);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM custom_fields WHERE organization_id=? AND field_key='roof_type'", [$fx['orgA']]));
        // in use → cannot delete; clone can be deleted
        $c->post('/admin/templates/' . $id . '/delete');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM industry_templates WHERE id=?', [$id]));
        $c->post('/admin/templates/' . $id . '/clone');
        $clone = (int) DB::value("SELECT id FROM industry_templates WHERE slug='solar-copy'");
        Assert::true($clone > 0, 'cloned');
        $c->post('/admin/templates/' . $clone . '/delete');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM industry_templates WHERE id=?', [$clone]));
        // built-in cannot be deleted
        $sys = (int) DB::value("SELECT id FROM industry_templates WHERE slug='insurance'");
        $c->post('/admin/templates/' . $sys . '/delete');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM industry_templates WHERE id=?', [$sys]));
        DB::delete('automation_workflows', ['organization_id' => $fx['orgA'], 'name' => 'Solar notify']);
        DB::update('organizations', ['industry_template_id' => DB::value("SELECT id FROM industry_templates WHERE slug='real-estate'")], ['id' => $fx['orgA']]);
    },
    'invoice create and mark paid reactivates organization' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        App\Core\Settings::setPlatform('billing.tax_percent', '10');
        DB::update('organizations', ['status' => 'suspended', 'suspended_reason' => App\Services\Cron::BILLING_SUSPENSION_REASON], ['id' => $fx['orgB']]);
        $sub = DB::first('SELECT * FROM subscriptions WHERE organization_id=? ORDER BY id DESC LIMIT 1', [$fx['orgB']]);
        DB::update('subscriptions', ['status' => 'past_due', 'current_period_end' => gmdate('Y-m-d H:i:s', time() - 86400)], ['id' => $sub['id']]);
        $r = $c->post('/admin/billing/invoices', ['organization_id' => $fx['orgB'], 'amount' => '100']);
        $inv = DB::first('SELECT * FROM invoices WHERE organization_id=? ORDER BY id DESC LIMIT 1', [$fx['orgB']]);
        Assert::redirectTo('/admin/billing/invoices/' . $inv['id'], $r);
        Assert::equals(110.0, (float) $inv['total']);
        Assert::true(str_starts_with($inv['number'], 'INV-' . gmdate('Ym') . '-'), 'number format');
        Assert::status(200, $c->get('/admin/billing/invoices/' . $inv['id']));
        Assert::status(200, $c->get('/admin/billing'));
        $c->post('/admin/billing/invoices/' . $inv['id'] . '/paid', ['payment_method' => 'Bank transfer', 'payment_reference' => 'TX123']);
        Assert::equals('paid', DB::value('SELECT status FROM invoices WHERE id=?', [$inv['id']]));
        Assert::equals('active', DB::value('SELECT status FROM organizations WHERE id=?', [$fx['orgB']]));
        $sub2 = DB::first('SELECT * FROM subscriptions WHERE id=?', [$sub['id']]);
        Assert::equals('active', $sub2['status']);
        Assert::true(strtotime($sub2['current_period_end']) > time() + 20 * 86400, 'period extended');
        // a payment does not lift a suspension the platform admin made for another reason
        DB::update('organizations', ['status' => 'suspended', 'suspended_reason' => 'Terms of service violation'], ['id' => $fx['orgB']]);
        $c->post('/admin/billing/invoices', ['organization_id' => $fx['orgB'], 'amount' => '50']);
        $inv2 = DB::first('SELECT * FROM invoices WHERE organization_id=? ORDER BY id DESC LIMIT 1', [$fx['orgB']]);
        $c->post('/admin/billing/invoices/' . $inv2['id'] . '/paid', ['payment_method' => 'Bank transfer']);
        Assert::equals('paid', DB::value('SELECT status FROM invoices WHERE id=?', [$inv2['id']]));
        Assert::equals('suspended', DB::value('SELECT status FROM organizations WHERE id=?', [$fx['orgB']]));
        DB::update('organizations', ['status' => 'active', 'suspended_reason' => null], ['id' => $fx['orgB']]);
        // paid invoice cannot be voided
        $c->post('/admin/billing/invoices/' . $inv['id'] . '/void');
        Assert::equals('paid', DB::value('SELECT status FROM invoices WHERE id=?', [$inv['id']]));
        // org side: list + view own invoice, cannot view other org's
        $c->loginAs($fx['adminB']);
        $r = $c->get('/billing');
        Assert::status(200, $r);
        Assert::contains($inv['number'], $r->body);
        Assert::status(200, $c->get('/billing/invoices/' . $inv['id']));
        $c->loginAs($fx['adminA']);
        Assert::status(404, $c->get('/billing/invoices/' . $inv['id']));
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->get('/billing'));
        App\Core\Settings::setPlatform('billing.tax_percent', '0');
    },
    'subscription change from org page' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $starter = (int) DB::value("SELECT id FROM plans WHERE slug='starter'");
        $c->post('/admin/organizations/' . $fx['orgB'] . '/subscription', ['plan_id' => $starter, 'billing_cycle' => 'yearly', 'status' => 'active', 'current_period_end' => gmdate('Y-m-d', time() + 300 * 86400)]);
        Assert::equals($starter, (int) DB::value('SELECT plan_id FROM organizations WHERE id=?', [$fx['orgB']]));
        $sub = DB::first('SELECT * FROM subscriptions WHERE organization_id=? ORDER BY id DESC LIMIT 1', [$fx['orgB']]);
        Assert::equals('yearly', $sub['billing_cycle']);
        Assert::equals(190.0, (float) $sub['amount']);
        $business = (int) DB::value("SELECT id FROM plans WHERE slug='business'");
        $c->post('/admin/organizations/' . $fx['orgB'] . '/subscription', ['plan_id' => $business, 'billing_cycle' => 'monthly', 'status' => 'active']);
        Assert::equals($business, (int) DB::value('SELECT plan_id FROM organizations WHERE id=?', [$fx['orgB']]));
    },
    'org admin can request plan change' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $growth = (int) DB::value("SELECT id FROM plans WHERE slug='growth'");
        $r = $c->post('/billing/request', ['plan_id' => $growth, 'billing_cycle' => 'yearly', 'message' => 'Need more users']);
        Assert::redirectTo('/billing', $r);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE organization_id=? AND action='billing.change_requested'", [$fx['orgA']]));
    },
    'impersonation start and stop' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $r = $c->post('/admin/organizations/' . $fx['orgA'] . '/impersonate');
        Assert::redirectTo('/dashboard', $r);
        Assert::equals($fx['adminA'], (int) Session::get('auth_user_id'));
        Assert::equals($fx['admin_id'], (int) Session::get('impersonator_admin_id'));
        $r = $c->post('/impersonation/stop');
        Assert::redirectTo('/admin/organizations/' . $fx['orgA'], $r);
        Assert::true(!Session::get('auth_user_id'), 'user logged out');
        Assert::true(!Session::get('impersonator_admin_id'), 'flag cleared');
        Assert::status(200, $c->get('/admin'));
        Assert::equals(2, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'organization.impersonate%' AND organization_id=?", [$fx['orgA']]));
        // a normal user cannot call stop
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->post('/impersonation/stop'));
    },
    'reset owner password' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $ver = (int) DB::value('SELECT auth_version FROM users WHERE id=?', [$fx['adminB']]);
        $c->post('/admin/organizations/' . $fx['orgB'] . '/reset-admin-password');
        Assert::equals($ver + 1, (int) DB::value('SELECT auth_version FROM users WHERE id=?', [$fx['adminB']]));
        $alert = Session::get('_flash')['_alert']['message'] ?? '';
        Assert::contains('Temporary password', $alert);
        preg_match('/: (\S+) —/', $alert, $m);
        Assert::true(password_verify($m[1], DB::value('SELECT password FROM users WHERE id=?', [$fx['adminB']])), 'password works');
        DB::update('users', ['password' => password_hash('Secret123', PASSWORD_DEFAULT)], ['id' => $fx['adminB']]);
    },
    'platform settings save and mail test' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin/settings'));
        $c->post('/admin/settings/branding', ['name' => 'AcmeCloud CRM', 'primary_color' => '#123456', 'support_email' => 'help@acme.test']);
        Assert::equals('AcmeCloud CRM', App\Core\Settings::platform('branding.name'));
        $c->post('/admin/settings/mail', ['driver' => 'smtp', 'host' => 'smtp.example.test', 'port' => '587', 'encryption' => 'tls', 'username' => 'u', 'password' => 'p@ss', 'from_email' => 'no-reply@acme.test', 'from_name' => 'Acme']);
        Assert::equals('smtp.example.test', App\Core\Settings::platform('mail.host'));
        Assert::equals('p@ss', App\Core\Settings::platform('mail.password'));
        Assert::true(str_starts_with((string) DB::value("SELECT value FROM platform_settings WHERE `key`='mail.password'"), 'enc:v1:'), 'password encrypted');
        // blank password keeps existing
        $c->post('/admin/settings/mail', ['driver' => 'smtp', 'host' => 'smtp.example.test', 'port' => '587', 'encryption' => 'tls', 'username' => 'u', 'password' => '', 'from_email' => 'no-reply@acme.test']);
        Assert::equals('p@ss', App\Core\Settings::platform('mail.password'));
        $before = count(App\Services\Comm\Mailer::$fakeOutbox);
        $c->post('/admin/settings/mail/test', ['to' => 'me@acme.test']);
        Assert::equals($before + 1, count(App\Services\Comm\Mailer::$fakeOutbox));
        $c->post('/admin/settings/general', ['registration' => '1', 'grace_days' => '5', 'tax_percent' => '18', 'timezone' => 'Asia/Kolkata']);
        Assert::equals('18', App\Core\Settings::platform('billing.tax_percent'));
        Assert::equals('1', App\Core\Settings::platform('registration.enabled'));
        App\Core\Settings::setPlatform('billing.tax_percent', '0');
        App\Core\Settings::setPlatform('mail.driver', 'none');
        App\Core\Settings::setPlatform('registration.enabled', '0');
    },
    'super admin accounts, profile, audit and system pages' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin/admins'));
        $c->post('/admin/admins', ['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'OpsPass123']);
        $id = (int) DB::value("SELECT id FROM super_admins WHERE email='ops@platform.test'");
        Assert::true($id > 0, 'admin added');
        $c->post('/admin/admins/' . $id . '/toggle');
        Assert::equals('disabled', DB::value('SELECT status FROM super_admins WHERE id=?', [$id]));
        $c->post('/admin/admins/' . $fx['admin_id'] . '/toggle');
        Assert::equals('active', DB::value('SELECT status FROM super_admins WHERE id=?', [$fx['admin_id']]), 'cannot disable self');
        Assert::status(200, $c->get('/admin/profile'));
        $c->post('/admin/profile', ['name' => 'Root Admin', 'email' => 'root@platform.test', 'current_password' => 'Secret123', 'password' => 'NewSecret456', 'password_confirmation' => 'NewSecret456']);
        Assert::true(password_verify('NewSecret456', DB::value('SELECT password FROM super_admins WHERE id=?', [$fx['admin_id']])), 'password changed');
        Assert::status(200, $c->get('/admin'), 'session survives own password change');
        DB::update('super_admins', ['password' => password_hash('Secret123', PASSWORD_DEFAULT), 'name' => 'Root'], ['id' => $fx['admin_id']]);
        $r = $c->get('/admin/audit-log', ['org' => $fx['orgA']]);
        Assert::status(200, $r);
        Assert::contains('organization.impersonate', $r->body);
        Assert::status(200, $c->get('/admin/audit-log', ['actor' => 'super_admin', 'action' => 'plan', 'from' => gmdate('Y-m-d')]));
        $r = $c->get('/admin/system');
        Assert::status(200, $r);
        Assert::contains('001_core_schema.sql', $r->body);
        Assert::true($c->post('/admin/system/migrate')->isRedirect());
        Assert::true($c->post('/admin/system/run-cron')->isRedirect());
    },
    'delete organization requires slug confirmation' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $id = (int) DB::value("SELECT id FROM organizations WHERE name='Gamma Institute'");
        $c->post('/admin/organizations/' . $id . '/delete', ['confirm_slug' => 'wrong']);
        Assert::true(DB::value('SELECT deleted_at FROM organizations WHERE id=?', [$id]) === null, 'not deleted');
        $slug = DB::value('SELECT slug FROM organizations WHERE id=?', [$id]);
        $r = $c->post('/admin/organizations/' . $id . '/delete', ['confirm_slug' => $slug]);
        Assert::redirectTo('/admin/organizations', $r);
        Assert::true(DB::value('SELECT deleted_at FROM organizations WHERE id=?', [$id]) !== null, 'deleted');
        $c->logout();
        $c->post('/login', ['email' => 'gina@gamma.test', 'password' => 'Welcome123']);
        Assert::true(!Session::get('auth_user_id'), 'deleted org user cannot log in');
    },
];
