<?php /** @var string $title */ /** @var ?array $user */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#07090a">
<link rel="manifest" href="<?= u('/manifest.php') ?>">
<link rel="icon" type="image/png" href="<?= u('/assets/icons/icon-192.png') ?>">
<link rel="apple-touch-icon" href="<?= u('/assets/icons/apple-touch-icon.png') ?>">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="GhanaFinePay">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="<?= u('/assets/styles.css') ?>">
</head>
<body>
<div class="pilot" role="note"><b>Academic pilot</b> · Final year project · Test data and test payments only · Not affiliated with the Ghana Police Service</div>
<?php if ($user): $label = ['citizen' => 'Citizen', 'officer' => 'Officer', 'admin' => 'Admin'][$user['role']] ?? ''; ?>
<header class="topbar">
  <a class="logo" href="<?= e(u(dashboard_for($user['role']))) ?>"><?= brand_mark() ?>GhanaFinePay</a>
  <div class="me">
    <span class="chip <?= e($user['role']) ?>"><?= e($label) ?></span>
    <div class="avatar"><?= e(mb_substr($user['full_name'] ?: '?', 0, 1)) ?></div>
    <div><b><?= e($user['full_name']) ?></b><small><?= e($user['phone']) ?></small></div>
    <a class="btn" href="<?= u('/account.php') ?>">Account</a>
    <form method="post" action="<?= u('/logout.php') ?>" style="display:inline"><?= csrf_field() ?><button class="btn">Log out</button></form>
  </div>
</header>
<?php endif; ?>
