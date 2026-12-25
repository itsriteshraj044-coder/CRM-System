<?php
use App\Core\DB;

/** Cross-module conveniences: Create menu on records, quotation/invoice settings, "My targets" dashboard widget. */
return [
    'record pages offer a Create menu linked to the record' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $pipe = (int) DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY id LIMIT 1', [$org]);
        $stage = (int) DB::value('SELECT id FROM pipeline_stages WHERE pipeline_id = ? ORDER BY sort_order LIMIT 1', [$pipe]);
        $deal = DB::insert('deals', ['organization_id' => $org, 'pipeline_id' => $pipe, 'stage_id' => $stage, 'title' => 'Link Deal', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $cust = DB::insert('customers', ['organization_id' => $org, 'name' => 'Link Customer', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($fx['adminA']);
        $body = $c->get('/deals/' . $deal)->body;
        Assert::contains('/quotes/create?deal_id=' . $deal, html_entity_decode($body), 'quote from deal');
        $body = html_entity_decode($c->get('/customers/' . $cust)->body);
        Assert::contains('/invoices/create?customer_id=' . $cust, $body, 'invoice from customer');
        Assert::contains('/tickets/create?customer_id=' . $cust, $body, 'ticket from customer');
    },
    'quotation prefix and terms come from settings' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->post('/sales-docs/settings', ['quote_prefix' => 'EST/', 'invoice_prefix' => 'BILL-', 'payment_days' => '7', 'quote_terms' => 'Valid 15 days', 'invoice_terms' => '']);
        Assert::true($r->isRedirect());
        $c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'valid_until' => gmdate('Y-m-d', strtotime('+30 days')), 'currency' => 'USD', 'items' => [['description' => 'Prefix test', 'quantity' => '1', 'unit_price' => '10']]]);
        $num = (string) DB::value("SELECT number FROM sales_documents WHERE organization_id = ? AND type = 'quote' ORDER BY id DESC LIMIT 1", [$fx['orgA']]);
        Assert::true(str_starts_with($num, 'EST/'), "number uses the prefix ($num)");
        Assert::status(302, $c->post('/sales-docs/settings', ['quote_prefix' => '<x>', 'invoice_prefix' => 'B', 'payment_days' => '7']), 'invalid prefix rejected');
        Assert::equals('EST/', App\Core\Settings::org('sales_docs.quote_prefix', null, $fx['orgA']));
        $c->post('/sales-docs/settings', ['quote_prefix' => 'QT-', 'invoice_prefix' => 'INV-', 'payment_days' => '14', 'quote_terms' => '', 'invoice_terms' => '']);
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->post('/sales-docs/settings', ['quote_prefix' => 'X-', 'invoice_prefix' => 'Y-', 'payment_days' => '1']), 'needs settings.manage');
    },
    'my targets widget renders on the dashboard' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        DB::query('INSERT INTO sales_targets (organization_id, user_id, period_month, metric, target_value, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE target_value = VALUES(target_value)',
            [$org, $fx['adminA'], gmdate('Y-m-01'), 'deals_won', 5, DB::now(), DB::now()]);
        $c->loginAs($fx['adminA']);
        $c->post('/dashboard/widgets', ['widgets' => ['kpi_total_leads', 'my_targets']]);
        $r = $c->get('/dashboard');
        Assert::status(200, $r);
        Assert::contains('My targets this month', $r->body);
        $c->post('/dashboard/widgets', ['reset' => '1']);
    },
    'super admin dashboard shows what is new and demo shortcuts' => function (TestClient $c, array $fx) {
        $c->loginAdmin($fx['admin_id']);
        $r = $c->get('/admin');
        Assert::status(200, $r);
        foreach (["What's new", 'Quotes &amp; Invoices', 'Customer Portal', 'Create demo workspace', 'Tours &amp; Travel demo'] as $needle) {
            Assert::contains($needle, $r->body, $needle);
        }
    },
];
