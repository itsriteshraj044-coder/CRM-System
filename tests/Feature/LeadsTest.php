<?php
use App\Core\DB;

return [
    'admin creates, views, edits and deletes a lead with custom fields' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/leads/create'));
        $status = (int) DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order LIMIT 1', [$fx['orgA']]);
        $r = $c->post('/leads', ['first_name' => 'Lena', 'last_name' => 'Test', 'email' => 'LENA@Example.test', 'phone' => '+1 (555) 010-7788', 'priority' => 'high',
            'status_id' => $status, 'owner_id' => $fx['salesA'], 'value' => '125000', 'custom' => ['property_type' => 'Villa', 'home_loan' => '1']]);
        Assert::true($r->isRedirect(), 'redirect after create');
        $lead = DB::first("SELECT * FROM leads WHERE email = 'lena@example.test'");
        Assert::equals('Lena Test', $lead['full_name']);
        Assert::equals('+15550107788', $lead['phone']);
        Assert::equals('Villa', json_decode($lead['custom'], true)['property_type']);
        Assert::true((int) $lead['score'] > 30, 'scored');
        $r = $c->get('/leads/' . $lead['id']);
        Assert::status(200, $r);
        Assert::contains('Lena Test', $r->body);
        Assert::contains('Villa', $r->body);
        Assert::redirectTo('/leads/' . $lead['id'], $c->post('/leads/' . $lead['id'], ['full_name' => 'Lena Updated', 'email' => 'lena@example.test', 'priority' => 'low', 'status_id' => $status, 'owner_id' => $fx['salesA'], 'custom' => ['property_type' => 'Plot']]));
        Assert::equals('Lena Updated', DB::value('SELECT full_name FROM leads WHERE id = ?', [$lead['id']]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'lead.updated' AND entity_id = ?", [$lead['id']]) === 1, 'audited');
        // invalid select option rejected
        $r = $c->post('/leads/' . $lead['id'], ['full_name' => 'X', 'priority' => 'low', 'custom' => ['property_type' => 'Spaceship']]);
        Assert::true($r->isRedirect());
        Assert::equals('Plot', json_decode((string) DB::value('SELECT custom FROM leads WHERE id = ?', [$lead['id']]), true)['property_type']);
        Assert::redirectTo('/leads', $c->post('/leads/' . $lead['id'] . '/delete'));
        Assert::true(DB::value('SELECT deleted_at FROM leads WHERE id = ?', [$lead['id']]) !== null, 'soft deleted');
    },
    'list, board, filters, export and duplicate check work' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        foreach (['', '?view=uncontacted', '?temp=hot', '?owner=none', '?q=Priya', '?view=meta&platform=ig'] as $q) {
            Assert::status(200, $c->get('/leads' . $q), "list $q");
        }
        Assert::status(200, $c->get('/leads/board'));
        $csv = $c->get('/leads/export', ['format' => 'csv']);
        Assert::status(200, $csv);
        Assert::contains('Full name', $csv->body);
        $x = $c->get('/leads/export', ['format' => 'xlsx']);
        Assert::contains('spreadsheetml', $x->headers['Content-Type'] ?? '');
        Assert::xlsxContains('Full name', $x->body);
        Assert::xlsxContains('Full name', $c->get('/leads/export', ['format' => 'xls'])->body, 'old xls links still work');
        $r = $c->ajax('GET', '/leads/duplicates?email=lead' . 'L100@example.com');
        Assert::status(200, $r);
    },
    'sales exec sees only own leads, cannot assign others or export' => function (TestClient $c, array $fx) {
        $mine = App\Core\Tenant::run($fx['orgA'], fn () => App\Services\LeadService::create(['full_name' => 'Mine Lead', 'owner_id' => $fx['salesA']], ['notify' => false]));
        $theirs = App\Core\Tenant::run($fx['orgA'], fn () => App\Services\LeadService::create(['full_name' => 'Their Lead', 'owner_id' => $fx['salesA2']], ['notify' => false]));
        $c->loginAs($fx['salesA']);
        $list = $c->get('/leads?q=Lead');
        Assert::contains('Mine Lead', $list->body);
        Assert::notContains('Their Lead', $list->body);
        Assert::status(404, $c->get('/leads/' . $theirs));
        Assert::status(200, $c->get('/leads/' . $mine));
        Assert::status(403, $c->get('/leads/export'));
        Assert::status(403, $c->post('/leads/' . $mine . '/assign', ['owner_id' => $fx['salesA2']]));
        // creating a lead as sales exec forces ownership to self even if owner_id is posted
        $c->post('/leads', ['full_name' => 'Self Owned', 'priority' => 'medium', 'owner_id' => $fx['salesA2']]);
        Assert::equals($fx['salesA'], (int) DB::value("SELECT owner_id FROM leads WHERE full_name = 'Self Owned'"));
        // cannot reference another org's status
        $foreignStatus = (int) DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? LIMIT 1', [$fx['orgB']]);
        $c->post('/leads/' . $mine . '/status', ['status_id' => $foreignStatus]);
        Assert::true((int) DB::value('SELECT status_id FROM leads WHERE id = ?', [$mine]) !== $foreignStatus, 'foreign status rejected');
    },
    'status change, follow-up, log call, board move, assign, convert, merge' => function (TestClient $c, array $fx) {
        $id = App\Core\Tenant::run($fx['orgA'], fn () => App\Services\LeadService::create(['full_name' => 'Flow Lead', 'email' => 'flow@x.test', 'company_name' => 'Flow Co', 'value' => 5000], ['notify' => false]));
        $dup = App\Core\Tenant::run($fx['orgA'], fn () => App\Services\LeadService::create(['full_name' => 'Flow Dup', 'email' => 'flow@x.test', 'phone' => '+15550001111'], ['notify' => false]));
        $c->loginAs($fx['adminA']);
        $statuses = DB::column('SELECT id FROM lead_statuses WHERE organization_id = ? AND is_won = 0 AND is_lost = 0 ORDER BY sort_order', [$fx['orgA']]);
        $c->post("/leads/$id/status", ['status_id' => $statuses[1]]);
        Assert::equals($statuses[1], (int) DB::value('SELECT status_id FROM leads WHERE id = ?', [$id]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type='lead' AND subject_id=? AND type='status_change'", [$id]) === 1);
        $c->post("/leads/$id/follow-up", ['next_follow_up_at' => date('Y-m-d\TH:i', time() + 86400), 'create_task' => '1']);
        Assert::true(DB::value('SELECT next_follow_up_at FROM leads WHERE id = ?', [$id]) !== null);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE related_type='lead' AND related_id=? AND type='follow_up'", [$id]));
        $c->post("/leads/$id/log", ['type' => 'call', 'outcome' => 'Connected', 'duration' => 5, 'body' => 'Discussed pricing']);
        Assert::true(DB::value('SELECT last_contacted_at FROM leads WHERE id = ?', [$id]) !== null, 'marked contacted');
        $r = $c->ajax('POST', '/leads/board/move', ['id' => $id, 'stage_id' => $statuses[2], 'order' => [$id]]);
        Assert::status(200, $r);
        Assert::equals($statuses[2], (int) DB::value('SELECT status_id FROM leads WHERE id = ?', [$id]));
        $c->post("/leads/$id/assign", ['owner_id' => $fx['salesA2']]);
        Assert::equals($fx['salesA2'], (int) DB::value('SELECT owner_id FROM leads WHERE id = ?', [$id]));
        $c->post("/leads/$id/merge", ['duplicate_id' => $dup]);
        Assert::equals('+15550001111', DB::value('SELECT phone FROM leads WHERE id = ?', [$id]), 'empty field filled from duplicate');
        Assert::true(DB::value('SELECT deleted_at FROM leads WHERE id = ?', [$dup]) !== null, 'duplicate removed');
        $r = $c->post("/leads/$id/convert", ['create_deal' => '1', 'deal_value' => '7500']);
        Assert::true($r->isRedirect());
        $lead = DB::first('SELECT * FROM leads WHERE id = ?', [$id]);
        Assert::true($lead['customer_id'] && $lead['contact_id'] && $lead['deal_id'], 'converted with contact, customer and deal');
        Assert::equals('7500.00', DB::value('SELECT value FROM deals WHERE id = ?', [$lead['deal_id']]));
        Assert::equals(1, (int) DB::value('SELECT is_won FROM lead_statuses WHERE id = ?', [$lead['status_id']]));
        Assert::equals('Flow Co', DB::value('SELECT name FROM companies WHERE id = (SELECT company_id FROM customers WHERE id = ?)', [$lead['customer_id']]));
    },
    'bulk assign, status and delete' => function (TestClient $c, array $fx) {
        $ids = [];
        foreach (['Bulk 1', 'Bulk 2'] as $n) {
            $ids[] = App\Core\Tenant::run($fx['orgA'], fn () => App\Services\LeadService::create(['full_name' => $n], ['notify' => false]));
        }
        $c->loginAs($fx['managerA']);
        $c->post('/leads/bulk', ['action' => 'assign', 'owner_id' => $fx['salesA'], 'ids' => $ids]);
        Assert::equals(2, (int) DB::value('SELECT COUNT(*) FROM leads WHERE owner_id = ? AND id IN (' . implode(',', $ids) . ')', [$fx['salesA']]));
        $c->loginAs($fx['adminA']);
        $c->post('/leads/bulk', ['action' => 'delete', 'ids' => $ids]);
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM leads WHERE deleted_at IS NULL AND id IN (' . implode(',', $ids) . ')'));
    },
];
