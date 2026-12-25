<?php $statusColors = ['trial' => '#6366f1', 'active' => '#10b981', 'suspended' => '#f59e0b', 'cancelled' => '#ef4444']; ?>
<div class="page-head">
  <div><h1>Organizations</h1><p>Client workspaces hosted on the platform. Each one has fully isolated data.</p></div>
  <div class="page-actions">
    <div class="dropdown">
      <button class="btn btn-lime" data-dropdown><?= icon('sparkles', 'sm') ?> Create demo workspace</button>
      <div class="dropdown-menu">
        <div class="head">A new organization filled with sample data</div>
        <?php foreach (\App\Services\DemoData::PROFILES as $key => $profile): ?>
          <form method="post" action="<?= e(url('/admin/organizations/demo')) ?>" data-confirm="Create the <?= e($profile['label']) ?> demo organization with sample leads, deals, quotes, tickets and more?" data-confirm-style="primary">
            <?= csrf_field() ?><input type="hidden" name="industry" value="<?= e($key) ?>">
            <button type="submit"><?= icon($key === 'travel' ? 'plane' : 'building-2', 'sm') ?> <?= e($profile['label']) ?> demo</button>
          </form>
        <?php endforeach; ?>
      </div>
    </div>
    <a class="btn btn-primary" href="<?= e(url('/admin/organizations/create')) ?>"><?= icon('plus', 'sm') ?> New organization</a>
  </div>
</div>
<div class="card">
  <form class="filters" method="get">
    <input type="search" name="q" class="grow" placeholder="Search by name, slug or email" value="<?= e($filters['q'] ?? '') ?>">
    <select name="status" data-autosubmit><option value="">All statuses</option>
      <?php foreach (['trial', 'active', 'suspended', 'cancelled'] as $s): ?><option value="<?= $s ?>" <?= selected($s, $filters['status'] ?? '') ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
    </select>
    <select name="plan" data-autosubmit><option value="">All plans</option>
      <?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], $filters['plan'] ?? '') ?>><?= e($pl['name']) ?></option><?php endforeach; ?>
    </select>
    <select name="template" data-autosubmit><option value="">All industries</option>
      <?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], $filters['template'] ?? '') ?>><?= e($t['name']) ?></option><?php endforeach; ?>
    </select>
    <select name="sort" data-autosubmit><option value="created_at">Newest first</option><option value="name" <?= selected('name', $filters['sort'] ?? '') ?>>Name A–Z</option></select>
    <button class="btn btn-sm" type="submit"><?= icon('search', 'sm') ?> Filter</button>
  </form>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Organization</th><th>Industry</th><th>Plan</th><th>Status</th><th class="right">Users</th><th class="right">Leads</th><th class="right">FB pages</th><th>Created</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $o): ?>
        <tr>
          <td><div class="cell-main"><span class="avatar sm" style="<?= $o['primary_color'] ? 'background:' . e($o['primary_color']) . ';color:#fff' : '' ?>"><?= e(initials($o['name'])) ?></span>
            <div><a href="<?= e(url('/admin/organizations/' . $o['id'])) ?>"><?= e($o['name']) ?></a><div class="sub"><?= e($o['slug']) ?><?= $o['email'] ? ' · ' . e($o['email']) : '' ?></div></div></div></td>
          <td class="small"><?= e($o['template_name'] ?? 'Generic') ?></td>
          <td><?= e($o['plan_name'] ?? '—') ?></td>
          <td><?= badge(ucfirst($o['status']), $statusColors[$o['status']] ?? '#64748b') ?></td>
          <td class="right"><?= (int) $o['users_count'] ?></td>
          <td class="right"><?= number_format((int) $o['leads_count']) ?></td>
          <td class="right"><?= (int) $o['pages_count'] ?></td>
          <td class="nowrap subtle small"><?= e(fmt_date($o['created_at'])) ?></td>
          <td class="actions"><a class="btn btn-sm" href="<?= e(url('/admin/organizations/' . $o['id'])) ?>">Manage</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$p['data']): ?><tr><td colspan="9"><div class="empty"><?= icon('building') ?><h3>No organizations found</h3><p>Try different filters or create a new organization.</p></div></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
