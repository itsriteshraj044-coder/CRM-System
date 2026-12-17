<div class="page-head"><div><h1>Audit log</h1><p>Immutable record of sign-ins, configuration changes and data changes across the platform.</p></div></div>
<div class="card">
  <form class="filters" method="get">
    <input type="search" name="q" class="grow" placeholder="Search description, actor or IP" value="<?= e($filters['q'] ?? '') ?>">
    <select name="org" data-autosubmit><option value="">All organizations</option><?php foreach ($orgs as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $filters['org'] ?? '') ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
    <select name="scope" data-autosubmit><option value="">Everything</option><option value="platform" <?= selected('platform', $filters['scope'] ?? '') ?>>Platform only</option></select>
    <select name="actor" data-autosubmit><option value="">Any actor</option><?php foreach (['super_admin' => 'Super admin', 'user' => 'User', 'api' => 'API', 'system' => 'System'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $filters['actor'] ?? '') ?>><?= $l ?></option><?php endforeach; ?></select>
    <select name="action" data-autosubmit><option value="">Any action</option><?php foreach ($actions as $a): ?><option value="<?= e($a) ?>" <?= selected($a, $filters['action'] ?? '') ?>><?= e($a) ?></option><?php endforeach; ?></select>
    <input type="date" name="from" value="<?= e($filters['from'] ?? '') ?>" title="From">
    <input type="date" name="to" value="<?= e($filters['to'] ?? '') ?>" title="To">
    <button class="btn btn-sm" type="submit">Filter</button>
  </form>
  <div class="table-wrap"><table class="table table-compact">
    <thead><tr><th>When (UTC)</th><th>Organization</th><th>Actor</th><th>Action</th><th>Description</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $a): $changes = $a['changes'] ? json_decode($a['changes'], true) : null; ?>
      <tr>
        <td class="nowrap small"><?= e(substr($a['created_at'], 0, 16)) ?></td>
        <td class="small"><?= $a['org_name'] ? '<a href="' . e(url('/admin/organizations/' . $a['organization_id'])) . '">' . e($a['org_name']) . '</a>' : '<span class="subtle">Platform</span>' ?></td>
        <td class="small"><?= e($a['actor_name']) ?> <span class="pill"><?= e($a['actor_type']) ?></span></td>
        <td><code><?= e($a['action']) ?></code></td>
        <td class="small"><?= e($a['description']) ?>
          <?php if ($changes): ?><details><summary class="xs subtle" style="cursor:pointer">changes</summary><pre class="xs" style="white-space:pre-wrap;margin:4px 0;max-width:460px"><?= e(json_encode($changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details><?php endif; ?></td>
        <td class="small subtle mono"><?= e($a['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['data']): ?><tr><td colspan="6"><div class="empty"><?= icon('scroll-text') ?><h3>No entries</h3></div></td></tr><?php endif; ?>
    </tbody></table></div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
