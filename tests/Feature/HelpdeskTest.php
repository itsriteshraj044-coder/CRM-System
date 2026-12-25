<?php
use App\Core\DB;

/**
 * Creates (once) a role in org A with the given data scope and permissions, and a user holding it.
 * The default sales-executive role has no tickets.* permissions, so helpdesk agents are made here.
 */
$helpdeskMakeUser = function (array $fx, string $roleSlug, string $scope, array $perms, string $email, string $name): int {
    $org = $fx['orgA'];
    $roleId = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [$org, $roleSlug]);
    if (!$roleId) {
        $roleId = DB::insert('roles', ['organization_id' => $org, 'name' => $roleSlug, 'slug' => $roleSlug, 'data_scope' => $scope, 'is_admin' => 0, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        foreach ($perms as $perm) {
            DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE `key` = ?', [$roleId, $perm]);
        }
    }
    $userId = (int) DB::value('SELECT id FROM users WHERE email = ?', [$email]);
    if (!$userId) {
        $userId = DB::insert('users', ['organization_id' => $org, 'role_id' => $roleId, 'name' => $name, 'email' => $email, 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'calendar_token' => bin2hex(random_bytes(12)), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    }
    return $userId;
};

/** Create a ticket over HTTP as the currently logged-in user and return its row. */
$helpdeskCreate = function (TestClient $c, array $data): array {
    $r = $c->post('/tickets', $data + ['priority' => 'medium', 'channel' => 'web']);
    $t = DB::first('SELECT * FROM tickets WHERE subject = ? ORDER BY id DESC LIMIT 1', [$data['subject']]);
    Assert::true($t !== null, 'ticket created: ' . $data['subject'] . ' (HTTP ' . $r->status . ' ' . ($r->headers['Location'] ?? '') . ')');
    Assert::redirectTo('/tickets/' . $t['id'], $r);
    return $t;
};

$helpdeskOutboxTo = fn (string $email): array => array_values(array_filter(App\Services\Comm\Mailer::$fakeOutbox ?? [], fn ($m) => $m['to'] === $email));

return [
    'create ticket gets a per-org number, SLA due time, audit entry and assignee notification' => function (TestClient $c, array $fx) use ($helpdeskCreate) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/tickets/create'));
        $t1 = $helpdeskCreate($c, ['subject' => 'HD Printer on fire', 'description' => 'Smoke everywhere', 'requester_name' => 'Pat Customer',
            'requester_email' => 'Pat@Customer.test', 'priority' => 'urgent', 'channel' => 'email', 'category' => 'Technical', 'assigned_to' => $fx['managerA']]);
        Assert::equals($fx['orgA'], (int) $t1['organization_id']);
        Assert::true((bool) preg_match('/^TK-\d{4,}$/', $t1['number']), 'number format TK-0001: ' . $t1['number']);
        Assert::equals('open', $t1['status']);
        Assert::equals('pat@customer.test', $t1['requester_email']);
        Assert::equals($fx['managerA'], (int) $t1['assigned_to']);
        Assert::true(abs(strtotime($t1['due_at'] . ' UTC') - strtotime($t1['created_at'] . ' UTC') - 4 * 3600) <= 5, 'urgent SLA = 4h');
        Assert::true($t1['first_response_at'] === null, 'no first response yet');

        $t2 = $helpdeskCreate($c, ['subject' => 'HD Second ticket', 'priority' => 'low']);
        Assert::equals((int) substr($t1['number'], 3) + 1, (int) substr($t2['number'], 3), 'numbers are sequential per org');
        Assert::true(abs(strtotime($t2['due_at'] . ' UTC') - strtotime($t2['created_at'] . ' UTC') - 72 * 3600) <= 5, 'low SLA = 72h');
        Assert::true($t2['assigned_to'] === null, 'admin (can assign) may leave a ticket unassigned');

        // Org B numbering is independent and starts from its own counter
        $c->loginAs($fx['adminB']);
        $b = $helpdeskCreate($c, ['subject' => 'HD Org B ticket']);
        Assert::equals($fx['orgB'], (int) $b['organization_id']);
        Assert::equals('TK-0001', $b['number'], 'org B starts at TK-0001');

        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.created' AND entity_type = 'ticket' AND entity_id = ?", [$t1['id']]), 'audited');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'ticket.assigned' AND url = ?", [$fx['managerA'], '/tickets/' . $t1['id']]), 'assignee notified');

        $c->loginAs($fx['adminA']);
        $list = $c->get('/tickets');
        Assert::status(200, $list);
        Assert::contains($t1['number'], $list->body);
        Assert::contains('HD Printer on fire', $list->body);
        Assert::notContains('HD Org B ticket', $list->body);
        foreach (['?view=mine', '?view=unassigned', '?view=overdue', '?view=done', '?q=Printer', '?status=pending', '?priority=urgent', '?assignee=none', '?category=Technical', '?page=2'] as $q) {
            Assert::status(200, $c->get('/tickets' . $q), "list $q");
        }
        Assert::contains('HD Printer on fire', $c->get('/tickets?q=Printer&priority=urgent')->body);
        Assert::notContains('HD Printer on fire', $c->get('/tickets?view=unassigned')->body, 'assigned ticket not in unassigned tab');
        $show = $c->get('/tickets/' . $t1['id']);
        Assert::status(200, $show);
        Assert::contains('Smoke everywhere', $show->body);
        Assert::contains('Pat Customer', $show->body);
        // validation: subject required
        $r = $c->post('/tickets', ['subject' => '', 'priority' => 'medium']);
        Assert::true($r->isRedirect(), 'validation redirects back');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM tickets WHERE subject = ''"));
    },

    'public reply sets first response and emails the requester; internal notes are never emailed' => function (TestClient $c, array $fx) use ($helpdeskCreate, $helpdeskOutboxTo) {
        $c->loginAs($fx['adminA']);
        $email = 'requester-' . bin2hex(random_bytes(4)) . '@customer.test';
        $t = $helpdeskCreate($c, ['subject' => 'HD Reply flow', 'requester_name' => 'Rae Requester', 'requester_email' => $email, 'priority' => 'high', 'assigned_to' => $fx['managerA']]);

        $r = $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Top secret internal note', 'is_internal' => '1', 'notify_requester' => '1']);
        Assert::redirectTo('/tickets/' . $t['id'], $r);
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ? AND is_internal = 1', [$t['id']]));
        Assert::true(DB::value('SELECT first_response_at FROM tickets WHERE id = ?', [$t['id']]) === null, 'internal note is not a first response');
        Assert::equals(0, count($helpdeskOutboxTo($email)), 'internal note not emailed');

        $r = $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Hello Rae, we are on it.', 'notify_requester' => '1']);
        Assert::redirectTo('/tickets/' . $t['id'], $r);
        $first = DB::value('SELECT first_response_at FROM tickets WHERE id = ?', [$t['id']]);
        Assert::true($first !== null, 'public reply sets first_response_at');
        $mails = $helpdeskOutboxTo($email);
        Assert::equals(1, count($mails), 'public reply emailed once');
        Assert::contains('we are on it', $mails[0]['html']);
        Assert::contains($t['number'], $mails[0]['subject']);
        Assert::notContains('Top secret', $mails[0]['html'], 'internal note text never leaks into the email');

        // A later public reply keeps the original first response time; without the email box ticked nothing is sent
        $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Follow-up without email']);
        Assert::equals($first, DB::value('SELECT first_response_at FROM tickets WHERE id = ?', [$t['id']]));
        Assert::equals(1, count($helpdeskOutboxTo($email)), 'no email when not requested');
        Assert::equals(3, (int) DB::value('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ?', [$t['id']]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'ticket.reply'", [$fx['managerA']]) >= 1, 'assignee notified of reply');

        $show = $c->get('/tickets/' . $t['id']);
        Assert::contains('Top secret internal note', $show->body);
        Assert::contains('Internal note', $show->body);
        // reply with a status change
        $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Waiting for your answer', 'set_status' => 'pending']);
        Assert::equals('pending', DB::value('SELECT status FROM tickets WHERE id = ?', [$t['id']]));
    },

    'resolve, close and reopen maintain timestamps; priority change moves the SLA' => function (TestClient $c, array $fx) use ($helpdeskCreate) {
        $c->loginAs($fx['adminA']);
        $t = $helpdeskCreate($c, ['subject' => 'HD Lifecycle', 'priority' => 'medium']);
        $id = (int) $t['id'];

        Assert::redirectTo('/tickets/' . $id, $c->post("/tickets/$id", ['status' => 'resolved']));
        $row = DB::first('SELECT * FROM tickets WHERE id = ?', [$id]);
        Assert::equals('resolved', $row['status']);
        Assert::true($row['resolved_at'] !== null, 'resolved_at set');
        Assert::true($row['closed_at'] === null);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.status_changed' AND entity_id = ?", [$id]));
        Assert::status(200, $c->get('/tickets?view=done'));
        Assert::contains('HD Lifecycle', $c->get('/tickets?view=done')->body);
        Assert::notContains('HD Lifecycle', $c->get('/tickets')->body, 'resolved ticket leaves the open list');

        $c->post("/tickets/$id", ['status' => 'open']);
        $row = DB::first('SELECT * FROM tickets WHERE id = ?', [$id]);
        Assert::equals('open', $row['status']);
        Assert::true($row['resolved_at'] === null, 'reopening clears resolved_at');

        $c->post("/tickets/$id", ['status' => 'closed']);
        $row = DB::first('SELECT * FROM tickets WHERE id = ?', [$id]);
        Assert::true($row['closed_at'] !== null && $row['resolved_at'] !== null, 'closing stamps closed_at and resolved_at');
        $c->post("/tickets/$id", ['status' => 'pending']);
        $row = DB::first('SELECT * FROM tickets WHERE id = ?', [$id]);
        Assert::true($row['closed_at'] === null && $row['resolved_at'] === null, 'reopen from closed clears both');

        $c->post("/tickets/$id", ['priority' => 'urgent', 'category' => 'Billing']);
        $row = DB::first('SELECT * FROM tickets WHERE id = ?', [$id]);
        Assert::equals('urgent', $row['priority']);
        Assert::equals('Billing', $row['category']);
        Assert::true(abs(strtotime($row['due_at'] . ' UTC') - strtotime($row['created_at'] . ' UTC') - 4 * 3600) <= 5, 'SLA recomputed from creation time');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.updated' AND entity_id = ?", [$id]));

        // invalid status rejected
        $c->post("/tickets/$id", ['status' => 'exploded']);
        Assert::equals('pending', DB::value('SELECT status FROM tickets WHERE id = ?', [$id]));

        // assign + delete
        $c->post("/tickets/$id", ['assigned_to' => $fx['managerA']]);
        Assert::equals($fx['managerA'], (int) DB::value('SELECT assigned_to FROM tickets WHERE id = ?', [$id]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.assigned' AND entity_id = ?", [$id]));
        Assert::redirectTo('/tickets', $c->post("/tickets/$id/delete"));
        Assert::true(DB::value('SELECT deleted_at FROM tickets WHERE id = ?', [$id]) !== null, 'soft deleted');
        Assert::status(404, $c->get("/tickets/$id"));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.deleted' AND entity_id = ?", [$id]));
    },

    'another organization gets 404 for a ticket and cannot change it' => function (TestClient $c, array $fx) use ($helpdeskCreate) {
        $c->loginAs($fx['adminA']);
        $t = $helpdeskCreate($c, ['subject' => 'HD Org A private', 'requester_email' => 'private@a-customer.test']);
        $id = (int) $t['id'];
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get("/tickets/$id"));
        Assert::status(404, $c->post("/tickets/$id", ['status' => 'closed']));
        Assert::status(404, $c->post("/tickets/$id/reply", ['body' => 'Injected']));
        Assert::status(404, $c->post("/tickets/$id/delete"));
        Assert::notContains('HD Org A private', $c->get('/tickets?q=private')->body);
        Assert::equals('open', DB::value('SELECT status FROM tickets WHERE id = ?', [$id]));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ?', [$id]));
        Assert::true(DB::value('SELECT deleted_at FROM tickets WHERE id = ?', [$id]) === null);
        // org B cannot link org A's contact or assign to org A's users
        $contactA = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'Alien', 'last_name' => 'Contact', 'email' => 'alien@a.test', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post('/tickets', ['subject' => 'HD Cross link', 'priority' => 'low', 'contact_id' => $contactA, 'assigned_to' => $fx['adminA']]);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM tickets WHERE subject = 'HD Cross link'"), 'foreign ids rejected');
    },

    'own-scope agent sees only own tickets and cannot assign' => function (TestClient $c, array $fx) use ($helpdeskMakeUser, $helpdeskCreate) {
        $perms = ['tickets.view', 'tickets.create', 'tickets.edit'];
        $agent1 = $helpdeskMakeUser($fx, 'hd-test-agent', 'own', $perms, 'hd-agent1@a.test', 'Alice Agent');
        $agent2 = $helpdeskMakeUser($fx, 'hd-test-agent', 'own', $perms, 'hd-agent2@a.test', 'Bert Agent');

        $c->loginAs($fx['adminA']);
        $theirs = $helpdeskCreate($c, ['subject' => 'HD Colleague ticket', 'assigned_to' => $agent2]);
        $unassigned = $helpdeskCreate($c, ['subject' => 'HD Nobody ticket']);

        $c->loginAs($agent1);
        Assert::status(200, $c->get('/tickets'));
        Assert::status(404, $c->get('/tickets/' . $theirs['id']), 'colleague ticket invisible');
        Assert::status(404, $c->get('/tickets/' . $unassigned['id']), 'unassigned invisible without tickets.assign');
        Assert::status(404, $c->post('/tickets/' . $theirs['id'] . '/reply', ['body' => 'Sneaky']));
        $list = $c->get('/tickets?q=HD');
        Assert::notContains('HD Colleague ticket', $list->body);
        Assert::notContains('HD Nobody ticket', $list->body);

        // creating forces ownership to self even if another assignee is posted
        $mine = $helpdeskCreate($c, ['subject' => 'HD Agent own ticket', 'assigned_to' => $agent2]);
        Assert::equals($agent1, (int) $mine['assigned_to']);
        Assert::status(200, $c->get('/tickets/' . $mine['id']));
        Assert::contains('HD Agent own ticket', $c->get('/tickets')->body);
        // reassigning needs tickets.assign
        Assert::status(403, $c->post('/tickets/' . $mine['id'], ['assigned_to' => $agent2]));
        Assert::equals($agent1, (int) DB::value('SELECT assigned_to FROM tickets WHERE id = ?', [$mine['id']]));
        // but status changes are fine
        $c->post('/tickets/' . $mine['id'], ['status' => 'resolved']);
        Assert::equals('resolved', DB::value('SELECT status FROM tickets WHERE id = ?', [$mine['id']]));
        // no delete permission
        Assert::status(403, $c->post('/tickets/' . $mine['id'] . '/delete'));

        // A user with tickets.assign (support-executive style) also sees unassigned tickets
        $lead = $helpdeskMakeUser($fx, 'hd-test-lead', 'own', ['tickets.view', 'tickets.edit', 'tickets.assign'], 'hd-lead@a.test', 'Lena Lead');
        $c->loginAs($lead);
        Assert::status(200, $c->get('/tickets/' . $unassigned['id']));
        Assert::status(404, $c->get('/tickets/' . $theirs['id']));
        Assert::contains('HD Nobody ticket', $c->get('/tickets?view=unassigned')->body);
    },

    'users without tickets.view are denied' => function (TestClient $c, array $fx) use ($helpdeskCreate) {
        $c->loginAs($fx['adminA']);
        $t = $helpdeskCreate($c, ['subject' => 'HD Denied ticket', 'assigned_to' => $fx['salesA']]);
        $c->loginAs($fx['salesA']); // sales-executive: no tickets.* permissions
        Assert::status(403, $c->get('/tickets'));
        Assert::status(403, $c->get('/tickets/create'));
        Assert::status(403, $c->get('/tickets/' . $t['id']));
        Assert::status(403, $c->post('/tickets', ['subject' => 'HD Should not exist', 'priority' => 'low']));
        Assert::status(403, $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Nope']));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM tickets WHERE subject = 'HD Should not exist'"));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id = ?', [$t['id']]));
    },

    'SLA targets can be changed by users with tickets.edit' => function (TestClient $c, array $fx) use ($helpdeskCreate, $helpdeskMakeUser) {
        $viewer = $helpdeskMakeUser($fx, 'hd-test-viewer', 'all', ['tickets.view'], 'hd-viewer@a.test', 'Vic Viewer');
        $c->loginAs($viewer);
        Assert::status(403, $c->post('/tickets/settings', ['sla_urgent' => 1, 'sla_high' => 2, 'sla_medium' => 3, 'sla_low' => 4]));
        Assert::status(200, $c->get('/tickets'));

        $c->loginAs($fx['adminA']);
        Assert::redirectTo('/tickets', $c->post('/tickets/settings', ['sla_urgent' => 2, 'sla_high' => 6, 'sla_medium' => 12, 'sla_low' => 48]));
        $t = $helpdeskCreate($c, ['subject' => 'HD Custom SLA', 'priority' => 'urgent']);
        Assert::true(abs(strtotime($t['due_at'] . ' UTC') - strtotime($t['created_at'] . ' UTC') - 2 * 3600) <= 5, 'custom urgent SLA = 2h');
        // out of range rejected, settings unchanged
        $c->post('/tickets/settings', ['sla_urgent' => 0, 'sla_high' => 6, 'sla_medium' => 12, 'sla_low' => 48]);
        $t2 = $helpdeskCreate($c, ['subject' => 'HD Custom SLA 2', 'priority' => 'urgent']);
        Assert::true(abs(strtotime($t2['due_at'] . ' UTC') - strtotime($t2['created_at'] . ' UTC') - 2 * 3600) <= 5, 'invalid SLA ignored');
        // restore defaults for other tests
        $c->post('/tickets/settings', ['sla_urgent' => 4, 'sla_high' => 8, 'sla_medium' => 24, 'sla_low' => 72]);
        // viewer cannot reply or change status
        $c->loginAs($viewer);
        Assert::status(200, $c->get('/tickets/' . $t['id']));
        Assert::status(403, $c->post('/tickets/' . $t['id'] . '/reply', ['body' => 'Viewer reply']));
        Assert::status(403, $c->post('/tickets/' . $t['id'], ['status' => 'closed']));
    },
];
