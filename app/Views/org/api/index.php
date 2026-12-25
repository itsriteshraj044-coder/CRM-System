<?php
$base = rtrim(url('/'), '/') . '/api/v1';
$endpoints = [
    ['GET', '/me', 'The employee the key belongs to'],
    ['GET', '/reference', 'Statuses, sources, pipelines & stages, users, products, custom fields'],
    ['GET', '/leads', 'List leads (status_id, source_id, owner_id, updated_since, q, page, per_page ≤ 100)'],
    ['POST', '/leads', 'Create a lead (auto-assigned by your rules). Add ?dedupe=1 to get 409 on duplicate email/phone'],
    ['GET', '/leads/{id}', 'Get a lead'],
    ['PUT', '/leads/{id}', 'Update a lead (POST also accepted)'],
    ['DELETE', '/leads/{id}', 'Delete a lead'],
    ['POST', '/leads/{id}/notes', 'Add a note {"body": "..."}'],
    ['GET', '/contacts', 'List contacts'], ['POST', '/contacts', 'Create a contact'], ['GET', '/contacts/{id}', 'Get a contact'],
    ['GET', '/deals', 'List deals'], ['POST', '/deals', 'Create a deal'], ['GET', '/deals/{id}', 'Get a deal'], ['PUT', '/deals/{id}', 'Update / move a deal'],
    ['GET', '/tasks', 'List tasks'], ['POST', '/tasks', 'Create a task'],
];
?>
<div class="page-head">
  <div><h1>API keys</h1><p>Connect websites, landing pages and other tools to your CRM through the REST API.</p></div>
  <div class="page-actions"><button class="btn btn-primary" data-modal-open="key-modal"><?= icon('plus', 'sm') ?> New API key</button></div>
</div>

<?php if ($newKey): ?>
<div class="alert alert-success"><?= icon('key-round') ?><div style="flex:1"><strong>Your new API key</strong> — copy it now, it won't be shown again.
  <div class="copy-field mt-1"><input id="new-key" readonly value="<?= e($newKey) ?>"><button class="btn" data-copy="new-key"><?= icon('copy', 'sm') ?> Copy</button></div></div></div>
<?php endif; ?>

<div class="card mb-2">
  <?php if (!$keys): ?><div class="empty"><?= icon('key-round') ?><h3>No API keys</h3><p>Create a key to start using the API.</p></div><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>Key</th><th>Acts as</th><th>Access</th><th>Last used</th><th>Expires</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($keys as $k): $expired = $k['expires_at'] && strtotime($k['expires_at'] . ' UTC') < time(); ?>
      <tr>
        <td><strong><?= e($k['name']) ?></strong><div class="xs subtle">Created <?= e(fmt_date($k['created_at'])) ?></div></td>
        <td><code><?= e($k['key_prefix']) ?>…</code></td>
        <td><?= e($k['user_name']) ?></td>
        <td class="small"><?php $sc = \App\Models\ApiKey::scopesOf($k); ?><?= $sc === null ? 'Full access' : ($sc ? e(implode(', ', $sc)) : 'None') ?></td>
        <td class="small"><?= e(time_ago($k['last_used_at'])) ?></td>
        <td class="small"><?= $k['expires_at'] ? e(fmt_date($k['expires_at'])) : 'Never' ?></td>
        <td><?= $k['revoked_at'] ? badge('Revoked', '#ef4444') : ($expired ? badge('Expired', '#f59e0b') : badge('Active', '#10b981')) ?></td>
        <td class="actions"><?php if (!$k['revoked_at']): ?><form method="post" action="<?= e(url('/api-keys/' . $k['id'] . '/revoke')) ?>" class="inline-form" data-confirm="Revoke this key? Integrations using it will stop working immediately."><?= csrf_field() ?><button class="btn btn-sm">Revoke</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-head"><h2>API reference</h2><span class="small muted">Base URL: <code><?= e($base) ?></code></span></div>
  <div class="card-body">
    <p class="small muted">Authenticate every request with <code>Authorization: Bearer &lt;key&gt;</code>. Requests and responses are JSON. A key has at most the permissions and data visibility of the employee who created it, further limited to the scopes chosen when it was created (<code>leads:read</code>, <code>leads:write</code>, …; write includes read). Limit: 120 requests / minute per key; 30 failed authentications / minute per IP.</p>
    <div class="table-wrap"><table class="table table-compact mb-2">
      <thead><tr><th>Method</th><th>Endpoint</th><th>Description</th></tr></thead>
      <tbody><?php foreach ($endpoints as [$m, $p, $d]): ?><tr><td><span class="pill mono"><?= $m ?></span></td><td><code><?= e($p) ?></code></td><td class="small"><?= e($d) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <h3 class="mb-1">Create a lead</h3>
    <pre class="small" style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:12px;overflow-x:auto">curl -X POST <?= e($base) ?>/leads \
  -H "Authorization: Bearer nx_your_key" \
  -H "Content-Type: application/json" \
  -d '{"full_name":"Jane Doe","email":"jane@example.com","phone":"+15551234567","city":"Austin","custom":{"budget":250000}}'</pre>
    <h3 class="mb-1 mt-2">List leads updated since a date</h3>
    <pre class="small" style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:12px;overflow-x:auto">curl "<?= e($base) ?>/leads?updated_since=2026-01-01T00:00:00Z&amp;per_page=50" -H "Authorization: Bearer nx_your_key"</pre>
    <p class="small muted mb-0">Errors: 401 invalid key · 403 missing permission or scope · 404 not found · 409 duplicate (with <code>dedupe=1</code>) · 422 validation (<code>errors</code> object) · 429 rate limit.</p>
  </div>
</div>

<div class="modal-backdrop" id="key-modal"><div class="modal sm"><form method="post" action="<?= e(url('/api-keys')) ?>"><?= csrf_field() ?>
  <div class="modal-head"><h3>New API key</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req">Name</label><input name="name" required maxlength="120" placeholder="e.g. Website contact form"></div>
    <div class="field"><label>Expires</label><select name="expires_in"><option value="never">Never</option><option value="30">In 30 days</option><option value="90">In 90 days</option><option value="365">In 1 year</option></select></div>
    <div class="field"><label>Access</label>
      <label class="check"><input type="radio" name="access" value="read" checked> Read-only (all modules)</label>
      <label class="check"><input type="radio" name="access" value="custom"> Only the scopes ticked below</label>
      <label class="check"><input type="radio" name="access" value="full"> Full access (everything your role allows)</label>
      <div class="mt-1"><?php foreach (\App\Models\ApiKey::SCOPES as $scope => $label): ?><label class="check small"><input type="checkbox" name="scopes[]" value="<?= e($scope) ?>"> <code><?= e($scope) ?></code> <?= e($label) ?></label><?php endforeach; ?></div>
      <?= error_for('scopes') ?>
    </div>
    <p class="xs subtle mb-0">The key acts as you (<?= e(user()['name']) ?>) and can never do more than your role allows.</p>
  </div>
  <div class="modal-foot"><button class="btn" type="button" data-modal-close>Cancel</button><button class="btn btn-primary">Create key</button></div>
</form></div></div>
