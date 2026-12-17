<?php
use App\Core\View;
$d = clone $gridStart;
?>
<div class="page-head">
  <div><h1>Calendar</h1><p>Tasks, lead follow-ups and expected deal closes.</p></div>
  <div class="page-actions">
    <div class="seg">
      <a href="<?= e(url('/calendar') . qs(['scope' => 'mine'])) ?>" class="<?= $mine ? 'active' : '' ?>">Mine</a>
      <a href="<?= e(url('/calendar') . qs(['scope' => 'team'])) ?>" class="<?= !$mine ? 'active' : '' ?>">Team</a>
    </div>
    <?php if ($feedUrl): ?><button class="btn" data-modal-open="ics-modal"><?= icon('link', 'sm') ?> Subscribe</button><?php endif; ?>
    <?php if (can('tasks.create')): ?><button class="btn btn-primary" data-modal-open="task-modal" data-task-new><?= icon('plus', 'sm') ?> New task</button><?php endif; ?>
  </div>
</div>
<div class="card">
  <div class="card-head">
    <div class="flex">
      <a class="btn btn-sm btn-icon" href="<?= e(url('/calendar') . qs(['month' => $prev])) ?>" aria-label="Previous month"><?= icon('chevron-left', 'sm') ?></a>
      <a class="btn btn-sm btn-icon" href="<?= e(url('/calendar') . qs(['month' => $next])) ?>" aria-label="Next month"><?= icon('chevron-right', 'sm') ?></a>
      <h2><?= e($first->format('F Y')) ?></h2>
    </div>
    <a class="btn btn-sm" href="<?= e(url('/calendar') . qs(['month' => null])) ?>">Today</a>
  </div>
  <div class="table-wrap">
  <div class="calendar" style="min-width:700px">
    <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dow): ?><div class="dow"><?= $dow ?></div><?php endforeach; ?>
    <?php for ($i = 0; $i < 42; $i++):
        $key = $d->format('Y-m-d');
        $cls = ($d->format('m') !== $first->format('m') ? ' other' : '') . ($key === $today ? ' today' : '');
        $evs = $events[$key] ?? [];
    ?>
      <div class="day<?= $cls ?>">
        <div class="num"><?= (int) $d->format('j') ?></div>
        <?php foreach (array_slice($evs, 0, 4) as $ev):
            $style = $ev['kind'] === 'deal' ? 'style="background:color-mix(in srgb,var(--success) 12%,transparent);color:var(--success);border-left-color:var(--success)"' : ($ev['kind'] === 'followup' && !$ev['overdue'] ? 'style="background:color-mix(in srgb,var(--warning) 12%,transparent);color:#b45309;border-left-color:var(--warning)"' : ''); ?>
          <a class="cal-ev<?= $ev['done'] ? ' done' : '' ?><?= $ev['overdue'] ? ' overdue' : '' ?>" <?= $style ?> href="<?= e(url($ev['url'])) ?>" title="<?= e($ev['time'] . ' ' . $ev['title']) ?>"><?= $ev['time'] ? '<strong>' . e($ev['time']) . '</strong> ' : '' ?><?= e($ev['title']) ?></a>
        <?php endforeach; ?>
        <?php if (count($evs) > 4): ?><div class="xs subtle">+<?= count($evs) - 4 ?> more</div><?php endif; ?>
      </div>
    <?php $d->modify('+1 day'); endfor; ?>
  </div>
  </div>
  <div class="card-foot flex flex-wrap small muted">
    <span class="flex gap-sm"><span class="color-swatch" style="background:var(--primary)"></span> Task</span>
    <span class="flex gap-sm"><span class="color-swatch" style="background:var(--warning)"></span> Lead follow-up</span>
    <span class="flex gap-sm"><span class="color-swatch" style="background:var(--success)"></span> Expected deal close</span>
    <span class="flex gap-sm"><span class="color-swatch" style="background:var(--danger)"></span> Overdue</span>
  </div>
</div>
<?php if ($feedUrl): ?>
<div class="modal-backdrop" id="ics-modal"><div class="modal">
  <div class="modal-head"><h3>Subscribe in your calendar app</h3><button class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="muted">Add this private URL in Google Calendar (Other calendars → From URL), Outlook (Add calendar → Subscribe from web) or Apple Calendar. It contains your open tasks and lead follow-ups and refreshes automatically.</p>
    <div class="copy-field"><input id="ics-url" readonly value="<?= e($feedUrl) ?>"><button class="btn" data-copy="ics-url"><?= icon('copy', 'sm') ?></button></div>
    <p class="xs subtle mt-1">Keep this link private. You can regenerate it from your profile.</p>
  </div>
</div></div>
<?php endif; ?>
<?= View::partial('org/tasks/_modal', []) ?>
