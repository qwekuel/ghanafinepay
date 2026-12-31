<?php if (show_codes() && !empty($_SESSION['pilot_code'])): ?>
  <div class="glass pad" style="margin-bottom:14px">Pilot only (stands in for the SMS): your code is <code id="pilot-code"><?= e($_SESSION['pilot_code']) ?></code></div>
<?php endif; ?>
