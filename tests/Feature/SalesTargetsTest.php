<?php
use App\Core\DB;

// Fixed past months keep these tests independent of "now" and of the organization timezone
// (records are stamped mid-month at noon UTC, inside the month in every timezone).
defined('ST_PREV') || define('ST_PREV', '2025-05');
defined('ST_MONTH') || define('ST_MONTH', '2025-06');
defined('ST_NEXT') || define('ST_NEXT', '2025-07');

$stTarget = function (int $org, int $user, string $month, string $metric): ?float {
    $v = DB::value('SELECT target_value FROM sales_targets WHERE organization_id = ? AND user_id = ? AND period_month = ? AND metric = ?', [$org, $user, $month . '-01', $metric]);
    return $v === null ? null : (float) $v;
};

return [
    'admin sets targets and achievement is computed live for the month' => function (TestClient $c, array $fx) use ($stTarget) {
        $c->loginAs($fx['adminA']);
        $r = $c->post('/targets', ['month' => ST_MONTH, 'targets' => [
            $fx['salesA'] => ['revenue' => '5000', 'deals_won' => '2', 'leads_converted' => '4', 'activities' => ''],
            $fx['salesA2'] => ['revenue' => '1000'],
        ]]);
        Assert::redirectTo('/targets', $r);
        Assert::equals(5000.0, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'revenue'));
        Assert::equals(2.0, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'deals_won'));
        Assert::equals(null, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'activities'), 'blank cell stores nothing');
        Assert::equals(1000.0, $stTarget($fx['orgA'], $fx['salesA2'], ST_MONTH, 'revenue'));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE organization_id = ? AND action = 'targets.updated'", [$fx['orgA']]), 'audited');

        // A won deal and a converted lead inside the month, plus records outside it that must not count.
        $pipeline = DB::first('SELECT p.id, s.id AS stage_id FROM pipelines p JOIN pipeline_stages s ON s.pipeline_id = p.id WHERE p.organization_id = ? ORDER BY s.id LIMIT 1', [$fx['orgA']]);
        Assert::true((bool) $pipeline, 'org A has a pipeline');
        $deal = fn (float $value, string $wonAt) => DB::insert('deals', [
            'organization_id' => $fx['orgA'], 'pipeline_id' => $pipeline['id'], 'stage_id' => $pipeline['stage_id'], 'title' => 'Target deal ' . $wonAt,
            'value' => $value, 'status' => 'won', 'won_at' => $wonAt, 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        $deal(2500, ST_MONTH . '-15 12:00:00');
        $deal(9999, ST_PREV . '-15 12:00:00');
        foreach ([ST_MONTH . '-10 12:00:00', ST_NEXT . '-10 12:00:00'] as $i => $convertedAt) {
            DB::insert('leads', ['organization_id' => $fx['orgA'], 'full_name' => 'Converted Lead ' . $i, 'owner_id' => $fx['salesA'], 'converted_at' => $convertedAt, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        }

        $r = $c->get('/targets', ['month' => ST_MONTH]);
        Assert::status(200, $r);
        Assert::contains('Sam Sales', $r->body);
        Assert::contains('Sara Sales', $r->body);
        Assert::contains('50%', $r->body, 'revenue 2500 of 5000');
        Assert::contains('Missed', $r->body, 'closed month below target');
        Assert::contains('targets-modal', $r->body, 'admin gets the bulk editor');
        Assert::status(200, $c->get('/targets', ['month' => ST_MONTH, 'metric' => 'leads_converted']));
        Assert::status(200, $c->get('/targets', ['month' => 'garbage', 'metric' => 'nope']), 'bad filters fall back');

        $c->loginAs($fx['salesA']);
        $j = json_decode($c->get('/targets/me.json', ['month' => ST_MONTH])->body, true);
        Assert::equals(ST_MONTH, $j['month']);
        Assert::equals(5000, $j['metrics']['revenue']['target']);
        Assert::equals(2500, $j['metrics']['revenue']['achieved'], 'only the deal won in the month counts');
        Assert::equals(50, $j['metrics']['revenue']['pct']);
        Assert::equals('missed', $j['metrics']['revenue']['status']);
        Assert::equals(1, $j['metrics']['deals_won']['achieved']);
        Assert::equals(1, $j['metrics']['leads_converted']['achieved'], 'only the lead converted in the month counts');
        Assert::equals('none', $j['metrics']['activities']['status']);
    },
    'sales executive sees only their own row and cannot manage' => function (TestClient $c, array $fx) use ($stTarget) {
        $c->loginAs($fx['salesA']);
        $r = $c->get('/targets', ['month' => ST_MONTH]);
        Assert::status(200, $r);
        Assert::contains('Sam Sales', $r->body);
        Assert::notContains('Sara Sales', $r->body, 'colleague hidden');
        Assert::notContains('targets-modal', $r->body, 'no editor without targets.manage');

        Assert::status(403, $c->post('/targets', ['month' => ST_MONTH, 'targets' => [$fx['salesA'] => ['revenue' => '1']]]));
        Assert::status(403, $c->post('/targets/copy', ['month' => ST_NEXT]));
        $id = (int) DB::value("SELECT id FROM sales_targets WHERE organization_id = ? AND user_id = ? AND period_month = ? AND metric = 'revenue'", [$fx['orgA'], $fx['salesA2'], ST_MONTH . '-01']);
        Assert::status(403, $c->post('/targets/' . $id . '/delete'));
        Assert::equals(5000.0, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'revenue'), 'unchanged');
        Assert::equals(1000.0, $stTarget($fx['orgA'], $fx['salesA2'], ST_MONTH, 'revenue'), 'not deleted');

        // a sales manager (targets.*) sees and may edit everyone
        $c->loginAs($fx['managerA']);
        $r = $c->get('/targets', ['month' => ST_MONTH]);
        Assert::contains('Sara Sales', $r->body);
        Assert::contains('targets-modal', $r->body);
    },
    'cross-organization ids and invalid values are rejected' => function (TestClient $c, array $fx) use ($stTarget) {
        $c->loginAs($fx['adminA']);
        $r = $c->post('/targets', ['month' => ST_MONTH, 'targets' => [$fx['salesB'] => ['revenue' => '100']]]);
        Assert::status(302, $r);
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM sales_targets WHERE user_id = ?', [$fx['salesB']]), 'no target for a user of org B');
        $r = $c->ajax('POST', '/targets', ['month' => ST_MONTH, 'targets' => [$fx['salesB'] => ['revenue' => '100']]]);
        Assert::status(422, $r);

        foreach (['-5', 'abc', '1e99'] as $bad) {
            $r = $c->ajax('POST', '/targets', ['month' => ST_MONTH, 'targets' => [$fx['salesA'] => ['revenue' => $bad]]]);
            Assert::status(422, $r, "value $bad");
        }
        Assert::status(422, $c->ajax('POST', '/targets', ['month' => ST_MONTH, 'targets' => [$fx['salesA'] => ['deals_won' => '1.5']]]), 'counts are whole numbers');
        Assert::status(422, $c->ajax('POST', '/targets', ['month' => '2025-13', 'targets' => [$fx['salesA'] => ['revenue' => '1']]]), 'bad month');
        Assert::equals(5000.0, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'revenue'), 'unchanged after rejected input');
        Assert::equals(2.0, $stTarget($fx['orgA'], $fx['salesA'], ST_MONTH, 'deals_won'));

        // a target of org B cannot be deleted from org A
        $foreign = DB::insert('sales_targets', ['organization_id' => $fx['orgB'], 'user_id' => $fx['salesB'], 'period_month' => ST_MONTH . '-01', 'metric' => 'revenue', 'target_value' => 10, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(404, $c->post('/targets/' . $foreign . '/delete'));
        Assert::true((bool) DB::value('SELECT id FROM sales_targets WHERE id = ?', [$foreign]), 'foreign target intact');
        // and org B's admin never sees org A's employees (org B's plan is changed by other suites, so the
        // module may be on or off here: either way nothing of org A leaks)
        $c->loginAs($fx['adminB']);
        $r = $c->get('/targets', ['month' => ST_MONTH]);
        Assert::true(in_array($r->status, [200, 403], true), 'org B page renders or is gated');
        Assert::notContains('Sam Sales', $r->body);
        DB::delete('sales_targets', ['id' => $foreign]);
    },
    'copy targets from the previous month keeps targets already set' => function (TestClient $c, array $fx) use ($stTarget) {
        $c->loginAs($fx['managerA']);
        Assert::redirectTo('/targets', $c->post('/targets', ['month' => ST_NEXT, 'targets' => [$fx['salesA2'] => ['revenue' => '999']]]));
        $r = $c->post('/targets/copy', ['month' => ST_NEXT]);
        Assert::redirectTo('/targets', $r);
        Assert::equals(5000.0, $stTarget($fx['orgA'], $fx['salesA'], ST_NEXT, 'revenue'), 'copied');
        Assert::equals(2.0, $stTarget($fx['orgA'], $fx['salesA'], ST_NEXT, 'deals_won'), 'copied');
        Assert::equals(4.0, $stTarget($fx['orgA'], $fx['salesA'], ST_NEXT, 'leads_converted'), 'copied');
        Assert::equals(999.0, $stTarget($fx['orgA'], $fx['salesA2'], ST_NEXT, 'revenue'), 'existing target kept');
        Assert::equals(4, (int) DB::value('SELECT COUNT(*) FROM sales_targets WHERE organization_id = ? AND period_month = ?', [$fx['orgA'], ST_NEXT . '-01']));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE organization_id = ? AND action = 'targets.copied'", [$fx['orgA']]), 'audited');

        $j = json_decode($c->ajax('POST', '/targets/copy', ['month' => ST_NEXT])->body, true);
        Assert::equals(0, $j['copied'], 'second copy adds nothing');
        // nothing to copy from an empty month
        $c->post('/targets/copy', ['month' => '2024-02']);
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM sales_targets WHERE organization_id = ? AND period_month = ?', [$fx['orgA'], '2024-02-01']));
    },
    'blank cell and delete button remove targets' => function (TestClient $c, array $fx) use ($stTarget) {
        $c->loginAs($fx['adminA']);
        $c->post('/targets', ['month' => ST_NEXT, 'targets' => [$fx['salesA2'] => ['revenue' => '']]]);
        Assert::equals(null, $stTarget($fx['orgA'], $fx['salesA2'], ST_NEXT, 'revenue'), 'blank removes');
        $id = (int) DB::value("SELECT id FROM sales_targets WHERE organization_id = ? AND user_id = ? AND period_month = ? AND metric = 'deals_won'", [$fx['orgA'], $fx['salesA'], ST_NEXT . '-01']);
        Assert::redirectTo('/targets', $c->post('/targets/' . $id . '/delete'));
        Assert::equals(null, $stTarget($fx['orgA'], $fx['salesA'], ST_NEXT, 'deals_won'));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE organization_id = ? AND action = 'targets.deleted' AND entity_id = ?", [$fx['orgA'], $id]), 'audited');
    },
];
