<?php
/** @var array $cfg @var array $record @var array $fields @var ?array $owner @var string $name @var string $subtitle @var string $related @var array $tasks */
use App\Services\CustomFields;

$m = $cfg['module'];
$skip = ['owner_id'];
$privacy = in_array($cfg['type'], ['contact', 'customer'], true);
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/' . $m)) ?>"><?= e($cfg['plural']) ?></a> / <?= e($name) ?></div>
    <div class="profile-head">
      <span class="avatar lg"><?= e(initials($name)) ?></span>
      <div><h1><?= e($name) ?></h1><?php if ($subtitle): ?><p><?= e($subtitle) ?></p><?php endif; ?></div>
    </div>
  </div>
  <div class="page-actions">
    <?php if (in_array($cfg['type'], ['customer', 'contact', 'company'], true)): ?>
      <?= \App\Core\View::partial('partials/record_create_menu', ['link' => [$cfg['type'] . '_id' => (int) $record['id']]]) ?>
    <?php endif; ?>
    <?php if (can($m . '.edit')): ?><a class="btn" href="<?= e(url('/' . $m . '/' . $record['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a><?php endif; ?>
    <?php if ($privacy || can($m . '.delete')): ?>
    <div class="dropdown">
      <button class="btn btn-icon" data-dropdown aria-label="More actions"><?= icon('more-horizontal') ?></button>
      <div class="dropdown-menu">
        <?php if ($privacy): ?>
          <a href="<?= e(url('/records/' . $cfg['type'] . '/' . $record['id'] . '/privacy-export')) ?>"><?= icon('download', 'sm') ?> Export personal data (GDPR)</a>
          <?php if (can($m . '.delete')): ?><button data-modal-open="erase-modal"><?= icon('shield-off', 'sm') ?> Erase personal data</button><?php endif; ?>
        <?php endif; ?>
        <?php if (can($m . '.delete')): ?>
          <div class="sep"></div>
          <form method="post" action="<?= e(url('/' . $m . '/' . $record['id'] . '/delete')) ?>" data-confirm="Delete this <?= e(strtolower($cfg['singular'])) ?>?"><?= csrf_field() ?><button type="submit" class="text-danger"><?= icon('trash-2', 'sm') ?> Delete</button></form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-sidebar">
  <div>
    <?= \App\Core\View::partial('org/records/_panels', ['type' => $cfg['type'], 'id' => (int) $record['id'], 'record' => $record]) ?>
  </div>
  <div class="stack">
    <div class="card">
      <div class="card-head"><h3>About</h3></div>
      <div class="card-body">
        <dl class="kv">
          <?php foreach ($fields as $k => $f):
              if (in_array($k, $skip, true)) continue;
              $v = $record[$k] ?? null;
              if ($v === null || $v === '') continue;
              if (($f['type'] ?? '') === 'select') { $v = $f['options'][$v] ?? $v; }
              if (($f['type'] ?? '') === 'checkbox') { $v = $v ? 'Yes' . (!empty($record['consent_at']) ? ' (' . fmt_date($record['consent_at']) . ')' : '') : 'No'; } ?>
            <dt><?= e($f['label']) ?></dt>
            <dd><?php if (($f['type'] ?? '') === 'email'): ?><a href="mailto:<?= e($v) ?>"><?= e($v) ?></a>
              <?php elseif (($f['type'] ?? '') === 'tel'): ?><a href="tel:<?= e($v) ?>"><?= e($v) ?></a>
              <?php elseif (($f['type'] ?? '') === 'url'): ?><a href="<?= e($v) ?>" target="_blank" rel="noopener noreferrer"><?= e($v) ?></a>
              <?php elseif ($k === 'annual_revenue' || $k === 'lifetime_value'): ?><?= e(money($v)) ?>
              <?php else: ?><?= e($v) ?><?php endif; ?></dd>
          <?php endforeach; ?>
          <dt>Owner</dt><dd><?= e($owner['name'] ?? 'Unassigned') ?></dd>
          <?php foreach (CustomFields::for($cfg['type']) as $cf): ?>
            <dt><?= e($cf['label']) ?></dt><dd><?= CustomFields::display($cf, $record['custom'][$cf['field_key']] ?? null) ?></dd>
          <?php endforeach; ?>
          <dt>Created</dt><dd><?= e(fmt_datetime($record['created_at'])) ?></dd>
        </dl>
      </div>
    </div>
    <?= $related ?>
    <?php if (can('tasks.view')): ?>
    <div class="card">
      <div class="card-head"><h3>Tasks</h3><?php if (can('tasks.create')): ?><a class="btn btn-xs" href="<?= e(url('/tasks', ['related_type' => $cfg['type'], 'related_id' => $record['id']])) ?>">Open tasks</a><?php endif; ?></div>
      <div class="card-body" style="padding-top:4px;padding-bottom:4px">
        <?php if (!$tasks): ?><div class="small subtle" style="padding:10px 0">No tasks linked.</div><?php endif; ?>
        <ul class="list">
          <?php foreach ($tasks as $t): ?>
            <li><?= icon($t['status'] === 'completed' ? 'check-circle-2' : 'circle', 'sm') ?>
              <div style="flex:1;min-width:0"><div class="truncate" style="<?= $t['status'] === 'completed' ? 'text-decoration:line-through;color:var(--text-3)' : '' ?>"><?= e($t['title']) ?></div>
              <div class="xs subtle"><?= e($t['assignee'] ?? 'Unassigned') ?> · <?= e(fmt_datetime($t['due_at'])) ?></div></div></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php if ($privacy && can($m . '.delete')): ?>
<div class="modal-backdrop" id="erase-modal"><div class="modal sm"><form method="post" action="<?= e(url('/records/' . $cfg['type'] . '/' . $record['id'] . '/erase')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Erase personal data</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="alert alert-error">This permanently anonymises the name, email, phone, address and custom fields, and deletes notes, files and message contents. Aggregated statistics are kept. This cannot be undone.</div>
    <label>Type <strong>ERASE</strong> to confirm</label><input name="confirm" autocomplete="off" required>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Erase permanently</button></div>
</form></div></div>
<?php endif; ?>
