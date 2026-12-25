<?php
use App\Core\Config;
use App\Core\DB;
use App\Core\Env;

/** Regression tests for the security-hardening pass (installer, RBAC ceilings, cron isolation, ...). */
return [
    'installer stays locked when .env has an APP_KEY even if APP_INSTALLED is false' => function (TestClient $c, array $fx) {
        $prevKey = (string) Env::get('APP_KEY', '');
        $prevUrl = Config::get('app.url');
        Env::set('APP_KEY', $prevKey !== '' ? $prevKey : 'base64:' . base64_encode(random_bytes(32)));
        Config::set('app.installed', false);
        try {
            Assert::status(404, $c->get('/install'), 'installer must be locked by APP_KEY');
            Assert::status(404, $c->post('/install', ['app_name' => 'Evil']), 'install POST must be locked');
        } finally {
            Config::set('app.installed', true);
            Config::set('app.url', $prevUrl);
            Env::set('APP_KEY', $prevKey);
        }
    },
    'installer refuses a database that already has super admins' => function (TestClient $c, array $fx) {
        $m = new ReflectionMethod(App\Controllers\InstallController::class, 'databaseInUse');
        Assert::true($m->invoke(null, DB::pdo()) === true, 'populated database detected');
    },
    'non-admin cannot assign, or take over users of, a role with more access than their own' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $mkRole = function (string $name, string $scope, array $perms) use ($org): int {
            $id = DB::insert('roles', ['organization_id' => $org, 'name' => $name, 'slug' => strtolower($name) . '-hard', 'data_scope' => $scope, 'is_admin' => 0, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
            foreach ($perms as $k) {
                DB::insert('role_permissions', ['role_id' => $id, 'permission_id' => (int) DB::value('SELECT id FROM permissions WHERE `key` = ?', [$k])]);
            }
            return $id;
        };
        $hrRole = $mkRole('HardHR', 'team', ['users.view', 'users.create', 'users.edit', 'users.delete']);
        $power = $mkRole('HardPower', 'all', ['users.view', 'settings.manage']);
        $small = $mkRole('HardSmall', 'own', ['users.view']);
        $teamA = DB::insert('teams', ['organization_id' => $org, 'name' => 'Hard A', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $teamB = DB::insert('teams', ['organization_id' => $org, 'name' => 'Hard B', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $mkUser = fn (string $email, int $role, ?int $team = null) => DB::insert('users', ['organization_id' => $org, 'role_id' => $role, 'team_id' => $team, 'name' => $email, 'email' => $email, 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $hr = $mkUser('hard-hr@a.test', $hrRole, $teamA);
        $boss = $mkUser('hard-boss@a.test', $power);
        $c->loginAs($hr);
        $pw = ['password_mode' => 'set', 'password' => 'Passw0rd1', 'password_confirmation' => 'Passw0rd1'];

        $c->post('/users', ['name' => 'Puppet', 'email' => 'hard-puppet@a.test', 'role_id' => $power] + $pw);
        Assert::true(!DB::value('SELECT id FROM users WHERE email = ?', ['hard-puppet@a.test']), 'user with a stronger role must not be created');
        Assert::status(302, $c->post('/users', ['name' => 'Junior', 'email' => 'hard-junior@a.test', 'role_id' => $small] + $pw));
        Assert::true((bool) DB::value('SELECT id FROM users WHERE email = ?', ['hard-junior@a.test']), 'weaker role can be assigned');

        $b = DB::first('SELECT * FROM users WHERE id = ?', [$boss]);
        $form = ['name' => $b['name'], 'email' => $b['email'], 'role_id' => $b['role_id'], 'status' => 'active'];
        Assert::status(403, $c->post('/users/' . $boss, $form + ['password' => 'Hijack123x', 'password_confirmation' => 'Hijack123x']), 'password of stronger user');
        Assert::status(403, $c->post('/users/' . $boss, ['email' => 'evil@a.test'] + $form), 'email of stronger user');
        Assert::status(403, $c->post('/users/' . $boss . '/delete'), 'delete stronger user');
        Assert::equals($b['password'], DB::value('SELECT password FROM users WHERE id = ?', [$boss]), 'password unchanged');

        $me = DB::first('SELECT * FROM users WHERE id = ?', [$hr]);
        $c->post('/users/' . $hr, ['name' => $me['name'], 'email' => $me['email'], 'role_id' => $me['role_id'], 'team_id' => $teamB, 'status' => 'active']);
        Assert::equals($teamA, (int) DB::value('SELECT team_id FROM users WHERE id = ?', [$hr]), 'cannot move yourself to another team');
    },
    'cron does not migrate while a deploy is still uploading (manifest gate)' => function (TestClient $c, array $fx) {
        $manifest = BASE_PATH . '/.deploy-manifest';
        $mig = BASE_PATH . '/database/migrations/999_hardening_gate_test.sql';
        if (is_file($manifest)) {
            return; // never touch a real deploy manifest
        }
        try {
            file_put_contents($mig, "SELECT 1;\n");
            file_put_contents($manifest, str_repeat('a', 64) . "  app/helpers.php\n");
            Assert::true(App\Core\Migrator::deployComplete() === false, 'new migration not in manifest yet');
            file_put_contents($manifest, hash_file('sha256', $mig) . "  database/migrations/999_hardening_gate_test.sql\n", FILE_APPEND);
            Assert::true(App\Core\Migrator::deployComplete() === true, 'migration listed with matching hash');
            file_put_contents($mig, "SELECT 2;\n");
            Assert::true(App\Core\Migrator::deployComplete() === false, 'hash mismatch = half uploaded');
        } finally {
            @unlink($mig);
            @unlink($manifest);
        }
    },
    'tenant SMTP settings cannot target internal hosts or non-mail ports' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $base = ['encryption' => 'tls', 'username' => 'u', 'password' => 'p', 'from_email' => 'crm@a.test', 'from_name' => 'A'];
        $c->post('/integrations/smtp', ['host' => '127.0.0.1', 'port' => '6379'] + $base);
        Assert::true(!DB::value("SELECT id FROM integrations WHERE organization_id = ? AND provider = 'smtp'", [$fx['orgA']]), 'non-SMTP port rejected');
        $c->post('/integrations/smtp', ['host' => '127.0.0.1', 'port' => '587'] + $base);
        $r = $c->ajax('POST', '/integrations/smtp/test');
        Assert::contains('public mail server', $r->body, 'loopback SMTP host refused before connecting');
        Assert::true(!App\Core\Http::isPublicIp('10.1.2.3') && App\Core\Http::isPublicIp('8.8.8.8'));
    },
    'related lists on a contact respect the viewer data scope' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $pipe = (int) DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY id LIMIT 1', [$org]);
        $stage = (int) DB::value('SELECT id FROM pipeline_stages WHERE pipeline_id = ? ORDER BY sort_order LIMIT 1', [$pipe]);
        $contact = DB::insert('contacts', ['organization_id' => $org, 'first_name' => 'Shared', 'last_name' => 'Contact', 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        foreach ([[$fx['salesA'], 'Mine Visible Deal'], [$fx['salesA2'], 'Hidden Colleague Deal']] as [$owner, $title]) {
            DB::insert('deals', ['organization_id' => $org, 'pipeline_id' => $pipe, 'stage_id' => $stage, 'title' => $title, 'owner_id' => $owner, 'contact_id' => $contact, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        }
        $c->loginAs($fx['salesA']);
        $r = $c->get('/contacts/' . $contact);
        Assert::status(200, $r);
        Assert::contains('Mine Visible Deal', $r->body);
        Assert::notContains('Hidden Colleague Deal', $r->body, 'own-scope user must not see a colleague deal via the contact');
        $c->loginAs($fx['adminA']);
        Assert::contains('Hidden Colleague Deal', $c->get('/contacts/' . $contact)->body, 'admin still sees everything');
    },
    'automation does not run for suspended organizations' => function (TestClient $c, array $fx) {
        $org = $fx['orgB'];
        $wf = DB::insert('automation_workflows', ['organization_id' => $org, 'name' => 'Hard wait', 'trigger_event' => 'lead.created', 'actions' => '[]', 'is_active' => 1, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $job = DB::insert('automation_queue', ['organization_id' => $org, 'workflow_id' => $wf, 'subject_type' => 'lead', 'subject_id' => 1, 'step_index' => 0, 'context' => '{}', 'run_at' => gmdate('Y-m-d H:i:s', time() - 60), 'status' => 'pending', 'created_at' => DB::now()]);
        $prev = DB::value('SELECT status FROM organizations WHERE id = ?', [$org]);
        DB::query("UPDATE organizations SET status = 'suspended' WHERE id = ?", [$org]);
        try {
            App\Services\Automation\Automation::cron();
            Assert::equals('pending', DB::value('SELECT status FROM automation_queue WHERE id = ?', [$job]), 'suspended org: step waits');
        } finally {
            DB::query('UPDATE organizations SET status = ? WHERE id = ?', [$prev, $org]);
        }
        App\Services\Automation\Automation::cron();
        Assert::true(DB::value('SELECT status FROM automation_queue WHERE id = ?', [$job]) !== 'pending', 'runs again once reactivated');
        DB::query('DELETE FROM automation_workflows WHERE id = ?', [$wf]);
    },
    'import needs the import_export plan module; GDPR and org exports need export rights' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $c->loginAs($fx['adminA']);
        DB::query('REPLACE INTO organization_modules (organization_id, module, is_enabled) VALUES (?, ?, 0)', [$org, 'import_export']);
        try {
            Assert::status(403, $c->get('/leads/import'), 'lead import blocked without module');
            Assert::status(403, $c->post('/contacts/import', []), 'contact import blocked without module');
        } finally {
            DB::query('DELETE FROM organization_modules WHERE organization_id = ? AND module = ?', [$org, 'import_export']);
        }
        Assert::status(200, $c->get('/leads/import'), 'available again with the module');

        $role = DB::insert('roles', ['organization_id' => $org, 'name' => 'Viewer Ops', 'slug' => 'viewer-ops-hard', 'data_scope' => 'all', 'is_admin' => 0, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        foreach (['contacts.view', 'settings.manage'] as $k) {
            DB::insert('role_permissions', ['role_id' => $role, 'permission_id' => (int) DB::value('SELECT id FROM permissions WHERE `key` = ?', [$k])]);
        }
        $u = DB::insert('users', ['organization_id' => $org, 'role_id' => $role, 'name' => 'Vic Viewer', 'email' => 'vic-hard@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $contact = DB::insert('contacts', ['organization_id' => $org, 'first_name' => 'Gdpr2', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($u);
        Assert::status(200, $c->get('/contacts/' . $contact), 'can view the contact');
        Assert::status(403, $c->get("/records/contact/$contact/privacy-export"), 'view-only user cannot download the dossier');
        Assert::status(403, $c->get('/settings/data-export'), 'full org export is admin-only');
    },
    'side effects registered with afterCommit run only after a successful commit' => function (TestClient $c, array $fx) {
        $ran = [];
        DB::transaction(function () use (&$ran) {
            DB::afterCommit(function () use (&$ran) { $ran[] = 'ok'; });
            Assert::equals([], $ran, 'not yet: still inside the transaction');
        });
        Assert::equals(['ok'], $ran, 'ran after commit');
        try {
            DB::transaction(function () use (&$ran) {
                DB::afterCommit(function () use (&$ran) { $ran[] = 'rolled-back'; });
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }
        DB::transaction(fn () => null);
        Assert::equals(['ok'], $ran, 'discarded on rollback, never leaks into the next transaction');
    },
    'lead.converted workflows still run (after the conversion is committed)' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $wf = DB::insert('automation_workflows', ['organization_id' => $org, 'name' => 'Hard convert note', 'trigger_event' => 'lead.converted', 'actions' => json_encode([['type' => 'add_note', 'body' => 'Converted-by-automation']]), 'is_active' => 1, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $lead = DB::insert('leads', ['organization_id' => $org, 'full_name' => 'Convert Me', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        App\Core\Tenant::run($org, fn () => App\Services\LeadService::convert($lead));
        Assert::true((bool) DB::value("SELECT id FROM notes WHERE organization_id = ? AND notable_type = 'lead' AND notable_id = ? AND body = 'Converted-by-automation'", [$org, $lead]), 'workflow ran');
        DB::query('DELETE FROM automation_workflows WHERE id = ?', [$wf]);
    },
    'login: per-account limit holds even when attempts come from many IPs' => function (TestClient $c, array $fx) {
        $email = 'sales@b.test';
        $try = fn (string $pw, int $n) => $c->request('POST', '/login', ['email' => $email, 'password' => $pw], ['REMOTE_ADDR' => '198.51.100.' . $n]);
        try {
            for ($i = 1; $i <= App\Controllers\Auth\LoginController::ACCOUNT_MAX_FAILS; $i++) {
                $try('Wrong-pass-' . $i, $i);
            }
            $try('Secret123', 250); // correct password, fresh IP
            Assert::true(!App\Core\Session::get('auth_user_id'), 'account is locked after too many failures from any IP');
        } finally {
            DB::query('DELETE FROM rate_limits');
        }
        $c->logout();
        $try('Secret123', 251);
        Assert::equals($fx['salesB'], (int) App\Core\Session::get('auth_user_id'), 'works again once the counter is cleared');
    },
    'cron URL accepts the key in a header; referer redirects only to this site' => function (TestClient $c, array $fx) {
        $prev = Config::get('app.cron_key');
        Config::set('app.cron_key', 'hard-cron-key-123');
        try {
            Assert::status(403, $c->get('/cron/run'), 'no key');
            Assert::status(403, $c->request('GET', '/cron/run', [], ['HTTP_X_CRON_KEY' => 'wrong']), 'wrong header key');
            Assert::status(200, $c->request('GET', '/cron/run', [], ['HTTP_X_CRON_KEY' => 'hard-cron-key-123']), 'header key');
        } finally {
            Config::set('app.cron_key', $prev);
        }
        // CSRF failure (419) bounces back to the Referer only when it is really this site.
        $r = $c->request('POST', '/login', ['_token' => 'bad', 'email' => 'x@y.z', 'password' => 'x'], ['HTTP_REFERER' => 'http://crm.test.evil.example/phish']);
        Assert::true(!str_contains((string) ($r->headers['Location'] ?? ''), 'evil.example'), 'look-alike host rejected');
        Assert::true(filter_var('off', FILTER_VALIDATE_BOOL) === false, 'APP_DEBUG=off parses as false');
    },
];
