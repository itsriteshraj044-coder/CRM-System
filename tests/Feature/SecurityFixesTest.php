<?php
use App\Core\DB;
use App\Core\Tenant;
use App\Services\CustomFields;
use App\Services\LeadService;

/** A non-admin "HR" user in Org A that holds users.* and roles.* but nothing else. */
$hr = function (array $fx): array {
    static $made = null;
    if ($made) {
        return $made;
    }
    $org = $fx['orgA'];
    $roleId = DB::insert('roles', ['organization_id' => $org, 'name' => 'HR', 'slug' => 'hr-sec', 'data_scope' => 'all', 'is_admin' => 0, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    foreach (['users.view', 'users.edit', 'users.create', 'users.delete', 'roles.view', 'roles.manage'] as $k) {
        DB::insert('role_permissions', ['role_id' => $roleId, 'permission_id' => (int) DB::value('SELECT id FROM permissions WHERE `key` = ?', [$k])]);
    }
    $uid = DB::insert('users', ['organization_id' => $org, 'role_id' => $roleId, 'name' => 'Holly HR', 'email' => 'hr@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    return $made = ['role' => $roleId, 'user' => $uid];
};

$userForm = function (array $u, array $over = []): array {
    return $over + ['name' => $u['name'], 'email' => $u['email'], 'role_id' => $u['role_id'], 'status' => $u['status']];
};

return [
    'non-admin with users.edit cannot change owner/admin credentials' => function (TestClient $c, array $fx) use ($hr, $userForm) {
        $h = $hr($fx);
        $owner = DB::first('SELECT * FROM users WHERE id = ?', [$fx['adminA']]);
        $c->loginAs($h['user']);
        $r = $c->post('/users/' . $owner['id'], $userForm($owner, ['password' => 'Hijack123x', 'password_confirmation' => 'Hijack123x']));
        Assert::status(403, $r, 'owner password change');
        $r = $c->post('/users/' . $owner['id'], $userForm($owner, ['email' => 'evil@evil.test']));
        Assert::status(403, $r, 'owner email change');
        $after = DB::first('SELECT * FROM users WHERE id = ?', [$owner['id']]);
        Assert::equals($owner['password'], $after['password'], 'owner password unchanged');
        Assert::equals($owner['email'], $after['email'], 'owner email unchanged');
        Assert::status(422, $c->post('/users/' . $owner['id'] . '/delete'), 'owner can never be deleted');
        $adminRole = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND is_admin = 1', [$fx['orgA']]);
        $other = DB::insert('users', ['organization_id' => $fx['orgA'], 'role_id' => $adminRole, 'name' => 'Ada Admin', 'email' => 'ada@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $ada = DB::first('SELECT * FROM users WHERE id = ?', [$other]);
        Assert::status(403, $c->post('/users/' . $other, $userForm($ada, ['status' => 'inactive'])), 'cannot deactivate admin');
        Assert::status(403, $c->post('/users/' . $other . '/delete'), 'cannot delete admin');
        DB::query('UPDATE users SET deleted_at = ?, status = ? WHERE id = ?', [DB::now(), 'inactive', $other]);
        // a regular employee can still be managed
        $sales = DB::first('SELECT * FROM users WHERE id = ?', [$fx['salesA2']]);
        Assert::redirectTo('/users/' . $sales['id'], $c->post('/users/' . $sales['id'], $userForm($sales, ['job_title' => 'Closer'])));
    },
    'org admin can reset another admin but not the owner' => function (TestClient $c, array $fx) {
        $adminRole = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND is_admin = 1', [$fx['orgA']]);
        $second = DB::insert('users', ['organization_id' => $fx['orgA'], 'role_id' => $adminRole, 'name' => 'Second Admin', 'email' => 'admin2@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($second);
        $owner = DB::first('SELECT * FROM users WHERE id = ?', [$fx['adminA']]);
        Assert::status(403, $c->post('/users/' . $owner['id'], ['name' => $owner['name'], 'email' => $owner['email'], 'role_id' => $owner['role_id'], 'password' => 'Hijack123x', 'password_confirmation' => 'Hijack123x']));
        $c->loginAs($fx['adminA']);
        $u = DB::first('SELECT * FROM users WHERE id = ?', [$second]);
        Assert::redirectTo('/users/' . $second, $c->post('/users/' . $second, ['name' => $u['name'], 'email' => $u['email'], 'role_id' => $u['role_id'], 'status' => 'active', 'password' => 'NewPass123x', 'password_confirmation' => 'NewPass123x']));
        Assert::true(password_verify('NewPass123x', (string) DB::value('SELECT password FROM users WHERE id = ?', [$second])));
    },
    'roles.manage cannot escalate own role or grant permissions it lacks' => function (TestClient $c, array $fx) use ($hr) {
        $h = $hr($fx);
        $c->loginAs($h['user']);
        Assert::status(403, $c->post('/roles/' . $h['role'], ['name' => 'HR', 'data_scope' => 'all', 'permissions' => ['users.view', 'leads.delete', 'settings.manage']]));
        $r = $c->post('/roles', ['name' => 'Puppet', 'data_scope' => 'all', 'permissions' => ['users.view', 'leads.delete', 'leads.view']]);
        Assert::redirectTo('/roles', $r);
        $pid = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND name = 'Puppet'", [$fx['orgA']]);
        $keys = DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$pid]);
        Assert::equals(['users.view'], $keys, 'only permissions the HR user holds were granted');
    },
    'custom field values from untrusted sources are sanitised and escaped' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        foreach ([['tags_x', 'multiselect', '["Gold","Silver"]'], ['site_x', 'url', null], ['budget_x', 'number', null]] as [$key, $type, $opts]) {
            DB::insert('custom_fields', ['organization_id' => $org, 'entity' => 'lead', 'label' => ucfirst($key), 'field_key' => $key, 'type' => $type, 'options' => $opts, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        }
        CustomFields::flush();
        // Same path the CSV import, Meta ingestor and web form use.
        $id = Tenant::run($org, fn () => LeadService::create([
            'full_name' => 'Xss Probe', 'owner_id' => $fx['adminA'],
            'custom' => ['tags_x' => 'gold, <img src=x onerror=alert(1)>', 'site_x' => 'javascript:alert(1)', 'budget_x' => '₹ 5,000', 'bogus' => '<script>'],
        ], ['skip_automation' => true, 'notify' => false]));
        $custom = json_decode((string) DB::value('SELECT custom FROM leads WHERE id = ?', [$id]), true);
        Assert::equals(['tags_x' => ['Gold'], 'budget_x' => 5000], $custom);
        $c->loginAs($fx['adminA']);
        $r = $c->get('/leads/' . $id);
        Assert::status(200, $r);
        Assert::notContains('onerror=alert', $r->body);
        Assert::notContains('javascript:alert', $r->body);
        // Legacy rows that already hold bad data are escaped on display.
        Assert::equals('&lt;b&gt;x&lt;/b&gt;', CustomFields::display(['type' => 'multiselect'], ['<b>x</b>']));
        Assert::equals('javascript:alert(1)', CustomFields::display(['type' => 'url'], 'javascript:alert(1)'));
        CustomFields::flush();
        DB::query("DELETE FROM custom_fields WHERE organization_id = ? AND field_key IN ('tags_x','site_x','budget_x')", [$org]);
    },
];
