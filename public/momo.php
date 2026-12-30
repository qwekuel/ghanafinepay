<?php
// Manual MoMo flow (fallback): records a PENDING payment that an officer verifies.
require_once __DIR__ . '/../lib/app.php';
$user = require_login('citizen');

$fineId = (int) ($_GET['fine_id'] ?? $_POST['fine_id'] ?? 0);
$fine = q_one('SELECT f.fine_id, f.fine_amount, f.fine_status, f.offence_type, v.owner_id
               FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_id=?', [$fineId]);
if (!$fine || (int) $fine['owner_id'] !== $user['user_id']) { flash('Fine not found'); redirect('/citizen.php'); }
if ($fine['fine_status'] !== 'UNPAID') { flash("Fine is already {$fine['fine_status']}"); redirect('/citizen.php'); }

$error = '';
$phone = ''; $network = 'MTN';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone = trim((string) ($_POST['momo_phone'] ?? ''));
    $network = strtoupper((string) ($_POST['momo_network'] ?? 'MTN'));
    if (!in_array($network, ['MTN', 'TELECEL', 'AIRTELTIGO'], true)) $error = 'Network must be MTN, TELECEL or AIRTELTIGO';
    elseif (!preg_match('/^0(20|50|24|54|27|57|26|56|23|53|28|55|59)\d{7}$/', $phone)) $error = 'MoMo phone must be 10 digits e.g. 0241234567';
    else {
        $txn = 'MOMO' . (int) (microtime(true) * 1000) . random_int(0, 999);
        $receipt = 'RCP' . (int) (microtime(true) * 1000);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Re-check under lock so two clicks cannot create two pending payments
            $cur = q_one('SELECT fine_status FROM fines WHERE fine_id=? FOR UPDATE', [$fineId]);
            if ($cur['fine_status'] !== 'UNPAID') { $pdo->rollBack(); flash("Fine is already {$cur['fine_status']}"); redirect('/citizen.php'); }
            q("INSERT INTO payments (fine_id, momo_txn_ref, momo_phone, amount_paid, payment_status, momo_network, receipt_number) VALUES (?,?,?,?,'PENDING',?,?)",
                [$fineId, $txn, $phone, $fine['fine_amount'], $network, $receipt]);
            q("UPDATE fines SET fine_status='PENDING' WHERE fine_id=? AND fine_status='UNPAID'", [$fineId]);
            $pdo->commit();
            // TODO: call the real MTN MoMo Collection API here and confirm via callback/webhook
            flash("Payment sent ($txn). Waiting for officer verification.");
            redirect('/citizen.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage());
            $error = 'Payment initiation failed';
        }
    }
}

render_header('Manual MoMo · GhanaFinePay', $user);
?>
<div class="wrap">
  <form class="modal" method="post" action="<?= u('/momo.php') ?>" style="margin:40px auto">
    <?= csrf_field() ?><input type="hidden" name="fine_id" value="<?= $fineId ?>">
    <h2>Pay <?= e(money($fine['fine_amount'])) ?></h2>
    <p class="sub"><?= e($fine['offence_type']) ?></p>
    <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <label class="field"><span>MoMo number</span><input class="input" name="momo_phone" required autofocus inputmode="numeric" value="<?= e($phone) ?>" placeholder="024XXXXXXX"></label>
    <label class="field"><span>Network</span>
      <select class="input" name="momo_network">
        <?php foreach (['MTN', 'TELECEL', 'AIRTELTIGO'] as $n): ?><option <?= $network === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?>
      </select></label>
    <div class="grid2"><a class="btn" href="<?= u('/citizen.php') ?>">Cancel</a><button class="btn btn-primary">Approve</button></div>
  </form>
</div>
<?php render_footer(); ?>
