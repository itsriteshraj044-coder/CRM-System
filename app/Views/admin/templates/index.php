<div class="page-head">
  <div><h1>Industry templates</h1><p>Reusable CRM blueprints: statuses, sources, pipelines, custom fields, widgets and starter workflows.</p></div>
  <div class="page-actions"><a class="btn btn-primary" href="<?= e(url('/admin/templates/create')) ?>"><?= icon('plus', 'sm') ?> New template</a></div>
</div>
<div class="grid grid-3">
<?php foreach ($templates as $t): $c = $t['config']; $fields = 0; foreach ((array) ($c['custom_fields'] ?? []) as $fs) { $fields += count((array) $fs); } ?>
  <div class="card">
    <div class="card-body">
      <div class="flex between" style="align-items:flex-start">
        <div class="flex"><span class="stat-icon"><?= icon($t['icon'] ?: 'layout-template') ?></span><div><h3><?= e($t['name']) ?></h3><div class="xs subtle"><?= e($t['slug']) ?></div></div></div>
        <div class="flex gap-sm"><?= $t['is_system'] ? '<span class="pill">Built-in</span>' : '' ?><?= $t['is_active'] ? '' : badge('Inactive', '#64748b') ?></div>
      </div>
      <p class="small muted mt-1"><?= e($t['description']) ?></p>
      <div class="flex flex-wrap gap-sm small">
        <span class="pill"><?= count((array) ($c['statuses'] ?? [])) ?> statuses</span>
        <span class="pill"><?= count((array) ($c['pipelines'] ?? [])) ?> pipeline(s)</span>
        <span class="pill"><?= $fields ?> custom fields</span>
        <span class="pill"><?= count((array) ($c['sources'] ?? [])) ?> sources</span>
        <span class="pill"><?= count((array) ($c['workflows'] ?? [])) ?> workflows</span>
      </div>
      <?php if (!empty($c['pipelines'][0]['stages'])): ?>
        <div class="xs subtle mt-1"><?= e(implode(' → ', array_map(fn ($s) => $s[0], $c['pipelines'][0]['stages']))) ?></div>
      <?php endif; ?>
    </div>
    <div class="card-foot flex between">
      <span class="small subtle"><?= (int) $t['orgs_count'] ?> organization(s)</span>
      <div class="flex gap-sm">
        <a class="btn btn-sm" href="<?= e(url('/admin/templates/' . $t['id'] . '/edit')) ?>">Edit</a>
        <form method="post" action="<?= e(url('/admin/templates/' . $t['id'] . '/clone')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-sm" type="submit" title="Duplicate"><?= icon('copy', 'sm') ?></button></form>
        <?php if (!$t['is_system']): ?><form method="post" action="<?= e(url('/admin/templates/' . $t['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete template <?= e($t['name']) ?>?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" type="submit" title="Delete"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?>
      </div>
    </div>
  </div>
<?php endforeach; ?>
</div>
