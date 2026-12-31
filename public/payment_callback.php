<?php
// Paystack sends the citizen back here with ?reference=PSK... after paying.
// We confirm it with Paystack, then show the result. If still processing, the page re-checks every 4s (up to 12 times).
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/paystack.php';
$user = require_login('citizen');

$reference = (string) ($_GET['reference'] ?? $_GET['trxref'] ?? '');
$tries = max(0, (int) ($_GET['tries'] ?? 0));
$status = 'checking'; $error = '';

if (!preg_match('/^PSK\d+$/', $reference)) {
    $status = 'error'; $error = 'No payment reference found.';
} else {
    $own = q_one("SELECT p.payer_id FROM payments p JOIN fines f ON p.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                  WHERE p.momo_txn_ref=? AND p.momo_txn_ref LIKE 'PSK%'", [$reference]);
    if (!$own) { $status = 'error'; $error = 'Payment not found'; }
    elseif ((int) $own['payer_id'] !== $user['user_id']) { $status = 'error'; $error = 'Not your payment'; }
    else {
        try {
            $r = paystack_settle($reference);
            if (isset($r['code'])) { $status = 'error'; $error = $r['error']; }
            elseif (in_array($r['status'], ['success', 'failed', 'abandoned', 'review'], true)) $status = $r['status'];
            else $status = ($tries + 1 < 12) ? 'checking' : 'pending'; // still processing, e.g. MoMo prompt not yet approved
        } catch (Throwable $ex) {
            error_log($ex->getMessage());
            $status = 'error'; $error = 'Could not verify the payment.';
        }
    }
}

$text = [
    'checking' => ['Confirming your payment…', 'Please wait while we check with Paystack. Approve the prompt on your phone if you see one.'],
    'review' => ['Payment received, needs review', 'Your fine could not be marked PAID because it was already settled or its status changed. The payment is on the refund list. Keep your reference and contact support.'],
    'success' => ['Payment received', 'Your fine is now marked PAID. You can view the receipt on your dashboard.'],
    'failed' => ['Payment failed', 'You have not been charged for this fine. Please try again.'],
    'abandoned' => ['Payment not completed', 'The payment was cancelled or not finished. Your fine is still unpaid.'],
    'pending' => ['Still waiting', 'We have not received confirmation yet. Check your dashboard in a minute. If you were charged it will update automatically.'],
    'error' => ['Something went wrong', $error],
][$status];

render_header('Payment · GhanaFinePay', $user);
if ($status === 'checking') {
    $next = u('/payment_callback.php') . '?' . http_build_query(['reference' => $reference, 'tries' => $tries + 1]);
    echo '<script nonce="' . csp_nonce() . '">setTimeout(function(){location.href=' . json_encode($next) . ';},4000);</script>';
}
?>
<div class="wrap">
  <div class="glass pad" style="max-width:520px;margin:40px auto;text-align:center">
    <h1 class="title" style="font-size:26px"><?= e($text[0]) ?></h1>
    <p class="lead"><?= e($text[1]) ?></p>
    <?php if ($status !== 'checking'): ?><a class="btn btn-primary" href="<?= u('/citizen.php') ?>">Back to my fines</a><?php endif; ?>
  </div>
</div>
<?php render_footer(); ?>
