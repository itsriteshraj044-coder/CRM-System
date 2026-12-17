<?php use App\Controllers\Admin\OrganizationController as OC; ?>
<div class="breadcrumb"><a href="<?= e(url('/admin/organizations')) ?>">Organizations</a> / New</div>
<div class="page-head"><div><h1>Create organization</h1><p>Provisions an isolated CRM workspace: roles, admin account, pipelines, statuses and industry setup.</p></div></div>
<form method="post" action="<?= e(url('/admin/organizations')) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card"><div class="card-head"><h2>Organization details</h2></div><div class="card-body">
        <div class="form-grid">
          <div class="field"><label class="req" for="name">Organization name</label><input id="name" name="name" value="<?= e(old('name')) ?>" required><?= error_for('name') ?></div>
          <div class="field"><label for="slug">URL slug</label><input id="slug" name="slug" value="<?= e(old('slug')) ?>" placeholder="auto from name"><div class="field-help">Branded login: <?= e(url('/o/')) ?><em>slug</em>/login</div><?= error_for('slug') ?></div>
          <div class="field"><label for="email">Business email</label><input type="email" id="email" name="email" value="<?= e(old('email')) ?>"><?= error_for('email') ?></div>
          <div class="field"><label for="phone">Phone</label><input id="phone" name="phone" value="<?= e(old('phone')) ?>"></div>
          <div class="field"><label for="country">Country</label><input id="country" name="country" value="<?= e(old('country')) ?>"></div>
          <div class="field"><label for="timezone" class="req">Timezone</label>
            <select id="timezone" name="timezone"><?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option <?= selected($tz, old('timezone', 'UTC')) ?>><?= e($tz) ?></option><?php endforeach; ?></select><?= error_for('timezone') ?></div>
          <div class="field"><label for="currency" class="req">Currency</label>
            <select id="currency" name="currency"><?php foreach (OC::CURRENCIES as $c): ?><option <?= selected($c, old('currency', 'USD')) ?>><?= $c ?></option><?php endforeach; ?></select></div>
        </div>
      </div></div>

      <div class="card"><div class="card-head"><h2>Industry template</h2><span class="subtle small">Pre-configures fields, stages, sources & workflows</span></div><div class="card-body">
        <div class="feature-list">
          <label class="feature-item" style="cursor:pointer;justify-content:flex-start"><input type="radio" name="industry_template_id" value="" <?= old('industry_template_id', '') === '' ? 'checked' : '' ?>> <span><strong>Generic CRM</strong><br><span class="xs subtle">Standard B2B-style setup</span></span></label>
          <?php foreach ($templates as $t): ?>
            <label class="feature-item" style="cursor:pointer;justify-content:flex-start;gap:10px"><input type="radio" name="industry_template_id" value="<?= (int) $t['id'] ?>" <?= checked((string) old('industry_template_id') === (string) $t['id']) ?>>
              <?= icon($t['icon'] ?: 'layout-template') ?><span><strong><?= e($t['name']) ?></strong><br><span class="xs subtle"><?= e(str_limit($t['description'], 70)) ?></span></span></label>
          <?php endforeach; ?>
        </div>
      </div></div>

      <div class="card"><div class="card-head"><h2>Organization admin</h2><span class="subtle small">Full access to this CRM only — never platform access</span></div><div class="card-body">
        <div class="form-grid">
          <div class="field"><label class="req" for="admin_name">Full name</label><input id="admin_name" name="admin_name" value="<?= e(old('admin_name')) ?>" required><?= error_for('admin_name') ?></div>
          <div class="field"><label class="req" for="admin_email">Email (login)</label><input type="email" id="admin_email" name="admin_email" value="<?= e(old('admin_email')) ?>" required><?= error_for('admin_email') ?></div>
          <div class="field"><label class="req" for="admin_password">Initial password</label><input type="text" id="admin_password" name="admin_password" autocomplete="off" required><div class="field-help">Min 8 characters with letters & numbers. Share securely.</div><?= error_for('admin_password') ?></div>
          <div class="field"><label class="check" style="margin-top:30px"><input type="checkbox" name="send_welcome" value="1" checked> Email the admin a welcome message (no password included)</label></div>
        </div>
      </div></div>
    </div>

    <div class="card"><div class="card-head"><h2>Plan</h2></div><div class="card-body">
      <div class="field"><label for="plan_id">Subscription plan</label>
        <select id="plan_id" name="plan_id"><option value="">No plan (unlimited, manual)</option>
          <?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], old('plan_id', $plans[0]['id'] ?? '')) ?>><?= e($pl['name']) ?> — <?= e(money($pl['price_monthly'], $pl['currency'])) ?>/mo<?= $pl['trial_days'] ? ' · ' . (int) $pl['trial_days'] . '-day trial' : '' ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label>Billing cycle</label>
        <div class="seg"><label class="check" style="margin:0;padding:5px 10px"><input type="radio" name="billing_cycle" value="monthly" <?= checked(old('billing_cycle', 'monthly') === 'monthly') ?>> Monthly</label>
        <label class="check" style="margin:0;padding:5px 10px"><input type="radio" name="billing_cycle" value="yearly" <?= checked(old('billing_cycle') === 'yearly') ?>> Yearly</label></div></div>
      <p class="small subtle">Plans with trial days start in <strong>trial</strong> status. Limits and modules come from the plan and can be overridden per organization afterwards.</p>
      <button class="btn btn-primary w-full btn-lg" type="submit"><?= icon('rocket', 'sm') ?> Create organization</button>
    </div></div>
  </div>
</form>
