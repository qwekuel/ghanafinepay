<?php
require_once __DIR__ . '/../lib/app.php';
$user = require_login('citizen', 'officer', 'admin');
$me = q_one('SELECT * FROM users WHERE user_id=?', [$user['user_id']]);
$staff = $me['role'] !== 'citizen';
$foreign = $me['id_type'] === 'ECOWAS_CARD';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $code = trim((string) ($_POST['code'] ?? ''));

    if ($action === 'password') {
        $new = (string) ($_POST['password'] ?? '');
        if (!password_verify((string) ($_POST['current'] ?? ''), $me['password_hash'])) $error = 'Current password is wrong';
        elseif ($problem = password_problem($new)) $error = $problem;
        else {
            q('UPDATE users SET password_hash=?, session_version=session_version+1, must_change_password=FALSE WHERE user_id=?', [hash_password($new), $me['user_id']]);
            $_SESSION['user']['session_version'] = (int) $me['session_version'] + 1; // keep this session
            audit((int) $me['user_id'], 'CHANGE_PASSWORD', 'users', (int) $me['user_id']);
            flash('Password changed');
            redirect('/account.php');
        }
    }
    if ($action === 'enable_2fa' && $staff && !$me['totp_secret']) {
        $secret = (string) ($_SESSION['totp_setup'] ?? '');
        if ($secret === '' || totp_match($secret, $code) === null) $error = 'That code does not match. Check the time on your phone and try again.';
        else {
            q('UPDATE users SET totp_secret=?, totp_last_step=NULL WHERE user_id=?', [$secret, $me['user_id']]);
            unset($_SESSION['totp_setup']);
            audit((int) $me['user_id'], 'ENABLE_2FA', 'users', (int) $me['user_id']);
            flash('Two-step sign-in is on');
            redirect('/account.php');
        }
    }
    if ($action === 'disable_2fa' && $me['totp_secret'] && !staff_2fa_required()) {
        if (!totp_login($me, $code)) $error = 'Wrong code';
        else {
            q('UPDATE users SET totp_secret=NULL WHERE user_id=?', [$me['user_id']]);
            audit((int) $me['user_id'], 'DISABLE_2FA', 'users', (int) $me['user_id']);
            flash('Two-step sign-in is off');
            redirect('/account.php');
        }
    }
    if ($action === 'claim' && !$staff) {
        $plate = normalize_plate((string) ($_POST['plate_number'] ?? ''));
        $kind = plate_kind($plate, $foreign);
        if (!$kind) $error = PLATE_HELP;
        else {
            db()->beginTransaction();
            claim_plate((int) $me['user_id'], $plate, $kind === 'standard' ? 'private' : $kind, $foreign);
            db()->commit();
            flash('Request sent. An officer will check it.');
            redirect('/account.php');
        }
    }
}

if ($staff && !$me['totp_secret'] && empty($_SESSION['totp_setup'])) $_SESSION['totp_setup'] = totp_new_secret();
$claims = $staff ? [] : q_all('SELECT c.status, c.created_at, v.plate_number FROM ownership_claims c JOIN vehicles v ON c.vehicle_id=v.vehicle_id WHERE c.user_id=? ORDER BY c.claim_id DESC', [$me['user_id']]);

render_header('Account · GhanaFinePay', $user);
?>
<div class="wrap" style="max-width:640px">
  <h1 class="title">Account</h1>
  <p><a class="link" href="<?= e(u(dashboard_for($me['role']))) ?>">Back to dashboard</a></p>
  <?php if ($me['must_change_password']): ?><div class="alert" role="alert">Set your own password before you continue.</div><?php endif; ?>
  <?php if ($staff && !$me['totp_secret'] && staff_2fa_required()): ?><div class="alert" role="alert">Staff must turn on two-step sign-in before continuing.</div><?php endif; ?>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>

  <form class="glass pad" method="post" action="<?= e(u('/account.php')) ?>" style="margin-bottom:16px">
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <p class="sec">Change password</p>
    <label class="field"><span>Current password</span><input class="input" type="password" name="current" required autocomplete="current-password"></label>
    <label class="field"><span>New password (8+ characters, letters and numbers)</span><input class="input" type="password" name="password" required minlength="8" autocomplete="new-password"></label>
    <button class="btn btn-primary">Change password</button>
  </form>

  <?php if ($staff): ?>
    <form class="glass pad" method="post" action="<?= e(u('/account.php')) ?>">
      <?= csrf_field() ?>
      <p class="sec">Two-step sign-in</p>
      <?php if ($me['totp_secret']): ?>
        <p class="meta">On. You need your authenticator app to sign in.</p>
        <?php if (!staff_2fa_required()): ?>
          <input type="hidden" name="action" value="disable_2fa">
          <label class="field"><span>Code from your app, to turn it off</span><input class="input" name="code" required inputmode="numeric" maxlength="6"></label>
          <button class="btn">Turn off</button>
        <?php endif; ?>
      <?php else: $secret = $_SESSION['totp_setup']; $uri = 'otpauth://totp/GhanaFinePay%20pilot:' . rawurlencode($me['phone']) . '?secret=' . $secret . '&issuer=GhanaFinePay%20pilot'; ?>
        <input type="hidden" name="action" value="enable_2fa">
        <p class="meta">Scan with Google Authenticator or a similar app, or type the key by hand.</p>
        <div id="qr" data-uri="<?= e($uri) ?>" style="background:#fff;padding:10px;width:max-content;margin:10px 0"></div>
        <p class="meta">Key: <code id="totp-secret"><?= e($secret) ?></code></p>
        <label class="field"><span>Code from your app</span><input class="input" name="code" required inputmode="numeric" maxlength="6"></label>
        <button class="btn btn-primary">Turn on</button>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
        <script nonce="<?= csp_nonce() ?>">if (window.QRCode) { var q = document.getElementById('qr'); new QRCode(q, {text: q.dataset.uri, width: 180, height: 180}); }</script>
      <?php endif; ?>
    </form>
  <?php else: ?>
    <form class="glass pad" method="post" action="<?= e(u('/account.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="claim">
      <p class="sec">Your plate requests</p>
      <?php foreach ($claims as $c): ?><div class="row"><span><?= e($c['plate_number']) ?></span><?= badge($c['status']) ?></div><?php endforeach; ?>
      <label class="field" style="margin-top:12px"><span>Request another plate (invented, for testing)</span><input class="input" name="plate_number" required placeholder="GT-1234-22" style="text-transform:uppercase"></label>
      <button class="btn">Send request</button>
    </form>
  <?php endif; ?>
</div>
<?php render_footer(); ?>
