<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/leads')) ?>">Leads</a> / Import</div><h1>Import leads</h1><p>Upload a CSV<?= $xlsx ? ' or Excel (.xlsx)' : '' ?> file, map the columns, then import.</p></div>
  <div class="page-actions"><a class="btn" href="<?= e(url('/leads/import/template')) ?>"><?= icon('download', 'sm') ?> Download template</a></div>
</div>
<div class="grid grid-sidebar">
  <div class="card"><div class="card-body">
    <form method="post" action="<?= e(url('/leads/import/preview')) ?>" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <div class="field"><label class="req" for="file">File</label><input type="file" id="file" name="file" accept="<?= $xlsx ? '.csv,.xlsx' : '.csv' ?>" required>
        <div class="field-help">Up to 10,000 rows and 20 MB. The first row must contain column headings.<?= $xlsx ? '' : ' Excel files: please “Save as CSV” first (this server has no zlib extension).' ?></div></div>
      <button class="btn btn-primary" type="submit"><?= icon('arrow-right', 'sm') ?> Continue to mapping</button>
    </form>
  </div></div>
  <div class="card"><div class="card-head"><h3>Tips</h3></div><div class="card-body small muted">
    <ul style="padding-left:18px;margin:0">
      <li>Columns like “Name”, “Email”, “Mobile”, “Company” are detected automatically.</li>
      <li>Source and status columns are matched by name (e.g. “Website”, “Qualified”).</li>
      <li>Owner can be given by employee email.</li>
      <li>Duplicates are detected by email or phone — you choose to skip, update or create.</li>
      <li>Custom fields can be mapped by their key or label.</li>
    </ul>
  </div></div>
</div>
