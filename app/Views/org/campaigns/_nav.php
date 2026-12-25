<?php /** Section switcher shared by the campaigns and templates pages. @var string $active */ ?>
<div class="seg mb-2" role="tablist" aria-label="Campaigns section">
  <a href="<?= e(url('/campaigns')) ?>" class="<?= $active === 'campaigns' ? 'active' : '' ?>"><?= icon('megaphone', 'sm') ?>&nbsp;Campaigns</a>
  <a href="<?= e(url('/campaigns/templates')) ?>" class="<?= $active === 'templates' ? 'active' : '' ?>"><?= icon('file-text', 'sm') ?>&nbsp;Templates</a>
</div>
