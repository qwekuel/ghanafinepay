<?php
require_once __DIR__ . '/../lib/app.php';
$user = q_one('SELECT * FROM users WHERE user_id=? AND is_active=1 AND totp_secret IS NOT NULL', [(int) ($_SESSION['two_factor_uid'] ?? 0)]);
if (!$user) redirect('/login.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (is_locked($user) || ip_blocked($ip)) $error = 'Too many tries. Wait 15 minutes.';
    elseif (totp_login($user, trim((string) ($_POST['code'] ?? '')))) {
        unset($_SESSION['two_factor_uid']);
        finish_login($user);
    } else {
        record_failure($user, $ip);
        $error = 'Wrong code';
    }
}
render_header('Two-step sign-in · GhanaFinePay');
?>
<div class="wrap" style="max-width:480px">
  <h1 class="title">Two-step sign-in</h1>
  <p class="lead">Enter the 6-digit code from your authenticator app.</p>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form class="glass pad" method="post" action="<?= e(u('/two_factor.php')) ?>">
    <?= csrf_field() ?>
    <label class="field"><span>Code</span><input class="input" name="code" required autofocus inputmode="numeric" maxlength="6" autocomplete="one-time-code"></label>
    <button class="btn btn-primary btn-block">Sign in</button>
  </form>
</div>
<?php render_footer(); ?>
