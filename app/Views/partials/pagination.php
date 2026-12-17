<?php
/** @var array $p paginate() result */
if (!isset($p) || $p['total'] === 0) {
    return;
}
$from = ($p['page'] - 1) * $p['per_page'] + 1;
$to = min($p['total'], $p['page'] * $p['per_page']);
$start = max(1, $p['page'] - 2);
$end = min($p['pages'], $p['page'] + 2);
?>
<div class="pagination">
  <div>Showing <strong><?= number_format($from) ?>–<?= number_format($to) ?></strong> of <strong><?= number_format($p['total']) ?></strong></div>
  <?php if ($p['pages'] > 1): ?>
  <div class="pages">
    <?php if ($p['page'] > 1): ?><a href="<?= e(qs(['page' => $p['page'] - 1])) ?>" aria-label="Previous">‹</a><?php endif; ?>
    <?php if ($start > 1): ?><a href="<?= e(qs(['page' => 1])) ?>">1</a><?php if ($start > 2): ?><span class="subtle">…</span><?php endif; endif; ?>
    <?php for ($i = $start; $i <= $end; $i++): ?>
      <?php if ($i === $p['page']): ?><span class="cur"><?= $i ?></span><?php else: ?><a href="<?= e(qs(['page' => $i])) ?>"><?= $i ?></a><?php endif; ?>
    <?php endfor; ?>
    <?php if ($end < $p['pages']): ?><?php if ($end < $p['pages'] - 1): ?><span class="subtle">…</span><?php endif; ?><a href="<?= e(qs(['page' => $p['pages']])) ?>"><?= $p['pages'] ?></a><?php endif; ?>
    <?php if ($p['page'] < $p['pages']): ?><a href="<?= e(qs(['page' => $p['page'] + 1])) ?>" aria-label="Next">›</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
