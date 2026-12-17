<?= \App\Core\View::partial('partials/head', ['title' => (string) $status]) ?>
<body>
<div style="min-height:100vh;display:grid;place-items:center;padding:24px">
  <div class="card" style="max-width:480px;width:100%;text-align:center;padding:40px 28px">
    <div style="font-size:56px;font-weight:800;letter-spacing:-.04em;color:var(--primary)"><?= (int) $status ?></div>
    <h1 style="margin:6px 0 10px"><?= e(\App\Core\Response::STATUS_TEXT[$status] ?? 'Error') ?></h1>
    <p class="muted"><?= e($message) ?></p>
    <div class="flex" style="justify-content:center;margin-top:20px">
      <a href="javascript:history.back()" class="btn">Go back</a>
      <a href="<?= e(url('/')) ?>" class="btn btn-primary">Home</a>
    </div>
  </div>
</div>
</body>
</html>
