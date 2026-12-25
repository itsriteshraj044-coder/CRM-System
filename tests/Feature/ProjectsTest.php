<?php
use App\Core\DB;

/** Latest (non-deleted) project with this name. */
$pjFind = fn (string $name): ?array => DB::first('SELECT * FROM projects WHERE name = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', [$name]);
$pjTask = fn (int $projectId, string $title): ?array => DB::first('SELECT * FROM project_tasks WHERE project_id = ? AND title = ? ORDER BY id DESC LIMIT 1', [$projectId, $title]);
$pjJson = fn (App\Core\Response $r): array => json_decode($r->body, true) ?: [];

return [
    'create a project from a won deal prefill' => function (TestClient $c, array $fx) use ($pjFind) {
        $org = $fx['orgA'];
        $customer = DB::insert('customers', ['organization_id' => $org, 'name' => 'PJ Acme Customer', 'owner_id' => $fx['managerA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $stage = DB::first('SELECT s.id, s.pipeline_id FROM pipeline_stages s WHERE s.organization_id = ? ORDER BY s.id LIMIT 1', [$org]);
        Assert::true((bool) $stage, 'org A has a pipeline');
        $deal = DB::insert('deals', [
            'organization_id' => $org, 'pipeline_id' => $stage['pipeline_id'], 'stage_id' => $stage['id'], 'title' => 'PJ Website rebuild',
            'value' => 12500, 'currency' => 'USD', 'status' => 'won', 'won_at' => DB::now(), 'owner_id' => $fx['managerA'],
            'customer_id' => $customer, 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);

        $c->loginAs($fx['managerA']);
        Assert::status(200, $c->get('/projects'));
        $r = $c->get('/projects/create', ['deal_id' => $deal]);
        Assert::status(200, $r);
        Assert::contains('PJ Website rebuild', $r->body, 'name prefilled from the deal');
        Assert::contains('12500', $r->body, 'deal value prefilled as budget');
        Assert::contains('value="' . $customer . '" selected', $r->body, 'customer prefilled');
        Assert::contains('value="' . $deal . '" selected', $r->body, 'deal linked');

        $r = $c->post('/projects', [
            'name' => 'PJ Website rebuild', 'status' => 'active', 'priority' => 'high', 'owner_id' => $fx['managerA'],
            'customer_id' => $customer, 'deal_id' => $deal, 'budget' => '12500', 'currency' => 'usd',
            'start_date' => '2026-01-05', 'due_date' => '2026-03-31', 'members' => [$fx['salesA']], 'description' => 'Full rebuild',
        ]);
        $p = $pjFind('PJ Website rebuild');
        Assert::true($p !== null, 'project created (HTTP ' . $r->status . ' ' . ($r->headers['Location'] ?? '') . ')');
        Assert::redirectTo('/projects/' . $p['id'], $r);
        Assert::true((bool) preg_match('/^PRJ-\d{3}$/', $p['code']), 'per-org code, got ' . $p['code']);
        Assert::equals($deal, (int) $p['deal_id']);
        Assert::equals($customer, (int) $p['customer_id']);
        Assert::equals(12500.0, (float) $p['budget']);
        Assert::equals('USD', $p['currency']);
        Assert::equals('active', $p['status']);
        Assert::equals($fx['managerA'], (int) $p['owner_id']);
        $members = array_map('intval', DB::column('SELECT user_id FROM project_members WHERE project_id = ? ORDER BY user_id', [$p['id']]));
        Assert::true(in_array($fx['managerA'], $members, true) && in_array($fx['salesA'], $members, true) && count($members) === 2, 'owner + selected member on the team');
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE organization_id = ? AND action = 'project.created' AND entity_type = 'project' AND entity_id = ?", [$org, $p['id']]), 'audited');

        $r = $c->get('/projects/' . $p['id']);
        Assert::status(200, $r);
        Assert::contains(e($p['code']), $r->body);
        Assert::contains('PJ Acme Customer', $r->body);

        // the next project of the organization gets the next code
        $c->post('/projects', ['name' => 'PJ Internal tooling', 'status' => 'planning', 'priority' => 'low', 'owner_id' => $fx['managerA']]);
        $p2 = $pjFind('PJ Internal tooling');
        Assert::true($p2 !== null, 'second project created');
        Assert::equals((int) substr($p['code'], 4) + 1, (int) substr($p2['code'], 4), 'codes increase per organization');

        // invalid input
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => '', 'status' => 'active', 'priority' => 'low']));
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => 'PJ Bad', 'status' => 'nope', 'priority' => 'low']));
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => 'PJ Bad', 'status' => 'active', 'priority' => 'low', 'start_date' => '2026-05-01', 'due_date' => '2026-04-01']));
        Assert::true($pjFind('PJ Bad') === null, 'nothing stored for invalid input');
    },

    'milestones and tasks; moving a task to done updates progress' => function (TestClient $c, array $fx) use ($pjFind, $pjTask, $pjJson) {
        $p = $pjFind('PJ Website rebuild');
        $id = (int) $p['id'];
        $c->loginAs($fx['managerA']);

        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/milestones", ['name' => 'PJ Design phase', 'due_date' => '2026-02-01']));
        $ms = DB::first('SELECT * FROM project_milestones WHERE project_id = ? AND name = ?', [$id, 'PJ Design phase']);
        Assert::true($ms !== null, 'milestone stored');
        Assert::equals('2026-02-01', $ms['due_date']);

        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/tasks", ['title' => 'PJ Wireframes', 'assigned_to' => $fx['salesA'], 'milestone_id' => $ms['id'], 'priority' => 'high', 'estimate_hours' => '4', 'due_date' => '2026-01-20']));
        $c->post("/projects/$id/tasks", ['title' => 'PJ Build pages', 'assigned_to' => $fx['managerA'], 'estimate_hours' => '6']);
        $c->post("/projects/$id/tasks", ['title' => 'PJ QA pass']);
        $wire = $pjTask($id, 'PJ Wireframes');
        $build = $pjTask($id, 'PJ Build pages');
        $qa = $pjTask($id, 'PJ QA pass');
        Assert::true($wire && $build && $qa, 'three tasks created');
        Assert::equals('todo', $wire['status']);
        Assert::equals((int) $ms['id'], (int) $wire['milestone_id']);
        Assert::equals(4.0, (float) $wire['estimate_hours']);
        Assert::equals(null, $qa['assigned_to']);
        Assert::true((bool) DB::value("SELECT id FROM notifications WHERE user_id = ? AND type = 'project.task_assigned' AND title LIKE ?", [$fx['salesA'], '%PJ Wireframes%']), 'assignee notified');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'project.task_assigned'", [$fx['managerA']]), 'no notification for assigning yourself');
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.task_created' AND entity_id = ?", [$id]), 'task creation audited');

        // assignees must be team members; milestones must belong to the project
        Assert::status(422, $c->ajax('POST', "/projects/$id/tasks", ['title' => 'PJ Not a member', 'assigned_to' => $fx['salesA2']]));
        $other = $pjFind('PJ Internal tooling');
        $foreignMs = DB::insert('project_milestones', ['organization_id' => $fx['orgA'], 'project_id' => $other['id'], 'name' => 'Other', 'sort_order' => 1, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(422, $c->ajax('POST', "/projects/$id/tasks", ['title' => 'PJ Wrong milestone', 'milestone_id' => $foreignMs]));
        Assert::true($pjTask($id, 'PJ Not a member') === null && $pjTask($id, 'PJ Wrong milestone') === null, 'rejected tasks not stored');

        $r = $c->get("/projects/$id");
        Assert::status(200, $r);
        Assert::contains('PJ Wireframes', $r->body);
        Assert::contains('PJ Design phase', $r->body);
        Assert::contains('data-kanban=', $r->body, 'board is interactive for editors');

        // drag & drop to "done"
        $r = $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $wire['id'], 'stage_id' => 'done', 'order' => [$wire['id']]]);
        Assert::status(200, $r);
        $j = $pjJson($r);
        Assert::true($j['ok'] ?? false, 'move ok');
        Assert::equals(33, $j['stats']['progress'], '1 of 3 tasks done');
        Assert::equals(1, $j['columns']['done']['count']);
        Assert::equals(2, $j['columns']['todo']['count']);
        $wire = $pjTask($id, 'PJ Wireframes');
        Assert::equals('done', $wire['status']);
        Assert::true($wire['completed_at'] !== null, 'completed_at stamped');
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.task_moved' AND entity_id = ?", [$id]), 'move audited');
        Assert::status(422, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $build['id'], 'stage_id' => 'nope']));
        Assert::status(404, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => 999999, 'stage_id' => 'done']));

        // the task modal can also move a task; moving back out of done clears completed_at
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/tasks/{$build['id']}", ['title' => 'PJ Build pages', 'assigned_to' => $fx['managerA'], 'status' => 'done', 'priority' => 'medium', 'estimate_hours' => '6']));
        $r = $c->get("/projects/$id");
        Assert::contains('66%', $r->body, '2 of 3 tasks done');
        $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $build['id'], 'stage_id' => 'review']);
        Assert::equals(null, $pjTask($id, 'PJ Build pages')['completed_at']);
        $j = $pjJson($c->ajax('POST', "/projects/$id/tasks/move", ['id' => $build['id'], 'stage_id' => 'done']));
        Assert::equals(66, $j['stats']['progress']);

        // milestones complete / reopen
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/milestones/{$ms['id']}/complete"));
        Assert::true(DB::value('SELECT completed_at FROM project_milestones WHERE id = ?', [$ms['id']]) !== null, 'milestone completed');
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.milestone_completed' AND entity_id = ?", [$id]), 'milestone audited');
        Assert::status(404, $c->post("/projects/$id/milestones/$foreignMs/complete"), 'milestone of another project');

        // the progress shows on the list too
        $r = $c->get('/projects');
        Assert::contains('PJ Website rebuild', $r->body);
        Assert::contains('2/3 tasks', $r->body);
    },

    'time logs and totals per member' => function (TestClient $c, array $fx) use ($pjFind, $pjTask) {
        $p = $pjFind('PJ Website rebuild');
        $id = (int) $p['id'];
        $wire = $pjTask($id, 'PJ Wireframes');
        $build = $pjTask($id, 'PJ Build pages');

        // a team member with projects.view only may log their own time
        $c->loginAs($fx['salesA']);
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '90', 'note' => 'Sketches']));
        $c->loginAs($fx['managerA']);
        $c->post("/projects/$id/time", ['project_task_id' => $build['id'], 'minutes' => '30']);
        $c->post("/projects/$id/time", ['project_task_id' => $build['id'], 'hours' => '1.5', 'logged_on' => '2025-06-10']);

        Assert::equals(210, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ?', [$id]));
        Assert::equals(90, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ? AND user_id = ?', [$id, $fx['salesA']]));
        Assert::equals(120, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ? AND user_id = ?', [$id, $fx['managerA']]));
        Assert::equals('2025-06-10', DB::value('SELECT logged_on FROM project_time_logs WHERE project_id = ? AND minutes = 90 AND user_id = ?', [$id, $fx['managerA']]));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.time_logged' AND entity_id = ?", [$id]), 'time audited');

        $r = $c->get("/projects/$id");
        Assert::status(200, $r);
        Assert::contains('3h 30m total', $r->body, 'project total');
        Assert::contains('3.5h', $r->body, 'hours logged stat');
        Assert::contains('10h', $r->body, 'estimate total (4h + 6h)');
        Assert::contains('2h', $r->body, 'manager total');
        Assert::contains('1h 30m', $r->body, 'sales total');

        // invalid entries
        Assert::status(422, $c->ajax('POST', "/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '0']));
        Assert::status(422, $c->ajax('POST', "/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '2000']));
        Assert::status(422, $c->ajax('POST', "/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '10', 'logged_on' => '2099-01-01']));
        $otherTask = DB::insert('project_tasks', ['organization_id' => $fx['orgA'], 'project_id' => $pjFind('PJ Internal tooling')['id'], 'title' => 'PJ Other task', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(422, $c->ajax('POST', "/projects/$id/time", ['project_task_id' => $otherTask, 'minutes' => '10']), 'task of another project');
        Assert::equals(210, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ?', [$id]), 'unchanged');

        // a user outside the project cannot log time; a member cannot delete someone else's entry
        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->post("/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '10']));
        $c->loginAs($fx['salesA']);
        $managerLog = (int) DB::value('SELECT id FROM project_time_logs WHERE project_id = ? AND user_id = ? ORDER BY id LIMIT 1', [$id, $fx['managerA']]);
        Assert::status(403, $c->post("/projects/$id/time/$managerLog/delete"));
        $ownLog = (int) DB::value('SELECT id FROM project_time_logs WHERE project_id = ? AND user_id = ?', [$id, $fx['salesA']]);
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/time/$ownLog/delete"));
        Assert::equals(120, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ?', [$id]), 'own entry removed');
        // restore it for later assertions
        $c->post("/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '90']);
        Assert::equals(210, (int) DB::value('SELECT SUM(minutes) FROM project_time_logs WHERE project_id = ?', [$id]));
    },

    'own-scope users see projects they own or are members of' => function (TestClient $c, array $fx) use ($pjFind, $pjTask) {
        $p = $pjFind('PJ Website rebuild');
        $internal = $pjFind('PJ Internal tooling');
        $id = (int) $p['id'];

        $c->loginAs($fx['salesA']);
        $r = $c->get('/projects');
        Assert::status(200, $r);
        Assert::contains('PJ Website rebuild', $r->body, 'member sees the project');
        Assert::notContains('PJ Internal tooling', $r->body, 'not a member of the other project');
        Assert::status(200, $c->get("/projects/$id"));
        Assert::status(404, $c->get('/projects/' . $internal['id']));
        $r = $c->get("/projects/$id");
        Assert::notContains('id="ptask-modal"', $r->body, 'no task editor without projects.edit');

        // a member may move the task assigned to them, but not others
        $wire = $pjTask($id, 'PJ Wireframes');
        $build = $pjTask($id, 'PJ Build pages');
        Assert::status(200, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $wire['id'], 'stage_id' => 'review']));
        Assert::equals('review', $pjTask($id, 'PJ Wireframes')['status']);
        Assert::status(403, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $build['id'], 'stage_id' => 'todo']));
        Assert::equals('done', $pjTask($id, 'PJ Build pages')['status']);
        Assert::status(200, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $wire['id'], 'stage_id' => 'done']));

        $c->loginAs($fx['salesA2']);
        $r = $c->get('/projects');
        Assert::status(200, $r);
        Assert::notContains('PJ Website rebuild', $r->body, 'not visible to a non-member');
        Assert::status(404, $c->get("/projects/$id"));
        Assert::status(404, $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $wire['id'], 'stage_id' => 'todo']));

        // org admin sees everything
        $c->loginAs($fx['adminA']);
        $r = $c->get('/projects');
        Assert::contains('PJ Website rebuild', $r->body);
        Assert::contains('PJ Internal tooling', $r->body);

        // adding salesA2 to the team makes the project visible to them; removing hides it again
        $c->loginAs($fx['managerA']);
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/members", ['user_id' => $fx['salesA2'], 'role' => 'Designer']));
        Assert::equals('Designer', DB::value('SELECT role FROM project_members WHERE project_id = ? AND user_id = ?', [$id, $fx['salesA2']]));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.member_added' AND entity_id = ?", [$id]), 'member audited');
        $c->post("/projects/$id/tasks", ['title' => 'PJ Mockups', 'assigned_to' => $fx['salesA2']]);
        Assert::true($pjTask($id, 'PJ Mockups') !== null, 'new member can be assigned');
        $c->loginAs($fx['salesA2']);
        Assert::status(200, $c->get("/projects/$id"));
        Assert::contains('PJ Website rebuild', $c->get('/projects')->body);

        $c->loginAs($fx['managerA']);
        Assert::status(422, $c->ajax('POST', "/projects/$id/members/{$fx['managerA']}/delete"), 'owner stays on the team');
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id/members/{$fx['salesA2']}/delete"));
        Assert::equals(null, $pjTask($id, 'PJ Mockups')['assigned_to'], 'open tasks of a removed member are unassigned');
        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->get("/projects/$id"));
    },

    'cross-organization ids are rejected and foreign projects are 404' => function (TestClient $c, array $fx) use ($pjFind, $pjTask) {
        $p = $pjFind('PJ Website rebuild');
        $id = (int) $p['id'];
        $foreignCustomer = DB::insert('customers', ['organization_id' => $fx['orgB'], 'name' => 'PJ Foreign Customer', 'created_at' => DB::now(), 'updated_at' => DB::now()]);

        $c->loginAs($fx['adminA']);
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => 'PJ Cross customer', 'status' => 'active', 'priority' => 'low', 'customer_id' => $foreignCustomer]));
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => 'PJ Cross owner', 'status' => 'active', 'priority' => 'low', 'owner_id' => $fx['salesB']]));
        Assert::status(422, $c->ajax('POST', '/projects', ['name' => 'PJ Cross member', 'status' => 'active', 'priority' => 'low', 'members' => [$fx['salesB']]]));
        $r = $c->post('/projects', ['name' => 'PJ Cross customer', 'status' => 'active', 'priority' => 'low', 'customer_id' => $foreignCustomer]);
        Assert::status(302, $r);
        foreach (['PJ Cross customer', 'PJ Cross owner', 'PJ Cross member'] as $name) {
            Assert::true($pjFind($name) === null, "$name not created");
        }
        Assert::status(422, $c->ajax('POST', "/projects/$id", ['name' => $p['name'], 'status' => $p['status'], 'priority' => $p['priority'], 'customer_id' => $foreignCustomer]));
        Assert::equals((int) $p['customer_id'], (int) $pjFind('PJ Website rebuild')['customer_id'], 'customer unchanged');
        Assert::status(422, $c->ajax('POST', "/projects/$id/members", ['user_id' => $fx['salesB']]));
        Assert::status(422, $c->ajax('POST', "/projects/$id/tasks", ['title' => 'PJ Cross assignee', 'assigned_to' => $fx['salesB']]));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM project_members WHERE user_id = ?', [$fx['salesB']]), 'no foreign member');
        Assert::true($pjTask($id, 'PJ Cross assignee') === null, 'no task with a foreign assignee');

        // org B never reaches org A's project (404 when the module is on for org B, 403 when another suite turned it off)
        $c->loginAs($fx['adminB']);
        $wire = $pjTask($id, 'PJ Wireframes');
        foreach ([$c->get("/projects/$id"), $c->get("/projects/$id/edit"), $c->post("/projects/$id/tasks", ['title' => 'PJ Hijack']),
            $c->post("/projects/$id/time", ['project_task_id' => $wire['id'], 'minutes' => '5']),
            $c->ajax('POST', "/projects/$id/tasks/move", ['id' => $wire['id'], 'stage_id' => 'todo']),
            $c->post("/projects/$id/delete")] as $r) {
            Assert::true(in_array($r->status, [403, 404], true), 'foreign project hidden, got HTTP ' . $r->status);
        }
        $r = $c->get('/projects');
        Assert::notContains('PJ Website rebuild', $r->body);
        Assert::true($pjTask($id, 'PJ Hijack') === null, 'nothing created from org B');
        Assert::equals('done', $pjTask($id, 'PJ Wireframes')['status'], 'not moved from org B');
        Assert::true($pjFind('PJ Website rebuild') !== null, 'not deleted from org B');
        DB::delete('customers', ['id' => $foreignCustomer]);
    },

    'permissions: view-only users get 403 and managers can delete' => function (TestClient $c, array $fx) use ($pjFind, $pjTask) {
        $p = $pjFind('PJ Website rebuild');
        $id = (int) $p['id'];
        $wire = $pjTask($id, 'PJ Wireframes');
        $ms = (int) DB::value('SELECT id FROM project_milestones WHERE project_id = ? LIMIT 1', [$id]);

        $c->loginAs($fx['salesA']); // sales-executive: projects.view only (but a team member)
        Assert::status(403, $c->get('/projects/create'));
        Assert::status(403, $c->post('/projects', ['name' => 'PJ Exec project', 'status' => 'active', 'priority' => 'low']));
        Assert::status(403, $c->get("/projects/$id/edit"));
        Assert::status(403, $c->post("/projects/$id", ['name' => 'PJ Renamed', 'status' => 'active', 'priority' => 'low']));
        Assert::status(403, $c->post("/projects/$id/delete"));
        Assert::status(403, $c->post("/projects/$id/tasks", ['title' => 'PJ Exec task']));
        Assert::status(403, $c->post("/projects/$id/tasks/{$wire['id']}", ['title' => 'PJ Exec rename']));
        Assert::status(403, $c->post("/projects/$id/tasks/{$wire['id']}/delete"));
        Assert::status(403, $c->post("/projects/$id/milestones", ['name' => 'PJ Exec milestone']));
        Assert::status(403, $c->post("/projects/$id/milestones/$ms/complete"));
        Assert::status(403, $c->post("/projects/$id/members", ['user_id' => $fx['salesA2']]));
        Assert::true($pjFind('PJ Exec project') === null && $pjFind('PJ Renamed') === null, 'nothing created or renamed');
        Assert::equals('PJ Wireframes', $pjTask($id, 'PJ Wireframes')['title'], 'task unchanged');
        Assert::true($pjTask($id, 'PJ Exec task') === null, 'no task created');

        // the sales manager (projects.*) may delete; the project then disappears
        $internal = $pjFind('PJ Internal tooling');
        $c->loginAs($fx['managerA']);
        Assert::redirectTo('/projects', $c->post('/projects/' . $internal['id'] . '/delete'));
        Assert::true(DB::value('SELECT deleted_at FROM projects WHERE id = ?', [$internal['id']]) !== null, 'soft deleted');
        Assert::status(404, $c->get('/projects/' . $internal['id']));
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.deleted' AND entity_id = ?", [$internal['id']]), 'deletion audited');

        // edit works for the manager
        Assert::redirectTo('/projects/' . $id, $c->post("/projects/$id", ['name' => 'PJ Website rebuild', 'status' => 'completed', 'priority' => 'high', 'owner_id' => $fx['managerA'], 'customer_id' => $p['customer_id'], 'deal_id' => $p['deal_id'], 'budget' => '13000', 'currency' => 'USD']));
        $after = $pjFind('PJ Website rebuild');
        Assert::equals('completed', $after['status']);
        Assert::true($after['completed_at'] !== null, 'completed_at stamped');
        Assert::equals(13000.0, (float) $after['budget']);
        Assert::true((bool) DB::value("SELECT id FROM audit_logs WHERE action = 'project.updated' AND entity_id = ?", [$id]), 'update audited');
        $r = $c->get('/projects', ['status' => 'completed']);
        Assert::contains('PJ Website rebuild', $r->body);
        Assert::status(200, $c->get('/projects', ['status' => 'garbage', 'q' => 'PJ', 'owner_id' => 'x']), 'bad filters fall back');
    },
];
