<?php
use App\Core\View;

$l = $lead;
$v = fn (string $k, $d = '') => old($k, $l[$k] ?? $d);
$action = $isNew ? url('/leads') : url('/leads/' . $l['id']);
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/leads')) ?>">Leads</a> <?= icon('chevron-right', 'sm') ?> <?= $isNew ? 'New' : e($l['full_name']) ?></div>
    <h1><?= $isNew ? 'Add lead' : 'Edit lead' ?></h1>
  </div>
</div>
<form method="post" action="<?= e($action) ?>" id="lead-form" novalidate>
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card">
        <div class="card-head"><h2>Contact details</h2></div>
        <div class="card-body">
          <div id="dupe-alert" class="alert alert-warning hidden"><?= icon('copy') ?><div></div></div>
          <div class="form-grid">
            <div class="field"><label for="first_name">First name</label><input id="first_name" name="first_name" value="<?= e($v('first_name')) ?>" autofocus><?= error_for('first_name') ?></div>
            <div class="field"><label for="last_name">Last name</label><input id="last_name" name="last_name" value="<?= e($v('last_name')) ?>"></div>
            <div class="field"><label for="email">Email</label><input type="email" id="email" name="email" value="<?= e($v('email')) ?>" data-dupe><?= error_for('email') ?></div>
            <div class="field"><label for="phone">Phone</label><input type="tel" id="phone" name="phone" value="<?= e($v('phone')) ?>" placeholder="+1 555 010 2030" data-dupe><?= error_for('phone') ?></div>
            <div class="field"><label for="company_name">Company</label><input id="company_name" name="company_name" value="<?= e($v('company_name')) ?>"></div>
            <div class="field"><label for="job_title">Job title</label><input id="job_title" name="job_title" value="<?= e($v('job_title')) ?>"></div>
          </div>
        </div>
      </div>
      <div class="card">
        <div class="card-head"><h2>Location</h2></div>
        <div class="card-body">
          <div class="field"><label for="address">Address</label><input id="address" name="address" value="<?= e($v('address')) ?>"></div>
          <div class="form-grid">
            <div class="field"><label for="city">City</label><input id="city" name="city" value="<?= e($v('city')) ?>"></div>
            <div class="field"><label for="state">State / region</label><input id="state" name="state" value="<?= e($v('state')) ?>"></div>
            <div class="field"><label for="country">Country</label><input id="country" name="country" value="<?= e($v('country')) ?>"></div>
            <div class="field"><label for="postal_code">Postal code</label><input id="postal_code" name="postal_code" value="<?= e($v('postal_code')) ?>"></div>
          </div>
        </div>
      </div>
      <?php if (\App\Services\CustomFields::for('lead')): ?>
      <div class="card">
        <div class="card-head"><h2>Additional information</h2></div>
        <div class="card-body"><?= View::partial('partials/custom_fields', ['entity' => 'lead', 'values' => is_array($l['custom'] ?? null) ? $l['custom'] : []]) ?></div>
      </div>
      <?php endif; ?>
      <div class="card">
        <div class="card-head"><h2>Notes</h2></div>
        <div class="card-body"><textarea name="description" rows="4" placeholder="Requirements, context, anything useful…" aria-label="Description"><?= e($v('description')) ?></textarea></div>
      </div>
    </div>
    <aside class="stack">
      <div class="card">
        <div class="card-head"><h2>Pipeline</h2></div>
        <div class="card-body">
          <div class="field"><label for="status_id">Status</label><select id="status_id" name="status_id"><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $v('status_id')) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="source_id">Source</label><select id="source_id" name="source_id"><option value="">—</option><?php foreach ($sources as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $v('source_id')) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="priority">Priority</label><select id="priority" name="priority"><?php foreach (['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'] as $k => $lbl): ?><option value="<?= $k ?>" <?= selected($k, $v('priority', 'medium')) ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
          <?php if (can('leads.assign')): ?>
            <div class="field"><label for="owner_id">Owner</label><select id="owner_id" name="owner_id"><option value="">Unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $v('owner_id')) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
            <?php if ($isNew): ?><label class="check mt-1 small"><input type="checkbox" name="auto_assign" value="1"> Auto-assign using assignment rules if no owner is chosen</label><?php endif; ?></div>
          <?php endif; ?>
          <?php if ($products): ?><div class="field"><label for="product_id">Product / service</label><select id="product_id" name="product_id"><option value="">—</option><?php foreach ($products as $pr): ?><option value="<?= (int) $pr['id'] ?>" <?= selected($pr['id'], $v('product_id')) ?>><?= e($pr['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
          <div class="field"><label for="value">Estimated value</label><input type="number" step="0.01" min="0" id="value" name="value" value="<?= e($v('value')) ?>"></div>
          <div class="field"><label for="next_follow_up_at">Next follow-up</label><input type="datetime-local" id="next_follow_up_at" name="next_follow_up_at" value="<?= e(old('next_follow_up_at', to_local_input($l['next_follow_up_at'] ?? null))) ?>"></div>
          <?php if (!$isNew): ?><div class="field"><label for="lost_reason">Lost reason</label><input id="lost_reason" name="lost_reason" value="<?= e($v('lost_reason')) ?>" placeholder="If status is lost"></div><?php endif; ?>
        </div>
      </div>
      <div class="card"><div class="card-body">
        <input type="hidden" name="consent_marketing" value="0">
        <label class="check"><input type="checkbox" name="consent_marketing" value="1" <?= checked($v('consent_marketing')) ?>> Lead consented to marketing communication</label>
        <?php if (!empty($l['consent_at'])): ?><div class="xs subtle">Consent recorded <?= e(fmt_datetime($l['consent_at'])) ?> · <?= e($l['consent_source']) ?></div><?php endif; ?>
      </div></div>
      <div class="flex">
        <button class="btn btn-primary w-full" type="submit"><?= $isNew ? 'Create lead' : 'Save changes' ?></button>
        <?php if ($isNew): ?><button class="btn" type="submit" name="after" value="new" title="Save and add another"><?= icon('copy-plus', 'sm') ?></button><?php endif; ?>
      </div>
      <a href="<?= e($isNew ? url('/leads') : url('/leads/' . $l['id'])) ?>" class="btn btn-ghost w-full">Cancel</a>
    </aside>
  </div>
</form>
<?php View::push('scripts'); ?>
<script>
(function () {
  const box = document.getElementById('dupe-alert');
  let t;
  const check = () => {
    clearTimeout(t);
    t = setTimeout(async () => {
      const email = document.getElementById('email').value.trim(), phone = document.getElementById('phone').value.trim();
      if (!email && !phone) { box.classList.add('hidden'); return; }
      try {
        const res = await CRM.api(CRM.BASE + '/leads/duplicates?' + new URLSearchParams({ email, phone, except: '<?= (int) ($l['id'] ?? 0) ?>' }));
        if (!res.count && !res.exists) { box.classList.add('hidden'); return; }
        const div = box.querySelector('div');
        div.textContent = res.count ? 'Possible duplicate: ' + res.count + ' existing lead(s) share this email or phone. ' : (res.message || 'A matching lead already exists.');
        res.items.forEach((it, i) => { const a = document.createElement('a'); a.href = it.url; a.target = '_blank'; a.textContent = it.name; div.append(i ? ', ' : '', a); });
        box.classList.remove('hidden');
      } catch (e) {}
    }, 400);
  };
  document.querySelectorAll('[data-dupe]').forEach(i => i.addEventListener('input', check));
})();
</script>
<?php View::endPush(); ?>
