<?php
require_once __DIR__ . '/../lib/app.php';
$user = require_login('citizen', 'officer', 'admin');

$r = q_one("SELECT p.receipt_number, p.amount_paid, p.momo_txn_ref, p.provider_ref, p.payer_id, p.payment_status, p.refund_status, p.verified_at AS paid_at, f.ticket_number, f.offence_type, f.location,
                   v.plate_number,
                   CASE WHEN p.momo_txn_ref LIKE 'PSK%' THEN 'Paystack (automatic)' ELSE u.full_name END AS verified_by_name
            FROM payments p JOIN fines f ON p.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id
            LEFT JOIN users u ON p.verified_by=u.user_id WHERE p.payment_id=? AND p.payment_status='PAID'", [(int) ($_GET['id'] ?? 0)]);
if (!$r) { http_response_code(404); flash('Receipt not found'); redirect(dashboard_for($user['role'])); }
if ($user['role'] === 'citizen' && (int) $r['payer_id'] !== $user['user_id']) { http_response_code(403); flash('Not your receipt'); redirect('/citizen.php'); }

render_header('Receipt · GhanaFinePay', $user);
?>
<div class="wrap">
  <div class="modal receipt" style="margin:40px auto">
    <h2>Receipt</h2><p class="sub"><?= e($r['receipt_number']) ?></p>
    <dl>
      <dt>Ticket</dt><dd><?= e($r['ticket_number']) ?></dd>
      <dt>Plate</dt><dd><?= e($r['plate_number']) ?></dd>
      <dt>Offence</dt><dd><?= e($r['offence_type']) ?></dd>
      <dt>Amount</dt><dd><?= e(money($r['amount_paid'])) ?></dd>
      <dt>Payment ref</dt><dd><?= e($r['provider_ref'] ?: $r['momo_txn_ref']) ?></dd>
      <dt>Paid on</dt><dd><?= e(fmt_date($r['paid_at'])) ?></dd>
      <dt>Status</dt><dd><?= e($r['refund_status'] === 'NONE' ? 'PAID' : 'REFUND ' . $r['refund_status']) ?></dd>
      <dt>Verified by</dt><dd><?= e($r['verified_by_name'] ?: '-') ?></dd>
    </dl>
    <button type="button" class="btn btn-primary btn-block no-print" data-print style="margin-top:18px">Print or save as PDF</button>
    <a class="btn btn-block no-print" style="margin-top:10px" href="<?= e(u(dashboard_for($user['role']))) ?>">Close</a>
  </div>
</div>
<?php render_footer(); ?>
