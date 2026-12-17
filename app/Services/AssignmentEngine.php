<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Lead assignment. Active rules are evaluated by priority (lowest number first); the first rule
 * whose conditions all match decides the owner:
 *   specific_user     → the selected employee
 *   round_robin       → rotate through the selected employees
 *   team_round_robin  → rotate through active members of a team
 *   least_loaded      → selected employee with the fewest open leads
 *   manual            → leave unassigned for a manager to assign
 * If no rule matches, the organization's fallback owner (settings: leads.default_owner) is used.
 */
final class AssignmentEngine
{
    public const METHODS = [
        'round_robin' => 'Round-robin between selected employees',
        'team_round_robin' => 'Round-robin within a sales team',
        'specific_user' => 'Always assign to a specific employee',
        'least_loaded' => 'Employee with the fewest open leads',
        'manual' => 'Leave unassigned (manual assignment)',
    ];

    /** @return array{user_id: ?int, rule_id: ?int, rule_name: ?string} */
    public static function resolve(array $lead, ?int $preferredRuleId = null): array
    {
        $orgId = Tenant::id();
        return DB::transaction(function () use ($lead, $orgId, $preferredRuleId) {
            $rules = DB::select('SELECT * FROM lead_assignment_rules WHERE organization_id = ? AND is_active = 1 ORDER BY priority, id FOR UPDATE', [$orgId]);
            if ($preferredRuleId) {
                usort($rules, fn ($a, $b) => ((int) $b['id'] === $preferredRuleId) <=> ((int) $a['id'] === $preferredRuleId));
            }
            foreach ($rules as $rule) {
                $conditions = json_decode((string) $rule['conditions'], true) ?: [];
                if (!Conditions::matchAll($conditions, fn ($f) => Conditions::leadValue($lead, $f))) {
                    continue;
                }
                $userId = self::pick($rule);
                if ($rule['method'] === 'manual') {
                    return ['user_id' => null, 'rule_id' => (int) $rule['id'], 'rule_name' => $rule['name']];
                }
                if ($userId) {
                    DB::query('UPDATE lead_assignment_rules SET last_user_id = ?, assigned_count = assigned_count + 1, updated_at = ? WHERE id = ?', [$userId, DB::now(), $rule['id']]);
                    return ['user_id' => $userId, 'rule_id' => (int) $rule['id'], 'rule_name' => $rule['name']];
                }
            }
            $fallback = (int) Settings::org('leads.default_owner', 0);
            if ($fallback && self::activeUsers([$fallback])) {
                return ['user_id' => $fallback, 'rule_id' => null, 'rule_name' => 'Default owner'];
            }
            return ['user_id' => null, 'rule_id' => null, 'rule_name' => null];
        });
    }

    private static function pick(array $rule): ?int
    {
        $ids = array_map('intval', json_decode((string) $rule['user_ids'], true) ?: []);
        switch ($rule['method']) {
            case 'specific_user':
                $active = self::activeUsers(array_slice($ids, 0, 1));
                return $active[0] ?? null;
            case 'team_round_robin':
                if (!$rule['team_id']) {
                    return null;
                }
                $members = array_map('intval', DB::column(
                    "SELECT id FROM users WHERE organization_id = ? AND team_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY id",
                    [Tenant::id(), $rule['team_id']]
                ));
                return self::rotate($members, $rule['last_user_id'] ? (int) $rule['last_user_id'] : null);
            case 'least_loaded':
                $active = self::activeUsers($ids);
                if (!$active) {
                    return null;
                }
                $in = implode(',', array_fill(0, count($active), '?'));
                $loads = [];
                foreach (DB::select(
                    "SELECT l.owner_id, COUNT(*) c FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id
                     WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.owner_id IN ($in) AND COALESCE(s.is_won,0) = 0 AND COALESCE(s.is_lost,0) = 0
                     GROUP BY l.owner_id",
                    [Tenant::id(), ...$active]
                ) as $r) {
                    $loads[(int) $r['owner_id']] = (int) $r['c'];
                }
                usort($active, fn ($a, $b) => ($loads[$a] ?? 0) <=> ($loads[$b] ?? 0) ?: $a <=> $b);
                return $active[0];
            case 'round_robin':
                return self::rotate(self::activeUsers($ids), $rule['last_user_id'] ? (int) $rule['last_user_id'] : null, $ids);
            default:
                return null;
        }
    }

    /** Next user after $last in configured order (skips inactive). */
    private static function rotate(array $active, ?int $last, ?array $order = null): ?int
    {
        if (!$active) {
            return null;
        }
        $order ??= $active;
        $order = array_values(array_filter($order, fn ($id) => in_array($id, $active, true)));
        if ($last === null || !in_array($last, $order, true)) {
            // Start after the last user's position in the original list if they became inactive
            return $order[0];
        }
        $pos = array_search($last, $order, true);
        return $order[($pos + 1) % count($order)];
    }

    /** Filter user ids to active users of the current organization, keeping order. */
    public static function activeUsers(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $active = array_map('intval', DB::column(
            "SELECT id FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL AND id IN ($in)",
            [Tenant::id(), ...$ids]
        ));
        return array_values(array_filter($ids, fn ($id) => in_array($id, $active, true)));
    }
}
