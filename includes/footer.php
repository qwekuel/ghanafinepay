<?php if (current_user()): ?>
<footer class="foot"><div class="kente" aria-hidden="true"></div><p>GhanaFinePay · Academic pilot. Not an official government service.</p></footer>
<?php endif; ?>
<?php $msg = flash(); if ($msg): ?>
<div class="toast" role="status" id="toast"><?= e($msg) ?></div>
<script>setTimeout(function(){var t=document.getElementById('toast');if(t)t.remove();},4500);</script>
<?php endif; ?>
<script>
// Service worker (installable PWA). Never caches /api.
if ('serviceWorker' in navigator) window.addEventListener('load', function(){ navigator.serviceWorker.register(<?= json_encode(u('/sw.js')) ?>, {scope: <?= json_encode(u('/')) ?>}).catch(function(){}); });
</script>
</body>
</html>
