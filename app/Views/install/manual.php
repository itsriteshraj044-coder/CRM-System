<h1>Almost done</h1>
<p class="muted">The database is ready, but the installer could not write the <code>.env</code> file. Create a file named <code>.env</code> in the project root (next to <code>bootstrap/</code>) with this content, then open the admin login.</p>
<textarea id="envc" readonly style="min-height:320px;font-family:monospace;font-size:12px"><?= e($envContent) ?></textarea>
<div class="flex mt-1"><button class="btn" data-copy="envc">Copy</button><a class="btn btn-primary" href="<?= e(url('/admin/login')) ?>">Go to admin login</a></div>
