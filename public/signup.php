<?php
require_once __DIR__ . '/../lib/app.php';

if ($u = current_user()) redirect(dashboard_for($u['role']));

$errors = [];
$f = ['full_name' => '', 'phone' => '', 'ghana_card' => '', 'email' => '', 'plate_number' => '', 'vehicle_type' => 'private', 'residency' => 'ghana', 'nationality' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($f as $k => $_) $f[$k] = trim((string) ($_POST[$k] ?? ''));
    $f['plate_number'] = normalize_plate($f['plate_number']);
    $foreign = $f['residency'] === 'foreign';
    $idStore = null;
    $f['ghana_card'] = strtoupper(preg_replace('/[\s]+/', '', $f['ghana_card']));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm'] ?? '');

    if ($f['full_name'] === '') $errors[] = 'Full name is required';
    if (empty($_POST['test_data'])) $errors[] = 'Confirm that you are using invented details';
    if ($foreign) {
        $f['phone'] = preg_replace('/[\s-]+/', '', $f['phone']);
        if (!isset(ECOWAS_COUNTRIES[$f['nationality']])) $errors[] = 'Choose the ECOWAS country that issued your card';
        if (!valid_intl_phone($f['phone'])) $errors[] = 'Phone must include the country code, e.g. +22890123456';
        if (!valid_ecowas_card($f['ghana_card'])) $errors[] = 'ECOWAS card number: 6-20 letters/digits';
        else $idStore = $f['nationality'] . '-' . $f['ghana_card']; // country prefix keeps numbers from clashing across countries
    } else {
        if (!preg_match('/^(\+233|0)(20|50|24|54|27|57|26|56|23|53|28|55|59)\d{7}$/', $f['phone'])) $errors[] = 'Ghana phone required, e.g. 0241234567';
        if (!preg_match('/^GHA-\d{9,}$/', $f['ghana_card'])) $errors[] = 'Ghana Card format GHA-XXXXXXXXX';
    }
    if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Email is not valid';
    $kind = plate_kind($f['plate_number'], $foreign); // foreign nationals may register a non-Ghana plate
    if (!$kind) $errors[] = $foreign ? 'Plate: 3-12 letters/digits, e.g. TG-4521-AB' : PLATE_HELP;
    if (!in_array($f['vehicle_type'], ['private', 'commercial', 'motorcycle'], true)) $f['vehicle_type'] = 'private';
    if ($kind === 'dealer' || $kind === 'foreign') $f['vehicle_type'] = $kind;
    if (strlen($password) < 6) $errors[] = 'Password min 6 characters';
    if ($password !== $confirm) $errors[] = "Passwords don't match";

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if (q_one('SELECT user_id FROM users WHERE phone=? OR ghana_card=?', [$f['phone'], $idStore ?? $f['ghana_card']])) {
                $pdo->rollBack(); $errors[] = 'Phone or ID card number already exists';
            } elseif ($f['email'] !== '' && q_one('SELECT user_id FROM users WHERE email=?', [$f['email']])) {
                $pdo->rollBack(); $errors[] = 'Email already exists';
            } else {
                $veh = q_one('SELECT vehicle_id, owner_id FROM vehicles WHERE plate_number=?', [$f['plate_number']]);
                if ($veh && $veh['owner_id']) {
                    $pdo->rollBack(); $errors[] = 'Plate already registered to another owner';
                } else {
                    q("INSERT INTO users (full_name, phone, ghana_card, id_type, nationality, email, password_hash, role) VALUES (?,?,?,?,?,?,?,'citizen')",
                        [$f['full_name'], $f['phone'], $idStore ?? $f['ghana_card'], $foreign ? 'ECOWAS_CARD' : 'GHANA_CARD', $foreign ? $f['nationality'] : 'GH', $f['email'] ?: null, password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])]);
                    $uid = (int) $pdo->lastInsertId();
                    // If the plate was fined before signup, claim it
                    if ($veh) q('UPDATE vehicles SET owner_id=?, vehicle_type=? WHERE vehicle_id=?', [$uid, $f['vehicle_type'], $veh['vehicle_id']]);
                    else q('INSERT INTO vehicles (plate_number, owner_id, vehicle_type) VALUES (?,?,?)', [$f['plate_number'], $uid, $f['vehicle_type']]);
                    audit($uid, 'REGISTER', 'users', $uid, ['phone' => $f['phone'], 'id_type' => $foreign ? 'ECOWAS_CARD' : 'GHANA_CARD', 'plate_number' => $f['plate_number']]);
                    $pdo->commit();
                    if ($veh) {
                        $n = (int) q_one("SELECT COUNT(*) AS c FROM fines WHERE vehicle_id=? AND fine_status='UNPAID'", [$veh['vehicle_id']])['c'];
                        if ($n > 0) send_sms($f['phone'], "GhanaFinePay: welcome. $n unpaid fine(s) on {$f['plate_number']}. Sign in to pay or contest within " . FINE_DAYS . ' days of issue.');
                    }
                    flash('Account created. Please sign in.');
                    redirect('/login.php');
                }
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage());
            $errors[] = 'Registration failed';
        }
    }
}

render_header('Create account · GhanaFinePay');
?>
<div class="auth">
  <div class="auth-hero">
    <div class="logo"><?= brand_mark() ?>GhanaFinePay</div>
    <h1>Link your car, <span class="grad">get alerts first.</span></h1>
    <p>Register your plate so fines reach you by SMS and appear in your dashboard the moment they are issued.</p>
  </div>
  <form class="glass pad auth-card" method="post" action="<?= u('/signup.php') ?>">
    <?= csrf_field() ?>
    <h2>Create account</h2>
    <p class="sub">Takes about a minute.</p>
    <?php if ($errors): ?><div class="alert" role="alert"><?= e(implode('; ', $errors)) ?></div><?php endif; ?>
    <div class="seg" role="radiogroup" aria-label="Residency" style="display:flex;gap:8px;margin-bottom:13px">
      <label class="btn <?= $f['residency'] === 'ghana' ? 'btn-primary' : '' ?>" style="flex:1;text-align:center;cursor:pointer"><input type="radio" name="residency" value="ghana" <?= $f['residency'] === 'ghana' ? 'checked' : '' ?> style="display:none">Ghanaian (Ghana Card)</label>
      <label class="btn <?= $f['residency'] === 'foreign' ? 'btn-primary' : '' ?>" style="flex:1;text-align:center;cursor:pointer"><input type="radio" name="residency" value="foreign" <?= $f['residency'] === 'foreign' ? 'checked' : '' ?> style="display:none">Foreign (ECOWAS card)</label>
    </div>
    <label class="field" id="natRow" style="display:none"><span>Country that issued your ECOWAS card</span>
      <select class="input" name="nationality"><option value="">Select country…</option>
        <?php foreach (ECOWAS_COUNTRIES as $cc => $cn): ?><option value="<?= e($cc) ?>" <?= $f['nationality'] === $cc ? 'selected' : '' ?>><?= e($cn) ?></option><?php endforeach; ?>
      </select></label>
    <label class="field"><span>Full name</span><input class="input" name="full_name" required value="<?= e($f['full_name']) ?>"></label>
    <div class="grid2">
      <label class="field"><span>Phone</span><input class="input" name="phone" id="phone" required value="<?= e($f['phone']) ?>" placeholder="024XXXXXXX"></label>
      <label class="field"><span id="idLabel">Ghana Card</span><input class="input" name="ghana_card" id="idnum" required value="<?= e($f['ghana_card']) ?>" placeholder="GHA-123456789"></label>
    </div>
    <label class="field"><span>Email (optional)</span><input class="input" name="email" type="email" value="<?= e($f['email']) ?>"></label>
    <div class="grid2">
      <label class="field"><span>Plate number</span><input class="input" name="plate_number" required value="<?= e($f['plate_number']) ?>" placeholder="GT-1234-22 or DV-1234" style="text-transform:uppercase"></label>
      <label class="field"><span>Vehicle type</span>
        <select class="input" name="vehicle_type">
          <?php foreach (['private' => 'Private', 'commercial' => 'Commercial', 'motorcycle' => 'Motorcycle'] as $v => $l): ?>
            <option value="<?= $v ?>" <?= $f['vehicle_type'] === $v ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select></label>
    </div>
    <div class="grid2">
      <label class="field"><span>Password</span><input class="input" name="password" required type="password" placeholder="Min 6 characters"></label>
      <label class="field"><span>Confirm</span><input class="input" name="confirm" required type="password"></label>
    </div>
    <label class="field" style="display:flex;gap:8px;align-items:flex-start"><input type="checkbox" name="test_data" value="1" required><span style="margin:0">This is a test pilot. I am using invented details, not my real name, ID, phone or plate.</span></label>
    <button class="btn btn-primary btn-block">Create account</button>
    <p class="sub" style="margin-top:16px;margin-bottom:0">Have an account? <a class="link" href="<?= u('/login.php') ?>">Sign in</a></p>
  </form>
</div>
<script>
(function(){
  var radios = document.querySelectorAll('input[name=residency]');
  function upd(){
    var foreign = document.querySelector('input[name=residency]:checked').value === 'foreign';
    document.getElementById('natRow').style.display = foreign ? 'block' : 'none';
    document.getElementById('idLabel').textContent = foreign ? 'ECOWAS card number' : 'Ghana Card';
    document.getElementById('idnum').placeholder = foreign ? 'e.g. A1234567' : 'GHA-123456789';
    document.getElementById('phone').placeholder = foreign ? '+22890123456' : '024XXXXXXX';
    radios.forEach(function(r){ r.parentNode.classList.toggle('btn-primary', r.checked); });
  }
  radios.forEach(function(r){ r.addEventListener('change', upd); });
  upd();
})();
</script>
<?php render_footer(); ?>
