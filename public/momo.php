<?php
// Manual MoMo: the citizen pays on the phone, then reports the transaction ID. It stays PENDING until it matches the statement.
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';
$user = require_login('citizen');

$fineId = (int) ($_GET['fine_id'] ?? $_POST['fine_id'] ?? 0);
$fine = q_one('SELECT f.fine_id, f.ticket_number, f.fine_amount, f.fine_status, f.offence_type, COALESCE(f.liable_id, v.owner_id) AS owner_id
               FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_id=?', [$fineId]);
if (!$fine || (int) $fine['owner_id'] !== $user['user_id']) { flash('Fine not found'); redirect('/citizen.php'); }
if ($fine['fine_status'] !== 'UNPAID') { flash("Fine is already {$fine['fine_status']}"); redirect('/citizen.php'); }

$error = '';
$in = ['momo_phone' => '', 'momo_network' => 'MTN', 'provider_ref' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($in as $k => $_) $in[$k] = trim((string) ($_POST[$k] ?? ''));
    $error = submit_momo($fineId, $in['momo_phone'], $in['momo_network'], $in['provider_ref'], $user['user_id'], 'WEB');
    if ($error === null) { flash('Payment reported. An officer will match it with the provider statement.'); redirect('/citizen.php'); }
}

render_header('Manual MoMo · GhanaFinePay', $user);
?>
<div class="wrap">
  <form class="modal" method="post" action="<?= u('/momo.php') ?>" style="margin:40px auto">
    <?= csrf_field() ?><input type="hidden" name="fine_id" value="<?= $fineId ?>">
    <h2>Pay <?= e(money($fine['fine_amount'])) ?></h2>
    <p class="sub"><?= e($fine['offence_type']) ?> · ticket <?= e($fine['ticket_number']) ?></p>
    <?php $amount = $fine['fine_amount']; require __DIR__ . '/../includes/momo_fields.php'; ?>
    <div class="grid2"><a class="btn" href="<?= u('/citizen.php') ?>">Cancel</a><button class="btn btn-primary">I have paid</button></div>
  </form>
</div>
<?php render_footer(); ?>
