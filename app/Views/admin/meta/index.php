<?php use App\Services\Meta\MetaClient; ?>
<div class="page-head">
  <div><h1>Meta App &amp; Webhooks</h1><p>One Meta (Facebook) App powers Lead Ads for every organization. Each organization connects its own Facebook account and Pages — credentials are never shared between organizations.</p></div>
  <div class="page-actions"><a class="btn" href="<?= e(url('/admin/integration-health')) ?>"><?= icon('activity', 'sm') ?> Integration health</a></div>
</div>

<?php if (!$https): ?><div class="alert alert-warning"><?= icon('alert-triangle') ?><div>APP_URL is not HTTPS. Meta requires a public <strong>HTTPS</strong> callback for webhooks and Facebook Login. Enable SSL in hPanel and set <code>APP_URL=https://…</code> in <code>.env</code>.</div></div><?php endif; ?>

<div class="grid grid-sidebar">
  <div class="stack">
    <form method="post" action="<?= e(url('/admin/meta')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h2>App credentials</h2><span class="flex small"><span class="status-dot <?= $appId && $hasSecret ? 'ok' : 'err' ?>"></span> <?= $appId && $hasSecret ? 'Configured' : 'Not configured' ?></span></div>
      <div class="card-body">
        <div class="form-grid">
          <div class="field"><label for="app_id">App ID</label><input id="app_id" name="app_id" value="<?= e(old('app_id', $appId)) ?>" inputmode="numeric" placeholder="123456789012345"><?= error_for('app_id') ?></div>
          <div class="field"><label for="app_secret">App Secret</label><input id="app_secret" type="password" name="app_secret" autocomplete="off" placeholder="<?= $hasSecret ? e($secretMasked) . ' (leave blank to keep)' : 'From App settings → Basic' ?>"><div class="field-help">Stored encrypted (AES-256-GCM). Used for token exchange, appsecret_proof and webhook signatures.</div></div>
          <div class="field"><label for="graph_version">Graph API version</label><input id="graph_version" name="graph_version" value="<?= e(old('graph_version', $version)) ?>" required><div class="field-help">Use a currently supported version from Meta's changelog (e.g. v24.0).</div><?= error_for('graph_version') ?></div>
          <div class="field"><label for="login_config_id">Facebook Login for Business configuration ID <span class="subtle">(optional)</span></label><input id="login_config_id" name="login_config_id" value="<?= e(old('login_config_id', $configId)) ?>"><div class="field-help">If set, the login dialog uses this configuration instead of the scope list below.</div></div>
        </div>
        <label class="label">Requested permissions</label>
        <div class="feature-list">
          <?php foreach (MetaClient::SCOPES as $scope => $why): $req = in_array($scope, ['pages_show_list', 'leads_retrieval', 'pages_manage_metadata'], true); ?>
            <label class="feature-item check" style="margin:0"><span><code><?= e($scope) ?></code><br><span class="xs subtle"><?= e($why) ?></span></span>
              <input type="checkbox" name="scopes[]" value="<?= e($scope) ?>" <?= in_array($scope, $scopes, true) || $req ? 'checked' : '' ?> <?= $req ? 'onclick="return false"' : '' ?>></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="card-foot flex between flex-wrap">
        <label class="check" style="margin:0"><input type="checkbox" name="register_webhook" value="1"> Also register the leadgen webhook with Meta now</label>
        <button class="btn btn-primary">Save settings</button>
      </div>
    </form>

    <div class="card">
      <div class="card-head"><h2>Webhook</h2><span class="flex small"><span class="status-dot <?= $verifiedAt ? 'ok' : 'warn' ?>"></span> <?= $verifiedAt ? 'Verified ' . e(time_ago($verifiedAt)) : 'Not verified yet' ?></span></div>
      <div class="card-body">
        <div class="field"><label>Callback URL</label><div class="copy-field"><input id="wh-url" readonly value="<?= e($webhookUrl) ?>"><button class="btn" data-copy="wh-url" type="button"><?= icon('copy', 'sm') ?></button></div></div>
        <div class="field"><label>Verify token</label><div class="copy-field"><input id="wh-token" readonly value="<?= e($verifyToken) ?>"><button class="btn" data-copy="wh-token" type="button"><?= icon('copy', 'sm') ?></button></div></div>
        <div class="field"><label>OAuth redirect URI (Valid OAuth Redirect URIs)</label><div class="copy-field"><input id="oauth-url" readonly value="<?= e($redirectUri) ?>"><button class="btn" data-copy="oauth-url" type="button"><?= icon('copy', 'sm') ?></button></div></div>
        <p class="small muted">Last webhook received: <?= $lastWebhook ? e(fmt_datetime($lastWebhook)) . ' (' . e(time_ago($lastWebhook)) . ')' : 'never' ?>. Signatures are verified with <code>X-Hub-Signature-256</code>; unsigned deliveries are rejected and logged.</p>
        <div class="flex flex-wrap gap-sm">
          <a class="btn btn-sm" href="<?= e(url('/admin/meta?check=1')) ?>"><?= icon('search-check', 'sm') ?> Check app subscriptions with Meta</a>
          <form method="post" action="<?= e(url('/admin/meta/rotate-verify-token')) ?>" class="inline-form" data-confirm="Rotate the verify token? You must update it in the Meta App dashboard afterwards."><?= csrf_field() ?><button class="btn btn-sm btn-ghost"><?= icon('rotate-cw', 'sm') ?> Rotate verify token</button></form>
        </div>
        <?php if ($subError): ?><div class="alert alert-error mt-2"><?= icon('alert-circle') ?><div><?= e($subError) ?></div></div><?php endif; ?>
        <?php if (is_array($subscriptions)): ?>
          <div class="table-wrap mt-2"><table class="table table-compact"><thead><tr><th>Object</th><th>Callback</th><th>Fields</th><th>Active</th></tr></thead><tbody>
          <?php foreach ($subscriptions as $s): ?>
            <tr><td><?= e($s['object'] ?? '') ?></td><td class="xs mono"><?= e($s['callback_url'] ?? '') ?></td><td class="small"><?= e(implode(', ', array_map(fn ($f) => is_array($f) ? ($f['name'] ?? '') : $f, (array) ($s['fields'] ?? [])))) ?></td><td><?= !empty($s['active']) ? badge('Active', '#10b981') : badge('Inactive', '#ef4444') ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$subscriptions): ?><tr><td colspan="4" class="small subtle">No subscriptions registered for this app yet.</td></tr><?php endif; ?>
          </tbody></table></div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <aside class="stack">
    <div class="card"><div class="card-body">
      <div class="grid grid-2">
        <div><div class="stat-label">Organizations connected</div><div class="stat-value"><?= (int) $connectedOrgs ?></div></div>
        <div><div class="stat-label">Pages subscribed</div><div class="stat-value"><?= (int) $connectedPages ?></div></div>
      </div>
    </div></div>
    <div class="card">
      <div class="card-head"><h2>Setup checklist</h2></div>
      <div class="card-body small">
        <ol style="padding-left:18px;margin:0;display:grid;gap:8px">
          <li>Create a <strong>Business</strong> type app at <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener noreferrer">developers.facebook.com/apps</a>.</li>
          <li>Add the <strong>Facebook Login for Business</strong> (or Facebook Login) product and add the OAuth redirect URI above to <em>Valid OAuth Redirect URIs</em>.</li>
          <li>Add the <strong>Webhooks</strong> product → <em>Page</em> object → subscribe to the <code>leadgen</code> field using the callback URL and verify token above (or tick “register the leadgen webhook” and save).</li>
          <li>Paste the App ID and App Secret here and save.</li>
          <li>Set the app's Privacy Policy URL, Terms URL, app icon and category; complete <strong>Business Verification</strong>.</li>
          <li>Request <strong>Advanced Access</strong> through App Review for: <code>leads_retrieval</code>, <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_metadata</code>, <code>pages_manage_ads</code> (and <code>business_management</code> if clients use Business Manager–owned Pages). Provide a screencast of: connecting Facebook → selecting a Page → a test lead arriving in the CRM.</li>
          <li>Until approved, only app admins/developers/testers can connect — use the <a href="https://developers.facebook.com/tools/lead-ads-testing" target="_blank" rel="noopener noreferrer">Lead Ads Testing Tool</a> to test.</li>
          <li>Switch the app to <strong>Live</strong> mode. Each page admin must also grant the app access in Page settings → Leads access (CRM access) if restricted.</li>
        </ol>
      </div>
    </div>
  </aside>
</div>
