<?php
use App\Core\DB;
use App\Core\Tenant;
use App\Services\LeadService;

$mkLead = function (int $org, string $name, ?int $owner, array $extra = []): int {
    return Tenant::run($org, fn () => LeadService::create(['full_name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.test', 'owner_id' => $owner] + $extra, ['skip_automation' => true, 'notify' => false]));
};

return [
    'dashboard renders for admin with widgets and leads' => function (TestClient $c, array $fx) use ($mkLead) {
        // Other suites may customise Org A's dashboard; reset to the full default layout for this test.
        App\Core\Settings::setOrg('dashboard.widgets', array_keys(App\Services\DashboardWidgets::WIDGETS), $fx['orgA']);
        App\Core\DB::query("UPDATE users SET preferences = NULL WHERE organization_id = ?", [$fx['orgA']]);
        $mkLead($fx['orgA'], 'Dana Dashboard', $fx['salesA'], ['meta_lead_id' => 'mx1', 'meta_platform' => 'ig', 'meta_campaign_id' => 'c1', 'meta_campaign_name' => 'Winter Promo']);
        $mkLead($fx['orgA'], 'Other Person', $fx['salesA2']);
        $c->loginAs($fx['adminA']);
        $r = $c->get('/dashboard');
        Assert::status(200, $r);
        Assert::contains('Dana Dashboard', $r->body);
        Assert::contains('data-chart', $r->body);
        foreach ([7, 90] as $d) {
            Assert::status(200, $c->get('/dashboard', ['days' => $d]));
        }
    },
    'dashboard for sales exec only shows own leads' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['salesA2']);
        $r = $c->get('/dashboard');
        Assert::status(200, $r);
        Assert::contains('Other Person', $r->body);
        Assert::notContains('Dana Dashboard', $r->body);
    },
    'every widget computes without error' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $all = array_keys(App\Services\DashboardWidgets::WIDGETS);
        Assert::redirectTo('/dashboard', $c->post('/dashboard/widgets', ['widgets' => $all]));
        $r = $c->get('/dashboard');
        Assert::status(200, $r);
        Assert::contains('Facebook vs Instagram', $r->body);
        Assert::contains('Top performers', $r->body);
    },
    'widget layout saves to user preferences and org default' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/dashboard/widgets', ['widgets' => ['recent_leads', 'kpi_total_leads', 'bogus']]);
        $prefs = json_decode((string) DB::value('SELECT preferences FROM users WHERE id = ?', [$fx['adminA']]), true);
        Assert::equals(['recent_leads', 'kpi_total_leads'], $prefs['widgets']);
        $c->post('/dashboard/widgets', ['widgets' => ['kpi_total_leads', 'leads_trend'], 'org_default' => '1']);
        Tenant::set($fx['orgA']);
        Assert::equals(['kpi_total_leads', 'leads_trend'], App\Core\Settings::org('dashboard.widgets'));
        App\Core\Settings::flush();
        $c->post('/dashboard/widgets', ['reset' => '1']);
        $prefs = json_decode((string) DB::value('SELECT preferences FROM users WHERE id = ?', [$fx['adminA']]), true) ?: [];
        Assert::true(!isset($prefs['widgets']), 'reset removes personal layout');
    },
    'global search is tenant and scope aware' => function (TestClient $c, array $fx) use ($mkLead) {
        $mkLead($fx['orgA'], 'Zed Alpha', $fx['salesA2']);
        $mkLead($fx['orgA'], 'Zed Beta', $fx['salesA']);
        $c->loginAs($fx['salesA']);
        $j = json_decode($c->ajax('GET', '/search?q=Zed')->body, true);
        $titles = array_column($j['groups']['Leads'], 'title');
        Assert::true(in_array('Zed Beta', $titles, true), 'own lead found');
        Assert::true(!in_array('Zed Alpha', $titles, true), 'colleague lead hidden');
        $c->loginAs($fx['adminA']);
        $j = json_decode($c->ajax('GET', '/search?q=Zed')->body, true);
        Assert::equals(2, count($j['groups']['Leads']));
        $c->loginAs($fx['adminB']);
        $j = json_decode($c->ajax('GET', '/search?q=Zed')->body, true);
        Assert::equals(0, count($j['groups']['Leads']), 'org B sees nothing from org A');
    },
    'all report tabs render and export' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        foreach (array_keys(App\Controllers\Org\ReportController::REPORTS) as $k) {
            foreach (['day', 'month'] as $g) {
                $r = $c->get('/reports', ['report' => $k, 'group' => $g]);
                Assert::status(200, $r, "report $k");
            }
        }
        $r = $c->get('/reports', ['report' => 'campaigns', 'preset' => '', 'from' => gmdate('Y-m-d', time() - 86400 * 3), 'to' => gmdate('Y-m-d', time() + 86400)]);
        Assert::contains('Winter Promo', $r->body);
        $csv = $c->get('/reports/export', ['report' => 'sources', 'format' => 'csv']);
        Assert::status(200, $csv);
        Assert::contains('attachment', $csv->headers['Content-Disposition'] ?? '');
        Assert::contains('Source', $csv->body);
        $xls = $c->get('/reports/export', ['report' => 'employees', 'format' => 'xlsx']);
        Assert::xlsxContains('Sam Sales', $xls->body);
    },
    'sales exec is forbidden from admin areas' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['salesA']);
        foreach (['/settings', '/roles', '/users/create', '/reports', '/audit-log', '/settings/custom-fields', '/teams'] as $u) {
            Assert::status(403, $c->get($u), $u);
        }
        Assert::status(403, $c->post('/settings/general', ['name' => 'Hack']));
    },
    'user creation respects plan limit' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $used = (int) DB::value('SELECT COUNT(*) FROM users WHERE organization_id = ? AND deleted_at IS NULL', [$fx['orgA']]);
        DB::upsert('organization_settings', ['organization_id' => $fx['orgA'], 'key' => 'limits.users', 'value' => (string) $used, 'is_encrypted' => 0, 'updated_at' => DB::now()], ['value']);
        $role = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'sales-executive'", [$fx['orgA']]);
        $r = $c->post('/users', ['name' => 'Over Limit', 'email' => 'over@a.test', 'role_id' => $role, 'password_mode' => 'set', 'password' => 'Passw0rd!', 'password_confirmation' => 'Passw0rd!']);
        Assert::status(403, $r);
        DB::delete('organization_settings', ['organization_id' => $fx['orgA'], 'key' => 'limits.users']);
        $r = $c->post('/users', ['name' => 'New Hire', 'email' => 'newhire@a.test', 'role_id' => $role, 'password_mode' => 'set', 'password' => 'Passw0rd1', 'password_confirmation' => 'Passw0rd1']);
        Assert::true($r->isRedirect(), 'created');
        $u = DB::first('SELECT * FROM users WHERE email = ?', ['newhire@a.test']);
        Assert::equals($fx['orgA'], (int) $u['organization_id']);
        Assert::true(password_verify('Passw0rd1', $u['password']));
        // invite flow sends reset email
        App\Services\Comm\Mailer::$fakeOutbox = [];
        $c->post('/users', ['name' => 'Invitee', 'email' => 'invitee@a.test', 'role_id' => $role, 'password_mode' => 'invite']);
        Assert::equals('invitee@a.test', App\Services\Comm\Mailer::$fakeOutbox[0]['to'] ?? null);
        Assert::status(200, $c->get('/users'));
        Assert::status(200, $c->get('/users/' . $u['id']));
        Assert::status(200, $c->get('/users/' . $u['id'] . '/edit'));
    },
    'cross-tenant role or team ids are rejected' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $foreignRole = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? LIMIT 1', [$fx['orgB']]);
        $c->post('/users', ['name' => 'X', 'email' => 'x@a.test', 'role_id' => $foreignRole, 'password_mode' => 'set', 'password' => 'Passw0rd1', 'password_confirmation' => 'Passw0rd1']);
        Assert::true(!DB::value('SELECT id FROM users WHERE email = ?', ['x@a.test']), 'not created');
        Assert::status(404, $c->get('/users/' . $fx['adminB']));
    },
    'deactivating a user invalidates their session' => function (TestClient $c, array $fx) {
        $u = DB::first('SELECT * FROM users WHERE email = ?', ['newhire@a.test']);
        $c->loginAs($fx['adminA']);
        $r = $c->post('/users/' . $u['id'], ['name' => $u['name'], 'email' => $u['email'], 'role_id' => $u['role_id'], 'status' => 'inactive']);
        Assert::true($r->isRedirect());
        $after = DB::first('SELECT * FROM users WHERE id = ?', [$u['id']]);
        Assert::equals('inactive', $after['status']);
        Assert::equals((int) $u['auth_version'] + 1, (int) $after['auth_version']);
        $c->logout();
        App\Core\Session::put('auth_user_id', (int) $u['id']);
        App\Core\Session::put('auth_user_ver', (int) $u['auth_version']);
        Assert::redirectTo('/login', $c->get('/dashboard'));
        // owner cannot be deactivated
        $c->loginAs($fx['adminA']);
        $owner = DB::first('SELECT * FROM users WHERE id = ?', [$fx['adminA']]);
        $c->post('/users/' . $owner['id'], ['name' => $owner['name'], 'email' => $owner['email'], 'role_id' => $owner['role_id'], 'status' => 'inactive']);
        Assert::equals('active', DB::value('SELECT status FROM users WHERE id = ?', [$fx['adminA']]));
    },
    'deleting a user reassigns open leads' => function (TestClient $c, array $fx) use ($mkLead) {
        $u = DB::first('SELECT * FROM users WHERE email = ?', ['invitee@a.test']);
        $lead = $mkLead($fx['orgA'], 'Orphan Lead', (int) $u['id']);
        $c->loginAs($fx['adminA']);
        $c->post('/users/' . $u['id'] . '/delete', ['reassign_to' => $fx['salesA']]);
        Assert::equals($fx['salesA'], (int) DB::value('SELECT owner_id FROM leads WHERE id = ?', [$lead]));
        Assert::true(DB::value('SELECT deleted_at FROM users WHERE id = ?', [$u['id']]) !== null);
        $r = $c->post('/users/' . $fx['adminA'] . '/delete', []);
        Assert::status(422, $r);
    },
    'teams CRUD' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/teams', ['name' => 'North', 'manager_user_id' => $fx['managerA'], 'members' => [$fx['salesA'], $fx['adminB']]]);
        $t = DB::first('SELECT * FROM teams WHERE organization_id = ? AND name = ?', [$fx['orgA'], 'North']);
        Assert::true((bool) $t);
        Assert::equals($t['id'], DB::value('SELECT team_id FROM users WHERE id = ?', [$fx['salesA']]));
        Assert::equals($t['id'], DB::value('SELECT team_id FROM users WHERE id = ?', [$fx['managerA']]), 'manager auto member');
        Assert::equals(null, DB::value('SELECT team_id FROM users WHERE id = ?', [$fx['adminB']]), 'foreign user ignored');
        Assert::contains('North', $c->get('/teams')->body);
        $c->post('/teams/' . $t['id'], ['name' => 'North Region', 'members' => [$fx['salesA']]]);
        Assert::equals('North Region', DB::value('SELECT name FROM teams WHERE id = ?', [$t['id']]));
        Assert::equals(null, DB::value('SELECT team_id FROM users WHERE id = ?', [$fx['managerA']]));
        $c->post('/teams/' . $t['id'] . '/delete');
        Assert::equals(null, DB::value('SELECT team_id FROM users WHERE id = ?', [$fx['salesA']]));
    },
    'custom role grants and revokes access' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/roles'));
        Assert::status(200, $c->get('/roles/create'));
        $c->post('/roles', ['name' => 'Analyst', 'data_scope' => 'all', 'permissions' => ['dashboard.view', 'reports.view', 'bogus.perm']]);
        $role = DB::first("SELECT * FROM roles WHERE organization_id = ? AND name = 'Analyst'", [$fx['orgA']]);
        Assert::equals(2, (int) DB::value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$role['id']]));
        DB::update('users', ['role_id' => $role['id']], ['id' => $fx['salesA2']]);
        $c->loginAs($fx['salesA2']);
        Assert::status(200, $c->get('/reports'));
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/roles/' . $role['id'] . '/edit'));
        $c->post('/roles/' . $role['id'], ['name' => 'Analyst', 'data_scope' => 'all', 'permissions' => ['dashboard.view']]);
        $c->loginAs($fx['salesA2']);
        Assert::status(403, $c->get('/reports'));
        // restore
        DB::update('users', ['role_id' => DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'sales-executive'", [$fx['orgA']])], ['id' => $fx['salesA2']]);
        $c->loginAs($fx['adminA']);
        $c->post('/roles/' . $role['id'] . '/delete');
        Assert::true(!DB::value('SELECT id FROM roles WHERE id = ?', [$role['id']]), 'deleted');
    },
    'org admin role is locked' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $admin = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND is_admin = 1', [$fx['orgA']]);
        Assert::status(403, $c->post('/roles/' . $admin, ['name' => 'X', 'data_scope' => 'own']));
        Assert::true($c->post('/roles/' . $admin . '/delete')->status >= 400, 'cannot delete');
        Assert::true((bool) DB::value('SELECT id FROM roles WHERE id = ?', [$admin]));
    },
    'settings general branding and menu' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/settings'));
        $c->post('/settings/general', ['name' => 'Org A Realty', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'date_format' => 'd/m/Y', 'website' => 'https://a.test']);
        $org = DB::first('SELECT * FROM organizations WHERE id = ?', [$fx['orgA']]);
        Assert::equals('Org A Realty', $org['name']);
        Assert::equals('INR', $org['currency']);
        $c->post('/settings/general', ['name' => 'Bad', 'timezone' => 'Mars/Base', 'currency' => 'INR', 'date_format' => 'd/m/Y']);
        Assert::equals('Org A Realty', DB::value('SELECT name FROM organizations WHERE id = ?', [$fx['orgA']]));
        $c->post('/settings/branding', ['custom_crm_name' => 'Realty Hub', 'primary_color' => '#ff0000']);
        Assert::contains('Realty Hub', $c->get('/dashboard')->body);
        Assert::contains(url('/products'), $c->get('/dashboard')->body);
        $c->post('/settings/menu', ['order' => ['dashboard', 'leads'], 'hidden' => ['products'], 'labels' => ['leads' => 'Prospects']]);
        $body = $c->get('/dashboard')->body;
        Assert::notContains('href="' . url('/products') . '"', $body);
        Assert::contains('Prospects', $body);
        $c->post('/settings/menu', ['order' => [], 'hidden' => [], 'labels' => []]);
        Assert::contains(url('/products'), $c->get('/dashboard')->body);
        DB::upsert('organization_settings', ['organization_id' => $fx['orgA'], 'key' => 'branding.locked', 'value' => '1', 'is_encrypted' => 0, 'updated_at' => DB::now()], ['value']);
        Assert::status(403, $c->post('/settings/branding', ['custom_crm_name' => 'Nope']));
        DB::delete('organization_settings', ['organization_id' => $fx['orgA'], 'key' => 'branding.locked']);
    },
    'lead statuses and sources CRUD' => function (TestClient $c, array $fx) use ($mkLead) {
        $c->loginAs($fx['adminA']);
        $c->post('/settings/statuses', ['name' => 'Hot Prospect', 'color' => '#ff5500', 'type' => 'open', 'is_default' => '0']);
        $sid = (int) DB::value("SELECT id FROM lead_statuses WHERE organization_id = ? AND name = 'Hot Prospect'", [$fx['orgA']]);
        Assert::true($sid > 0);
        $lead = $mkLead($fx['orgA'], 'Status Holder', $fx['salesA'], ['status_id' => $sid]);
        $c->post('/settings/statuses/' . $sid . '/delete');
        Assert::true((bool) DB::value('SELECT id FROM lead_statuses WHERE id = ?', [$sid]), 'in-use status kept without target');
        $target = (int) DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND is_default = 1', [$fx['orgA']]);
        $c->post('/settings/statuses/' . $sid . '/delete', ['reassign_to' => $target]);
        Assert::true(!DB::value('SELECT id FROM lead_statuses WHERE id = ?', [$sid]));
        Assert::equals($target, (int) DB::value('SELECT status_id FROM leads WHERE id = ?', [$lead]));
        $ids = DB::column('SELECT id FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$fx['orgA']]);
        $rev = array_reverse($ids);
        $c->ajax('POST', '/settings/statuses/reorder', ['order' => $rev]);
        Assert::equals($rev, DB::column('SELECT id FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$fx['orgA']]));
        $c->post('/settings/sources', ['name' => 'Trade Fair', 'color' => '#00aa00']);
        $src = (int) DB::value("SELECT id FROM lead_sources WHERE organization_id = ? AND name = 'Trade Fair'", [$fx['orgA']]);
        Assert::true($src > 0);
        $c->post('/settings/sources/' . $src . '/delete');
        Assert::true(!DB::value('SELECT id FROM lead_sources WHERE id = ?', [$src]));
        $sys = (int) DB::value("SELECT id FROM lead_sources WHERE organization_id = ? AND slug = 'facebook-ads'", [$fx['orgA']]);
        $c->post('/settings/sources/' . $sys . '/delete');
        Assert::true((bool) DB::value('SELECT id FROM lead_sources WHERE id = ?', [$sys]), 'system source protected');
        $foreign = (int) DB::value('SELECT id FROM lead_sources WHERE organization_id = ? LIMIT 1', [$fx['orgB']]);
        Assert::status(404, $c->post('/settings/sources/' . $foreign . '/delete'));
        $c->post('/settings/leads', ['default_owner' => $fx['salesA'], 'duplicate_check' => '1']);
        Tenant::set($fx['orgA']);
        App\Core\Settings::flush();
        Assert::equals((string) $fx['salesA'], App\Core\Settings::org('leads.default_owner'));
        $c->post('/settings/leads', ['default_owner' => '']);
    },
    'custom fields CRUD' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/settings/custom-fields'));
        $c->post('/settings/custom-fields', ['entity' => 'contact', 'label' => 'Shoe Size', 'type' => 'number', 'is_required' => '0', 'show_in_list' => '1']);
        $f = DB::first("SELECT * FROM custom_fields WHERE organization_id = ? AND entity = 'contact' AND label = 'Shoe Size'", [$fx['orgA']]);
        Assert::equals('shoe_size', $f['field_key']);
        $c->post('/settings/custom-fields', ['entity' => 'lead', 'label' => 'Tier', 'type' => 'select', 'options' => '']);
        Assert::true(!DB::value("SELECT id FROM custom_fields WHERE organization_id = ? AND label = 'Tier'", [$fx['orgA']]), 'select needs options');
        $c->post('/settings/custom-fields', ['entity' => 'lead', 'label' => 'Tier', 'type' => 'select', 'options' => "Gold\nSilver\n"]);
        $t = DB::first("SELECT * FROM custom_fields WHERE organization_id = ? AND label = 'Tier'", [$fx['orgA']]);
        Assert::equals(['Gold', 'Silver'], json_decode($t['options'], true));
        $c->post('/settings/custom-fields/' . $f['id'], ['label' => 'Shoe size (EU)', 'type' => 'number']);
        Assert::equals('Shoe size (EU)', DB::value('SELECT label FROM custom_fields WHERE id = ?', [$f['id']]));
        Assert::equals('shoe_size', DB::value('SELECT field_key FROM custom_fields WHERE id = ?', [$f['id']]));
        $c->post('/settings/custom-fields/' . $f['id'] . '/delete');
        Assert::true(!DB::value('SELECT id FROM custom_fields WHERE id = ?', [$f['id']]));
    },
    'profile update password and theme' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['managerA']);
        Assert::status(200, $c->get('/profile'));
        $c->post('/profile', ['name' => 'Max M. Manager', 'phone' => '+1 555 0100', 'timezone' => 'Europe/London', 'theme' => 'dark', 'email_notifications' => '0']);
        $u = DB::first('SELECT * FROM users WHERE id = ?', [$fx['managerA']]);
        Assert::equals('Max M. Manager', $u['name']);
        $prefs = json_decode($u['preferences'], true);
        Assert::equals('Europe/London', $prefs['timezone']);
        Assert::equals(false, $prefs['email_notifications']);
        $r = $c->json('POST', '/preferences/theme', ['theme' => 'light']);
        Assert::status(200, $r);
        Assert::equals('light', json_decode((string) DB::value('SELECT preferences FROM users WHERE id = ?', [$fx['managerA']]), true)['theme']);
        $c->post('/profile/password', ['current_password' => 'wrong', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123']);
        Assert::true(password_verify('Secret123', (string) DB::value('SELECT password FROM users WHERE id = ?', [$fx['managerA']])));
        $c->post('/profile/password', ['current_password' => 'Secret123', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123']);
        Assert::true(password_verify('NewPass123', (string) DB::value('SELECT password FROM users WHERE id = ?', [$fx['managerA']])));
        Assert::status(200, $c->get('/profile'), 'current session survives password change');
        $old = DB::value('SELECT calendar_token FROM users WHERE id = ?', [$fx['managerA']]);
        $c->post('/profile/calendar-token');
        Assert::true($old !== DB::value('SELECT calendar_token FROM users WHERE id = ?', [$fx['managerA']]));
        DB::update('users', ['password' => password_hash('Secret123', PASSWORD_DEFAULT)], ['id' => $fx['managerA']]);
    },
    'audit log lists organization events only' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->get('/audit-log');
        Assert::status(200, $r);
        Assert::contains('settings.general', $r->body);
        Assert::status(200, $c->get('/audit-log', ['action' => 'role.', 'from' => gmdate('Y-m-d', time() - 86400)]));
        $c->loginAs($fx['adminB']);
        Assert::notContains('settings.general', $c->get('/audit-log')->body);
    },
    'suspended organization sees suspension page' => function (TestClient $c, array $fx) {
        DB::update('organizations', ['status' => 'suspended', 'suspended_reason' => 'Payment overdue'], ['id' => $fx['orgB']]);
        $c->loginAs($fx['adminB']);
        Assert::redirectTo('/account-suspended', $c->get('/dashboard'));
        $r = $c->get('/account-suspended');
        Assert::status(200, $r);
        Assert::contains('Payment overdue', $r->body);
        DB::update('organizations', ['status' => 'active', 'suspended_reason' => null], ['id' => $fx['orgB']]);
        Assert::redirectTo('/dashboard', $c->get('/account-suspended'));
    },
];
