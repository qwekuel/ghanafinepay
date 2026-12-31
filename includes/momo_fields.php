<?php /** @var array{momo_phone:string,momo_network:string,provider_ref:string} $in */ /** @var ?string $error */ /** @var string $amount */ ?>
<?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
<p class="meta" style="margin-bottom:12px">1. Send <b><?= e(money($amount)) ?></b> by Mobile Money. 2. Enter the transaction ID from the message you receive.
  <?php if (demo_mode()): ?><br><a class="link" href="<?= e(u('/demo_momo.php?amount=' . rawurlencode($amount))) ?>" target="_blank" rel="noopener">Open the simulated MoMo phone</a> (no money moves)<?php endif; ?></p>
<label class="field"><span>MoMo number you paid from</span><input class="input" name="momo_phone" required inputmode="numeric" value="<?= e($in['momo_phone']) ?>" placeholder="024XXXXXXX"></label>
<label class="field"><span>Network</span>
  <select class="input" name="momo_network">
    <?php foreach (MOMO_NETWORKS as $n): ?><option <?= $in['momo_network'] === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?>
  </select></label>
<label class="field"><span>Transaction ID</span><input class="input" name="provider_ref" required maxlength="24" autocomplete="off" value="<?= e($in['provider_ref']) ?>" placeholder="e.g. 7712345678"></label>
