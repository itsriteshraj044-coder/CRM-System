<?php
use App\Core\View;
$colors = ['success' => '#10b981', 'partial' => '#f59e0b', 'failed' => '#ef4444', 'skipped' => '#64748b'];
?>
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/automation')) ?>">Automation</a> <?= icon('chevron-right', 'sm') ?> Logs</div><h1>Automation logs</h1>
    <p>Every workflow run with step-by-step results.<?= $pending ? ' ' . (int) $pending . ' delayed step(s) waiting in the queue.' : '' ?></p></div>
</div>
<div class="card">
  <form class="filters" method="get">
    <select name="workflow" data-autosubmit><option value="">All workflows</option>
      <?php foreach ($workflows as $w): ?><option value="<?= (int) $w['id'] ?>" <?= selected($filters['workflow'] ?? '', $w['id']) ?>><?= e($w['name']) ?></option><?php endforeach; ?></select>
    <select name="status" data-autosubmit><option value="">Any result</option>
      <?php foreach (array_keys($colors) as $s): ?><option value="<?= $s ?>" <?= selected($filters['status'] ?? '', $s) ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
  </form>
  <?php if (!$p['data']): ?><div class="empty"><?= icon('scroll-text') ?><h3>No runs yet</h3><p>Workflow runs will appear here.</p></div><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>When</th><th>Workflow</th><th>Record</th><th>Result</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $l):
        $steps = json_decode((string) $l['details'], true) ?: [];
        $seg = ['lead' => 'leads', 'deal' => 'deals', 'task' => 'tasks', 'contact' => 'contacts'][$l['subject_type']] ?? null; ?>
      <tr>
        <td class="nowrap small"><?= e(fmt_datetime($l['created_at'])) ?></td>
        <td><?= e($l['workflow_name'] ?? '(deleted)') ?></td>
        <td class="nowrap"><?php if ($seg): ?><a href="<?= e(url('/' . $seg . ($seg === 'tasks' ? '?task=' : '/') . $l['subject_id'])) ?>"><?= e(ucfirst($l['subject_type'])) ?> #<?= (int) $l['subject_id'] ?></a><?php endif; ?></td>
        <td><?= badge(ucfirst($l['status']), $colors[$l['status']] ?? '#64748b') ?></td>
        <td class="small">
          <?php if ($steps): ?><ol style="margin:0;padding-left:18px"><?php foreach ($steps as $s): ?><li class="<?= !empty($s['ok']) ? '' : 'text-danger' ?>"><strong><?= e($s['type'] ?? '') ?></strong> — <?= e($s['message'] ?? '') ?></li><?php endforeach; ?></ol>
          <?php else: ?><?= e($l['message']) ?><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
