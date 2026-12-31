<?php
// Simulated feature phone for the USSD menu. A real short code needs an agreement with the networks; the gateway would call /api/ussd.
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/ussd.php';
if (env('APP_ENV') === 'production') { http_response_code(404); exit('Not found'); }

$phone = '0241234567'; $text = ''; $screen = null; $open = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone = normalize_phone((string) ($_POST['phone'] ?? ''));
    $answer = str_replace('*', '', trim((string) ($_POST['answer'] ?? '')));
    $text = (string) ($_POST['text'] ?? '');
    if (isset($_POST['answer'])) $text = $text === '' ? $answer : "$text*$answer";
    if (!preg_match(MOMO_PHONE, $phone)) $screen = 'Use a Ghana number, e.g. 0241234567';
    elseif (!allow_hit('ussd', $phone, 40, 900)) $screen = 'Too many tries. Wait 15 minutes.';
    else { $reply = ussd_reply($text, $phone); $open = str_starts_with($reply, 'CON '); $screen = substr($reply, 4); }
}
render_header('USSD demo · GhanaFinePay', current_user());
?>
<div class="wrap" style="max-width:420px">
  <h1 class="title">USSD demo</h1>
  <p class="lead">Simulated feature phone. *713*45# is an example code, not a live one.</p>
  <div class="glass pad">
    <?php if ($screen !== null): ?><div class="ussd" role="status" id="ussd-screen"><?= e($screen) ?></div><?php endif; ?>
    <form method="post" action="<?= e(u('/ussd.php')) ?>"><?= csrf_field() ?>
      <?php if ($open): ?>
        <input type="hidden" name="phone" value="<?= e($phone) ?>"><input type="hidden" name="text" value="<?= e($text) ?>">
        <label class="field"><span>Reply</span><input class="input" name="answer" required autofocus autocomplete="off" maxlength="40"></label>
        <button class="btn btn-primary btn-block">Send</button>
      <?php else: ?>
        <label class="field"><span>Phone number</span><input class="input" name="phone" required inputmode="numeric" value="<?= e($phone) ?>"></label>
        <button class="btn btn-primary btn-block">Dial *713*45#</button>
      <?php endif; ?>
    </form>
  </div>
  <p style="margin-top:14px"><a class="link" href="<?= e(u($open ? '/ussd.php' : '/login.php')) ?>"><?= $open ? 'Hang up' : 'Back to sign in' ?></a></p>
</div>
<?php render_footer(); ?>
