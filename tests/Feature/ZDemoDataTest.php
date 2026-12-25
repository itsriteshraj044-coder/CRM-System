<?php
use App\Core\DB;

/** Runs last (file name) because it creates an extra organization. */
return [
    'super admin creates a filled demo workspace that its owner can use' => function (TestClient $c, array $fx) {
        $leadsA = (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ?', [$fx['orgA']]);
        $before = (int) DB::value('SELECT MAX(id) FROM organizations');
        $c->loginAdmin($fx['admin_id']);
        $r = $c->post('/admin/organizations/demo');
        Assert::true($r->isRedirect(), 'redirects to the new organization');
        $org = (int) DB::value('SELECT MAX(id) FROM organizations');
        Assert::true($org > $before, 'organization created');
        foreach (['leads' => 100, 'deals' => 10, 'contacts' => 20, 'companies' => 5, 'tasks' => 20, 'customers' => 1, 'users' => 5, 'tickets' => 5, 'sales_targets' => 8, 'sales_documents' => 10, 'payments' => 3, 'projects' => 3, 'project_tasks' => 20, 'documents' => 4, 'campaigns' => 1, 'message_logs' => 10] as $table => $min) {
            $n = (int) DB::value("SELECT COUNT(*) FROM `$table` WHERE organization_id = ?", [$org]);
            Assert::true($n >= $min, "$table: expected at least $min, got $n");
        }
        Assert::true((int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_lead_id IS NOT NULL', [$org]) > 0, 'some Meta ads leads');
        Assert::equals($leadsA, (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ?', [$fx['orgA']]), 'other organizations untouched');
        $owner = (int) DB::value('SELECT owner_user_id FROM organizations WHERE id = ?', [$org]);
        $c->loginAs($owner);
        foreach (['/dashboard', '/leads', '/deals/board', '/contacts', '/tasks', '/reports', '/tickets', '/targets', '/quotes', '/invoices', '/projects', '/documents', '/campaigns', '/inbox'] as $u) {
            Assert::status(200, $c->get($u), $u);
        }
        Assert::contains('Growing', $c->get('/dashboard')->body, 'new dashboard renders');
    },
    'tours & travel demo uses travel products, prices and trip details' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        Assert::true($c->post('/admin/organizations/demo', ['industry' => 'travel'])->isRedirect());
        $org = (int) DB::value('SELECT MAX(id) FROM organizations');
        Assert::contains('Wanderlust', (string) DB::value('SELECT name FROM organizations WHERE id = ?', [$org]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM products WHERE organization_id = ? AND name = 'International Holiday Package' AND price > 0", [$org]) === 1, 'priced travel packages');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM leads WHERE organization_id = ? AND JSON_EXTRACT(custom, '$.destination') IS NOT NULL", [$org]) > 50, 'trip details on leads');
        Assert::true((int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND value > 0', [$org]) > 50, 'lead values');
        $owner = (int) DB::value('SELECT owner_user_id FROM organizations WHERE id = ?', [$org]);
        $c->loginAs($owner);
        $lead = (int) DB::value('SELECT id FROM leads WHERE organization_id = ? ORDER BY id LIMIT 1', [$org]);
        foreach (['/dashboard', '/leads', '/leads/' . $lead, '/quotes', '/tickets'] as $u) {
            Assert::status(200, $c->get($u), $u);
        }
    },
];
