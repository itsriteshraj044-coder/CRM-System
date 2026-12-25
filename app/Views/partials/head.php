<?php
/** @var string $title */
$primary = $primary ?? (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5');
$favicon = $favicon ?? \App\Core\Settings::platform('branding.favicon');
$theme = $theme ?? 'system';
?><!doctype html>
<html lang="en"<?= $theme !== 'system' ? ' data-theme="' . e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="app-url" content="<?= e(rtrim(url('/'), '/')) ?>">
<meta name="robots" content="noindex, nofollow">
<title><?= e(($title ?? '') !== '' ? $title . ' · ' : '') ?><?= e($brandName ?? platform_name()) ?></title>
<?php if ($favicon): ?><link rel="icon" href="<?= e(url('media/' . $favicon)) ?>"><?php else: ?><link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='<?= rawurlencode($primary) ?>'/><text x='16' y='22' font-size='16' text-anchor='middle' fill='white' font-family='Arial' font-weight='bold'>N</text></svg>"><?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<style>:root{--primary:<?= e(preg_match('/^#[0-9a-fA-F]{6}$/', $primary) ? $primary : '#4f46e5') ?>}</style>
<script>(function(){try{var t=localStorage.getItem('theme');if(t&&t!=='system'&&!document.documentElement.dataset.theme)document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
</head>
