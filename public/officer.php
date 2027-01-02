<?php
require_once __DIR__ . '/../lib/app.php';
$user = require_login('officer');
$formErr = '';
$form = ['plate_number' => '', 'offence_type' => '', 'location' => '', 'fine_amount' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $uid = $user['user_id'];

    // ---- verify a manual MoMo payment
    if ($action === 'verify') {
        $paymentId = (int) ($_POST['payment_id'] ?? 0);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $p = q_one("SELECT p.payment_id, p.fine_id, p.momo_phone, p.momo_network, p.provider_ref, p.amount_paid FROM payments p WHERE p.payment_id=? AND p.payment_status='PENDING' AND p.momo_txn_ref NOT LIKE 'PSK%' FOR UPDATE", [$paymentId]);
            if (!$p) { $pdo->rollBack(); flash('Payment not found or already verified'); redirect('/officer.php'); }
            $fine = q_one('SELECT fine_status FROM fines WHERE fine_id=? FOR UPDATE', [$p['fine_id']]);
            if ($fine['fine_status'] !== 'PENDING') { // already settled or changed: never pay a fine twice
                q("UPDATE payments SET payment_status='FAILED', verified_by=?, verified_at=NOW() WHERE payment_id=?", [$uid, $paymentId]);
                audit($uid, 'CLOSE_STALE_PAYMENT', 'payments', $paymentId);
                $pdo->commit();
                flash("Not verified: the fine is already {$fine['fine_status']}. If money was received, refund it.");
                redirect('/officer.php');
            }
            $match = momo_match($p, true);
            if (!$match['ok']) { $pdo->rollBack(); flash('Not verified. ' . $match['reason'] . '.'); redirect('/officer.php'); }
            q('UPDATE momo_statement SET payment_id=? WHERE statement_id=? AND payment_id IS NULL', [$paymentId, $match['statement_id']]);
            q("UPDATE payments SET payment_status='PAID', verified_by=?, verified_at=NOW(), receipt_number=? WHERE payment_id=?", [$uid, new_receipt(), $paymentId]);
            q("UPDATE fines SET fine_status='PAID' WHERE fine_id=?", [$p['fine_id']]);
            audit($uid, 'VERIFY_PAYMENT', 'payments', $paymentId);
            $pdo->commit();
            send_sms($p['momo_phone'], 'GhanaFinePay: payment of ' . money($p['amount_paid']) . ' received. Your fine is PAID. Thank you.', (int) $p['fine_id']);
            flash('Payment verified. Receipt issued.');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Verify failed');
        }
        redirect('/officer.php');
    }

    // ---- plate ownership requests
    if ($action === 'approve_claim' || $action === 'reject_claim') {
        $claimId = (int) ($_POST['claim_id'] ?? 0);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $c = q_one("SELECT c.user_id, c.vehicle_id, c.vehicle_type, v.plate_number, u.phone FROM ownership_claims c
                        JOIN vehicles v ON c.vehicle_id=v.vehicle_id JOIN users u ON c.user_id=u.user_id
                        WHERE c.claim_id=? AND c.status='PENDING' FOR UPDATE", [$claimId]);
            if (!$c) { $pdo->rollBack(); flash('Request not found or already decided'); redirect('/officer.php'); }
            $approve = $action === 'approve_claim';
            q('UPDATE ownership_claims SET status=?, decided_by=?, decided_at=NOW() WHERE claim_id=?', [$approve ? 'APPROVED' : 'REJECTED', $uid, $claimId]);
            if ($approve) {
                // The previous owner keeps the fines from their time; a plate nobody owned brings its fines along
                q('UPDATE fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id SET f.liable_id=v.owner_id WHERE f.vehicle_id=? AND f.liable_id IS NULL AND v.owner_id IS NOT NULL AND v.owner_id<>?', [$c['vehicle_id'], $c['user_id']]);
                q('UPDATE vehicles SET owner_id=?, vehicle_type=? WHERE vehicle_id=?', [$c['user_id'], $c['vehicle_type'], $c['vehicle_id']]);
                q("UPDATE ownership_claims SET status='REJECTED', decided_by=?, decided_at=NOW() WHERE vehicle_id=? AND status='PENDING'", [$uid, $c['vehicle_id']]);
            }
            audit($uid, $approve ? 'APPROVE_CLAIM' : 'REJECT_CLAIM', 'ownership_claims', $claimId);
            $pdo->commit();
            send_sms($c['phone'], "GhanaFinePay: your request for plate {$c['plate_number']} was " . ($approve ? 'approved. Sign in to see its fines.' : 'not approved.'));
            flash($approve ? 'Plate linked to the account' : 'Request rejected');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Decision failed');
        }
        redirect('/officer.php');
    }

    // ---- reject a manual MoMo payment that never arrived
    if ($action === 'reject_payment') {
        $paymentId = (int) ($_POST['payment_id'] ?? 0);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $p = q_one("SELECT p.fine_id, p.momo_phone FROM payments p WHERE p.payment_id=? AND p.payment_status='PENDING' AND p.momo_txn_ref NOT LIKE 'PSK%' FOR UPDATE", [$paymentId]);
            if (!$p) { $pdo->rollBack(); flash('Payment not found or already handled'); redirect('/officer.php'); }
            q("UPDATE payments SET payment_status='FAILED', verified_by=?, verified_at=NOW() WHERE payment_id=?", [$uid, $paymentId]);
            q("UPDATE fines SET fine_status='UNPAID' WHERE fine_id=? AND fine_status='PENDING'", [$p['fine_id']]);
            audit($uid, 'REJECT_PAYMENT', 'payments', $paymentId);
            $pdo->commit();
            send_sms($p['momo_phone'], 'GhanaFinePay: your Mobile Money payment could not be confirmed. Your fine is still unpaid. Please sign in and try again.', (int) $p['fine_id']);
            flash('Payment rejected. The fine is unpaid again.');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Reject failed');
        }
        redirect('/officer.php');
    }

    // ---- camera detection: approve (starts the 14-day clock and texts the owner) or reject
    if ($action === 'approve_review' || $action === 'reject_review') {
        $fineId = (int) ($_POST['fine_id'] ?? 0);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $f = q_one("SELECT fine_id, vehicle_id FROM fines WHERE fine_id=? AND fine_status='REVIEW' FOR UPDATE", [$fineId]);
            if (!$f) { $pdo->rollBack(); flash('Detection not found or already reviewed'); redirect('/officer.php'); }
            if ($action === 'approve_review') {
                q_one('SELECT vehicle_id FROM vehicles WHERE vehicle_id=? FOR UPDATE', [$f['vehicle_id']]);
                $o = camera_outcome((int) $f['vehicle_id']);
                $new = $o['status'];
                q("UPDATE fines SET fine_status=?, fine_amount=?, offence_code=?, offence_type=?, offence_count_24months=?, ticket_number=?, reviewed_by=?, reviewed_at=NOW(), due_date=DATE_ADD(NOW(), INTERVAL 14 DAY) WHERE fine_id=?",
                    [$new, $o['amount'], $o['code'], $o['type'], $o['count'], new_ticket(), $uid, $fineId]);
                audit($uid, 'APPROVE_CAMERA_FINE', 'fines', $fineId, ['status' => $new]);
            } else {
                q("UPDATE fines SET fine_status='CANCELLED', reviewed_by=?, reviewed_at=NOW() WHERE fine_id=?", [$uid, $fineId]);
                audit($uid, 'REJECT_CAMERA_FINE', 'fines', $fineId);
            }
            $pdo->commit();
            if ($action === 'approve_review') {
                $sent = notify_fine($fineId);
                flash($sent ? "Fine #$fineId approved and the owner was texted" : "Fine #$fineId approved. The plate has no registered owner yet, so no SMS was sent");
            } else flash("Detection #$fineId rejected");
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Review failed');
        }
        redirect('/officer.php');
    }

    // ---- contest decision
    if ($action === 'uphold_contest' || $action === 'dismiss_contest') {
        $contestId = (int) ($_POST['contest_id'] ?? 0);
        $note = trim((string) ($_POST['note'] ?? ''));
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $c = q_one("SELECT contest_id, fine_id, citizen_id FROM contests WHERE contest_id=? AND status='PENDING' FOR UPDATE", [$contestId]);
            if (!$c) { $pdo->rollBack(); flash('Contest not found or already decided'); redirect('/officer.php'); }
            if ($action === 'uphold_contest') {
                // fine stands: back to UNPAID with a fresh 14 days to pay
                q("UPDATE contests SET status='UPHELD', decided_by=?, decision_note=?, decided_at=NOW() WHERE contest_id=?", [$uid, $note ?: null, $contestId]);
                q("UPDATE fines SET fine_status='UNPAID', due_date=DATE_ADD(NOW(), INTERVAL 14 DAY) WHERE fine_id=?", [$c['fine_id']]);
                audit($uid, 'UPHOLD_CONTEST', 'contests', $contestId);
                $msg = 'GhanaFinePay: your contest was reviewed and the fine stands. You have ' . FINE_DAYS . ' days to pay.' . ($note ? " Officer note: $note" : '');
            } else {
                q("UPDATE contests SET status='DISMISSED', decided_by=?, decision_note=?, decided_at=NOW() WHERE contest_id=?", [$uid, $note ?: null, $contestId]);
                q("UPDATE fines SET fine_status='CANCELLED' WHERE fine_id=?", [$c['fine_id']]);
                audit($uid, 'DISMISS_CONTEST', 'contests', $contestId);
                $msg = 'GhanaFinePay: your contest was accepted and the fine has been cancelled.' . ($note ? " Officer note: $note" : '');
            }
            $pdo->commit();
            $ph = q_one('SELECT phone FROM users WHERE user_id=?', [$c['citizen_id']]);
            if ($ph) send_sms($ph['phone'], $msg, (int) $c['fine_id']);
            flash($action === 'uphold_contest' ? 'Fine upheld. The citizen has 14 more days to pay.' : 'Contest accepted. Fine cancelled.');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Decision failed');
        }
        redirect('/officer.php');
    }

    // ---- refer an overdue fine to court
    if ($action === 'refer_court') {
        $fineId = (int) ($_POST['fine_id'] ?? 0);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $f = q_one("SELECT fine_id, due_date FROM fines WHERE fine_id=? AND fine_status='UNPAID' FOR UPDATE", [$fineId]);
            if (!$f || !is_overdue(['fine_status' => 'UNPAID', 'due_date' => $f['due_date']])) { $pdo->rollBack(); flash('Only unpaid fines past their due date can be referred'); redirect('/officer.php'); }
            q("UPDATE fines SET fine_status='COURT' WHERE fine_id=?", [$fineId]);
            audit($uid, 'REFER_TO_COURT', 'fines', $fineId);
            $pdo->commit();
            notify_fine($fineId);
            flash("Fine #$fineId referred to court");
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage()); flash('Referral failed');
        }
        redirect('/officer.php');
    }

    // ---- issue a fine
    if ($action === 'issue') {
        foreach ($form as $k => $_) $form[$k] = trim((string) ($_POST[$k] ?? ''));
        $plate = normalize_plate($form['plate_number']);
        $foreign = !empty($_POST['foreign']);
        $amount = is_numeric($form['fine_amount']) ? (float) $form['fine_amount'] : NAN;
        $offence = find_offence($form['offence_type']);
        $lat = is_numeric($_POST['latitude'] ?? null) ? (float) $_POST['latitude'] : null;
        $lng = is_numeric($_POST['longitude'] ?? null) ? (float) $_POST['longitude'] : null;

        if ($plate === '' || $form['location'] === '') $formErr = 'Plate and location are required';
        elseif (mb_strlen($form['location']) > 150) $formErr = 'Location is too long (150 characters at most)';
        elseif (!plate_kind($plate, $foreign)) $formErr = $foreign ? 'Foreign plate: 3-12 letters/digits with at least one of each' : PLATE_HELP . '. For a foreign plate tick the box';
        elseif (!$offence) $formErr = 'Invalid offence - must be one of the official offences';
        elseif (is_nan($amount) || $amount < max(1, $offence['min']) || $amount > $offence['max'])
            $formErr = "Amount GH¢{$form['fine_amount']} out of range GH¢" . max(1, $offence['min']) . "-{$offence['max']}. Jail: {$offence['jail']}";
        else {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $vid = vehicle_id_for_plate($plate, $foreign);
                $count = offence_count_24m($vid);
                $fineId = insert_fine($vid, $offence['code'], $offence['name'], $form['location'], $amount, 'UNPAID', 'OFFICER', $uid, $count, $lat, $lng);
                audit($uid, 'ISSUE_FINE', 'fines', $fineId, ['plate' => $plate, 'offence_type' => $offence['name'], 'amount' => $amount]);
                $pdo->commit();
                $sent = notify_fine($fineId);
                flash("Fine #$fineId issued (offence #$count in 24 months)" . ($sent ? ' and the owner was texted' : '. Plate not registered yet: the owner is texted when they sign up'));
                redirect('/officer.php');
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log($ex->getMessage()); $formErr = 'Could not issue fine';
            }
        }
    }
}

$claims = q_all("SELECT c.claim_id, v.plate_number, v.owner_id, u.full_name, u.phone, u.ghana_card,
                   (SELECT COUNT(*) FROM fines f WHERE f.vehicle_id=c.vehicle_id) AS fines
                 FROM ownership_claims c JOIN vehicles v ON c.vehicle_id=v.vehicle_id JOIN users u ON c.user_id=u.user_id
                 WHERE c.status='PENDING' AND u.phone_verified_at IS NOT NULL ORDER BY c.claim_id");
$now = db_now();
$offences = offences();
$pending = q_all("SELECT p.payment_id, p.momo_txn_ref, p.provider_ref, p.channel, p.momo_phone, p.momo_network, p.amount_paid, p.created_at, f.ticket_number, f.offence_type, v.plate_number
                  FROM payments p JOIN fines f ON p.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                  WHERE p.payment_status='PENDING' AND p.momo_txn_ref NOT LIKE 'PSK%' ORDER BY p.created_at");
$reviews = q_all("SELECT f.fine_id, f.vehicle_id, f.location, f.confidence, f.camera_id, f.evidence_image, f.created_at, v.plate_number, v.vehicle_type
                  FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_status='REVIEW' ORDER BY f.created_at");
$contests = q_all("SELECT c.contest_id, c.reason, c.created_at, f.fine_id, f.offence_type, f.fine_amount, v.plate_number, u.full_name
                   FROM contests c JOIN fines f ON c.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id JOIN users u ON c.citizen_id=u.user_id
                   WHERE c.status='PENDING' ORDER BY c.created_at");
$overdue = q_all("SELECT f.fine_id, f.offence_type, f.fine_amount, f.due_date, v.plate_number, v.owner_id
                  FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_status='UNPAID' AND f.due_date < NOW() ORDER BY f.due_date");
$recent = q_all("SELECT f.fine_id, f.ticket_number, v.plate_number, f.offence_type, f.location, f.fine_amount, f.fine_status, f.source, f.created_at
                 FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.fine_status <> 'REVIEW' ORDER BY f.created_at DESC, f.fine_id DESC LIMIT 30");

// ---- plate lookup (GET ?plate=)
$lookup = null; $lookupPlate = '';
if (isset($_GET['plate']) && $_GET['plate'] !== '') {
    $term = is_string($_GET['plate']) ? trim($_GET['plate']) : '';
    if (preg_match('/^\d{10}$/', $term)) $term = q_one('SELECT v.plate_number FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id WHERE f.ticket_number=?', [$term])['plate_number'] ?? $term;
    $lookupPlate = normalize_plate($term);
    $veh = q_one('SELECT v.vehicle_id, v.plate_number, v.vehicle_type, v.owner_id, u.full_name FROM vehicles v LEFT JOIN users u ON v.owner_id=u.user_id WHERE v.plate_number=?', [$lookupPlate]);
    $lookup = ['vehicle' => $veh, 'fines' => $veh ? q_all("SELECT fine_id, ticket_number, offence_type, location, fine_amount, fine_status, source, due_date, created_at FROM fines WHERE vehicle_id=? ORDER BY created_at DESC", [$veh['vehicle_id']]) : []];
}
$sel = find_offence($form['offence_type']);

render_header('Officer desk · GhanaFinePay', $user);
?>
<div class="wrap">
  <h1 class="title">Officer desk</h1>
  <p class="lead">Issue fines, review camera detections, decide contests and verify Mobile Money payments.</p>
  <?php if ($formErr): ?><div class="alert" role="alert"><?= e($formErr) ?></div><?php endif; ?>
  <div class="stats">
    <div class="glass stat hl"><span>PAYMENTS TO VERIFY</span><b><?= count($pending) ?></b></div>
    <div class="glass stat"><span>CAMERA TO REVIEW</span><b><?= count($reviews) ?></b></div>
    <div class="glass stat"><span>CONTESTS</span><b><?= count($contests) ?></b></div>
    <div class="glass stat"><span>OVERDUE</span><b><?= count($overdue) ?></b></div>
  </div>

  <form class="glass pad" method="get" action="<?= e(u('/officer.php')) ?>" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <label class="field" style="margin:0;flex:1;min-width:200px"><span>Look up a plate or ticket number</span><input class="input" name="plate" value="<?= e($lookupPlate) ?>" placeholder="GT-1234-22 or DV-1234" style="text-transform:uppercase"></label>
    <button class="btn">Look up</button>
  </form>
  <?php if ($lookup): ?>
    <div class="glass pad" style="margin-bottom:16px">
      <p class="sec">Plate <?= e($lookupPlate) ?></p>
      <?php if (!$lookup['vehicle']): ?><p class="meta">No record of this plate yet.<?= plate_kind($lookupPlate) ? '' : ' ' . e(PLATE_HELP) ?></p>
      <?php else: ?>
        <p class="meta" style="margin-bottom:10px"><?= $lookup['vehicle']['vehicle_type'] === 'dealer' ? '<span class="badge PENDING">DEALER PLATE</span> ' : ($lookup['vehicle']['vehicle_type'] === 'foreign' ? '<span class="badge PENDING">FOREIGN PLATE</span> ' : '') ?>
          <?= $lookup['vehicle']['owner_id'] ? 'Registered to ' . e($lookup['vehicle']['full_name']) : 'Not registered to an owner yet' ?> · offences in last 24 months: <?= offence_count_24m((int) $lookup['vehicle']['vehicle_id']) - 1 ?></p>
        <?php if (!$lookup['fines']): ?><p class="meta">No fines on record.</p><?php else: ?>
        <div class="tablewrap"><table><thead><tr><th>Ticket</th><th>Offence</th><th>Location</th><th>GH¢</th><th>Status</th><th>Due</th><th>Source</th></tr></thead><tbody>
          <?php foreach ($lookup['fines'] as $f): ?><tr><td><?= e($f['ticket_number'] ?? ($f['fine_status'] === 'REVIEW' ? 'In review' : 'No ticket')) ?></td><td><?= e($f['offence_type']) ?></td><td><?= e($f['location']) ?></td><td><?= e((string) (float) $f['fine_amount']) ?></td><td><?= is_overdue($f, $now) ? '<span class="badge OVERDUE">OVERDUE</span>' : badge($f['fine_status']) ?></td><td><?= $f['fine_status'] === 'UNPAID' ? e(fmt_date($f['due_date'])) : '-' ?></td><td><?= e($f['source']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="cols">
    <form class="glass pad" method="post" action="<?= e(u('/officer.php')) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="issue">
      <p class="sec">Issue fine</p>
      <label class="field"><span>Plate</span><input class="input" name="plate_number" required placeholder="GT-1234-22 or DV-1234" value="<?= e($form['plate_number']) ?>" style="text-transform:uppercase"></label>
      <label class="field" style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="foreign" value="1" <?= !empty($_POST['foreign']) ? 'checked' : '' ?>><span style="margin:0">Foreign plate (not Ghana format)</span></label>
      <label class="field"><span>Offence</span>
        <select class="input" name="offence_type" id="offence" required>
          <option value="">Select offence…</option>
          <?php foreach ($offences as $o): ?>
            <option value="<?= e($o['name']) ?>" data-min="<?= max(1, $o['min']) ?>" data-max="<?= $o['max'] ?>" data-jail="<?= e($o['jail']) ?>" <?= $form['offence_type'] === $o['name'] ? 'selected' : '' ?>><?= e($o['name']) ?></option>
          <?php endforeach; ?>
        </select></label>
      <div class="grid2">
        <label class="field"><span>Location</span><input class="input" name="location" required value="<?= e($form['location']) ?>"></label>
        <label class="field"><span id="amtLabel"><?= $sel ? "Amount (GH¢" . max(1, $sel['min']) . "-{$sel['max']})" : 'Amount (GH¢)' ?></span><input class="input" name="fine_amount" type="number" step="0.01" required value="<?= e($form['fine_amount']) ?>"></label>
      </div>
      <p class="meta" id="jail" style="margin-bottom:12px"><?= $sel ? 'Jail risk: ' . e($sel['jail']) : '' ?></p>
      <p class="meta" style="margin-bottom:12px">The owner gets an SMS and has <?= FINE_DAYS ?> days to pay or contest.</p>
      <button class="btn btn-primary btn-block">Issue fine</button>
    </form>
    <div class="glass pad">
      <p class="sec">Payments to verify</p>
      <?php if (!$pending): ?><p class="empty">Nothing waiting.</p><?php endif; ?>
      <?php foreach ($pending as $p): $match = momo_match($p); ?>
        <div class="row">
          <div><b><?= e($p['plate_number']) ?> · <?= e(money($p['amount_paid'])) ?></b><div class="meta">Ticket <?= e($p['ticket_number']) ?> · <?= e($p['momo_network']) ?> <?= e($p['momo_phone']) ?> · by <?= e(strtolower($p['channel'])) ?><br>Transaction ID <b><?= e($p['provider_ref'] ?: 'none') ?></b><br><span class="<?= $match['ok'] ? 'ok-text' : 'bad-text' ?>"><?= e($match['reason']) ?></span></div></div>
          <form method="post" action="<?= e(u('/officer.php')) ?>"><?= csrf_field() ?><input type="hidden" name="payment_id" value="<?= (int) $p['payment_id'] ?>"><div class="btn-row"><button class="btn btn-primary" name="action" value="verify" <?= $match['ok'] ? '' : 'disabled' ?>>Verify</button><button class="btn" name="action" value="reject_payment" data-confirm="Reject this payment? The fine becomes unpaid again.">Reject</button></div></form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="glass pad" style="margin-bottom:16px">
    <p class="sec">Plate ownership requests</p>
    <?php if (!$claims): ?><p class="empty">No requests waiting.</p><?php endif; ?>
    <?php foreach ($claims as $c): ?>
      <div class="row">
        <div><b><?= e($c['plate_number']) ?></b> · <?= e($c['full_name']) ?> <?= $c['owner_id'] ? '<span class="badge OVERDUE">HAS AN OWNER</span>' : '' ?>
          <div class="meta"><?= e($c['ghana_card']) ?> · <?= e($c['phone']) ?> · <?= (int) $c['fines'] ?> fine(s) on this plate</div></div>
        <form method="post" action="<?= e(u('/officer.php')) ?>"><?= csrf_field() ?><input type="hidden" name="claim_id" value="<?= (int) $c['claim_id'] ?>"><div class="btn-row"><button class="btn btn-primary" name="action" value="approve_claim" data-confirm="Link this plate to the account?">Approve</button><button class="btn" name="action" value="reject_claim">Reject</button></div></form>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="glass pad" style="margin-bottom:16px">
    <p class="sec">Camera detections to review</p>
    <?php if (!$reviews): ?><p class="empty">No detections waiting. Camera fines only reach the owner after an officer approves them.</p><?php endif; ?>
    <?php foreach ($reviews as $r): $o = camera_outcome((int) $r['vehicle_id']); ?>
      <div class="row">
        <div><b><?= e($r['plate_number']) ?></b> <?= $r['vehicle_type'] === 'dealer' ? '<span class="badge PENDING">DEALER</span>' : ($r['vehicle_type'] === 'foreign' ? '<span class="badge PENDING">FOREIGN</span>' : '') ?> · If approved: <?= $o['status'] === 'COURT' ? 'court referral' : e(money($o['amount'])) ?> · offence #<?= $o['count'] ?>
          <div class="meta"><?= e($r['location']) ?> · <?= e(date('j M, H:i', strtotime($r['created_at']))) ?><?= $r['camera_id'] ? ' · ' . e($r['camera_id']) : '' ?><br>
          Plate reading: <?php if ($r['confidence'] === null): ?><span class="bad-text">no confidence given</span><?php else: ?><span class="<?= $r['confidence'] < LOW_CONFIDENCE ? 'bad-text' : 'ok-text' ?>"><?= round($r['confidence'] * 100) ?>% sure<?= $r['confidence'] < LOW_CONFIDENCE ? ', check the image' : '' ?></span><?php endif; ?>
          · <?php if ($r['evidence_image']): ?><a class="link" href="<?= e($r['evidence_image']) ?>" target="_blank" rel="noopener noreferrer">View evidence</a><?php else: ?>no image sent<?php endif; ?></div></div>
        <div class="btn-row">
          <form method="post" action="<?= e(u('/officer.php')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="approve_review"><input type="hidden" name="fine_id" value="<?= (int) $r['fine_id'] ?>"><button class="btn btn-primary">Approve</button></form>
          <form method="post" action="<?= e(u('/officer.php')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="reject_review"><input type="hidden" name="fine_id" value="<?= (int) $r['fine_id'] ?>"><button class="btn">Reject</button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="glass pad" style="margin-bottom:16px">
    <p class="sec">Contests to decide</p>
    <?php if (!$contests): ?><p class="empty">No contests waiting.</p><?php endif; ?>
    <?php foreach ($contests as $c): ?>
      <form class="row" style="align-items:flex-start;flex-wrap:wrap" method="post" action="<?= e(u('/officer.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="contest_id" value="<?= (int) $c['contest_id'] ?>">
        <div style="flex:1;min-width:240px"><b><?= e($c['plate_number']) ?> · <?= e(money($c['fine_amount'])) ?></b> <span class="meta"><?= e($c['offence_type']) ?> · <?= e($c['full_name']) ?></span>
          <div class="meta" style="margin-top:6px">“<?= e($c['reason']) ?>”</div>
          <input class="input" name="note" placeholder="Note to the citizen (optional)" style="margin-top:8px"></div>
        <div class="btn-row"><button class="btn btn-primary" name="action" value="dismiss_contest" data-confirm="Accept the contest and cancel this fine?" title="Accept the contest and cancel the fine">Cancel fine</button><button class="btn" name="action" value="uphold_contest" data-confirm="Uphold this fine? The citizen cannot contest it again." title="The fine stands: 14 more days to pay">Uphold fine</button></div>
      </form>
    <?php endforeach; ?>
  </div>

  <div class="glass pad" style="margin-bottom:16px">
    <p class="sec">Overdue fines (past <?= FINE_DAYS ?> days)</p>
    <?php if (!$overdue): ?><p class="empty">Nothing overdue.</p><?php endif; ?>
    <?php foreach ($overdue as $o): ?>
      <div class="row">
        <div><b><?= e($o['plate_number']) ?> · <?= e(money($o['fine_amount'])) ?></b> <span class="badge OVERDUE">OVERDUE <?= max(1, abs((int) days_left($o['due_date'], $now))) ?>d</span>
          <div class="meta"><?= e($o['offence_type']) ?> · was due <?= e(fmt_date($o['due_date'])) ?></div></div>
        <form method="post" action="<?= e(u('/officer.php')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="refer_court"><input type="hidden" name="fine_id" value="<?= (int) $o['fine_id'] ?>"><button class="btn" data-confirm="Refer this fine to court? This cannot be undone here.">Refer to court</button></form>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="glass pad">
    <p class="sec">Recent fines</p>
    <div class="tablewrap"><table>
      <thead><tr><th>Ticket</th><th>Plate</th><th>Offence</th><th>Location</th><th>GH¢</th><th>Status</th><th>Source</th></tr></thead>
      <tbody>
        <?php foreach ($recent as $f): ?>
          <tr><td><?= e($f['ticket_number'] ?? ($f['fine_status'] === 'REVIEW' ? 'In review' : 'No ticket')) ?></td><td><?= e($f['plate_number']) ?></td><td><?= e($f['offence_type']) ?></td><td><?= e($f['location']) ?></td><td><?= e((string) (float) $f['fine_amount']) ?></td><td><?= badge($f['fine_status']) ?></td><td><?= e($f['source']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>
<script nonce="<?= csp_nonce() ?>">
(function(){
  var sel = document.getElementById('offence');
  function upd(){
    var o = sel.options[sel.selectedIndex];
    document.getElementById('amtLabel').textContent = o && o.dataset.min !== undefined ? 'Amount (GH¢' + o.dataset.min + '-' + o.dataset.max + ')' : 'Amount (GH¢)';
    document.getElementById('jail').textContent = o && o.dataset.jail ? 'Jail risk: ' + o.dataset.jail : '';
  }
  sel.addEventListener('change', upd);
})();
</script>
<?php render_footer(); ?>
