<?php
use App\Core\DB;
use App\Core\Settings;

$form = fn (array $over = []) => $over + [
    'company' => 'Sunrise Realty', 'name' => 'Riya Sen', 'email' => 'riya@sunrise.test', 'password' => 'Sunrise123',
    'password_confirmation' => 'Sunrise123', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
    'industry_template_id' => (string) DB::value("SELECT id FROM industry_templates WHERE slug = 'real-estate'"),
];

return [
    'register is unavailable until enabled with a default plan' => function (TestClient $c) use ($form) {
        Settings::setPlatform('registration.enabled', '0');
        Settings::setPlatform('registration.default_plan', '');
        Assert::status(404, $c->get('/register'));
        Assert::notContains('/register', $c->get('/login')->body);
        Settings::setPlatform('registration.enabled', '1');
        Assert::status(404, $c->get('/register'), 'enabled but no plan');
        Assert::status(404, $c->post('/register', $form()));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM organizations WHERE name = 'Sunrise Realty'"));
    },
    'self sign-up creates a trial workspace and signs the owner in' => function (TestClient $c) use ($form) {
        $plan = DB::first("SELECT * FROM plans WHERE slug = 'growth'");
        Settings::setPlatform('registration.enabled', '1');
        Settings::setPlatform('registration.default_plan', (string) $plan['id']);
        Settings::flush();
        Assert::contains('/register', $c->get('/login')->body);
        $r = $c->get('/register');
        Assert::status(200, $r);
        Assert::contains($plan['name'], $r->body);
        Assert::redirectTo('/dashboard', $c->post('/register', $form()));
        $org = DB::first("SELECT * FROM organizations WHERE name = 'Sunrise Realty'");
        Assert::true((bool) $org, 'organization created');
        Assert::equals((int) $plan['id'], (int) $org['plan_id']);
        Assert::equals('trial', $org['status']);
        Assert::equals('Asia/Kolkata', $org['timezone']);
        Assert::true((int) DB::value('SELECT COUNT(*) FROM lead_statuses WHERE organization_id = ?', [$org['id']]) > 0, 'industry template applied');
        $owner = DB::first('SELECT * FROM users WHERE email = ?', ['riya@sunrise.test']);
        Assert::equals(1, (int) $owner['is_owner']);
        Assert::status(200, $c->get('/dashboard'), 'signed in');
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'organization.registered' AND organization_id = ?", [$org['id']]));
    },
    'sign-up rejects duplicates, weak passwords and bots' => function (TestClient $c) use ($form) {
        Assert::status(302, $c->post('/register', $form(['company' => 'Second Co'])));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM organizations WHERE name = 'Second Co'"), 'duplicate email refused');
        $c->post('/register', $form(['company' => 'Weak Co', 'email' => 'weak@x.test', 'password' => 'short', 'password_confirmation' => 'short']));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM organizations WHERE name = 'Weak Co'"), 'weak password refused');
        Assert::redirectTo('/login', $c->post('/register', $form(['company' => 'Bot Co', 'email' => 'bot@x.test', 'website' => 'http://spam'])));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM organizations WHERE name = 'Bot Co'"), 'honeypot');
        Settings::setPlatform('registration.enabled', '0');
        Settings::flush();
    },
];
