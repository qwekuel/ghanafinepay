<?php
require_once __DIR__ . '/../lib/app.php';
$user = require_login('citizen');
$fineId = (int) ($_GET['fine_id'] ?? $_POST['fine_id'] ?? 0);
$fine = q_one('SELECT f.fine_id, f.offence_type, f.fine_amount, f.location, f.fine_status, f.due_date, COALESCE(f.liable_id, v.owner_id) AS owner_id, v.plate_number
               FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_id=?', [$fineId]);
if (!$fine || (int) $fine['owner_id'] !== $user['user_id']) { flash('Fine not found'); redirect('/citizen.php'); }
if ($fine['fine_status'] !== 'UNPAID') { flash('Only unpaid fines can be contested'); redirect('/citizen.php'); }
if (q_one('SELECT contest_id FROM contests WHERE fine_id=?', [$fineId])) { flash('This fine has already been contested once'); redirect('/citizen.php'); }
if (is_overdue($fine)) { flash('The ' . FINE_DAYS . '-day window has passed, so this fine can no longer be contested'); redirect('/citizen.php'); }

$err = ''; $reason = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $reason = trim((string) ($_POST['reason'] ?? ''));
    if (mb_strlen($reason) < 10) $err = 'Please explain in at least 10 characters';
    elseif (mb_strlen($reason) > 1000) $err = 'Keep it under 1000 characters';
    else {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $lock = q_one("SELECT fine_id FROM fines WHERE fine_id=? AND fine_status='UNPAID' FOR UPDATE", [$fineId]);
            if (!$lock) { $pdo->rollBack(); flash('This fine can no longer be contested'); redirect('/citizen.php'); }
            q("UPDATE fines SET fine_status='CONTESTED' WHERE fine_id=?", [$fineId]);
            q('INSERT INTO contests (fine_id, citizen_id, reason) VALUES (?,?,?)', [$fineId, $user['user_id'], $reason]);
            audit($user['user_id'], 'CONTEST_FINE', 'fines', $fineId);
            $pdo->commit();
            flash('Contest sent. An officer will review it and you will get an SMS.');
            redirect('/citizen.php');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); $err = 'Could not send the contest';
        }
    }
}
render_header('Contest a fine · GhanaFinePay', $user);
?>
<div class="wrap" style="max-width:640px">
  <h1 class="title">Contest a fine</h1>
  <p class="lead"><?= e($fine['plate_number']) ?> · <?= e($fine['offence_type']) ?> · <?= e(money($fine['fine_amount'])) ?> · <?= e($fine['location']) ?></p>
  <?php if ($err): ?><div class="alert" role="alert"><?= e($err) ?></div><?php endif; ?>
  <form class="glass pad" method="post" action="<?= e(u('/contest.php')) ?>">
    <?= csrf_field() ?><input type="hidden" name="fine_id" value="<?= (int) $fineId ?>">
    <label class="field"><span>Why is this fine wrong?</span><textarea class="input" name="reason" rows="5" required minlength="10" maxlength="1000" placeholder="e.g. my vehicle was sold on 3 March; I have the transfer letter"><?= e($reason) ?></textarea></label>
    <p class="meta" style="margin-bottom:12px">Contest by <?= e(fmt_date($fine['due_date'])) ?>. While it is under review you cannot pay it. If an officer upholds the fine you get <?= FINE_DAYS ?> more days to pay.</p>
    <div class="btn-row"><button class="btn btn-primary">Send contest</button><a class="btn" href="<?= e(u('/citizen.php')) ?>">Back</a></div>
  </form>
</div>
<?php render_footer(); ?>
