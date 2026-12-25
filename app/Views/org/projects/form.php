<?php
use App\Services\Projects;

$isEdit = !empty($project['id']);
$v = function (string $k, $default = '') use ($project) { $o = old($k, null); return $o !== null ? $o : ($project[$k] ?? $default); };
$sel = function (string $name, array $opts, string $label, bool $blank = true) use ($v) { ?>
  <div class="field"><label for="f_<?= e($name) ?>"><?= e($label) ?></label>
    <select id="f_<?= e($name) ?>" name="<?= e($name) ?>"><?php if ($blank): ?><option value="">—</option><?php endif; ?><?php foreach ($opts as $id => $l): ?><option value="<?= e($id) ?>" <?= selected($id, $v($name)) ?>><?= e($l) ?></option><?php endforeach; ?></select><?= error_for($name) ?></div>
<?php };
$oldMembers = old('members', null);
$selectedMembers = array_map('intval', is_array($oldMembers) ? $oldMembers : ($project['members'] ?? []));
?>
<div class="page-head"><div>
  <div class="breadcrumb"><a href="<?= e(url('/projects')) ?>">Projects</a> / <?= $isEdit ? e($project['code']) . ' / Edit' : 'New' ?></div>
  <h1><?= e($title) ?></h1>
  <?php if (!$isEdit && !empty($project['deal_id'])): ?><p>Prefilled from the deal: name, customer, contact, company and the deal value as budget.<?= !empty($notice) ? ' <span class="text-warning">' . e($notice) . '</span>' : '' ?></p><?php endif; ?>
</div></div>
<form method="post" action="<?= e(url($isEdit ? '/projects/' . $project['id'] : '/projects')) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="card"><div class="card-head"><h2>Project</h2></div><div class="card-body">
    <div class="form-grid">
      <div class="field span-2"><label class="req" for="f_name">Name</label><input id="f_name" name="name" value="<?= e($v('name')) ?>" required maxlength="190"><?= error_for('name') ?></div>
      <?php $sel('status', array_map(fn ($s) => $s[0], Projects::STATUSES), 'Status', false); ?>
      <?php $sel('priority', Projects::PRIORITIES, 'Priority', false); ?>
      <?php $sel('owner_id', $users, 'Project owner'); ?>
      <div class="field"><label for="f_budget">Budget</label><div class="input-group"><input id="f_budget" type="number" step="0.01" min="0" name="budget" value="<?= e($v('budget')) ?>"><input name="currency" value="<?= e($v('currency', 'USD')) ?>" maxlength="3" style="width:80px" aria-label="Currency"></div><?= error_for('budget') ?><?= error_for('currency') ?></div>
      <div class="field"><label for="f_start">Start date</label><input id="f_start" type="date" name="start_date" value="<?= e($v('start_date')) ?>"><?= error_for('start_date') ?></div>
      <div class="field"><label for="f_due">Due date</label><input id="f_due" type="date" name="due_date" value="<?= e($v('due_date')) ?>"><?= error_for('due_date') ?></div>
      <?php if (!$isEdit): ?>
      <div class="field span-2"><label for="f_members">Team members</label>
        <select id="f_members" name="members[]" multiple size="<?= max(3, min(8, count($users))) ?>">
          <?php foreach ($users as $id => $name): ?><option value="<?= (int) $id ?>" <?= in_array((int) $id, $selectedMembers, true) ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
        </select>
        <div class="field-help">The owner joins the team automatically. Manage the team later on the project's Team tab.</div><?= error_for('members') ?></div>
      <?php endif; ?>
    </div>
  </div></div>
  <div class="card"><div class="card-head"><h2>Client &amp; sale</h2></div><div class="card-body"><div class="form-grid">
    <?php if ($deals): $sel('deal_id', $deals, 'Won deal'); endif; ?>
    <?php if ($customers): $sel('customer_id', $customers, 'Customer'); endif; ?>
    <?php if ($contacts): $sel('contact_id', $contacts, 'Contact'); endif; ?>
    <?php if ($companies): $sel('company_id', $companies, 'Company'); endif; ?>
    <?php foreach (['deal_id' => $deals, 'customer_id' => $customers, 'contact_id' => $contacts, 'company_id' => $companies] as $k => $opts): if (!$opts && $v($k)): ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v($k) ?>">
    <?php endif; endforeach; ?>
    <div class="field span-2"><label for="f_desc">Description / scope</label><textarea id="f_desc" name="description" rows="5"><?= e($v('description')) ?></textarea><?= error_for('description') ?></div>
  </div></div></div>
  <div class="form-actions mt-2"><a class="btn" href="<?= e(url($isEdit ? '/projects/' . $project['id'] : '/projects')) ?>">Cancel</a><button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Create project' ?></button></div>
</form>
