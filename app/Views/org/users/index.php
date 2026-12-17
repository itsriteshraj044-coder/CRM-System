<div class="page-head">
  <div><h1>Employees</h1><p><?= (int) $limit['used'] ?> <?= $limit['limit'] !== null ? 'of ' . (int) $limit['limit'] . ' ' : '' ?>users on your plan</p></div>
  <div class="page-actions">
    <?php if (can('teams.view')): ?><a class="btn" href="<?= e(url('/teams')) ?>"><?= icon('users', 'sm') ?> Teams</a><?php endif; ?>
    <?php if (can('roles.view')): ?><a class="btn" href="<?= e(url('/roles')) ?>"><?= icon('shield-check', 'sm') ?> Roles</a><?php endif; ?>
    <?php if (can('users.create')): ?><a class="btn btn-primary" href="<?= e(url('/users/create')) ?>"><?= icon('user-plus', 'sm') ?> Add employee</a><?php endif; ?>
  </div>
</div>
<div class="card">
  <form class="filters" method="get">
    <input class="grow" type="search" name="q" value="<?= e($_GET['q'] ?? ($GLOBALS['request']->query['q'] ?? '')) ?>" placeholder="Search name, email, phone…">
    <select name="role_id" data-autosubmit><option value="">All roles</option><?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>" <?= selected($r['id'], $GLOBALS['request']->query['role_id'] ?? '') ?>><?= e($r['name']) ?></option><?php endforeach; ?></select>
    <select name="team_id" data-autosubmit><option value="">All teams</option><?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], $GLOBALS['request']->query['team_id'] ?? '') ?>><?= e($t['name']) ?></option><?php endforeach; ?></select>
    <select name="status" data-autosubmit><option value="">Any status</option><option value="active" <?= selected('active', $GLOBALS['request']->query['status'] ?? '') ?>>Active</option><option value="inactive" <?= selected('inactive', $GLOBALS['request']->query['status'] ?? '') ?>>Inactive</option></select>
  </form>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Employee</th><th>Role</th><th>Team</th><th>Status</th><th>Last login</th><th></th></tr></thead>
      <tbody>
      <?php if (!$p['data']): ?><tr><td colspan="6"><div class="empty"><?= icon('users') ?><h3>No employees found</h3></div></td></tr><?php endif; ?>
      <?php foreach ($p['data'] as $u): ?>
        <tr>
          <td><div class="cell-main"><span class="avatar"><?= e(initials($u['name'])) ?></span><div><a href="<?= e(url('/users/' . $u['id'])) ?>"><?= e($u['name']) ?></a><?= $u['is_owner'] ? ' <span class="pill">Owner</span>' : '' ?><div class="sub"><?= e($u['email']) ?><?= $u['job_title'] ? ' · ' . e($u['job_title']) : '' ?></div></div></div></td>
          <td><?= e($u['role_name'] ?? '—') ?></td>
          <td><?= e($u['team_name'] ?? '—') ?></td>
          <td><?= $u['status'] === 'active' ? badge('Active', '#10b981') : badge('Inactive', '#94a3b8') ?></td>
          <td class="small muted"><?= $u['last_login_at'] ? e(time_ago($u['last_login_at'])) : 'Never' ?></td>
          <td class="actions"><?php if (can('users.edit')): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('/users/' . $u['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?></a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
