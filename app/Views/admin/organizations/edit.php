<?php use App\Controllers\Admin\OrganizationController as OC; ?>
<div class="breadcrumb"><a href="<?= e(url('/admin/organizations')) ?>">Organizations</a> / <a href="<?= e(url('/admin/organizations/' . $org['id'])) ?>"><?= e($org['name']) ?></a> / Edit</div>
<div class="page-head"><div><h1>Edit organization</h1></div></div>
<form method="post" action="<?= e(url('/admin/organizations/' . $org['id'])) ?>" class="card" style="max-width:860px">
  <?= csrf_field() ?>
  <div class="card-body">
    <div class="form-grid">
      <div class="field"><label class="req">Name</label><input name="name" value="<?= e(old('name', $org['name'])) ?>" required><?= error_for('name') ?></div>
      <div class="field"><label class="req">Slug</label><input name="slug" value="<?= e(old('slug', $org['slug'])) ?>" required><?= error_for('slug') ?></div>
      <div class="field"><label>Email</label><input type="email" name="email" value="<?= e(old('email', $org['email'])) ?>"><?= error_for('email') ?></div>
      <div class="field"><label>Phone</label><input name="phone" value="<?= e(old('phone', $org['phone'])) ?>"></div>
      <div class="field"><label>Website</label><input name="website" value="<?= e(old('website', $org['website'])) ?>" placeholder="https://"><?= error_for('website') ?></div>
      <div class="field"><label>Country</label><input name="country" value="<?= e(old('country', $org['country'])) ?>"></div>
      <div class="field span-2"><label>Address</label><input name="address" value="<?= e(old('address', $org['address'])) ?>"></div>
      <div class="field"><label class="req">Timezone</label><select name="timezone"><?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option <?= selected($tz, old('timezone', $org['timezone'])) ?>><?= e($tz) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label class="req">Currency</label><select name="currency"><?php foreach (OC::CURRENCIES as $c): ?><option <?= selected($c, old('currency', $org['currency'])) ?>><?= $c ?></option><?php endforeach; ?></select></div>
      <div class="field"><label class="req">Date format</label><select name="date_format"><?php foreach (OC::DATE_FORMATS as $f): ?><option value="<?= e($f) ?>" <?= selected($f, old('date_format', $org['date_format'])) ?>><?= e(date($f)) ?></option><?php endforeach; ?></select></div>
    </div>
  </div>
  <div class="card-foot form-actions"><a class="btn" href="<?= e(url('/admin/organizations/' . $org['id'])) ?>">Cancel</a><button class="btn btn-primary" type="submit">Save changes</button></div>
</form>
