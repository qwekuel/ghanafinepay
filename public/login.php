<?php
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/demo_foreign.php';
require_once __DIR__ . '/../lib/paystack.php';

if ($u = current_user()) redirect(dashboard_for($u['role']));

$roles = ['citizen' => 'Citizen', 'officer' => 'Officer', 'admin' => 'Admin'];
$demo = ['citizen' => '0242222222', 'officer' => '0241111111', 'admin' => '0240000000'];
$error = '';
$form = ['phone' => '', 'role' => 'citizen'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone = trim((string) ($_POST['phone'] ?? ''));
    if (str_starts_with($phone, '+')) $phone = preg_replace('/[\s-]+/', '', $phone); // "+228 90 12 34 56" works too
    $password = (string) ($_POST['password'] ?? '');
    $role = (string) ($_POST['role'] ?? '');
    $form = ['phone' => $phone, 'role' => isset($roles[$role]) ? $role : 'citizen'];

    $user = q_one('SELECT * FROM users WHERE phone=? AND is_active=1', [$phone]);
    // Same message for unknown phone / wrong password (no account enumeration)
    if ($phone === '' || $password === '' || !$user || !password_verify($password, $user['password_hash'])) {
        $error = 'Invalid phone or password';
    } elseif ($role !== '' && $user['role'] !== $role) {
        $error = "This account is {$user['role']}, not $role. Choose the correct role.";
    } else {
        $veh = q_one('SELECT plate_number FROM vehicles WHERE owner_id=? LIMIT 1', [$user['user_id']]);
        audit((int) $user['user_id'], 'LOGIN', null, null, ['role' => $user['role']], $_SERVER['REMOTE_ADDR'] ?? null);
        log_in($user, $veh['plate_number'] ?? null);
        redirect(dashboard_for($user['role']));
    }
}

render_header('Sign in · GhanaFinePay');
?>
<div class="auth">
  <div class="auth-hero">
    <div class="logo"><?= brand_mark() ?>GhanaFinePay</div>
    <h1>Traffic fines, <span class="grad">paid in seconds.</span></h1>
    <p>See your fines, pay with Mobile Money and get a verified receipt. Officers and admins get live tools for issuing, verifying and tracking.</p>
    <div class="float-card glass" aria-hidden="true">
      <span class="badge PAID">PAID</span>
      <div class="fc-amt">GH¢200.00</div>
      <div class="meta">SPEEDING · Tetteh Quarshie</div>
      <div class="fc-line"></div>
      <div class="meta">Receipt RCP1700000000001 · Paystack</div>
    </div>
    <div class="perks"><span class="perk">Instant SMS alerts</span><span class="perk">MoMo payments</span><span class="perk">Officer verified</span></div>
  </div>
  <form class="glass pad auth-card" method="post" action="<?= u('/login.php') ?>" id="loginForm">
    <?= csrf_field() ?>
    <h2>Welcome back</h2>
    <p class="sub">Choose your role and sign in.</p>
    <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <input type="hidden" name="role" id="role" value="<?= e($form['role']) ?>">
    <div class="seg" role="tablist">
      <?php foreach ($roles as $v => $l): ?>
        <button type="button" data-role="<?= $v ?>" class="<?= $form['role'] === $v ? 'on' : '' ?>"><?= $l ?></button>
      <?php endforeach; ?>
    </div>
    <label class="field"><span>Phone</span><input class="input" name="phone" id="phone" required value="<?= e($form['phone']) ?>" placeholder="024XXXXXXX or +228..." inputmode="tel"></label>
    <label class="field"><span>Password</span><input class="input" name="password" id="password" required type="password" placeholder="Your password"></label>
    <button class="btn btn-primary btn-block">Sign in</button>
    <?php if (demo_mode()): ?>
    <div class="demo">Demo: <button type="button" id="fillDemo">Fill <span id="demoRole"><?= e($form['role']) ?></span> login</button></div>
    <div class="demo" id="foreignDemo"<?= $form['role'] === 'citizen' ? '' : ' style="display:none"' ?>>Foreign national:
      <?php foreach (DEMO_FOREIGN as $cc => $d): ?><button type="button" data-phone="<?= e($d['phone']) ?>"><?= e(ECOWAS_COUNTRIES[$cc]) ?></button> <?php endforeach; ?></div>
    <?php endif; ?>
    <p class="sub" style="margin-top:16px;margin-bottom:0">No account? <a class="link" href="<?= u('/signup.php') ?>">Create one</a></p>
  </form>
</div>
<script>
(function(){
  var demo = <?= json_encode(demo_mode() ? $demo : []) ?>, role = document.getElementById('role');
  document.querySelectorAll('.seg button').forEach(function(b){
    b.addEventListener('click', function(){
      document.querySelectorAll('.seg button').forEach(function(x){ x.classList.remove('on'); });
      b.classList.add('on'); role.value = b.dataset.role;
      if (!document.getElementById('fillDemo')) return;
      document.getElementById('demoRole').textContent = role.value;
      document.getElementById('foreignDemo').style.display = role.value === 'citizen' ? '' : 'none';
    });
  });
  document.querySelectorAll('#foreignDemo button').forEach(function(b){
    b.addEventListener('click', function(){
      document.getElementById('phone').value = b.dataset.phone;
      document.getElementById('password').value = '123456';
    });
  });
  var fill = document.getElementById('fillDemo');
  if (fill) fill.addEventListener('click', function(){
    document.getElementById('phone').value = demo[role.value];
    document.getElementById('password').value = '123456';
  });
})();
</script>
<?php render_footer(); ?>
