<?php
require_once __DIR__ . '/../lib/app.php';
$user = q_one('SELECT * FROM users WHERE user_id=? AND is_active=1 AND phone_verified_at IS NULL', [(int) ($_SESSION['verify_uid'] ?? 0)]);
if (!$user) redirect('/login.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'resend') {
        send_code($user, 'VERIFY');
        redirect('/verify.php');
    }
    if (check_code((int) $user['user_id'], 'VERIFY', trim((string) ($_POST['code'] ?? '')))) {
        q('UPDATE users SET phone_verified_at=NOW() WHERE user_id=?', [$user['user_id']]);
        unset($_SESSION['verify_uid'], $_SESSION['pilot_code']);
        audit((int) $user['user_id'], 'VERIFY_PHONE', 'users', (int) $user['user_id']);
        flash('Phone confirmed. Please sign in.');
        redirect('/login.php');
    }
    $error = 'Wrong or expired code';
}
render_header('Confirm your phone · GhanaFinePay');
?>
<div class="wrap" style="max-width:480px">
  <h1 class="title">Confirm your phone</h1>
  <p class="lead">Enter the 6-digit code sent to <?= e($user['phone']) ?>.</p>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?php require __DIR__ . '/../includes/pilot_code.php'; ?>
  <form class="glass pad" method="post" action="<?= e(u('/verify.php')) ?>">
    <?= csrf_field() ?>
    <label class="field"><span>Code</span><input class="input" name="code" required inputmode="numeric" maxlength="6" autocomplete="one-time-code"></label>
    <button class="btn btn-primary btn-block">Confirm</button>
  </form>
  <form method="post" action="<?= e(u('/verify.php')) ?>" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><button class="btn">Send a new code</button></form>
</div>
<?php render_footer(); ?>
