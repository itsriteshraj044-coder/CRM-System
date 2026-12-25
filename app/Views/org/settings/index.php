<?php
use App\Controllers\Org\SettingsController as S;

$tzs = \DateTimeZone::listIdentifiers();
$items = $menuItems;
if ($menuOrder) {
    $sorted = [];
    foreach ($menuOrder as $k) { if (isset($items[$k])) { $sorted[$k] = $items[$k]; } }
    $items = $sorted + $items;
}
$formUrl = $webformKey ? url('/f/' . $webformKey) : null;
?>
<div class="page-head">
  <div><h1>Settings</h1><p>Configure and customize <?= e($org['name']) ?>'s CRM.</p></div>
  <div class="page-actions">
    <a class="btn" href="<?= e(url('/settings/custom-fields')) ?>"><?= icon('list-plus', 'sm') ?> Custom fields</a>
    <?php if (\App\Core\Modules::enabled('deals')): ?><a class="btn" href="<?= e(url('/pipelines')) ?>"><?= icon('git-branch', 'sm') ?> Pipelines</a><?php endif; ?>
  </div>
</div>

<div>
<nav class="tabs" aria-label="Settings sections">
  <button data-tab="general" class="active">General</button>
  <button data-tab="branding">Branding</button>
  <button data-tab="statuses">Lead statuses</button>
  <button data-tab="sources">Lead sources</button>
  <button data-tab="leads">Lead settings</button>
  <button data-tab="menu">Menu</button>
  <button data-tab="webform">Web form</button>
  <button data-tab="privacy">Privacy &amp; data</button>
</nav>

<section class="tab-panel active" id="general">
  <form method="post" action="<?= e(url('/settings/general')) ?>" class="card" style="max-width:900px">
    <?= csrf_field() ?>
    <div class="card-body"><div class="form-grid">
      <div class="field"><label class="req">Organization name</label><input name="name" value="<?= e(old('name', $org['name'])) ?>" required><?= error_for('name') ?></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="<?= e(old('email', $org['email'])) ?>"><?= error_for('email') ?></div>
      <div class="field"><label>Phone</label><input name="phone" value="<?= e(old('phone', $org['phone'])) ?>"><?= error_for('phone') ?></div>
      <div class="field"><label>Website</label><input name="website" value="<?= e(old('website', $org['website'])) ?>" placeholder="https://"><?= error_for('website') ?></div>
      <div class="field span-2"><label>Address</label><input name="address" value="<?= e(old('address', $org['address'])) ?>"></div>
      <div class="field"><label>Country</label><input name="country" value="<?= e(old('country', $org['country'])) ?>"></div>
      <div class="field"><label class="req">Timezone</label><select name="timezone"><?php foreach ($tzs as $tz): ?><option <?= selected($tz, old('timezone', $org['timezone'])) ?>><?= e($tz) ?></option><?php endforeach; ?></select><?= error_for('timezone') ?></div>
      <div class="field"><label class="req">Currency</label><select name="currency"><?php foreach (S::CURRENCIES as $c): ?><option <?= selected($c, old('currency', $org['currency'])) ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label class="req">Date format</label><select name="date_format"><?php foreach (S::DATE_FORMATS as $k => $ex): ?><option value="<?= e($k) ?>" <?= selected($k, old('date_format', $org['date_format'])) ?>><?= e($ex) ?></option><?php endforeach; ?></select></div>
    </div></div>
    <div class="card-foot form-actions"><button class="btn btn-primary">Save</button></div>
  </form>
</section>

<section class="tab-panel" id="branding">
  <?php if ($brandingLocked): ?><div class="alert alert-info"><?= icon('lock') ?><div>Branding for your account is managed by the platform administrator.</div></div><?php endif; ?>
  <form method="post" action="<?= e(url('/settings/branding')) ?>" enctype="multipart/form-data" class="card" style="max-width:900px">
    <?= csrf_field() ?>
    <fieldset <?= $brandingLocked ? 'disabled' : '' ?> style="border:0;margin:0;padding:0">
    <div class="card-body"><div class="form-grid">
      <div class="field"><label>CRM display name</label><input name="custom_crm_name" value="<?= e($org['custom_crm_name']) ?>" placeholder="<?= e($org['name']) ?>"><div class="field-help">Shown in the sidebar, browser tab and login page.</div></div>
      <div class="field"><label>Brand colour</label><div class="flex"><input type="color" name="primary_color" value="<?= e($org['primary_color'] ?: '#4f46e5') ?>"><span class="small subtle">Buttons, links and highlights</span></div><?= error_for('primary_color') ?></div>
      <div class="field"><label>Logo</label>
        <?php if ($org['logo_path']): ?><div class="flex mb-1"><img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="Logo" style="height:36px;max-width:180px;background:#0f1222;padding:4px;border-radius:6px"><label class="check" style="margin:0"><input type="checkbox" name="remove_logo" value="1"> Remove</label></div><?php endif; ?>
        <input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp"><div class="field-help">PNG/JPG/WebP, max 2 MB (SVG is not accepted). Shown on a dark sidebar.</div></div>
      <div class="field"><label>Favicon</label>
        <?php if ($org['favicon_path']): ?><div class="flex mb-1"><img src="<?= e(url('media/' . $org['favicon_path'])) ?>" alt="Favicon" style="height:24px"><label class="check" style="margin:0"><input type="checkbox" name="remove_favicon" value="1"> Remove</label></div><?php endif; ?>
        <input type="file" name="favicon" accept=".png,.ico,.jpg,.jpeg,.webp"><div class="field-help">Square PNG/ICO/JPG/WebP, max 1 MB.</div></div>
    </div>
    <p class="small muted">Branded login page: <code><?= e(url('/o/' . $org['slug'] . '/login')) ?></code></p>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary">Save branding</button></div>
    </fieldset>
  </form>
</section>

<section class="tab-panel" id="statuses">
  <div class="card">
    <div class="card-head"><div><h3>Lead statuses</h3><div class="xs subtle">Use the arrows to reorder. Won = converted, Lost = closed lost.</div></div><button class="btn btn-sm btn-primary" data-modal-open="status-new"><?= icon('plus', 'sm') ?> Add status</button></div>
    <div class="table-wrap"><table class="table"><thead><tr><th style="width:70px">Order</th><th>Status</th><th>Type</th><th>Leads</th><th></th></tr></thead>
    <tbody id="status-rows">
      <?php foreach ($statuses as $s): ?>
        <tr data-id="<?= (int) $s['id'] ?>">
          <td><button type="button" class="btn btn-xs btn-ghost" data-mv="-1" aria-label="Up"><?= icon('chevron-up', 'sm') ?></button><button type="button" class="btn btn-xs btn-ghost" data-mv="1" aria-label="Down"><?= icon('chevron-down', 'sm') ?></button></td>
          <td><?= badge($s['name'], $s['color']) ?> <?= $s['is_default'] ? '<span class="pill">Default</span>' : '' ?></td>
          <td><?= $s['is_won'] ? 'Won' : ($s['is_lost'] ? 'Lost' : 'Open') ?></td>
          <td><?= (int) $s['leads'] ?></td>
          <td class="actions"><button class="btn btn-sm btn-ghost" data-modal-open="status-<?= (int) $s['id'] ?>"><?= icon('pencil', 'sm') ?></button>
            <button class="btn btn-sm btn-ghost" data-modal-open="status-del-<?= (int) $s['id'] ?>"><?= icon('trash-2', 'sm') ?></button></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </div>
  <?php foreach (array_merge([null], $statuses) as $s): $sid = $s ? (int) $s['id'] : 'new'; ?>
    <div class="modal-backdrop" id="status-<?= $sid ?>"><div class="modal sm"><form method="post" action="<?= e(url('/settings/statuses')) ?>">
      <?= csrf_field() ?><?php if ($s): ?><input type="hidden" name="id" value="<?= $sid ?>"><?php endif; ?>
      <div class="modal-head"><h2><?= $s ? 'Edit status' : 'New status' ?></h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
      <div class="modal-body">
        <div class="field"><label class="req">Name</label><input name="name" value="<?= e($s['name'] ?? '') ?>" required maxlength="120"></div>
        <div class="field"><label>Colour</label><input type="color" name="color" value="<?= e($s['color'] ?? '#6366f1') ?>"></div>
        <div class="field"><label>Type</label><select name="type"><?php foreach (['open' => 'Open (in progress)', 'won' => 'Won / converted', 'lost' => 'Lost'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $s ? ($s['is_won'] ? 'won' : ($s['is_lost'] ? 'lost' : 'open')) : 'open') ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <label class="check"><input type="hidden" name="is_default" value="0"><input type="checkbox" name="is_default" value="1" <?= checked($s['is_default'] ?? 0) ?>> Default status for new leads</label>
      </div>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form></div></div>
    <?php if ($s): ?>
    <div class="modal-backdrop" id="status-del-<?= $sid ?>"><div class="modal sm"><form method="post" action="<?= e(url('/settings/statuses/' . $sid . '/delete')) ?>">
      <?= csrf_field() ?>
      <div class="modal-head"><h2>Delete “<?= e($s['name']) ?>”</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
      <div class="modal-body"><?php if ($s['leads']): ?><p class="muted"><?= (int) $s['leads'] ?> lead(s) use this status. Move them to:</p>
        <select name="reassign_to" required><?php foreach ($statuses as $o): if ((int) $o['id'] === $sid) continue; ?><option value="<?= (int) $o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select>
        <?php else: ?><p class="muted">No leads use this status.</p><?php endif; ?></div>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger">Delete</button></div>
    </form></div></div>
    <?php endif; ?>
  <?php endforeach; ?>
</section>

<section class="tab-panel" id="sources">
  <div class="card">
    <div class="card-head"><h3>Lead sources</h3><button class="btn btn-sm btn-primary" data-modal-open="source-new"><?= icon('plus', 'sm') ?> Add source</button></div>
    <div class="table-wrap"><table class="table"><thead><tr><th>Source</th><th>Leads</th><th></th></tr></thead><tbody>
      <?php foreach ($sources as $s): ?>
        <tr><td><?= badge($s['name'], $s['color']) ?> <?= $s['is_system'] ? '<span class="pill">System</span>' : '' ?></td><td><?= (int) $s['leads'] ?></td>
          <td class="actions"><button class="btn btn-sm btn-ghost" data-modal-open="source-<?= (int) $s['id'] ?>"><?= icon('pencil', 'sm') ?></button>
          <?php if (!$s['is_system']): ?><form class="inline-form" method="post" action="<?= e(url('/settings/sources/' . $s['id'] . '/delete')) ?>" data-confirm="Delete source <?= e($s['name']) ?>? Leads keep their data but lose the source."><?= csrf_field() ?><button class="btn btn-sm btn-ghost"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </div>
  <?php foreach (array_merge([null], $sources) as $s): $sid = $s ? (int) $s['id'] : 'new'; ?>
    <div class="modal-backdrop" id="source-<?= $sid ?>"><div class="modal sm"><form method="post" action="<?= e(url('/settings/sources')) ?>">
      <?= csrf_field() ?><?php if ($s): ?><input type="hidden" name="id" value="<?= $sid ?>"><?php endif; ?>
      <div class="modal-head"><h2><?= $s ? 'Edit source' : 'New source' ?></h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
      <div class="modal-body">
        <div class="field"><label class="req">Name</label><input name="name" value="<?= e($s['name'] ?? '') ?>" required maxlength="120" <?= !empty($s['is_system']) ? 'readonly' : '' ?>></div>
        <div class="field"><label>Colour</label><input type="color" name="color" value="<?= e($s['color'] ?? '#64748b') ?>"></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form></div></div>
  <?php endforeach; ?>
</section>

<section class="tab-panel" id="leads">
  <form method="post" action="<?= e(url('/settings/leads')) ?>" class="card" style="max-width:720px">
    <?= csrf_field() ?>
    <div class="card-body">
      <div class="field"><label>Fallback owner</label>
        <select name="default_owner"><option value="">Leave unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $defaultOwner) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
        <div class="field-help">Used when no <a href="<?= e(url('/assignment-rules')) ?>">assignment rule</a> matches an incoming lead.</div></div>
      <label class="switch"><input type="checkbox" name="duplicate_check" value="1" <?= checked($duplicateCheck) ?>><span class="track"></span> Warn about duplicate leads (same email or phone)</label>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary">Save</button></div>
  </form>
</section>

<section class="tab-panel" id="menu">
  <form method="post" action="<?= e(url('/settings/menu')) ?>" class="card" style="max-width:820px">
    <?= csrf_field() ?>
    <div class="card-head"><div><h3>Sidebar menu</h3><div class="xs subtle">Rename, hide or reorder items for everyone in your organization. Permissions still apply.</div></div></div>
    <div class="table-wrap"><table class="table table-compact"><thead><tr><th style="width:80px">Order</th><th>Item</th><th>Custom label</th><th>Visible</th></tr></thead>
    <tbody id="menu-rows">
      <?php foreach ($items as $k => [$label, $ic]): $locked = in_array($k, ['dashboard', 'settings'], true); ?>
        <tr><td><input type="hidden" name="order[]" value="<?= e($k) ?>"><button type="button" class="btn btn-xs btn-ghost" data-mv="-1" aria-label="Up"><?= icon('chevron-up', 'sm') ?></button><button type="button" class="btn btn-xs btn-ghost" data-mv="1" aria-label="Down"><?= icon('chevron-down', 'sm') ?></button></td>
          <td><?= icon($ic, 'sm') ?> <?= e($label) ?></td>
          <td><input name="labels[<?= e($k) ?>]" value="<?= e($menuLabels[$k] ?? '') ?>" placeholder="<?= e($label) ?>" maxlength="40" style="height:32px"></td>
          <td><?php if ($locked): ?><span class="xs subtle">Always</span><?php else: ?><label class="switch"><input type="checkbox" name="visible[]" value="<?= e($k) ?>" <?= in_array($k, $menuHidden, true) ? '' : 'checked' ?> data-key="<?= e($k) ?>"><span class="track"></span></label><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <div id="hidden-inputs"></div>
    <div class="card-foot form-actions"><button class="btn btn-primary">Save menu</button></div>
  </form>
</section>

<section class="tab-panel" id="webform">
  <div class="card" style="max-width:900px">
    <div class="card-head"><div><h3>Website lead capture form</h3><div class="xs subtle">Leads submitted from your website arrive with the “Website” source and are auto-assigned.</div></div></div>
    <div class="card-body">
      <?php if (!$webformKey): ?>
        <p class="muted">No form key has been generated yet.</p>
      <?php else: ?>
        <div class="field"><label>Form endpoint</label><div class="copy-field"><input id="wf-url" readonly value="<?= e($formUrl) ?>"><button class="btn" type="button" data-copy="wf-url">Copy</button></div></div>
        <div class="field"><label>Embed HTML</label>
<textarea id="wf-html" readonly style="min-height:200px;font-family:monospace;font-size:12px"><?= e('<form method="post" action="' . $formUrl . '">
  <input name="full_name" placeholder="Your name" required>
  <input name="email" type="email" placeholder="Email">
  <input name="phone" placeholder="Phone">
  <textarea name="message" placeholder="How can we help?"></textarea>
  <input name="website_url" style="display:none" tabindex="-1" autocomplete="off">
  <label><input type="checkbox" name="consent" value="1"> I agree to be contacted</label>
  <button type="submit">Send</button>
</form>') ?></textarea>
          <button class="btn btn-sm mt-1" type="button" data-copy="wf-html">Copy HTML</button>
          <div class="field-help">Optional fields: first_name, last_name, company_name, city, country, utm_source, utm_medium, utm_campaign. The hidden <code>website_url</code> field is a spam trap — keep it empty.</div></div>
      <?php endif; ?>
      <form method="post" action="<?= e(url('/settings/web-form/regenerate')) ?>" class="inline-form" <?= $webformKey ? 'data-confirm="Regenerating the key breaks forms that use the old URL. Continue?"' : '' ?>><?= csrf_field() ?><button class="btn"><?= icon('refresh-cw', 'sm') ?> <?= $webformKey ? 'Regenerate key' : 'Generate form key' ?></button></form>
      <hr>
      <form method="post" action="<?= e(url('/settings/leads')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="default_owner" value="<?= $defaultOwner ?: '' ?>">
        <input type="hidden" name="duplicate_check" value="<?= $duplicateCheck ? '1' : '0' ?>">
        <div class="field"><label>Thank-you redirect URL</label><input name="webform_redirect_url" value="<?= e($webformRedirect) ?>" placeholder="https://yourwebsite.com/thank-you"><?= error_for('webform_redirect_url') ?></div>
        <button class="btn btn-primary btn-sm">Save redirect</button>
      </form>
    </div>
  </div>
</section>

<section class="tab-panel" id="privacy">
  <div class="card" style="max-width:820px"><div class="card-body">
    <h3 class="mb-1">Data protection (GDPR-aware)</h3>
    <ul class="small muted" style="padding-left:18px;line-height:1.8">
      <li>Every lead and contact records marketing consent, consent time and source.</li>
      <li>Individual data-subject export and erasure are available on each lead, contact and customer page (Privacy menu).</li>
      <li>All changes are recorded in the <a href="<?= e(url('/audit-log')) ?>">audit log</a>.</li>
      <li>Integration credentials and Meta access tokens are encrypted at rest (AES-256-GCM).</li>
      <li>Your data stays isolated from every other organization on the platform.</li>
    </ul>
    <a class="btn btn-primary mt-1" href="<?= e(url('/settings/data-export')) ?>"><?= icon('download', 'sm') ?> Export all organization data</a>
  </div></div>
</section>
</div>

<?php \App\Core\View::push('scripts'); ?>
<script>
(function () {
  function mover(tbodyId, onChange) {
    var tb = document.getElementById(tbodyId); if (!tb) return;
    tb.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mv]'); if (!b) return;
      var tr = b.closest('tr');
      if (+b.dataset.mv < 0 && tr.previousElementSibling) tr.parentNode.insertBefore(tr, tr.previousElementSibling);
      else if (+b.dataset.mv > 0 && tr.nextElementSibling) tr.parentNode.insertBefore(tr.nextElementSibling, tr);
      if (onChange) onChange(tb);
    });
  }
  mover('status-rows', function (tb) {
    var ids = [].map.call(tb.querySelectorAll('tr[data-id]'), function (r) { return r.dataset.id; });
    CRM.api(CRM.BASE + '/settings/statuses/reorder', { method: 'POST', body: { order: ids } }).then(function () { CRM.toast('Order saved', 'success'); }).catch(function (e) { CRM.toast(e.message, 'error'); });
  });
  mover('menu-rows');
  var mf = document.getElementById('menu-rows');
  if (mf) mf.closest('form').addEventListener('submit', function () {
    var box = document.getElementById('hidden-inputs'); box.innerHTML = '';
    mf.querySelectorAll('input[data-key]').forEach(function (c) {
      if (!c.checked) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'hidden[]'; h.value = c.dataset.key; box.appendChild(h); }
    });
  });
})();
</script>
<?php \App\Core\View::endPush(); ?>
