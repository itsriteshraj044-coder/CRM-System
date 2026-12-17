<?php use App\Controllers\Admin\PlanController as PC; ?>
<div class="page-head">
  <div><h1>Plans</h1><p>Pricing, trials, limits and included modules. Organizations inherit these unless overridden.</p></div>
  <div class="page-actions"><a class="btn btn-primary" href="<?= e(url('/admin/plans/create')) ?>"><?= icon('plus', 'sm') ?> New plan</a></div>
</div>
<div class="grid grid-4">
<?php foreach ($plans as $pl): $mods = json_decode((string) $pl['modules'], true) ?: []; $feat = json_decode((string) $pl['features'], true) ?: []; ?>
  <div class="plan-card">
    <div class="flex between"><h2><?= e($pl['name']) ?></h2>
      <?= $pl['is_active'] ? ($pl['is_public'] ? badge('Public', '#10b981') : badge('Private', '#6366f1')) : badge('Inactive', '#64748b') ?></div>
    <p class="small muted mt-1"><?= e($pl['description']) ?></p>
    <div class="plan-price"><?= e(money($pl['price_monthly'], $pl['currency'])) ?><span class="small subtle" style="font-weight:500">/mo</span></div>
    <div class="small subtle"><?= e(money($pl['price_yearly'], $pl['currency'])) ?>/yr · <?= (int) $pl['trial_days'] ?>-day trial</div>
    <hr>
    <ul class="list small">
      <?php foreach (PC::LIMITS as $k => $label): ?><li style="padding:5px 0"><span class="muted"><?= e($label) ?></span><strong style="margin-left:auto"><?= $pl[$k] === null ? 'Unlimited' : number_format((int) $pl[$k]) ?></strong></li><?php endforeach; ?>
    </ul>
    <div class="flex flex-wrap gap-sm mt-1">
      <?php foreach ($mods as $m): if (isset($features[$m]) && !$features[$m][2]): ?><span class="pill"><?= e($features[$m][0]) ?></span><?php endif; endforeach; ?>
    </div>
    <?php if ($feat): ?><ul class="small mt-1" style="padding-left:18px;margin-bottom:0"><?php foreach ($feat as $f): ?><li><?= e($f) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <hr>
    <div class="flex between"><span class="small subtle"><?= (int) $pl['orgs_count'] ?> organization(s)</span>
      <div class="flex gap-sm">
        <a class="btn btn-sm" href="<?= e(url('/admin/plans/' . $pl['id'] . '/edit')) ?>">Edit</a>
        <form method="post" action="<?= e(url('/admin/plans/' . $pl['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete the <?= e($pl['name']) ?> plan?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" type="submit" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form>
      </div>
    </div>
  </div>
<?php endforeach; ?>
</div>
<?php if (!$plans): ?><div class="card"><div class="empty"><?= icon('layers') ?><h3>No plans yet</h3><p>Create your first subscription plan.</p></div></div><?php endif; ?>
