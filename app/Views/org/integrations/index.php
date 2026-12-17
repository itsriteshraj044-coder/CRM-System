<?php
use App\Core\View;

$st = function (?array $row): string {
    if (!$row || !$row['config']) {
        return '<span class="flex gap-sm small"><span class="status-dot off"></span> Not configured</span>';
    }
    if (!$row['is_active']) {
        return '<span class="flex gap-sm small"><span class="status-dot warn"></span> Saved, inactive</span>';
    }
    return match ($row['status']) {
        'connected' => '<span class="flex gap-sm small"><span class="status-dot ok"></span> Connected</span>',
        'error' => '<span class="flex gap-sm small"><span class="status-dot err"></span> Error</span>',
        default => '<span class="flex gap-sm small"><span class="status-dot warn"></span> Active, not tested</span>',
    };
};
$c = fn (string $p, string $k, string $d = '') => e($rows[$p]['config'][$k] ?? $d);
$dis = $canManage ? '' : 'disabled';
?>
<div class="page-head">
  <div><h1>Integrations</h1><p>Connect lead sources and communication channels. Nothing sends until you configure and activate it.</p></div>
  <div class="page-actions"><a class="btn" href="<?= e(url('/integrations/messages')) ?>"><?= icon('inbox', 'sm') ?> Message log</a></div>
</div>

<div class="grid grid-2">
  <?php if ($meta !== null): ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#1877f2"><?= icon('facebook') ?></div>
    <div style="flex:1">
      <div class="flex between"><h3>Facebook & Instagram Lead Ads</h3>
        <?= $meta['accounts'] ? '<span class="flex gap-sm small"><span class="status-dot ' . ($meta['broken'] ? 'warn' : 'ok') . '"></span> ' . ($meta['broken'] ? 'Needs attention' : 'Connected') . '</span>' : '<span class="flex gap-sm small"><span class="status-dot off"></span> Not connected</span>' ?></div>
      <p class="small muted">Real-time lead delivery via Meta webhooks with automatic assignment.</p>
      <div class="small"><?= (int) $meta['pages'] ?> page(s) · <?= (int) $meta['forms'] ?> active form(s)</div>
      <a class="btn btn-sm mt-1" href="<?= e(url('/integrations/meta')) ?>">Manage</a>
    </div>
  </div></div>
  <?php endif; ?>

  <?php if ($modules['email']): $r = $rows['smtp'] ?? null; ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#6366f1"><?= icon('mail') ?></div>
    <div style="flex:1">
      <div class="flex between"><h3>SMTP Email</h3><?= $st($r) ?></div>
      <p class="small muted">Send emails from your own domain (e.g. Hostinger email: smtp.hostinger.com, port 465 SSL).<?= $platformMail ? ' Without it, the platform mail server is used for notifications.' : '' ?></p>
      <?php if ($r && $r['last_error']): ?><div class="xs text-danger mb-1"><?= e(str_limit($r['last_error'], 160)) ?></div><?php endif; ?>
      <form method="post" action="<?= e(url('/integrations/smtp')) ?>"><?= csrf_field() ?>
        <div class="form-grid-3">
          <div class="field"><label class="small">Host</label><input name="host" value="<?= $c('smtp', 'host') ?>" placeholder="smtp.example.com" <?= $dis ?>></div>
          <div class="field"><label class="small">Port</label><input name="port" type="number" value="<?= $c('smtp', 'port', '587') ?>" <?= $dis ?>></div>
          <div class="field"><label class="small">Encryption</label><select name="encryption" <?= $dis ?>><?php foreach (['tls' => 'STARTTLS', 'ssl' => 'SSL/TLS', 'none' => 'None'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($rows['smtp']['config']['encryption'] ?? 'tls', $k) ?>><?= $l ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="form-grid">
          <div class="field"><label class="small">Username</label><input name="username" value="<?= $c('smtp', 'username') ?>" autocomplete="off" <?= $dis ?>></div>
          <div class="field"><label class="small">Password</label><input type="password" name="password" placeholder="<?= $c('smtp', 'password_masked') ?: '' ?>" autocomplete="new-password" <?= $dis ?>><div class="field-help">Leave blank to keep the saved password.</div></div>
          <div class="field"><label class="small">From email</label><input name="from_email" type="email" value="<?= $c('smtp', 'from_email') ?>" <?= $dis ?>></div>
          <div class="field"><label class="small">From name</label><input name="from_name" value="<?= $c('smtp', 'from_name', $currentOrg['name'] ?? '') ?>" <?= $dis ?>></div>
        </div>
        <?php if ($canManage): ?>
        <div class="flex between">
          <label class="switch"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked(!$r || $r['is_active']) ?>><span class="track"></span> Active</label>
          <div class="flex"><?php if ($r && $r['config']): ?><button class="btn btn-sm" type="button" data-ajax-post="<?= e(url('/integrations/smtp/test')) ?>" data-reload>Test</button><?php endif; ?><button class="btn btn-primary btn-sm">Save</button></div>
        </div>
        <?php endif; ?>
      </form>
      <?php if ($canManage && $r && $r['config']): ?><form method="post" action="<?= e(url('/integrations/smtp/disconnect')) ?>" class="mt-1" data-confirm="Remove SMTP credentials?"><?= csrf_field() ?><button class="link-btn small text-danger">Disconnect</button></form><?php endif; ?>
    </div>
  </div></div>
  <?php endif; ?>

  <?php if ($modules['whatsapp']): $r = $rows['whatsapp'] ?? null; ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#22c55e"><?= icon('message-circle') ?></div>
    <div style="flex:1">
      <div class="flex between"><h3>WhatsApp Business (Cloud API)</h3><?= $st($r) ?></div>
      <p class="small muted">From Meta Business Suite → WhatsApp Manager → API setup. Use a permanent System User token with <code>whatsapp_business_messaging</code>. Business-initiated messages require approved templates.</p>
      <?php if ($r && $r['last_error']): ?><div class="xs text-danger mb-1"><?= e(str_limit($r['last_error'], 160)) ?></div><?php endif; ?>
      <form method="post" action="<?= e(url('/integrations/whatsapp')) ?>"><?= csrf_field() ?>
        <div class="form-grid">
          <div class="field"><label class="small">Phone number ID</label><input name="phone_number_id" value="<?= $c('whatsapp', 'phone_number_id') ?>" <?= $dis ?>></div>
          <div class="field"><label class="small">WhatsApp Business Account ID</label><input name="business_account_id" value="<?= $c('whatsapp', 'business_account_id') ?>" <?= $dis ?>></div>
          <div class="field span-2"><label class="small">Access token</label><input type="password" name="access_token" placeholder="<?= $c('whatsapp', 'access_token_masked') ?: 'EAAG…' ?>" autocomplete="new-password" <?= $dis ?>><div class="field-help">Leave blank to keep the saved token.</div></div>
        </div>
        <?php if ($canManage): ?>
        <div class="flex between">
          <label class="switch"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked(!$r || $r['is_active']) ?>><span class="track"></span> Active</label>
          <div class="flex"><?php if ($r && $r['config']): ?><button class="btn btn-sm" type="button" data-modal-open="wa-test">Test</button><?php endif; ?><button class="btn btn-primary btn-sm">Save</button></div>
        </div>
        <?php endif; ?>
      </form>
      <?php if ($canManage && $r && $r['config']): ?><form method="post" action="<?= e(url('/integrations/whatsapp/disconnect')) ?>" class="mt-1" data-confirm="Remove WhatsApp credentials?"><?= csrf_field() ?><button class="link-btn small text-danger">Disconnect</button></form><?php endif; ?>
    </div>
  </div></div>
  <?php endif; ?>

  <?php if ($modules['sms']): $r = $rows['sms'] ?? null; $drv = $rows['sms']['config']['driver'] ?? 'twilio'; ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#0ea5e9"><?= icon('smartphone') ?></div>
    <div style="flex:1">
      <div class="flex between"><h3>SMS Gateway</h3><?= $st($r) ?></div>
      <p class="small muted">Twilio, or any HTTP SMS provider (MSG91, Textlocal, Vonage…) using placeholders <code>{to}</code> <code>{message}</code> <code>{sender}</code> <code>{api_key}</code>.</p>
      <?php if ($r && $r['last_error']): ?><div class="xs text-danger mb-1"><?= e(str_limit($r['last_error'], 160)) ?></div><?php endif; ?>
      <form method="post" action="<?= e(url('/integrations/sms')) ?>" id="sms-form"><?= csrf_field() ?>
        <div class="field"><label class="small">Provider</label><select name="driver" id="sms-driver" <?= $dis ?>><option value="twilio" <?= selected($drv, 'twilio') ?>>Twilio</option><option value="http" <?= selected($drv, 'http') ?>>Generic HTTP gateway</option></select></div>
        <div data-drv="twilio" class="form-grid">
          <div class="field"><label class="small">Account SID</label><input name="account_sid" value="<?= $c('sms', 'account_sid') ?>" <?= $dis ?>></div>
          <div class="field"><label class="small">Auth token</label><input type="password" name="auth_token" placeholder="<?= $c('sms', 'auth_token_masked') ?>" autocomplete="new-password" <?= $dis ?>></div>
          <div class="field"><label class="small">From number / sender ID</label><input name="from" value="<?= $c('sms', 'from') ?>" <?= $dis ?>></div>
        </div>
        <div data-drv="http">
          <div class="form-grid">
            <div class="field span-2"><label class="small">Gateway URL (HTTPS)</label><input name="url" value="<?= $c('sms', 'url') ?>" placeholder="https://api.provider.com/send" <?= $dis ?>></div>
            <div class="field"><label class="small">Method</label><select name="method" <?= $dis ?>><?php foreach (['POST', 'GET'] as $m): ?><option <?= selected($rows['sms']['config']['method'] ?? 'POST', $m) ?>><?= $m ?></option><?php endforeach; ?></select></div>
            <div class="field"><label class="small">Body format</label><select name="format" <?= $dis ?>><option value="form" <?= selected($rows['sms']['config']['format'] ?? 'form', 'form') ?>>Form</option><option value="json" <?= selected($rows['sms']['config']['format'] ?? '', 'json') ?>>JSON</option></select></div>
            <div class="field"><label class="small">Parameters (one key=value per line)</label><textarea name="params" rows="4" placeholder="to={to}&#10;message={message}&#10;sender={sender}" <?= $dis ?>><?= $c('sms', 'params') ?></textarea></div>
            <div class="field"><label class="small">Headers (one per line)</label><textarea name="headers" rows="4" placeholder="Authorization: Bearer {api_key}" <?= $dis ?>><?= $c('sms', 'headers') ?></textarea></div>
            <div class="field"><label class="small">Sender ID</label><input name="sender" value="<?= $c('sms', 'sender') ?>" <?= $dis ?>></div>
            <div class="field"><label class="small">API key</label><input type="password" name="api_key" placeholder="<?= $c('sms', 'api_key_masked') ?>" autocomplete="new-password" <?= $dis ?>></div>
            <div class="field span-2"><label class="small">Success response contains (optional)</label><input name="success_contains" value="<?= $c('sms', 'success_contains') ?>" placeholder="e.g. &quot;status&quot;:&quot;success&quot;" <?= $dis ?>></div>
          </div>
        </div>
        <?php if ($canManage): ?>
        <div class="flex between">
          <label class="switch"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked(!$r || $r['is_active']) ?>><span class="track"></span> Active</label>
          <div class="flex"><?php if ($r && $r['config']): ?><button class="btn btn-sm" type="button" data-modal-open="sms-test">Test</button><?php endif; ?><button class="btn btn-primary btn-sm">Save</button></div>
        </div>
        <?php endif; ?>
      </form>
      <?php if ($canManage && $r && $r['config']): ?><form method="post" action="<?= e(url('/integrations/sms/disconnect')) ?>" class="mt-1" data-confirm="Remove SMS credentials?"><?= csrf_field() ?><button class="link-btn small text-danger">Disconnect</button></form><?php endif; ?>
    </div>
  </div></div>
  <?php endif; ?>

  <?php if ($modules['api']): ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#14b8a6"><?= icon('code') ?></div>
    <div style="flex:1"><h3>REST API</h3><p class="small muted">Push leads from your website, landing pages or other tools with API keys.</p>
      <a class="btn btn-sm" href="<?= e(url('/api-keys')) ?>">API keys & docs</a></div>
  </div></div>
  <?php endif; ?>

  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:#f97316"><?= icon('webhook') ?></div>
    <div style="flex:1"><h3>Outgoing webhooks</h3><p class="small muted">Send lead or deal data to Zapier, Make, n8n or your own systems with a “Send webhook” step in any automation workflow.</p>
      <?php if (\App\Core\Modules::enabled('automation')): ?><a class="btn btn-sm" href="<?= e(url('/automation')) ?>">Open automation</a><?php endif; ?></div>
  </div></div>
</div>

<div class="modal-backdrop" id="wa-test"><div class="modal sm"><form method="post" action="<?= e(url('/integrations/whatsapp/test')) ?>"><?= csrf_field() ?>
  <div class="modal-head"><h3>Test WhatsApp</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">Leave the number empty to only verify the credentials, or send an approved template (default <code>hello_world</code>) to a test number.</p>
    <div class="field"><label class="small">Send to (with country code)</label><input name="to" placeholder="+919876543210"></div>
    <div class="form-grid"><div class="field"><label class="small">Template</label><input name="template" value="hello_world"></div><div class="field"><label class="small">Language</label><input name="language" value="en_US"></div></div>
  </div>
  <div class="modal-foot"><button class="btn" type="button" data-modal-close>Cancel</button><button class="btn btn-primary">Run test</button></div>
</form></div></div>
<div class="modal-backdrop" id="sms-test"><div class="modal sm"><form method="post" action="<?= e(url('/integrations/sms/test')) ?>"><?= csrf_field() ?>
  <div class="modal-head"><h3>Send test SMS</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><div class="field"><label class="small">Phone number (with country code)</label><input name="to" required placeholder="+15551234567"></div></div>
  <div class="modal-foot"><button class="btn" type="button" data-modal-close>Cancel</button><button class="btn btn-primary">Send</button></div>
</form></div></div>

<?php View::push('scripts'); ?>
<script>
(function () {
  const sel = document.getElementById('sms-driver'); if (!sel) return;
  const sync = () => document.querySelectorAll('[data-drv]').forEach(el => el.style.display = el.dataset.drv === sel.value ? '' : 'none');
  sel.addEventListener('change', sync); sync();
})();
</script>
<?php View::endPush(); ?>
