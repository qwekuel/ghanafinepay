<?php
require_once __DIR__ . '/../lib/app.php';
if ($u = current_user()) redirect(dashboard_for($u['role']));
if (isset($_GET['restart'])) { unset($_SESSION['reset_phone'], $_SESSION['pilot_code']); redirect('/forgot.php'); }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'send') {
        $_SESSION['reset_phone'] = normalize_phone((string) ($_POST['phone'] ?? ''));
        unset($_SESSION['pilot_code']);
        $user = q_one('SELECT * FROM users WHERE phone=? AND is_active=1', [$_SESSION['reset_phone']]);
        if ($user) send_code($user, 'RESET');
        if ($user && $user['role'] !== 'citizen') audit((int) $user['user_id'], 'STAFF_RESET_REQUEST', 'users', (int) $user['user_id']);
        redirect('/forgot.php'); // same answer whether or not the number has an account
    }
    $password = (string) ($_POST['password'] ?? '');
    $user = q_one('SELECT * FROM users WHERE phone=? AND is_active=1', [(string) ($_SESSION['reset_phone'] ?? '')]);
    if ($problem = password_problem($password)) $error = $problem;
    elseif (!$user || !check_code((int) $user['user_id'], 'RESET', trim((string) ($_POST['code'] ?? '')))) $error = 'Wrong or expired code';
    else {
        // A new password signs out every other session
        q('UPDATE users SET password_hash=?, session_version=session_version+1, must_change_password=FALSE, failed_logins=0, locked_until=NULL,
           phone_verified_at=COALESCE(phone_verified_at, NOW()) WHERE user_id=?', [hash_password($password), $user['user_id']]);
        audit((int) $user['user_id'], 'RESET_PASSWORD', 'users', (int) $user['user_id']);
        unset($_SESSION['reset_phone'], $_SESSION['pilot_code']);
        flash('Password changed. Please sign in.');
        redirect('/login.php');
    }
}
$phone = (string) ($_SESSION['reset_phone'] ?? '');
render_header('Reset password · GhanaFinePay');
?>
<div class="wrap" style="max-width:480px">
  <h1 class="title">Reset password</h1>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?php if ($phone === ''): ?>
    <form class="glass pad" method="post" action="<?= e(u('/forgot.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="send">
      <label class="field"><span>Your phone number</span><input class="input" name="phone" required inputmode="tel"></label>
      <button class="btn btn-primary btn-block">Send code</button>
    </form>
  <?php else: ?>
    <p class="lead">If <?= e($phone) ?> has an account, a code has been sent to it. <?= hosted() ? 'This demo sends no real SMS, so ask the presenter for a password. ' : '' ?>Staff accounts get no on-screen code: officers ask the admin for a temporary password.</p>
    <?php require __DIR__ . '/../includes/pilot_code.php'; ?>
    <form class="glass pad" method="post" action="<?= e(u('/forgot.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="reset">
      <label class="field"><span>Code</span><input class="input" name="code" required inputmode="numeric" maxlength="6" autocomplete="one-time-code"></label>
      <label class="field"><span>New password (8+ characters, letters and numbers)</span><input class="input" type="password" name="password" required minlength="8" autocomplete="new-password"></label>
      <button class="btn btn-primary btn-block">Change password</button>
    </form>
    <p style="margin-top:12px"><a class="link" href="<?= e(u('/forgot.php?restart=1')) ?>">Use another number</a></p>
  <?php endif; ?>
  <p style="margin-top:12px"><a class="link" href="<?= e(u('/login.php')) ?>">Back to sign in</a></p>
</div>
<?php render_footer(); ?>
