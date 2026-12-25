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
        foreach (['leads' => 100, 'deals' => 10, 'contacts' => 20, 'companies' => 5, 'tasks' => 20, 'customers' => 1, 'users' => 5, 'tickets' => 5, 'sales_targets' => 8, 'sales_documents' => 10, 'payments' => 3] as $table => $min) {
            $n = (int) DB::value("SELECT COUNT(*) FROM `$table` WHERE organization_id = ?", [$org]);
            Assert::true($n >= $min, "$table: expected at least $min, got $n");
        }
        Assert::true((int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND meta_lead_id IS NOT NULL', [$org]) > 0, 'some Meta ads leads');
        Assert::equals($leadsA, (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ?', [$fx['orgA']]), 'other organizations untouched');
        $owner = (int) DB::value('SELECT owner_user_id FROM organizations WHERE id = ?', [$org]);
        $c->loginAs($owner);
        foreach (['/dashboard', '/leads', '/deals/board', '/contacts', '/tasks', '/reports', '/tickets', '/targets', '/quotes', '/invoices'] as $u) {
            Assert::status(200, $c->get($u), $u);
        }
        Assert::contains('Growing', $c->get('/dashboard')->body, 'new dashboard renders');
    },
];
