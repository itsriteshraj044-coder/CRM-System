<?php
use App\Services\Automation\Automation;
?>
<div class="page-head">
  <div><h1>Automation</h1><p>Workflows that assign, notify, follow up and update records for you.</p></div>
  <div class="page-actions">
    <a href="<?= e(url('/automation/logs')) ?>" class="btn"><?= icon('scroll-text', 'sm') ?> Run logs</a>
    <?php if (can('automation.create')): ?><a href="<?= e(url('/automation/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> New workflow</a><?php endif; ?>
  </div>
</div>
<?php if ($usage['limit'] !== null): ?>
  <div class="small muted mb-2">Using <?= (int) $usage['used'] ?> of <?= (int) $usage['limit'] ?> workflows on your plan.</div>
<?php endif; ?>
<div class="card">
  <?php if (!$workflows): ?>
    <div class="empty"><?= icon('zap') ?><h3>No workflows yet</h3><p>Create your first workflow, e.g. “New Facebook lead → create a call task for the owner”.</p>
      <?php if (can('automation.create')): ?><a class="btn btn-primary mt-1" href="<?= e(url('/automation/create')) ?>">Create workflow</a><?php endif; ?></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Workflow</th><th>Trigger</th><th>Steps</th><th class="right">Runs</th><th>Last run</th><th>Active</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($workflows as $w): $acts = json_decode((string) $w['actions'], true) ?: []; ?>
      <tr>
        <td><div class="cell-main"><span class="stat-icon" style="width:34px;height:34px;border-radius:9px"><?= icon('zap', 'sm') ?></span>
          <div><a href="<?= e(url('/automation/' . $w['id'] . '/edit')) ?>"><?= e($w['name']) ?></a><?php if ($w['description']): ?><div class="sub"><?= e(str_limit($w['description'], 70)) ?></div><?php endif; ?></div></div></td>
        <td><span class="pill"><?= e(Automation::TRIGGERS[$w['trigger_event']][0] ?? $w['trigger_event']) ?></span></td>
        <td class="small muted"><?= e(implode(' → ', array_map(fn ($a) => Automation::ACTIONS[$a['type'] ?? ''][0] ?? '?', $acts))) ?></td>
        <td class="right"><?= number_format((int) $w['run_count']) ?><?php if ($w['failures']): ?> <a class="xs text-danger" href="<?= e(url('/automation/logs?workflow=' . $w['id'] . '&status=failed')) ?>">(<?= (int) $w['failures'] ?> failed)</a><?php endif; ?></td>
        <td class="nowrap small"><?= e(time_ago($w['last_run_at'])) ?></td>
        <td>
          <?php if (can('automation.edit')): ?>
            <form method="post" action="<?= e(url('/automation/' . $w['id'] . '/toggle')) ?>"><?= csrf_field() ?>
              <label class="switch"><input type="checkbox" <?= checked($w['is_active']) ?> onchange="this.form.submit()"><span class="track"></span></label></form>
          <?php else: ?><?= $w['is_active'] ? badge('Active', '#10b981') : badge('Paused') ?><?php endif; ?>
        </td>
        <td class="actions">
          <a class="btn btn-ghost btn-sm btn-icon" href="<?= e(url('/automation/logs?workflow=' . $w['id'])) ?>" title="Logs"><?= icon('list', 'sm') ?></a>
          <?php if (can('automation.edit')): ?><a class="btn btn-ghost btn-sm btn-icon" href="<?= e(url('/automation/' . $w['id'] . '/edit')) ?>" title="Edit"><?= icon('pencil', 'sm') ?></a><?php endif; ?>
          <?php if (can('automation.delete')): ?><form method="post" action="<?= e(url('/automation/' . $w['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this workflow? Its logs are kept."><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-icon" title="Delete"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
