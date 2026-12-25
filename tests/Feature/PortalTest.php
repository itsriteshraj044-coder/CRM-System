<?php
use App\Core\DB;
use App\Core\RateLimiter;
use App\Core\Settings;
use App\Services\Portal;

/**
 * Customer Portal: settings, magic-link sign-in (no enumeration, single use, expiry, org-bound), record isolation
 * between clients, internal notes hidden, client replies / new tickets, and separation from staff sessions.
 */

/** Seed (once) the portal fixtures in org A (and a contact in org B) and switch both portals on. */
$portalSeed = function (array $fx): array {
    static $data = null;
    foreach ([$fx['orgA'], $fx['orgB']] as $org) {
        Settings::setOrg('portal.enabled', '1', $org);
        Settings::setOrg('portal.sections', array_keys(Portal::SECTIONS), $org);
        Settings::setOrg('portal.allow_new_tickets', '1', $org);
    }
    DB::delete('organization_modules', ['module' => 'portal', 'organization_id' => $fx['orgA']]);
    // Fresh rate-limit windows for the sign-in requests of each test
    RateLimiter::clear(Portal::ipKey('127.0.0.1'));
    foreach (DB::column('SELECT slug FROM organizations WHERE id IN (?, ?)', [$fx['orgA'], $fx['orgB']]) as $s) {
        RateLimiter::clear('throttle:127.0.0.1:/portal/' . $s . '/login');
        RateLimiter::clear('throttle:127.0.0.1:/portal/' . $s . '/home');
        RateLimiter::clear('throttle:127.0.0.1:/portal/' . $s);
    }
    foreach (['portal.client@example.test', 'portal.other@example.test', 'portal.contact@example.test', 'nobody@example.test', 'portal.bonly@example.test'] as $em) {
        RateLimiter::clear(Portal::emailKey($fx['orgA'], $em));
        RateLimiter::clear(Portal::emailKey($fx['orgB'], $em));
    }
    App\Core\Modules::flush();
    Settings::flush();
    if ($data) {
        return $data;
    }
    $a = $fx['orgA'];
    $now = DB::now();
    $slugA = (string) DB::value('SELECT slug FROM organizations WHERE id = ?', [$a]);
    $slugB = (string) DB::value('SELECT slug FROM organizations WHERE id = ?', [$fx['orgB']]);
    $cust = fn (string $name, string $email) => DB::insert('customers', ['organization_id' => $a, 'name' => $name, 'email' => $email, 'created_at' => $now, 'updated_at' => $now]);
    $c1 = $cust('Portal Client Ltd', 'Portal.Client@Example.test');
    $c2 = $cust('Portal Other Ltd', 'portal.other@example.test');
    $contactB = DB::insert('contacts', ['organization_id' => $fx['orgB'], 'first_name' => 'Bea', 'last_name' => 'Only', 'email' => 'portal.bonly@example.test', 'created_at' => $now, 'updated_at' => $now]);
    $doc = function (string $number, string $type, string $status, int $customer) use ($a, $now) {
        $token = bin2hex(random_bytes(24));
        DB::insert('sales_documents', [
            'organization_id' => $a, 'type' => $type, 'number' => $number, 'status' => $status, 'customer_id' => $customer,
            'issue_date' => gmdate('Y-m-d'), 'due_date' => gmdate('Y-m-d', time() + 14 * 86400), 'currency' => 'USD',
            'subtotal' => 1000, 'total' => 1000, 'amount_paid' => $status === 'partially_paid' ? 250 : 0,
            'public_token' => $token, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return $token;
    };
    $invToken = $doc('PTL-INV-001', 'invoice', 'partially_paid', $c1);
    $quoteToken = $doc('PTL-QT-001', 'quote', 'sent', $c1);
    $doc('PTL-INV-DRAFT', 'invoice', 'draft', $c1);
    $doc('PTL-INV-VOID', 'invoice', 'void', $c1);
    $doc('PTL-INV-OTHER', 'invoice', 'sent', $c2);
    $ticket = fn (string $number, string $subject, ?int $customer, ?string $email, string $status = 'open') => DB::insert('tickets', [
        'organization_id' => $a, 'number' => $number, 'subject' => $subject, 'description' => 'Description of ' . $subject,
        'customer_id' => $customer, 'requester_email' => $email, 'priority' => 'medium', 'status' => $status, 'channel' => 'email',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $t1 = $ticket('TK-8001', 'Portal own ticket', $c1, null, 'pending');
    $t2 = $ticket('TK-8002', 'Portal other ticket', $c2, 'portal.other@example.test');
    $t3 = $ticket('TK-8003', 'Portal emailed ticket', null, 'PORTAL.CLIENT@example.test');
    DB::insert('ticket_replies', ['organization_id' => $a, 'ticket_id' => $t1, 'user_id' => $fx['adminA'], 'body' => 'Public answer from support', 'is_internal' => 0, 'created_at' => $now]);
    DB::insert('ticket_replies', ['organization_id' => $a, 'ticket_id' => $t1, 'user_id' => $fx['adminA'], 'body' => 'SECRET internal note about this client', 'is_internal' => 1, 'created_at' => $now]);
    return $data = compact('slugA', 'slugB', 'c1', 'c2', 'contactB', 'invToken', 'quoteToken', 't1', 't2', 't3');
};

/** Request a sign-in link over HTTP; returns [response, token|null] (token taken from the captured email). */
$portalRequestLink = function (TestClient $c, string $slug, string $email): array {
    $before = count(App\Services\Comm\Mailer::$fakeOutbox ?? []);
    $r = $c->post('/portal/' . $slug . '/login', ['email' => $email]);
    $token = null;
    foreach (array_slice(App\Services\Comm\Mailer::$fakeOutbox ?? [], $before) as $m) {
        if (preg_match('#/portal/' . preg_quote($slug, '#') . '/auth/([a-f0-9]{64})#', $m['html'], $mm)) {
            $token = $mm[1];
        }
    }
    return [$r, $token];
};

/** Sign in to a portal as $email (fresh session) and assert the landing redirect. */
$portalLogin = function (TestClient $c, string $slug, string $email) use ($portalRequestLink): string {
    $c->logout();
    [, $token] = $portalRequestLink($c, $slug, $email);
    Assert::true($token !== null, "sign-in link emailed to $email");
    Assert::redirectTo('/portal/' . $slug . '/home', $c->post('/portal/' . $slug . '/auth/' . $token));
    return $token;
};

return [
    'org admin saves portal settings; the portal shows them; others cannot manage it' => function (TestClient $c, array $fx) use ($portalSeed) {
        $d = $portalSeed($fx);
        $c->loginAs($fx['adminA']);
        $page = $c->get('/portal-settings');
        Assert::status(200, $page);
        Assert::contains('/portal/' . $d['slugA'], $page->body, 'portal URL shown');
        $r = $c->post('/portal-settings', ['enabled' => '1', 'headline' => 'Hello from Org A', 'welcome' => 'Your documents live here.', 'sections' => ['invoices', 'tickets', 'bogus'], 'allow_new_tickets' => '0']);
        Assert::redirectTo('/portal-settings', $r);
        Settings::flush();
        Assert::equals('1', Settings::org('portal.enabled', null, $fx['orgA']));
        Assert::equals('Hello from Org A', Settings::org('portal.headline', null, $fx['orgA']));
        Assert::equals(['invoices', 'tickets'], Settings::org('portal.sections', null, $fx['orgA']), 'unknown sections dropped');
        Assert::equals('0', Settings::org('portal.allow_new_tickets', null, $fx['orgA']));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE organization_id = ? AND action = 'portal.settings_updated'", [$fx['orgA']]) >= 1, 'audited');

        $c->logout();
        $login = $c->get('/portal/' . $d['slugA']);
        Assert::status(200, $login);
        Assert::contains('Hello from Org A', $login->body);
        Assert::contains('Org A', $login->body, 'org branding');

        // Sales executives have no portal.manage permission
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->get('/portal-settings'));
        Assert::status(403, $c->post('/portal-settings', ['enabled' => '0']));
        Settings::flush();
        Assert::equals('1', Settings::org('portal.enabled', null, $fx['orgA']), 'unchanged');
    },

    'portal answers 404 when disabled, when the module is off and for unknown slugs' => function (TestClient $c, array $fx) use ($portalSeed) {
        $d = $portalSeed($fx);
        Assert::status(200, $c->get('/portal/' . $d['slugA']));
        Settings::setOrg('portal.enabled', '0', $fx['orgA']);
        Assert::status(404, $c->get('/portal/' . $d['slugA']));
        Assert::status(404, $c->post('/portal/' . $d['slugA'] . '/login', ['email' => 'portal.client@example.test']));
        Settings::setOrg('portal.enabled', '1', $fx['orgA']);
        DB::upsert('organization_modules', ['organization_id' => $fx['orgA'], 'module' => 'portal', 'is_enabled' => 0], ['is_enabled']);
        Assert::status(404, $c->get('/portal/' . $d['slugA']));
        DB::delete('organization_modules', ['module' => 'portal', 'organization_id' => $fx['orgA']]);
        Assert::status(200, $c->get('/portal/' . $d['slugA']));
        Assert::status(404, $c->get('/portal/no-such-org-here'));
    },

    'magic link is only sent for a known email and the response is identical for unknown ones' => function (TestClient $c, array $fx) use ($portalSeed, $portalRequestLink) {
        $d = $portalSeed($fx);
        $slug = $d['slugA'];
        // Known customer email, different case
        [$known, $token] = $portalRequestLink($c, $slug, '  PORTAL.client@example.TEST ');
        Assert::redirectTo('/portal/' . $slug, $known);
        Assert::true($token !== null, 'link emailed');
        $knownPage = $c->followRedirect();
        Assert::contains(App\Controllers\PortalController::SENT_MESSAGE, $knownPage->body);
        $row = DB::first('SELECT * FROM portal_login_tokens WHERE organization_id = ? AND email = ? ORDER BY id DESC LIMIT 1', [$fx['orgA'], 'portal.client@example.test']);
        Assert::true($row !== null, 'token row stored');
        Assert::equals(hash('sha256', $token), $row['token_hash'], 'only the hash is stored');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM portal_login_tokens WHERE token_hash = ?', [$token]), 'plain token never stored');
        Assert::true(abs(strtotime($row['expires_at'] . ' UTC') - time() - 1800) <= 10, 'expires in 30 minutes');

        // Unknown email, and an email that only exists in org B: same redirect, same page, no mail, no token
        foreach (['nobody@example.test', 'portal.bonly@example.test'] as $email) {
            $tokensBefore = (int) DB::value('SELECT COUNT(*) FROM portal_login_tokens');
            [$unknown, $none] = $portalRequestLink($c, $slug, $email);
            Assert::equals($known->status, $unknown->status, 'same status');
            Assert::equals($known->headers['Location'] ?? '', $unknown->headers['Location'] ?? '', 'same redirect');
            Assert::true($none === null, "no link for $email");
            Assert::equals(0, count(array_filter(App\Services\Comm\Mailer::$fakeOutbox, fn ($m) => $m['to'] === $email)), "nothing mailed to $email");
            Assert::equals($tokensBefore, (int) DB::value('SELECT COUNT(*) FROM portal_login_tokens'), 'no token row');
            Assert::equals($knownPage->body, $c->followRedirect()->body, 'identical page');
        }
        // Invalid input is a validation message, not a different "sent" answer
        $bad = $c->post('/portal/' . $slug . '/login', ['email' => 'not-an-email']);
        Assert::redirectTo('/portal/' . $slug, $bad);

        // Per-email limit is silent: after EMAIL_MAX requests no more links, same answer
        RateLimiter::clear(Portal::emailKey($fx['orgA'], 'portal.client@example.test'));
        $sent = 0;
        for ($i = 0; $i < Portal::EMAIL_MAX + 2; $i++) {
            [$r, $tk] = $portalRequestLink($c, $slug, 'portal.client@example.test');
            Assert::redirectTo('/portal/' . $slug, $r);
            $sent += $tk !== null ? 1 : 0;
        }
        Assert::equals(Portal::EMAIL_MAX, $sent, 'per-email rate limit');
        Assert::contains(App\Controllers\PortalController::SENT_MESSAGE, $c->followRedirect()->body, 'same message when limited');
    },

    'sign-in link is single use and expires' => function (TestClient $c, array $fx) use ($portalSeed, $portalRequestLink) {
        $d = $portalSeed($fx);
        $slug = $d['slugA'];
        [, $token] = $portalRequestLink($c, $slug, 'portal.client@example.test');
        $landing = $c->get('/portal/' . $slug . '/auth/' . $token); // a link scanner's GET must not use up the token
        Assert::status(200, $landing);
        Assert::contains('Continue', $landing->body);
        Assert::redirectTo('/portal/' . $slug . '/home', $c->post('/portal/' . $slug . '/auth/' . $token));
        $identity = App\Core\Session::get(Portal::SESSION_KEY);
        Assert::equals($fx['orgA'], (int) $identity['org_id']);
        Assert::equals('portal.client@example.test', $identity['email']);
        Assert::true(in_array($d['c1'], $identity['customer_ids'], true), 'customer id in identity');
        Assert::status(200, $c->get('/portal/' . $slug . '/home'));
        Assert::true(DB::value('SELECT used_at FROM portal_login_tokens WHERE token_hash = ?', [hash('sha256', $token)]) !== null, 'marked used');

        // Second use (new browser) fails
        $c->logout();
        Assert::redirectTo('/portal/' . $slug, $c->post('/portal/' . $slug . '/auth/' . $token));
        Assert::true(App\Core\Session::get(Portal::SESSION_KEY) === null, 'no identity after reuse');
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/home'));

        // Expired link fails
        [, $token2] = $portalRequestLink($c, $slug, 'portal.client@example.test');
        DB::query('UPDATE portal_login_tokens SET expires_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 60), hash('sha256', $token2)]);
        Assert::redirectTo('/portal/' . $slug, $c->post('/portal/' . $slug . '/auth/' . $token2));
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/home'));
        // Garbage token
        Assert::redirectTo('/portal/' . $slug, $c->post('/portal/' . $slug . '/auth/' . str_repeat('ab', 32)));

        // Absolute session lifetime
        [, $token3] = $portalRequestLink($c, $slug, 'portal.client@example.test');
        $c->post('/portal/' . $slug . '/auth/' . $token3);
        $id = App\Core\Session::get(Portal::SESSION_KEY);
        $id['started_at'] = time() - Portal::SESSION_TTL - 5;
        App\Core\Session::put(Portal::SESSION_KEY, $id);
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/home'), 'expired portal session');

        // Logout
        $c->post('/portal/' . $slug . '/auth/' . $portalRequestLink($c, $slug, 'portal.client@example.test')[1]);
        Assert::status(200, $c->get('/portal/' . $slug . '/home'));
        Assert::redirectTo('/portal/' . $slug, $c->post('/portal/' . $slug . '/logout'));
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/home'));
    },

    'portal session sees only its own invoices, quotes and tickets; internal notes never shown' => function (TestClient $c, array $fx) use ($portalSeed, $portalLogin) {
        $d = $portalSeed($fx);
        $slug = $d['slugA'];
        $portalLogin($c, $slug, 'portal.client@example.test');
        $home = $c->get('/portal/' . $slug . '/home');
        Assert::status(200, $home);
        Assert::contains('PTL-INV-001', $home->body);
        Assert::contains('/q/' . $d['invToken'], $home->body, 'link to the invoice share page');
        Assert::contains('/q/' . $d['quoteToken'], $home->body, 'link to the quote share page');
        Assert::contains('750', $home->body, 'balance due shown');
        Assert::notContains('PTL-INV-DRAFT', $home->body, 'drafts hidden');
        Assert::notContains('PTL-INV-VOID', $home->body, 'void hidden');
        Assert::notContains('PTL-INV-OTHER', $home->body, "another customer's invoice hidden");
        Assert::contains('Portal own ticket', $home->body);
        Assert::contains('Portal emailed ticket', $home->body, 'ticket matched by requester email');
        Assert::notContains('Portal other ticket', $home->body);

        $show = $c->get('/portal/' . $slug . '/tickets/' . $d['t1']);
        Assert::status(200, $show);
        Assert::contains('Public answer from support', $show->body);
        Assert::notContains('SECRET internal note', $show->body, 'internal note hidden');
        Assert::status(404, $c->get('/portal/' . $slug . '/tickets/' . $d['t2']), "another client's ticket");
        Assert::status(404, $c->post('/portal/' . $slug . '/tickets/' . $d['t2'] . '/reply', ['body' => 'Sneaky']));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ? AND body = ?', [$d['t2'], 'Sneaky']));

        // The other client sees their own data only
        $portalLogin($c, $slug, 'portal.other@example.test');
        $other = $c->get('/portal/' . $slug . '/home');
        Assert::contains('PTL-INV-OTHER', $other->body);
        Assert::notContains('PTL-INV-001', $other->body);
        Assert::notContains('Portal own ticket', $other->body);
        Assert::status(404, $c->get('/portal/' . $slug . '/tickets/' . $d['t1']));

        // Sections switched off are not shown
        Settings::setOrg('portal.sections', ['tickets'], $fx['orgA']);
        $only = $c->get('/portal/' . $slug . '/home');
        Assert::notContains('PTL-INV-OTHER', $only->body, 'invoices section off');
        Assert::contains('Portal other ticket', $only->body);
    },

    'an org A link or session cannot be used on the org B portal' => function (TestClient $c, array $fx) use ($portalSeed, $portalRequestLink) {
        $d = $portalSeed($fx);
        [, $token] = $portalRequestLink($c, $d['slugA'], 'portal.client@example.test');
        Assert::redirectTo('/portal/' . $d['slugB'], $c->post('/portal/' . $d['slugB'] . '/auth/' . $token));
        Assert::true(App\Core\Session::get(Portal::SESSION_KEY) === null, 'no identity');
        Assert::true(DB::value('SELECT used_at FROM portal_login_tokens WHERE token_hash = ?', [hash('sha256', $token)]) === null, 'token not consumed by the wrong org');
        // Still valid on its own organization
        Assert::redirectTo('/portal/' . $d['slugA'] . '/home', $c->post('/portal/' . $d['slugA'] . '/auth/' . $token));
        // ...but that session does not open org B
        Assert::redirectTo('/portal/' . $d['slugB'], $c->get('/portal/' . $d['slugB'] . '/home'));
        Assert::status(200, $c->get('/portal/' . $d['slugB']), 'org B shows its login page');
        Assert::redirectTo('/portal/' . $d['slugB'], $c->get('/portal/' . $d['slugB'] . '/tickets/' . $d['t1']));
    },

    'client reply is stored with user_id NULL and clients can open tickets when allowed' => function (TestClient $c, array $fx) use ($portalSeed, $portalLogin) {
        $d = $portalSeed($fx);
        $slug = $d['slugA'];
        $portalLogin($c, $slug, 'portal.client@example.test');
        $r = $c->post('/portal/' . $slug . '/tickets/' . $d['t1'] . '/reply', ['body' => 'Thanks, here is more detail']);
        Assert::redirectTo('/portal/' . $slug . '/tickets/' . $d['t1'], $r);
        $reply = DB::first('SELECT * FROM ticket_replies WHERE ticket_id = ? ORDER BY id DESC LIMIT 1', [$d['t1']]);
        Assert::equals('Thanks, here is more detail', $reply['body']);
        Assert::true($reply['user_id'] === null, 'requester reply has no user');
        Assert::equals(0, (int) $reply['is_internal']);
        Assert::equals($fx['orgA'], (int) $reply['organization_id']);
        Assert::equals('open', DB::value('SELECT status FROM tickets WHERE id = ?', [$d['t1']]), 'pending ticket back to open');
        Assert::contains('Thanks, here is more detail', $c->get('/portal/' . $slug . '/tickets/' . $d['t1'])->body);
        // Empty reply rejected
        Assert::redirectTo('/portal/' . $slug . '/tickets/' . $d['t1'], $c->post('/portal/' . $slug . '/tickets/' . $d['t1'] . '/reply', ['body' => '']));

        // New ticket
        $r = $c->post('/portal/' . $slug . '/tickets', ['subject' => 'Portal new ticket please', 'description' => 'Something broke']);
        $t = DB::first('SELECT * FROM tickets WHERE organization_id = ? AND subject = ?', [$fx['orgA'], 'Portal new ticket please']);
        Assert::true($t !== null, 'ticket created');
        Assert::redirectTo('/portal/' . $slug . '/tickets/' . $t['id'], $r);
        Assert::true((bool) preg_match('/^TK-\d{4,}$/', $t['number']), 'helpdesk number: ' . $t['number']);
        Assert::equals('medium', $t['priority']);
        Assert::equals('web', $t['channel']);
        Assert::equals('open', $t['status']);
        Assert::equals('portal.client@example.test', $t['requester_email']);
        Assert::equals($d['c1'], (int) $t['customer_id']);
        Assert::true($t['created_by'] === null, 'not created by a staff user');
        Assert::true(abs(strtotime($t['due_at'] . ' UTC') - strtotime($t['created_at'] . ' UTC') - 24 * 3600) <= 5, 'medium SLA');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND url = ?", [$fx['adminA'], '/tickets/' . $t['id']]) >= 1, 'admins notified');

        // Not allowed => 404, nothing created
        Settings::setOrg('portal.allow_new_tickets', '0', $fx['orgA']);
        Assert::status(404, $c->post('/portal/' . $slug . '/tickets', ['subject' => 'Portal blocked ticket', 'description' => 'x']));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM tickets WHERE subject = ?', ['Portal blocked ticket']));
        Assert::notContains('Submit ticket', $c->get('/portal/' . $slug . '/home')->body, 'form hidden');
    },

    'portal sign-in never creates a staff session and a staff session never opens the portal' => function (TestClient $c, array $fx) use ($portalSeed, $portalLogin, $portalRequestLink) {
        $d = $portalSeed($fx);
        $slug = $d['slugA'];
        $portalLogin($c, $slug, 'portal.client@example.test');
        App\Core\Auth::flush();
        Assert::true(App\Core\Session::get('auth_user_id') === null, 'no staff id in session');
        Assert::true(!App\Core\Auth::check(), 'Auth::check() is false');
        Assert::redirectTo('/login', $c->get('/dashboard'));
        Assert::redirectTo('/login', $c->get('/tickets/' . $d['t1']));

        // An admin's email address is not a client: no link
        [, $adminToken] = $portalRequestLink($c, $slug, 'admin@a.test');
        Assert::true($adminToken === null, 'staff email gets no portal link');

        // Staff session (org A admin) does not open the portal
        $c->loginAs($fx['adminA']);
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/home'));
        Assert::redirectTo('/portal/' . $slug, $c->get('/portal/' . $slug . '/tickets/' . $d['t1']));
        Assert::redirectTo('/portal/' . $slug, $c->post('/portal/' . $slug . '/tickets', ['subject' => 'Staff via portal', 'description' => 'x']));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM tickets WHERE subject = ?', ['Staff via portal']));
    },
];
