<?php $scopes = ['own' => 'Own records', 'team' => 'Team records', 'all' => 'All records']; ?>
<div class="page-head">
  <div><h1>Roles &amp; permissions</h1><p>Control what each role can view, create, edit, delete, export, import and assign.</p></div>
  <?php if (can('roles.manage')): ?><div class="page-actions"><a class="btn btn-primary" href="<?= e(url('/roles/create')) ?>"><?= icon('plus', 'sm') ?> New role</a></div><?php endif; ?>
</div>
<div class="card"><div class="table-wrap"><table class="table">
  <thead><tr><th>Role</th><th>Data visibility</th><th>Permissions</th><th>Employees</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($roles as $r): ?>
    <tr>
      <td><div style="font-weight:600"><?= e($r['name']) ?> <?= $r['is_admin'] ? '<span class="pill">Full access</span>' : ($r['is_system'] ? '<span class="pill">Built-in</span>' : '<span class="pill">Custom</span>') ?></div>
        <?php if ($r['description']): ?><div class="xs subtle"><?= e($r['description']) ?></div><?php endif; ?></td>
      <td><?= e($r['is_admin'] ? 'All records' : $scopes[$r['data_scope']]) ?></td>
      <td><?= $r['is_admin'] ? 'All' : (int) $r['perms'] ?></td>
      <td><?= (int) $r['users'] ?></td>
      <td class="actions">
        <?php if (can('roles.manage') && !$r['is_admin']): ?>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('/roles/' . $r['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a>
          <?php if (!$r['is_system'] && !$r['users']): ?>
            <form class="inline-form" method="post" action="<?= e(url('/roles/' . $r['id'] . '/delete')) ?>" data-confirm="Delete the role <?= e($r['name']) ?>?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost"><?= icon('trash-2', 'sm') ?></button></form>
          <?php endif; ?>
        <?php elseif ($r['is_admin']): ?><span class="xs subtle"><?= icon('lock', 'sm') ?> Locked</span><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
