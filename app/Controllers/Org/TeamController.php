<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Models\Team;
use App\Services\Audit;
use App\Services\TenantGuard;

final class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('teams.view');
        $org = Tenant::id();
        $teams = DB::select('SELECT t.*, m.name AS manager_name FROM teams t LEFT JOIN users m ON m.id = t.manager_user_id WHERE t.organization_id = ? ORDER BY t.name', [$org]);
        $users = DB::select('SELECT id, name, team_id, job_title FROM users WHERE organization_id = ? AND deleted_at IS NULL ORDER BY name', [$org]);
        $members = [];
        foreach ($users as $u) {
            if ($u['team_id']) {
                $members[(int) $u['team_id']][] = $u;
            }
        }
        return $this->view('org/teams/index', ['title' => 'Teams', 'teams' => $teams, 'users' => $users, 'members' => $members]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('teams.manage');
        $data = $this->data($request);
        $id = Team::create(['name' => $data['name'], 'description' => $data['description'], 'manager_user_id' => $data['manager_user_id']]);
        $this->syncMembers($id, $data['members']);
        Audit::log('team.created', 'team', $id, 'Created team ' . $data['name']);
        return $this->redirect('/teams', 'Team created.');
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('teams.manage');
        Team::findOrFail($id);
        $data = $this->data($request);
        Team::update($id, ['name' => $data['name'], 'description' => $data['description'], 'manager_user_id' => $data['manager_user_id']]);
        $this->syncMembers($id, $data['members']);
        Audit::log('team.updated', 'team', $id, 'Updated team ' . $data['name']);
        return $this->redirect('/teams', 'Team updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('teams.manage');
        $t = Team::findOrFail($id);
        DB::query('UPDATE users SET team_id = NULL WHERE organization_id = ? AND team_id = ?', [Tenant::id(), $id]);
        Team::delete($id);
        Audit::log('team.deleted', 'team', $id, 'Deleted team ' . $t['name']);
        return $this->redirect('/teams', 'Team deleted. Members are now without a team.');
    }

    private function data(Request $request): array
    {
        $data = $this->validate($request, ['name' => 'required|max:120', 'description' => 'nullable|max:255', 'manager_user_id' => 'nullable|integer', 'members' => 'nullable|array']);
        $data['manager_user_id'] = TenantGuard::id('users', $data['manager_user_id'] ?? null, 'manager_user_id', 'Manager');
        $data['members'] = TenantGuard::ids('users', (array) ($data['members'] ?? []));
        if ($data['manager_user_id'] && !in_array($data['manager_user_id'], $data['members'], true)) {
            $data['members'][] = $data['manager_user_id'];
        }
        $data['description'] ??= null;
        return $data;
    }

    private function syncMembers(int $teamId, array $ids): void
    {
        $org = Tenant::id();
        if (!Auth::isOrgAdmin()) {
            // Non-admins cannot change their own membership: joining a team widens a team-scoped role's data access.
            $me = (int) Auth::id();
            $wasMember = (int) (Auth::user()['team_id'] ?? 0) === $teamId;
            $ids = array_values(array_diff($ids, [$me]));
            if ($wasMember) {
                $ids[] = $me;
            }
        }
        DB::query('UPDATE users SET team_id = NULL WHERE organization_id = ? AND team_id = ?', [$org, $teamId]);
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            DB::query("UPDATE users SET team_id = ? WHERE organization_id = ? AND id IN ($in)", [$teamId, $org, ...$ids]);
        }
    }
}
