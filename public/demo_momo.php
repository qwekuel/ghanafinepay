<?php
// DEMO ONLY: a pretend Mobile Money phone. "Sending" adds a line to the provider statement and shows the transaction ID.
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';
if (!demo_mode()) { http_response_code(404); exit('Not found'); }

$sent = null; $error = '';
$f = ['phone' => '0241234567', 'network' => 'MTN', 'amount' => is_string($_GET['amount'] ?? null) ? $_GET['amount'] : ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($f as $k => $_) $f[$k] = trim((string) ($_POST[$k] ?? ''));
    if (!allow_hit('demo_momo', $_SERVER['REMOTE_ADDR'] ?? '', 60, 900)) $error = 'Too many tries. Wait 15 minutes.';
    elseif (!preg_match(MOMO_PHONE, normalize_phone($f['phone'])) || !in_array($f['network'], MOMO_NETWORKS, true)) $error = 'Use a Ghana number, e.g. 0241234567';
    elseif (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $f['amount']) || (float) $f['amount'] <= 0) $error = 'Enter an amount';
    else {
        $sent = (string) random_int(7000000000, 7999999999);
        add_statement_line(['ref' => $sent, 'network' => $f['network'], 'phone' => normalize_phone($f['phone']), 'amount' => $f['amount'], 'time' => db_now()], 'SIMULATOR');
    }
}
render_header('Simulated MoMo phone', current_user());
?>
<div class="wrap"><form class="modal" method="post" action="<?= e(u('/demo_momo.php')) ?>" style="margin:40px auto">
  <?= csrf_field() ?>
  <p class="meta" style="margin-bottom:8px">SIMULATED PHONE · no money moves</p>
  <h2>Send Mobile Money</h2>
  <p class="sub">To: GhanaFinePay (test merchant)</p>
  <?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?php if ($sent): ?><div class="ussd" role="status">Payment of GHS <?= e(number_format((float) $f['amount'], 2)) ?> to GhanaFinePay successful.
Transaction ID: <b id="momo-ref"><?= e($sent) ?></b></div><p class="meta" style="margin-bottom:14px">Go back to the payment page and enter this ID.</p><?php endif; ?>
  <label class="field"><span>From</span><input class="input" name="phone" required inputmode="numeric" value="<?= e($f['phone']) ?>"></label>
  <div class="grid2"><label class="field"><span>Network</span><select class="input" name="network"><?php foreach (MOMO_NETWORKS as $n): ?><option <?= $f['network'] === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></label>
  <label class="field"><span>Amount (GH¢)</span><input class="input" name="amount" required inputmode="decimal" value="<?= e($f['amount']) ?>"></label></div>
  <button class="btn btn-primary btn-block">Send</button>
</form></div>
<?php render_footer(); ?>
