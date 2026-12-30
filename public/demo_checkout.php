<?php
// DEMO ONLY: stands in for Paystack's hosted checkout page. Disabled unless DEMO_MODE=1.
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';
if (!demo_mode()) { http_response_code(404); exit('Not found'); }
$user = require_login('citizen');

$ref = (string) ($_GET['reference'] ?? $_POST['reference'] ?? '');
$p = q_one("SELECT p.payment_id, p.momo_phone, p.amount_paid, p.payment_status, f.offence_type, v.plate_number, v.owner_id
            FROM payments p JOIN fines f ON p.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id
            WHERE p.momo_txn_ref=? AND p.momo_txn_ref LIKE 'PSK%'", [$ref]);
if (!$p || (int) $p['owner_id'] !== $user['user_id']) { flash('Payment not found'); redirect('/citizen.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $approve = ($_POST['decision'] ?? '') === 'approve';
    audit($user['user_id'], $approve ? 'DEMO_PSK_APPROVED' : 'DEMO_PSK_DECLINED', 'payments', (int) $p['payment_id']);
    redirect('/payment_callback.php?reference=' . rawurlencode($ref));
}
render_header('Paystack (demo checkout)');
?>
<div class="wrap">
  <form class="modal" method="post" style="margin:40px auto">
    <?= csrf_field() ?><input type="hidden" name="reference" value="<?= e($ref) ?>">
    <p class="meta" style="margin-bottom:8px">DEMO CHECKOUT · this simulates Paystack's page. No money moves.</p>
    <h2>Pay <?= e(money($p['amount_paid'])) ?></h2>
    <p class="sub"><?= e($p['plate_number']) ?> · <?= e($p['offence_type']) ?></p>
    <label class="field"><span>Mobile Money number</span><input class="input" value="<?= e($p['momo_phone']) ?>" readonly></label>
    <p class="meta" style="margin-bottom:14px">Reference <?= e($ref) ?></p>
    <div class="grid2">
      <button class="btn" name="decision" value="decline">Decline</button>
      <button class="btn btn-primary" name="decision" value="approve">Approve on phone</button>
    </div>
  </form>
</div>
<?php render_footer(); ?>
