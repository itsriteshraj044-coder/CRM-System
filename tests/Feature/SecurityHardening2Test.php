<?php
use App\Core\Auth;
use App\Core\DB;
use App\Core\Session;
use App\Core\Tenant;
use App\Core\Totp;
use App\Services\AdminTwoFactor;
use App\Services\LeadService;

/** Security hardening, second pass: API scopes, own-scope create, existence oracles, webhook payload, uploads, CSV, 2FA, CSP, session lifetime. */

$json = fn (App\Core\Response $r): array => json_decode($r->body, true) ?: [];

/** Create an API key directly (faster than the UI). $scopes null = legacy full access. */
$makeKey = function (array $fx, int $userId, ?array $scopes, string $name): string {
    $token = 'nx_' . App\Core\Crypto::randomToken(32);
    Tenant::run($fx['orgA'], fn () => App\Models\ApiKey::create([
        'user_id' => $userId, 'name' => $name, 'key_prefix' => substr($token, 0, 10), 'key_hash' => App\Core\Crypto::hashToken($token),
        'scopes' => $scopes === null ? null : json_encode($scopes),
    ]));
    return $token;
};

$lastAlert = fn (): string => (string) ((Session::get('_flash')['_alert']['message'] ?? ''));

/** A 6-digit code that is NOT valid for the secret right now (current step ±1). */
$wrongCode = function (string $secret): string {
    $s = Totp::currentStep();
    $valid = [Totp::code($secret, $s - 1), Totp::code($secret, $s), Totp::code($secret, $s + 1), Totp::code($secret, $s + 2)];
    do {
        $x = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    } while (in_array($x, $valid, true));
    return $x;
};

return [
    // ------------------------------------------------------------------ 1. API key scopes
    'api: read-only keys cannot write, scopes are per module, legacy keys keep full access' => function (TestClient $c, array $fx) use ($json, $makeKey) {
        $c->loginAs($fx['adminA']);
        $c->post('/api-keys', ['name' => 'Scoped RO', 'expires_in' => 'never', 'access' => 'read']);
        preg_match('/value="(nx_[A-Za-z0-9_-]+)"/', $c->get('/api-keys')->body, $m);
        Assert::true(!empty($m[1]), 'token shown once');
        $scopes = json_decode((string) DB::value("SELECT scopes FROM api_keys WHERE name = 'Scoped RO'"), true);
        Assert::equals(['leads:read', 'contacts:read', 'deals:read', 'tasks:read'], $scopes, 'read-only preset stored');
        $c->logout();
        $ro = ['HTTP_AUTHORIZATION' => 'Bearer ' . $m[1]];
        Assert::status(200, $c->json('GET', '/api/v1/leads', [], $ro));
        Assert::status(200, $c->json('GET', '/api/v1/me', [], $ro));
        $w = $c->json('POST', '/api/v1/leads', ['full_name' => 'Scope Blocked'], $ro);
        Assert::status(403, $w, 'write with a read-only key');
        Assert::contains('leads:write', $json($w)['message'] ?? '');
        Assert::true(!DB::value("SELECT id FROM leads WHERE full_name = 'Scope Blocked'"), 'nothing created');
        Assert::status(403, $c->json('POST', '/api/v1/tasks', ['title' => 'x'], $ro));

        // custom: contacts:write only (write implies read of the same module)
        $cw = ['HTTP_AUTHORIZATION' => 'Bearer ' . $makeKey($fx, $fx['adminA'], ['contacts:write'], 'Scoped CW')];
        Assert::status(200, $c->json('GET', '/api/v1/contacts', [], $cw), 'write implies read');
        Assert::status(201, $c->json('POST', '/api/v1/contacts', ['first_name' => 'Scoped'], $cw));
        Assert::status(403, $c->json('GET', '/api/v1/leads', [], $cw), 'other module refused');
        Assert::status(403, $c->json('POST', '/api/v1/deals', ['title' => 'No'], $cw));

        // scope never widens RBAC: a sales exec key with leads:write still cannot delete
        $mine = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Scope Mine', 'owner_id' => $fx['salesA']], ['skip_automation' => true, 'notify' => false]));
        $ex = ['HTTP_AUTHORIZATION' => 'Bearer ' . $makeKey($fx, $fx['salesA'], ['leads:write'], 'Exec LW')];
        Assert::status(403, $c->json('DELETE', '/api/v1/leads/' . $mine, [], $ex), 'RBAC still applies');

        // legacy key (scopes NULL) = full access
        $legacy = ['HTTP_AUTHORIZATION' => 'Bearer ' . $makeKey($fx, $fx['adminA'], null, 'Legacy full')];
        Assert::status(201, $c->json('POST', '/api/v1/leads', ['full_name' => 'Legacy Works'], $legacy));
        Assert::equals(App\Controllers\Org\ApiKeyController::scopesFromInput('custom', ['deals:write', 'bogus:all']), ['deals:write'], 'unknown scopes dropped');
    },
    'api: invalid keys are rate limited per IP' => function (TestClient $c, array $fx) use ($makeKey) {
        $ip = ['REMOTE_ADDR' => '203.0.113.77'];
        try {
            for ($i = 0; $i < App\Middleware\Middleware::API_BAD_KEY_MAX; $i++) {
                Assert::status(401, $c->json('GET', '/api/v1/me', [], $ip + ['HTTP_AUTHORIZATION' => 'Bearer nx_guess_' . $i]));
            }
            Assert::status(429, $c->json('GET', '/api/v1/me', [], $ip + ['HTTP_AUTHORIZATION' => 'Bearer nx_guess_more']), 'blocked after 30 failures');
            $good = $makeKey($fx, $fx['adminA'], null, 'Good from blocked IP');
            Assert::status(429, $c->json('GET', '/api/v1/me', [], $ip + ['HTTP_AUTHORIZATION' => 'Bearer ' . $good]), 'whole IP is paused');
            Assert::status(200, $c->json('GET', '/api/v1/me', [], ['REMOTE_ADDR' => '203.0.113.78', 'HTTP_AUTHORIZATION' => 'Bearer ' . $good]), 'other IPs unaffected');
        } finally {
            App\Core\RateLimiter::clear('api-bad-key:203.0.113.77');
        }
    },

    // ------------------------------------------------------------------ 2. own-scope create
    'own-scope users always own the contacts they create and can only link visible companies' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $c->loginAs($fx['salesA']);
        $r = $c->post('/contacts', ['first_name' => 'Forced', 'last_name' => 'Owner', 'owner_id' => $fx['salesA2']]);
        Assert::true($r->isRedirect());
        Assert::equals($fx['salesA'], (int) DB::value("SELECT owner_id FROM contacts WHERE organization_id = ? AND first_name = 'Forced' AND last_name = 'Owner'", [$org]), 'owner forced to self');

        $hiddenCo = DB::insert('companies', ['organization_id' => $org, 'name' => 'Hidden Colleague Co', 'owner_id' => $fx['salesA2'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post('/contacts', ['first_name' => 'Linked', 'last_name' => 'Probe', 'company_id' => $hiddenCo]);
        Assert::true(!DB::value("SELECT id FROM contacts WHERE organization_id = ? AND first_name = 'Linked' AND last_name = 'Probe'", [$org]), 'invisible company refused');
        $myCo = DB::insert('companies', ['organization_id' => $org, 'name' => 'My Own Co', 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post('/contacts', ['first_name' => 'Linked', 'last_name' => 'Fine', 'company_id' => $myCo]);
        Assert::equals($myCo, (int) DB::value("SELECT company_id FROM contacts WHERE organization_id = ? AND first_name = 'Linked' AND last_name = 'Fine'", [$org]), 'visible company accepted');

        // admins may still create for someone else
        $c->loginAs($fx['adminA']);
        $c->post('/contacts', ['first_name' => 'Admin', 'last_name' => 'Assigned', 'owner_id' => $fx['salesA2']]);
        Assert::equals($fx['salesA2'], (int) DB::value("SELECT owner_id FROM contacts WHERE organization_id = ? AND first_name = 'Admin' AND last_name = 'Assigned'", [$org]));
    },

    // ------------------------------------------------------------------ 3. existence oracles
    'duplicate checks, API dedupe and deal prefill do not reveal leads outside the data scope' => function (TestClient $c, array $fx) use ($json, $makeKey, $lastAlert) {
        $org = $fx['orgA'];
        $hidden = Tenant::run($org, fn () => LeadService::create(['full_name' => 'Hidden Oracle Lead', 'email' => 'oracle-hidden@x.test', 'owner_id' => $fx['salesA2']], ['skip_automation' => true, 'notify' => false]));
        $visible = Tenant::run($org, fn () => LeadService::create(['full_name' => 'Visible Oracle Lead', 'email' => 'oracle-mine@x.test', 'owner_id' => $fx['salesA']], ['skip_automation' => true, 'notify' => false]));

        $c->loginAs($fx['salesA']);
        $r = $c->ajax('GET', '/leads/duplicates?email=oracle-hidden@x.test');
        Assert::status(200, $r);
        $d = $json($r);
        Assert::equals(0, $d['count'], 'hidden duplicate not counted');
        Assert::true($d['exists'] === true, 'but a match is still signalled');
        Assert::equals([], $d['items']);
        Assert::notContains('Hidden Oracle Lead', $r->body);
        Assert::notContains('"id":' . $hidden, $r->body);
        $d2 = $json($c->ajax('GET', '/leads/duplicates?email=oracle-mine@x.test'));
        Assert::equals(1, $d2['count']);
        Assert::equals($visible, $d2['items'][0]['id']);

        // API dedupe: 409 still blocks, existing_id only when visible
        $key = ['HTTP_AUTHORIZATION' => 'Bearer ' . $makeKey($fx, $fx['salesA'], null, 'Exec oracle')];
        $c->logout();
        $h = $c->json('POST', '/api/v1/leads?dedupe=1', ['full_name' => 'Again', 'email' => 'oracle-hidden@x.test'], $key);
        Assert::status(409, $h);
        Assert::true(!array_key_exists('existing_id', $json($h)), 'no id for an invisible duplicate');
        $v = $c->json('POST', '/api/v1/leads?dedupe=1', ['full_name' => 'Again', 'email' => 'oracle-mine@x.test'], $key);
        Assert::status(409, $v);
        Assert::equals($visible, $json($v)['existing_id']);

        // UI create: warns about the hidden match without counting or linking it
        $c->loginAs($fx['salesA']);
        $c->post('/leads', ['first_name' => 'Dup', 'last_name' => 'Probe', 'email' => 'oracle-hidden@x.test', 'priority' => 'medium']);
        Assert::contains('A matching lead already exists', $lastAlert(), 'generic duplicate warning');
        Assert::notContains('Possible duplicate of', $lastAlert());

        // deal create prefill
        $p = $c->get('/deals/create', ['lead_id' => $hidden]);
        Assert::status(200, $p);
        Assert::notContains('Hidden Oracle Lead', $p->body, 'no prefill from an invisible lead');
        Assert::notContains('name="lead_id" value="' . $hidden . '"', $p->body);
        Assert::contains('Visible Oracle Lead', $c->get('/deals/create', ['lead_id' => $visible])->body, 'visible lead still prefills');
    },

    // ------------------------------------------------------------------ 4. webhook payload allowlist
    'automation webhook payload only carries allow-listed fields' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $id = Tenant::run($org, fn () => LeadService::create([
            'full_name' => 'Payload Person', 'email' => 'payload@x.test', 'phone' => '+15550009999', 'owner_id' => $fx['adminA'],
            'utm_source' => 'google', 'description' => 'internal note', 'consent_marketing' => 1, 'consent_source' => 'Recorded by staff',
        ], ['skip_automation' => true, 'notify' => false]));
        DB::query("UPDATE leads SET meta_answers = ?, meta_campaign_name = 'Spring', custom = ? WHERE id = ?", [json_encode(['secret_q' => 'x']), json_encode(['budget' => 5]), $id]);
        $payload = Tenant::run($org, fn () => App\Services\Automation\Actions::publicPayload(App\Services\Automation\Context::load('lead', $id)));
        foreach (['organization_id', 'owner_email', 'owner_id', 'created_by', 'team_id', 'consent_source', 'consent_at', 'meta_answers', 'deleted_at', 'description', 'meta_lead_id'] as $k) {
            Assert::true(!array_key_exists($k, $payload), "$k must not be sent");
        }
        Assert::equals('Payload Person', $payload['full_name']);
        Assert::equals('payload@x.test', $payload['email']);
        Assert::equals('Spring', $payload['meta_campaign_name']);
        Assert::equals('google', $payload['utm_source']);
        Assert::equals(['budget' => 5], $payload['custom'], 'custom fields decoded');
        Assert::true(array_key_exists('owner_name', $payload) && array_key_exists('status_name', $payload));
        Assert::equals([], array_values(array_diff(array_keys($payload), App\Services\Automation\Actions::PAYLOAD_FIELDS)), 'nothing outside the allowlist');
    },

    // ------------------------------------------------------------------ 5. SVG uploads + media CSP
    'branding uploads reject SVG; old SVG files are still served sandboxed' => function (TestClient $c, array $fx) {
        $svg = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
        $file = fn (string $name) => ['name' => $name, 'type' => 'image/svg+xml', 'tmp_name' => $svg, 'error' => UPLOAD_ERR_OK, 'size' => filesize($svg)];
        $c->loginAdmin($fx['admin_id']);
        $before = App\Core\Settings::platform('branding.logo');
        $r = $c->request('POST', '/admin/settings/branding', ['name' => 'NexaCRM', 'primary_color' => '#4f46e5'], [], null, ['logo' => $file('logo.svg')]);
        Assert::status(422, $r, 'platform logo');
        Assert::contains('SVG', $r->body);
        App\Core\Settings::flush();
        Assert::equals($before, App\Core\Settings::platform('branding.logo'), 'logo unchanged');
        Assert::status(422, $c->request('POST', '/admin/organizations/' . $fx['orgA'] . '/branding', [], [], null, ['favicon' => $file('icon.svg')]), 'org favicon');
        Assert::status(422, $c->request('POST', '/admin/organizations/' . $fx['orgA'] . '/branding', [], [], null, ['logo' => $file('disguised.png')]), 'svg content with a .png name');
        $c->loginAs($fx['adminA']);
        Assert::status(422, $c->request('POST', '/settings/branding', [], [], null, ['logo' => $file('logo.svg')]), 'tenant logo');
        @unlink($svg);

        // A legacy SVG already in storage keeps working, under the media sandbox CSP (not the app CSP).
        $dir = BASE_PATH . '/storage/uploads/branding';
        is_dir($dir) || mkdir($dir, 0755, true);
        $name = 'legacy-' . bin2hex(random_bytes(4)) . '.svg';
        file_put_contents("$dir/$name", '<svg xmlns="http://www.w3.org/2000/svg"/>');
        try {
            $m = $c->get('/media/branding/' . $name);
            Assert::status(200, $m);
            Assert::equals("default-src 'none'; style-src 'unsafe-inline'; sandbox", $m->headers['Content-Security-Policy'] ?? null, 'media CSP untouched');
        } finally {
            @unlink("$dir/$name");
        }
    },

    // ------------------------------------------------------------------ 6. CSV formula injection
    'exports neutralise formulas in headers and behind leading whitespace' => function (TestClient $c, array $fx) {
        $csv = App\Services\Exporter::csv(['a' => '=HYPERLINK("http://evil")', 'b' => 'Plain'], [['a' => " \t=1+1", 'b' => '-5'], ['a' => '@SUM(A1)', 'b' => '+15551234567']]);
        Assert::contains("'=HYPERLINK", $csv, 'header sanitised');
        Assert::contains("' \t=1+1", $csv, 'leading whitespace before =');
        Assert::contains("'@SUM(A1)", $csv);
        Assert::contains(',-5', $csv, 'negative numbers untouched');
        Assert::contains('+15551234567', $csv);
        Assert::notContains("'+15551234567", $csv, 'phone numbers untouched');
        Assert::equals("'\x01x", App\Services\Exporter::safe("\x01x"), 'leading control character');
        Assert::equals('a=b', App\Services\Exporter::safe('a=b'));

        // through a real export: a custom field label is a header cell
        $org = $fx['orgA'];
        DB::insert('custom_fields', ['organization_id' => $org, 'entity' => 'contact', 'label' => '=EvilLabel()', 'field_key' => 'evil_lbl', 'type' => 'text', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        App\Services\CustomFields::flush();
        try {
            $c->loginAs($fx['adminA']);
            $r = $c->get('/contacts/export', ['format' => 'csv']);
            Assert::status(200, $r);
            Assert::contains("'=EvilLabel()", $r->body);
            // xlsx: the header cell is written (XML-escaped) with the apostrophe prefix
            $x = $c->get('/contacts/export', ['format' => 'xlsx']);
            $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
            file_put_contents($tmp, $x->body);
            $sheet = App\Services\Zip::read($tmp)['xl/worksheets/sheet1.xml'] ?? '';
            @unlink($tmp);
            Assert::contains('&apos;=EvilLabel()', $sheet, 'xlsx header too');
        } finally {
            DB::query("DELETE FROM custom_fields WHERE organization_id = ? AND field_key = 'evil_lbl'", [$org]);
            App\Services\CustomFields::flush();
        }
    },

    // ------------------------------------------------------------------ 7. super admin TOTP
    'super admin 2FA: setup, login with code, wrong code, replay, recovery codes, lockout' => function (TestClient $c, array $fx) use ($wrongCode) {
        $adminId = $fx['admin_id'];
        $login = fn () => $c->post('/admin/login', ['email' => 'root@platform.test', 'password' => 'Secret123']);
        DB::query('DELETE FROM rate_limits'); // earlier login tests may have left failures for this IP
        try {
            $c->loginAdmin($adminId);
            Assert::contains('Set up two-factor authentication', $c->get('/admin/profile')->body);
            $c->post('/admin/profile/2fa/setup');
            $secret = (string) Session::get('admin_2fa_setup');
            Assert::true(strlen($secret) >= 32, 'secret generated');
            $page = $c->get('/admin/profile');
            Assert::contains('otpauth://totp/', $page->body);
            Assert::contains(substr($secret, 0, 4), $page->body);

            $c->post('/admin/profile/2fa/enable', ['code' => $wrongCode($secret)]);
            Assert::true(!DB::value('SELECT totp_enabled_at FROM super_admins WHERE id = ?', [$adminId]), 'wrong code does not enable');
            $step = Totp::currentStep();
            $c->post('/admin/profile/2fa/enable', ['code' => Totp::code($secret, $step)]);
            $row = DB::first('SELECT * FROM super_admins WHERE id = ?', [$adminId]);
            Assert::true(!empty($row['totp_enabled_at']), '2FA enabled');
            Assert::true(str_starts_with((string) $row['totp_secret'], 'enc:v1:') && !str_contains((string) $row['totp_secret'], $secret), 'secret stored encrypted');
            Assert::true($row['totp_last_step'] !== null && (int) $row['totp_last_step'] >= $step, 'setup code consumed');
            preg_match_all('/\b[A-Z2-7]{5}-[A-Z2-7]{5}\b/', $c->get('/admin/profile')->body, $mm);
            $codes = array_values(array_unique($mm[0]));
            Assert::equals(10, count($codes), '10 recovery codes shown once');
            Assert::true(!preg_match('/\b[A-Z2-7]{5}-[A-Z2-7]{5}\b/', $c->get('/admin/profile')->body), 'not shown again');
            Assert::true(!str_contains((string) $row['totp_recovery_codes'], $codes[0]), 'recovery codes stored hashed');

            // Password alone no longer signs in.
            $c->logout();
            Assert::redirectTo('/admin/login/2fa', $login());
            Assert::true(!Session::get('auth_admin_id'), 'not signed in after the password');
            Assert::redirectTo('/admin/login', $c->get('/admin'), 'panel still locked');
            Assert::status(200, $c->get('/admin/login/2fa'));

            $c->post('/admin/login/2fa', ['code' => $wrongCode($secret)]);
            Assert::true(!Session::get('auth_admin_id'), 'wrong code refused');

            $code = Totp::code($secret, (int) $row['totp_last_step'] + 1); // next step: still inside the ±1 window
            Assert::redirectTo('/admin', $c->post('/admin/login/2fa', ['code' => $code]));
            Assert::equals($adminId, (int) Session::get('auth_admin_id'), 'signed in with password + code');

            // Replay of the same code in a new sign-in
            $c->logout();
            $login();
            $c->post('/admin/login/2fa', ['code' => $code]);
            Assert::true(!Session::get('auth_admin_id'), 'a code works only once');

            // Recovery code (case / dash insensitive), single use
            $typed = strtolower(str_replace('-', '', $codes[0]));
            Assert::redirectTo('/admin/profile', $c->post('/admin/login/2fa', ['code' => $typed]));
            Assert::equals($adminId, (int) Session::get('auth_admin_id'), 'recovery code signs in');
            Assert::equals(9, AdminTwoFactor::remainingRecoveryCodes(DB::first('SELECT * FROM super_admins WHERE id = ?', [$adminId])));
            $c->logout();
            $login();
            $c->post('/admin/login/2fa', ['code' => $codes[0]]);
            Assert::true(!Session::get('auth_admin_id'), 'recovery code works only once');

            // Lockout after repeated wrong codes: the pending sign-in is dropped.
            for ($i = 0; $i < App\Controllers\Auth\AdminLoginController::TWO_FACTOR_MAX_FAILS; $i++) {
                $c->post('/admin/login/2fa', ['code' => $wrongCode($secret)]);
            }
            Assert::redirectTo('/admin/login', $c->post('/admin/login/2fa', ['code' => $codes[1]]));
            Assert::true(!Session::get('auth_admin_id') && !Session::get(App\Controllers\Auth\AdminLoginController::PENDING), 'locked out');
            DB::query('DELETE FROM rate_limits');

            // The admin can turn it off for themselves (password + code); there is no route to remove another admin's 2FA.
            $c->logout();
            $login();
            $c->post('/admin/login/2fa', ['code' => $codes[2]]);
            Assert::equals($adminId, (int) Session::get('auth_admin_id'));
            $c->post('/admin/profile/2fa/disable', ['current_password' => 'wrong-password', 'code' => $codes[3]]);
            Assert::true(AdminTwoFactor::enabled(DB::first('SELECT * FROM super_admins WHERE id = ?', [$adminId])), 'wrong password keeps 2FA');
            $c->post('/admin/profile/2fa/disable', ['current_password' => 'Secret123', 'code' => $codes[3]]);
            Assert::true(!AdminTwoFactor::enabled(DB::first('SELECT * FROM super_admins WHERE id = ?', [$adminId])), 'disabled by its owner');
            $c->logout();
            Assert::redirectTo('/admin', $login());
        } finally {
            AdminTwoFactor::disable($adminId); // same as `php bin/console admin:2fa-reset`
            DB::query('DELETE FROM rate_limits');
            $c->logout();
        }
    },

    // ------------------------------------------------------------------ 8. CSP
    'HTML pages carry the Content-Security-Policy; JSON does not' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->get('/dashboard');
        Assert::status(200, $r);
        $csp = (string) ($r->headers['Content-Security-Policy'] ?? '');
        Assert::equals(App\Core\Kernel::CSP, $csp);
        foreach (["object-src 'none'", "frame-ancestors 'self'", "base-uri 'self'", 'https://checkout.razorpay.com', 'https://fonts.googleapis.com', 'https://checkout.stripe.com'] as $part) {
            Assert::contains($part, $csp);
        }
        $c->logout();
        Assert::contains("default-src 'self'", (string) ($c->get('/login')->headers['Content-Security-Policy'] ?? ''), 'guest pages too');
        Assert::true(!isset($c->get('/health')->headers['Content-Security-Policy']), 'not on JSON');
    },

    // ------------------------------------------------------------------ 9. absolute session lifetime
    'sessions expire after the absolute lifetime regardless of activity' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['salesA']);
        Assert::status(200, $c->get('/dashboard'));
        Assert::true((int) Session::get('auth_user_at') > 0, 'sign-in time recorded');
        Session::put('auth_user_at', time() - 11 * 3600);
        Assert::status(200, $c->get('/dashboard'), 'still inside 12 h');
        Session::put('auth_user_at', time() - 13 * 3600);
        Assert::redirectTo('/login', $c->get('/dashboard'));
        Assert::true(!Session::get('auth_user_id'), 'signed out');
        Assert::equals(Auth::SESSION_EXPIRED_MESSAGE, Session::get('_flash')['_alert']['message'] ?? null, 'message shown on the login page');

        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin'));
        Session::put('auth_admin_at', time() - 13 * 3600);
        Assert::redirectTo('/admin/login', $c->get('/admin'));
        Assert::true(!Session::get('auth_admin_id'), 'super admin signed out');

        // configurable
        $prev = App\Core\Config::get('app.session.absolute_hours');
        App\Core\Config::set('app.session.absolute_hours', 24);
        try {
            $c->loginAs($fx['salesA']);
            $c->get('/dashboard');
            Session::put('auth_user_at', time() - 13 * 3600);
            Assert::status(200, $c->get('/dashboard'), 'SESSION_ABSOLUTE_HOURS=24');
        } finally {
            App\Core\Config::set('app.session.absolute_hours', $prev);
        }
    },
];
