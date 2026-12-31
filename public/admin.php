<?php
require_once __DIR__ . '/../lib/app.php';
$user = require_login('admin');

$tabs = ['overview' => 'Overview', 'contests' => 'Contests', 'officers' => 'Officer management', 'court' => 'Court cases'];
$tab = (string) ($_GET['tab'] ?? 'overview');
if (!isset($tabs[$tab])) $tab = 'overview';
$err = '';
$form = ['full_name' => '', 'phone' => '', 'ghana_card' => '', 'officer_badge' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_officer') {
        foreach ($form as $k => $_) $form[$k] = trim((string) ($_POST[$k] ?? ''));
        $form['ghana_card'] = strtoupper(preg_replace('/\s+/', '', $form['ghana_card']));
        $form['officer_badge'] = strtoupper($form['officer_badge']);
        $password = (string) ($_POST['password'] ?? '');
        $form['phone'] = normalize_phone($form['phone']);
        if ($form['full_name'] === '') $err = 'Full name is required';
        elseif (!preg_match('/^0\d{9}$/', $form['phone'])) $err = 'Phone must be 10 digits, e.g. 0241234567';
        elseif (!preg_match('/^GHA-\d{9,}$/', $form['ghana_card'])) $err = 'Ghana Card format GHA-XXXXXXXXX';
        elseif (!preg_match('/^[A-Z0-9]{3,20}$/', $form['officer_badge'])) $err = 'Badge number: 3-20 letters/digits, e.g. PILOT004';
        elseif ($problem = password_problem($password)) $err = $problem;
        elseif (q_one('SELECT user_id FROM users WHERE phone=? OR ghana_card=? OR officer_badge=?', [$form['phone'], $form['ghana_card'], $form['officer_badge']]))
            $err = 'That phone, Ghana Card or badge number is already in use';
        else {
            try {
                q("INSERT INTO users (full_name, phone, ghana_card, password_hash, role, officer_badge, phone_verified_at, must_change_password) VALUES (?,?,?,?,'officer',?,NOW(),TRUE)",
                    [$form['full_name'], $form['phone'], $form['ghana_card'], password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]), $form['officer_badge']]);
                audit($user['user_id'], 'ADD_OFFICER', 'users', (int) db()->lastInsertId(), ['badge' => $form['officer_badge']]);
                flash("Officer {$form['full_name']} added. They sign in with {$form['phone']}.");
                redirect('/admin.php?tab=officers');
            } catch (PDOException $ex) {
                error_log($ex->getMessage()); $err = 'Could not add the officer';
            }
        }
    }

    if ($action === 'toggle_officer') {
        $id = (int) ($_POST['user_id'] ?? 0);
        $active = !empty($_POST['active']) ? 1 : 0;
        q("UPDATE users SET is_active=? WHERE user_id=? AND role='officer'", [$active, $id]);
        audit($user['user_id'], $active ? 'ENABLE_OFFICER' : 'DISABLE_OFFICER', 'users', $id);
        flash($active ? 'Officer re-enabled' : 'Officer disabled. They can no longer sign in.');
        redirect('/admin.php?tab=officers');
    }

    if ($action === 'reset_2fa') {
        $id = (int) ($_POST['user_id'] ?? 0);
        q("UPDATE users SET totp_secret=NULL, failed_logins=0, locked_until=NULL, session_version=session_version+1 WHERE user_id=? AND role='officer'", [$id]);
        audit($user['user_id'], 'RESET_2FA', 'users', $id);
        flash('Two-step sign-in reset and account unlocked');
        redirect('/admin.php?tab=officers');
    }

    if ($action === 'refer_court') {
        $fineId = (int) ($_POST['fine_id'] ?? 0);
        $fine = q_one("SELECT fine_status, due_date FROM fines WHERE fine_id=?", [$fineId]);
        if (!$fine || !is_overdue($fine)) flash('Only unpaid fines past their due date can be referred');
        elseif (q("UPDATE fines SET fine_status='COURT' WHERE fine_id=? AND fine_status='UNPAID'", [$fineId])->rowCount()) {
            audit($user['user_id'], 'REFER_TO_COURT', 'fines', $fineId);
            notify_fine($fineId);
            flash("Fine #$fineId referred to court");
        }
        redirect('/admin.php?tab=court');
    }
}

$contests = q_all("SELECT c.reason, c.status, c.decision_note, c.created_at, f.fine_id, f.offence_type, f.fine_amount, v.plate_number,
                          u.full_name AS citizen, o.full_name AS officer
                   FROM contests c JOIN fines f ON c.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                   JOIN users u ON c.citizen_id=u.user_id LEFT JOIN users o ON c.decided_by=o.user_id
                   ORDER BY CASE WHEN c.status='PENDING' THEN 0 ELSE 1 END, c.contest_id DESC LIMIT 50");
$officers = q_all("SELECT u.user_id, u.full_name, u.phone, u.officer_badge, u.is_active,
                          (SELECT COUNT(*) FROM fines f WHERE f.officer_id=u.user_id) AS issued
                   FROM users u WHERE u.role='officer' ORDER BY u.full_name");
$cases = q_all("SELECT f.fine_id, f.offence_type, f.location, f.fine_amount, f.created_at, v.plate_number, u.full_name, u.phone
                FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id LEFT JOIN users u ON v.owner_id=u.user_id
                WHERE f.fine_status='COURT' ORDER BY f.created_at DESC");
$overdue = q_all("SELECT f.fine_id, f.offence_type, f.fine_amount, f.due_date, v.plate_number FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                  WHERE f.fine_status='UNPAID' AND f.due_date < NOW() ORDER BY f.due_date");

$rev = q_one("SELECT COALESCE(SUM(amount_paid),0) AS total, COUNT(*) AS count FROM payments WHERE payment_status='PAID'");
$hot = q_all("SELECT location, COUNT(*) AS count, SUM(fine_amount) AS total FROM fines WHERE fine_status NOT IN ('REVIEW','CANCELLED') GROUP BY location ORDER BY count DESC LIMIT 10");
$repeat = q_all("SELECT v.plate_number, COUNT(*) AS count, SUM(f.fine_amount) AS total FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_status NOT IN ('REVIEW','CANCELLED') GROUP BY v.plate_number HAVING COUNT(*)>=3 ORDER BY count DESC LIMIT 10");
$byOffence = q_all("SELECT offence_type, offence_code, COUNT(*) AS count, SUM(fine_amount) AS total FROM fines WHERE fine_status NOT IN ('REVIEW','CANCELLED') GROUP BY offence_type, offence_code ORDER BY count DESC");
$overdueN = (int) q_one("SELECT COUNT(*) AS c FROM fines WHERE fine_status='UNPAID' AND due_date < NOW()")['c'];
$reviewN = (int) q_one("SELECT COUNT(*) AS c FROM fines WHERE fine_status='REVIEW'")['c'];
$contestN = (int) q_one("SELECT COUNT(*) AS c FROM contests WHERE status='PENDING'")['c'];
$sms = q_all('SELECT s.created_at, s.to_phone, s.message, s.status FROM sms_log s ORDER BY s.sms_id DESC LIMIT 15');
$court = (int) q_one("SELECT COUNT(*) AS c FROM fines WHERE fine_status='COURT'")['c'];

function bars(array $rows, string $label): void {
    if (!$rows) { echo '<p class="empty">No data yet</p>'; return; }
    $max = max(1, ...array_map(fn($r) => (int) $r['count'], $rows));
    foreach ($rows as $r) {
        $pct = ((int) $r['count'] / $max) * 100;
        echo '<div class="row" style="display:block"><div style="display:flex;justify-content:space-between;gap:10px"><b>' . e($r[$label])
           . '</b><span class="meta">' . (int) $r['count'] . ' fines · GH¢' . number_format((float) $r['total'], 0, '.', '') . '</span></div>'
           . '<div class="bar"><i style="width:' . round($pct, 2) . '%"></i></div></div>';
    }
}

render_header('Overview · GhanaFinePay', $user);
?>
<div class="wrap">
  <h1 class="title">Overview</h1>
  <p class="lead">Revenue, contests, officers and court cases.</p>
  <nav class="btn-row" aria-label="Admin sections" style="margin-bottom:18px;flex-wrap:wrap">
    <?php foreach ($tabs as $k => $label): ?><a class="btn<?= $tab === $k ? ' btn-primary' : '' ?>" href="<?= e(u('/admin.php?tab=' . $k)) ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($label) ?><?= $k === 'contests' ? " ($contestN)" : ($k === 'court' ? " ($court)" : '') ?></a><?php endforeach; ?>
  </nav>
  <?php if ($tab === 'overview'): ?>
  <div class="stats">
    <div class="glass stat hl"><span>REVENUE COLLECTED</span><b><?= e(money($rev['total'])) ?></b></div>
    <div class="glass stat"><span>VERIFIED PAYMENTS</span><b><?= (int) $rev['count'] ?></b></div>
    <div class="glass stat"><span>COURT CASES</span><b><?= $court ?></b></div>
    <div class="glass stat"><span>OVERDUE FINES</span><b><?= $overdueN ?></b></div>
  </div>
  <?php endif; ?>
  <?php if ($err): ?><div class="alert" role="alert"><?= e($err) ?></div><?php endif; ?>

  <?php if ($tab === 'contests'): ?>
  <div class="glass pad" id="contests" style="margin-bottom:16px">
    <p class="sec">Contests</p>
    <?php if (!$contests): ?><p class="empty">No contests yet.</p><?php else: ?>
    <div class="tablewrap"><table><thead><tr><th>Fine #</th><th>Plate</th><th>Citizen</th><th>Offence</th><th>GH¢</th><th>Reason</th><th>Outcome</th><th>Decided by</th></tr></thead><tbody>
      <?php foreach ($contests as $c): ?>
        <tr><td><?= (int) $c['fine_id'] ?></td><td><?= e($c['plate_number']) ?></td><td><?= e($c['citizen']) ?></td><td><?= e($c['offence_type']) ?></td><td><?= e((string) (float) $c['fine_amount']) ?></td>
          <td><?= e($c['reason']) ?><?php if ($c['decision_note']): ?><div class="meta">Officer note: <?= e($c['decision_note']) ?></div><?php endif; ?></td>
          <td><?= e(['PENDING' => 'Waiting', 'UPHELD' => 'Fine upheld', 'DISMISSED' => 'Fine cancelled'][$c['status']]) ?></td><td><?= e($c['officer'] ?? '-') ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </div>

  <?php endif; ?>
  <?php if ($tab === 'officers'): ?>
  <div class="cols" id="officers">
    <form class="glass pad" method="post" action="<?= e(u('/admin.php?tab=officers')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_officer">
      <p class="sec">Add officer</p>
      <label class="field"><span>Full name</span><input class="input" name="full_name" required value="<?= e($form['full_name']) ?>"></label>
      <div class="grid2">
        <label class="field"><span>Phone</span><input class="input" name="phone" required inputmode="numeric" placeholder="024XXXXXXX" value="<?= e($form['phone']) ?>"></label>
        <label class="field"><span>Badge number</span><input class="input" name="officer_badge" required placeholder="PILOT004" value="<?= e($form['officer_badge']) ?>"></label>
      </div>
      <label class="field"><span>Ghana Card</span><input class="input" name="ghana_card" required placeholder="GHA-123456789" value="<?= e($form['ghana_card']) ?>"></label>
      <label class="field"><span>Temporary password</span><input class="input" name="password" type="password" required minlength="8" autocomplete="new-password"></label>
      <button class="btn btn-primary btn-block">Add officer</button>
    </form>
    <div class="glass pad">
      <p class="sec">Officers</p>
      <?php if (!$officers): ?><p class="empty">No officers yet.</p><?php endif; ?>
      <?php foreach ($officers as $o): ?>
        <div class="row">
          <div><b><?= e($o['full_name']) ?></b><?= $o['is_active'] ? '' : ' <span class="badge CANCELLED">DISABLED</span>' ?>
            <div class="meta"><?= e($o['officer_badge'] ?? '-') ?> · <?= e($o['phone']) ?> · <?= (int) $o['issued'] ?> fines issued</div></div>
          <form method="post" action="<?= e(u('/admin.php?tab=officers')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_officer"><input type="hidden" name="user_id" value="<?= (int) $o['user_id'] ?>"><input type="hidden" name="active" value="<?= $o['is_active'] ? 0 : 1 ?>"><button class="btn"><?= $o['is_active'] ? 'Disable' : 'Enable' ?></button></form>
          <form method="post" action="<?= e(u('/admin.php?tab=officers')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="user_id" value="<?= (int) $o['user_id'] ?>"><button class="btn" title="For a lost phone or a locked account">Reset sign-in</button></form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php endif; ?>
  <?php if ($tab === 'court'): ?>
  <div class="glass pad" id="court" style="margin-bottom:16px">
    <p class="sec">Court cases</p>
    <?php if (!$cases): ?><p class="empty">No court cases.</p><?php else: ?>
    <div class="tablewrap"><table><thead><tr><th>Fine #</th><th>Plate</th><th>Owner</th><th>Offence</th><th>Location</th><th>GH¢</th><th>Date of offence</th></tr></thead><tbody>
      <?php foreach ($cases as $c): ?>
        <tr><td><?= (int) $c['fine_id'] ?></td><td><?= e($c['plate_number']) ?></td><td><?= $c['full_name'] ? e($c['full_name']) . '<div class="meta">' . e($c['phone']) . '</div>' : 'Not registered' ?></td><td><?= e($c['offence_type']) ?></td><td><?= e($c['location']) ?></td><td><?= e((string) (float) $c['fine_amount']) ?></td><td><?= e(fmt_date($c['created_at'])) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <?php if ($overdue): ?><p class="sec" style="margin-top:16px">Overdue: ready to refer</p>
      <?php foreach ($overdue as $o): ?>
        <div class="row"><div><b><?= e($o['plate_number']) ?> · <?= e(money($o['fine_amount'])) ?></b><div class="meta"><?= e($o['offence_type']) ?> · was due <?= e(fmt_date($o['due_date'])) ?></div></div>
          <form method="post" action="<?= e(u('/admin.php?tab=court')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="refer_court"><input type="hidden" name="fine_id" value="<?= (int) $o['fine_id'] ?>"><button class="btn">Refer to court</button></form></div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <?php endif; ?>
  <?php if ($tab === 'overview'): ?>
  <div class="cols">
    <div class="glass pad"><p class="sec">Hotspots</p><?php bars($hot, 'location'); ?></div>
    <div class="glass pad"><p class="sec">Repeat offenders (3+)</p><?php bars($repeat, 'plate_number'); ?></div>
  </div>
  <div class="glass pad" style="margin-bottom:16px"><p class="sec">Fines by offence</p><?php bars($byOffence, 'offence_type'); ?></div>
  <div class="cols">
    <div class="glass pad"><p class="sec">Operations queue</p>
      <div class="row"><span>Camera detections awaiting review</span><b><?= $reviewN ?></b></div>
      <div class="row"><span>Contests awaiting a decision</span><b><?= $contestN ?></b></div>
      <div class="row"><span>Unpaid fines past <?= FINE_DAYS ?> days</span><b><?= $overdueN ?></b></div>
      <p class="meta" style="margin-top:10px">Camera detections and contests are decided on the Officer desk.</p></div>
    <div class="glass pad"><p class="sec">SMS outbox (latest)</p>
      <?php if (!$sms): ?><p class="empty">No messages yet.</p><?php endif; ?>
      <?php foreach ($sms as $m): ?><div class="row" style="display:block"><div style="display:flex;justify-content:space-between;gap:8px"><b><?= e($m['to_phone']) ?></b><span class="meta"><?= e($m['status']) ?> · <?= e(date('j M H:i', strtotime($m['created_at']))) ?></span></div><div class="meta"><?= e($m['message']) ?></div></div><?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php render_footer(); ?>
