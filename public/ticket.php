<?php
// Check and pay a fine without an account. Ticket number and plate must both match, and no owner details are shown.
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';

$fine = null; $error = null;
$t = ['ticket' => '', 'plate' => ''];
$in = ['momo_phone' => '', 'momo_network' => 'MTN', 'provider_ref' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($t as $k => $_) $t[$k] = trim((string) ($_POST[$k] ?? ''));
    if (!allow_hit('ticket', $_SERVER['REMOTE_ADDR'] ?? '', 20, 900)) $error = 'Too many tries. Wait 15 minutes.';
    elseif (!$fine = find_ticket($t['ticket'], $t['plate'])) $error = 'No fine matches that ticket number and plate.';
    elseif (($_POST['action'] ?? '') === 'pay') {
        foreach ($in as $k => $_) $in[$k] = trim((string) ($_POST[$k] ?? ''));
        $error = submit_momo((int) $fine['fine_id'], $in['momo_phone'], $in['momo_network'], $in['provider_ref'], null, 'GUEST');
        if ($error === null) flash('Payment reported. An officer will match it with the provider statement.');
        $fine = find_ticket($t['ticket'], $t['plate']);
    }
}
render_header('Check a ticket · GhanaFinePay', current_user());
?>
<div class="wrap" style="max-width:520px">
  <h1 class="title">Check a ticket</h1>
  <p class="lead">Enter the ticket number from your SMS and the vehicle's plate.</p>
  <form class="glass pad" method="post" action="<?= e(u('/ticket.php')) ?>" style="margin-bottom:16px">
    <?= csrf_field() ?>
    <?php if ($error && !$fine): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <label class="field"><span>Ticket number</span><input class="input" name="ticket" required inputmode="numeric" maxlength="14" value="<?= e($t['ticket']) ?>" placeholder="10 digits"></label>
    <label class="field"><span>Plate</span><input class="input" name="plate" required value="<?= e($t['plate']) ?>" placeholder="GT-1234-22" style="text-transform:uppercase"></label>
    <button class="btn btn-primary btn-block">Check</button>
  </form>
  <?php if ($fine): ?>
    <div class="glass pad fine <?= e($fine['fine_status']) ?>">
      <?= badge($fine['fine_status']) ?>
      <h3><?= e($fine['offence_type']) ?></h3>
      <div class="amt"><?= e(money($fine['fine_amount'])) ?></div>
      <div class="meta"><?= e($fine['plate_number']) ?> · <?= e($fine['location']) ?><?= $fine['fine_status'] === 'UNPAID' ? ' · due ' . e(fmt_date($fine['due_date'])) : '' ?></div>
      <?php if ($fine['fine_status'] === 'UNPAID'): ?>
        <form method="post" action="<?= e(u('/ticket.php')) ?>" style="margin-top:18px"><?= csrf_field() ?>
          <input type="hidden" name="action" value="pay"><input type="hidden" name="ticket" value="<?= e($t['ticket']) ?>"><input type="hidden" name="plate" value="<?= e($t['plate']) ?>">
          <?php $amount = $fine['fine_amount']; require __DIR__ . '/../includes/momo_fields.php'; ?>
          <button class="btn btn-primary btn-block">I have paid</button></form>
      <?php elseif ($fine['fine_status'] === 'PENDING'): ?><p class="meta" style="margin-top:12px">A payment was reported and is waiting for an officer.</p><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if (!current_user()): ?><p><a class="link" href="<?= e(u('/login.php')) ?>">Back to sign in</a></p><?php endif; ?>
</div>
<?php render_footer(); ?>
