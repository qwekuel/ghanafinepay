<?php
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';
$user = require_login('citizen');

// "Pay with Paystack": create a PENDING payment, then send the citizen to Paystack's page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'paystack') {
    csrf_check();
    $fineId = (int) ($_POST['fine_id'] ?? 0);
    try {
        $fine = q_one('SELECT f.fine_amount, f.fine_status, f.offence_type, COALESCE(f.liable_id, v.owner_id) AS owner_id, v.plate_number
                       FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_id=?', [$fineId]);
        if (!$fine) { flash('Fine not found'); redirect('/citizen.php'); }
        if ((int) $fine['owner_id'] !== $user['user_id']) { flash('This fine is not on your vehicle'); redirect('/citizen.php'); }
        if ($fine['fine_status'] !== 'UNPAID') { flash("Fine is already {$fine['fine_status']}"); redirect('/citizen.php'); }

        $u = q_one('SELECT phone, email FROM users WHERE user_id=?', [$user['user_id']]);
        $email = $u['email'] ?: $u['phone'] . '@ghanafinepay.app'; // Paystack needs an email
        $reference = 'PSK' . (int) (microtime(true) * 1000) . random_int(0, 999);
        $base = app_url();
        $callback = env('PAYSTACK_CALLBACK_URL', "$base/payment_callback.php");

        // The fine stays UNPAID until Paystack confirms, so an abandoned checkout can simply be retried.
        q("INSERT INTO payments (fine_id, momo_txn_ref, momo_phone, amount_paid, payment_status, payer_id) VALUES (?,?,?,?,'PENDING',?)",
            [$fineId, $reference, $u['phone'], $fine['fine_amount'], $user['user_id']]);
        $paymentId = (int) db()->lastInsertId();
        try {
            $data = paystack_initialize($email, $fine['fine_amount'], $reference, $callback,
                ['fine_id' => $fineId, 'plate' => $fine['plate_number'], 'offence' => $fine['offence_type']]);
            redirect($data['authorization_url']);
        } catch (RuntimeException $ex) {
            q("UPDATE payments SET payment_status='FAILED' WHERE payment_id=?", [$paymentId]);
            error_log('Paystack initialize failed: ' . $ex->getMessage());
            flash('Could not start the Paystack payment. Try again.');
            redirect('/citizen.php');
        }
    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        flash('Payment initiation failed');
        redirect('/citizen.php');
    }
}

$fines = q_all('SELECT f.*, v.plate_number,
                  (SELECT payment_id FROM payments p WHERE p.fine_id=f.fine_id AND p.payment_status=\'PAID\' AND p.refund_status=\'NONE\' ORDER BY payment_id DESC LIMIT 1) AS payment_id,
                  (SELECT COUNT(*) FROM contests c WHERE c.fine_id=f.fine_id) AS contested
                FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                WHERE COALESCE(f.liable_id, v.owner_id)=? AND f.fine_status <> "REVIEW" ORDER BY f.created_at DESC', [$user['user_id']]);

$now = db_now();
$plates = array_column(q_all('SELECT plate_number FROM vehicles WHERE owner_id=?', [$user['user_id']]), 'plate_number');
$waiting = array_column(q_all("SELECT v.plate_number FROM ownership_claims c JOIN vehicles v ON c.vehicle_id=v.vehicle_id WHERE c.user_id=? AND c.status='PENDING'", [$user['user_id']]), 'plate_number');
$owed = 0.0; $counts = ['UNPAID' => 0, 'PENDING' => 0, 'PAID' => 0, 'COURT' => 0, 'CONTESTED' => 0, 'CANCELLED' => 0];
foreach ($fines as $f) {
    if ($f['fine_status'] === 'UNPAID') $owed += (float) $f['fine_amount'];
    $counts[$f['fine_status']]++;
}

render_header('My fines · GhanaFinePay', $user);
$first = explode(' ', trim($user['full_name']))[0];
?>
<div class="wrap">
  <h1 class="title">Hello, <?= e($first) ?></h1>
  <p class="lead"><?= $plates ? 'Vehicle ' . e(implode(', ', $plates)) : 'Your fines and payments' ?></p>
  <?php if ($waiting): ?><div class="glass pad" style="margin-bottom:14px">Waiting for an officer to approve: <b><?= e(implode(', ', $waiting)) ?></b>. Fines appear here after approval.</div><?php endif; ?>
  <div class="stats">
    <div class="glass stat hl"><span>AMOUNT DUE</span><b><?= e(money($owed)) ?></b></div>
    <div class="glass stat"><span>UNPAID</span><b><?= $counts['UNPAID'] ?></b></div>
    <div class="glass stat"><span>PENDING</span><b><?= $counts['PENDING'] ?></b></div>
    <div class="glass stat"><span>PAID</span><b><?= $counts['PAID'] ?></b></div>
  </div>
  <p class="sec">Your fines</p>
  <?php if (!$fines): ?><div class="glass empty">No fines on your vehicle. Drive safe.</div><?php endif; ?>
  <div class="fines">
    <?php foreach ($fines as $f): ?>
      <?php $od = is_overdue($f, $now); $dl = $f['fine_status'] === 'UNPAID' ? days_left($f['due_date'], $now) : null; ?>
      <div class="glass fine <?= $od ? 'OVERDUE' : e($f['fine_status']) ?>">
        <?= $od ? '<span class="badge OVERDUE">OVERDUE</span>' : badge($f['fine_status']) ?>
        <h3><?= e($f['offence_type']) ?></h3>
        <div class="amt"><?= e(money($f['fine_amount'])) ?></div>
        <div class="meta">Ticket <b><?= e($f['ticket_number']) ?></b> · <?= e($f['plate_number']) ?></div>
        <div class="meta"><?= e($f['location']) ?> · offence #<?= (int) $f['offence_count_24months'] ?> · <?= e(fmt_date($f['created_at'])) ?></div>
        <?php if ($f['fine_status'] === 'UNPAID'): ?><div class="meta"><?= $od ? 'Was due ' . e(fmt_date($f['due_date'])) . '. Pay now to avoid court referral.' : 'Pay or contest by ' . e(fmt_date($f['due_date'])) . ' (' . (int) $dl . ' day' . ($dl == 1 ? '' : 's') . ' left)' ?></div><?php endif; ?>
        <div class="btn-row" style="margin-top:12px">
          <?php if ($f['fine_status'] === 'UNPAID'): ?>
            <form method="post" action="<?= u('/citizen.php') ?>" style="display:inline"><?= csrf_field() ?>
              <input type="hidden" name="action" value="paystack"><input type="hidden" name="fine_id" value="<?= (int) $f['fine_id'] ?>">
              <button class="btn btn-primary">Pay with Paystack</button></form>
            <a class="btn" href="<?= u('/momo.php?fine_id=') ?><?= (int) $f['fine_id'] ?>">Manual MoMo</a>
            <?php if (!$od && !$f['contested']): ?><a class="btn" href="<?= u('/contest.php?fine_id=') ?><?= (int) $f['fine_id'] ?>">Contest</a><?php endif; ?>
          <?php elseif ($f['fine_status'] === 'CONTESTED'): ?>
            <span class="meta">Contest under review by an officer</span>
          <?php elseif ($f['fine_status'] === 'CANCELLED'): ?>
            <span class="meta">Cancelled. Nothing to pay</span>
          <?php elseif ($f['fine_status'] === 'PENDING'): ?>
            <span class="meta">Awaiting officer verification</span>
          <?php elseif ($f['fine_status'] === 'PAID' && $f['payment_id']): ?>
            <a class="btn" href="<?= u('/receipt.php?id=') ?><?= (int) $f['payment_id'] ?>">View receipt</a>
          <?php elseif ($f['fine_status'] === 'COURT'): ?>
            <span class="meta">Referred to court</span>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php render_footer(); ?>
