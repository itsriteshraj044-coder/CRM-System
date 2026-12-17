<?php $fv = fn ($k) => is_string($filters[$k] ?? null) ? $filters[$k] : ''; ?>
<div class="page-head"><div><h1>Audit log</h1><p>Security-relevant and data-changing actions in your organization.</p></div></div>
<div class="card">
  <form class="filters" method="get">
    <input type="search" name="actor" value="<?= e($fv('actor')) ?>" placeholder="Actor name">
    <input type="search" name="action" value="<?= e($fv('action')) ?>" placeholder="Action (e.g. lead.)">
    <select name="entity"><option value="">All entities</option><?php foreach ($entities as $en): ?><option <?= selected($en, $fv('entity')) ?>><?= e($en) ?></option><?php endforeach; ?></select>
    <input type="date" name="from" value="<?= e($fv('from')) ?>" aria-label="From">
    <input type="date" name="to" value="<?= e($fv('to')) ?>" aria-label="To">
    <button class="btn btn-sm btn-primary">Filter</button>
  </form>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Description</th><th>IP</th><th></th></tr></thead>
    <tbody>
    <?php if (!$p['data']): ?><tr><td colspan="6"><div class="empty"><?= icon('scroll-text') ?><h3>No audit entries</h3></div></td></tr><?php endif; ?>
    <?php foreach ($p['data'] as $a): $changes = $a['changes'] ? json_decode((string) $a['changes'], true) : null; ?>
      <tr>
        <td class="nowrap small"><?= e(fmt_datetime($a['created_at'])) ?></td>
        <td><?= e($a['actor_name'] ?: ucfirst(str_replace('_', ' ', $a['actor_type']))) ?><div class="xs subtle"><?= e($a['actor_type']) ?></div></td>
        <td><code><?= e($a['action']) ?></code><?php if ($a['entity_type']): ?><div class="xs subtle"><?= e($a['entity_type']) ?> #<?= (int) $a['entity_id'] ?></div><?php endif; ?></td>
        <td class="small"><?= e($a['description']) ?></td>
        <td class="xs subtle"><?= e($a['ip']) ?></td>
        <td class="actions"><?php if ($changes): ?><button type="button" class="btn btn-xs btn-ghost" onclick="this.closest('tr').nextElementSibling.classList.toggle('hidden')">Changes</button><?php endif; ?></td>
      </tr>
      <?php if ($changes): ?>
      <tr class="hidden"><td colspan="6" style="background:var(--surface-2)">
        <table class="table table-compact"><thead><tr><th>Field</th><th>From</th><th>To</th></tr></thead><tbody>
        <?php foreach ($changes as $field => $ch): ?>
          <tr><td><code><?= e($field) ?></code></td>
            <td class="small"><?= e(is_array($ch) && array_key_exists('from', $ch) ? (is_scalar($ch['from']) || $ch['from'] === null ? (string) $ch['from'] : json_encode($ch['from'])) : '') ?></td>
            <td class="small"><?= e(is_array($ch) && array_key_exists('to', $ch) ? (is_scalar($ch['to']) || $ch['to'] === null ? (string) $ch['to'] : json_encode($ch['to'])) : json_encode($ch)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </td></tr>
      <?php endif; ?>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
