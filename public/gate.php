<?php
// Shared password for the online copy. Not used on your own computer.
require_once __DIR__ . '/../lib/app.php';
if (!hosted() || site_open()) redirect('/login.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $given = is_string($_POST['site_password'] ?? null) ? $_POST['site_password'] : '';
    if (!allow_hit('gate', $_SERVER['REMOTE_ADDR'] ?? '', 20, 900)) $error = 'Too many tries. Wait 15 minutes.';
    elseif (!hash_equals((string) env('SITE_PASSWORD'), $given)) $error = 'Wrong site password.';
    else { open_site(); redirect('/login.php'); }
}
render_header('Student project demo', null);
?>
<div class="wrap"><form class="modal" method="post" action="<?= e(u('/gate.php')) ?>" style="margin:60px auto">
  <?= csrf_field() ?>
  <h2>Student project demo</h2>
  <p class="sub">This is a BlueCrest final year project with invented data. It is not a government service and cannot take a real payment. If someone sent you here to pay a fine, do not pay.</p>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
  <label class="field"><span>Site password</span><input class="input" type="password" name="site_password" required autofocus autocomplete="current-password"></label>
  <button class="btn btn-primary btn-block">Enter</button>
</form></div>
<?php render_footer(); ?>
