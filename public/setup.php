<?php
// One-click installer for XAMPP: creates the database, applies the migrations and adds invented test data.
// Only works from this computer (localhost) and locks itself after a successful run. Delete this file before going live.
declare(strict_types=1);
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/seed.php';
require_once __DIR__ . '/../lib/migrate.php';

$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (hosted()) { http_response_code(404); exit('Not found'); } // online, use seed.php over SSH
$lockFile = __DIR__ . '/../data/setup.lock';
$locked = is_file($lockFile);
$checks = [
    ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1.0', '>='), 'You have ' . PHP_VERSION],
    ['pdo_mysql extension', extension_loaded('pdo_mysql'), 'In XAMPP, open php.ini and make sure extension=pdo_mysql is not commented out'],
    ['curl extension (Paystack)', extension_loaded('curl'), 'In php.ini enable extension=curl'],
    ['mbstring extension', extension_loaded('mbstring'), 'In php.ini enable extension=mbstring'],
];
$log = []; $error = ''; $done = false;

if ($local && !$locked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST', 'localhost'), env('DB_PORT', '3306'));
        $root = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $log[] = 'Connected to MySQL as ' . env('DB_USER', 'root');
        $name = (string) env('DB_NAME', 'ghanafinepay');
        if (!preg_match('/^\w+$/', $name)) throw new RuntimeException('DB_NAME may only contain letters, digits and _');
        $root->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        run_migrations();
        $log[] = "Database \"$name\" is up to date";
        $log[] = seed_sample() ? 'Added invented test data (password 123456)' : 'Accounts already exist: data left as it is';
        if (!is_dir(dirname($lockFile))) mkdir(dirname($lockFile), 0775, true);
        file_put_contents($lockFile, date('c'));
        $log[] = 'Setup locked. Delete public/setup.php when you are done';
        $done = true; $locked = true;
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}
render_header('Setup · GhanaFinePay');
?>
<div class="wrap" style="max-width:640px">
  <h1 class="title">Setup</h1>
  <p class="lead">Creates the GhanaFinePay database in XAMPP.</p>
  <?php if (!$local): ?>
    <div class="alert" role="alert">For safety, setup only runs on the same computer as the server (http://localhost/…).</div>
  <?php else: ?>
    <div class="glass pad" style="margin-bottom:16px">
      <p class="sec">Checks</p>
      <?php foreach ($checks as [$label, $ok, $help]): ?>
        <div class="row"><span><?= $ok ? '✅' : '❌' ?> <?= e($label) ?></span><span class="meta"><?= $ok ? '' : e($help) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?><br><small>Is MySQL started in the XAMPP Control Panel? If you set a MySQL password, put it in .env as DB_PASSWORD.</small></div><?php endif; ?>
    <?php if ($log): ?><div class="glass pad" style="margin-bottom:16px"><?php foreach ($log as $l): ?><div class="row"><span>✅ <?= e($l) ?></span></div><?php endforeach; ?></div><?php endif; ?>
    <?php if ($done): ?>
      <a class="btn btn-primary btn-block" href="<?= e(u('/login.php')) ?>">Go to login</a>
      <p class="sub" style="margin-top:14px">Demo logins (password 123456): citizen 0242222222, officer 0241111111, admin 0240000000.</p>
    <?php elseif ($locked): ?>
      <div class="glass pad"><b>Setup already ran.</b><p class="sub" style="margin:6px 0 0">To run it again, drop the ghanafinepay database in phpMyAdmin and delete data/setup.lock.</p></div>
      <a class="btn btn-block" style="margin-top:14px" href="<?= e(u('/login.php')) ?>">Go to login</a>
    <?php else: ?>
      <form method="post" action="<?= e(u('/setup.php')) ?>"><?= csrf_field() ?><button class="btn btn-primary btn-block">Create database and demo users</button></form>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php render_footer(); ?>
