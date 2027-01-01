<?php
declare(strict_types=1);
// Invented test data for the pilot. Every person, number, card and plate here is made up.
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/offences.php';
require_once __DIR__ . '/demo_foreign.php';

/** Fills an empty database. Returns false (and changes nothing) if accounts already exist. */
function seed_sample(): bool {
    if ((int) q_one('SELECT COUNT(*) AS n FROM users')['n'] > 0) return false;
    if (hosted() && ($problem = hosted_problems())) throw new RuntimeException('Fix .env first: ' . implode(', ', $problem));
    db()->beginTransaction();
    $hash = password_hash(seed_password(), PASSWORD_BCRYPT, ['cost' => 10]);
    $ins = fn(string $n, string $ph, string $card, string $role, ?string $badge, ?string $email = null) =>
        (function () use ($n, $ph, $card, $role, $badge, $email, $hash) {
            q('INSERT INTO users (full_name, phone, ghana_card, email, password_hash, role, officer_badge) VALUES (?,?,?,?,?,?,?)', [$n, $ph, $card, $email, $hash, $role, $badge]);
            return (int) db()->lastInsertId();
        })();
    $admin = $ins('System Admin', '0240000000', 'GHA-000000000', 'admin', 'ADM001');
    $kofi = $ins('Officer Kofi (pilot)', '0241111111', 'GHA-000000001', 'officer', 'PILOT002');
    $ama = $ins('Officer Ama (pilot)', '0241111112', 'GHA-000000011', 'officer', 'PILOT003');
    $prince = $ins('Prince Citizen', '0242222222', 'GHA-000000002', 'citizen', null, 'prince@example.com');
    $efua = $ins('Efua Mensah', '0242222223', 'GHA-000000003', 'citizen', null);

    $veh = function (string $plate, ?int $owner, string $type = 'private') {
        q('INSERT INTO vehicles (plate_number, owner_id, vehicle_type) VALUES (?,?,?)', [$plate, $owner, $type]);
        return (int) db()->lastInsertId();
    };
    $foreigner = [];
    foreach (DEMO_FOREIGN as $cc => $d) {
        $foreigner[$cc] = $ins($d['name'], $d['phone'], $d['card'], 'citizen', null);
        q("UPDATE users SET id_type='ECOWAS_CARD', nationality=? WHERE user_id=?", [$cc, $foreigner[$cc]]);
    }
    $v1 = $veh('GT-1234-22', $prince); $v2 = $veh('GR-5678-21', $efua, 'commercial');
    $v3 = $veh('AS-9012-23', null); $v4 = $veh('GW-3456-20', null, 'motorcycle'); $v5 = $veh('GE-7777-22', null);

    $ago = fn(int $days) => date('Y-m-d H:i:s', time() - $days * 86400);
    $fine = function (int $vid, string $code, string $type, string $loc, float $amt, string $status, string $src, ?int $off, int $count, int $daysAgo) use ($ago) {
        // due date = 14 days after the fine was issued
        q('INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, fine_status, source, officer_id, offence_count_24months, created_at, due_date, ticket_number) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$vid, $code, $type, $loc, $amt, $status, $src, $off, $count, $ago($daysAgo), $ago($daysAgo - FINE_DAYS), $status === 'REVIEW' ? null : new_ticket()]);
        return (int) db()->lastInsertId();
    };
    $pay = function (int $fid, string $ref, string $phone, float $amt, string $status, string $rcp, ?int $by, string $net = 'MTN') use ($ago) {
        q('INSERT INTO payments (fine_id, momo_network, momo_txn_ref, momo_phone, amount_paid, payment_status, verified_by, verified_at, receipt_number, created_at, provider_ref) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$fid, $net, $ref, $phone, $amt, $status, $by, $status === 'PAID' ? $ago(1) : null, $status === 'PAID' ? $rcp : null, $ago(2), str_starts_with($ref, 'MOMO') ? substr($ref, -10) : null]);
    };

    // Prince: one unpaid (try Paystack), one unpaid (try manual MoMo), one paid (receipt)
    $fine($v1, 'SPEEDING', 'SPEEDING', 'Tetteh Quarshie', 200, 'UNPAID', 'OFFICER', $kofi, 1, 1);
    $fine($v1, 'PHONE', 'USING A PHONE WHILE DRIVING', 'Spintex Road', 300, 'UNPAID', 'OFFICER', $ama, 2, 3);
    $paid = $fine($v1, 'JAYWALKING', 'JAYWALKING/REFUSING TO USE A FOOTBRIDGE', 'Kwame Nkrumah Circle', 40, 'PAID', 'OFFICER', $kofi, 3, 20);
    $pay($paid, 'PSK1700000000001', '0242222222', 40, 'PAID', 'RCP1700000000001', null);
    // Efua: pending manual payment waiting for an officer; one camera fine
    $pf = $fine($v2, 'REDLIGHT', 'JUMPING A RED LIGHT', 'Achimota Interchange', 240, 'PENDING', 'OFFICER', $kofi, 1, 2);
    $pay($pf, 'MOMO1700000000002', '0245550101', 240, 'PENDING', 'RCP1700000000002', null, 'TELECEL');
    $fine($v2, 'SPEEDING', 'SPEEDING (Camera)', 'Tetteh Quarshie', 120, 'UNPAID', 'ANPR', null, 2, 5);
    // Another pending for the officer queue
    $pf2 = $fine($v5, 'DOUBLE_PARK', 'IMPROPER/DOUBLE PARKING', 'Osu Oxford Street', 150, 'PENDING', 'OFFICER', $ama, 1, 1);
    $pay($pf2, 'MOMO1700000000003', '0207770202', 150, 'PENDING', 'RCP1700000000003', null, 'AIRTELTIGO');
    // Repeat offender with camera progression ending in a court referral
    foreach ([[120, 400], [120, 300], [120, 200], [180, 100], [240, 40]] as $i => [$amt, $d])
        $fine($v3, 'SPEEDING', 'SPEEDING (Camera)', 'Tetteh Quarshie', $amt, 'UNPAID', 'ANPR', null, $i + 1, $d);
    $fine($v3, 'REPEAT', '6TH+ OFFENCE WITHIN 24 MONTHS - Licence suspended/revoked for at least 12 months', 'Tetteh Quarshie', 0, 'COURT', 'ANPR', null, 6, 2);
    // Okada rider, a few historical paid fines for revenue/hotspot charts
    $fine($v4, 'OKADA_RIDER', 'OKADA/ABOBOYAA OPERATING WITHOUT AUTHORISATION - Rider', 'Madina Market', 400, 'UNPAID', 'OFFICER', $ama, 1, 4);
    foreach ([['SPEEDING', 'SPEEDING', 'Tetteh Quarshie', 200], ['REDLIGHT', 'JUMPING A RED LIGHT', 'Kwame Nkrumah Circle', 300], ['DUI', 'DRINK/DRUG DRIVING', 'Osu Oxford Street', 1200]] as $i => [$c, $t, $l, $a]) {
        $vid = $veh('GN-' . (1000 + $i) . '-22', null);
        $f = $fine($vid, $c, $t, $l, (float) $a, 'PAID', 'OFFICER', $kofi, 1, 10 + $i);
        $pay($f, 'PSK17000000001' . $i, '0240000' . (100 + $i), (float) $a, 'PAID', 'RCP17000000001' . $i, null);
    }
    // --- v3 showcase data ---
    // Overdue fine (unregistered plate): shows on the officer overdue panel, ready to refer to court
    $fine($veh('GS-4411-21', null), 'DOUBLE_PARK', 'IMPROPER/DOUBLE PARKING', 'Makola Market', 100, 'UNPAID', 'OFFICER', $kofi, 1, 20);
    // Dealer plate with a normal fine
    $vd = $veh('DV-1045-24', null, 'dealer');
    $fine($vd, 'SPEEDING', 'SPEEDING', 'N1 Highway, Mallam', 200, 'UNPAID', 'OFFICER', $ama, 1, 2);
    // Camera detections waiting for officer review (one on a dealer plate, one 6th-offence court referral)
    $vd2 = $veh('DV-2045-24', null, 'dealer');
    $fine($vd2, 'SPEEDING', 'SPEEDING (Camera)', 'Tema Motorway', 120, 'REVIEW', 'ANPR', null, 1, 0);
    $fine($v5, 'SPEEDING', 'SPEEDING (Camera)', 'Accra-Kumasi Road', 120, 'REVIEW', 'ANPR', null, 2, 0);
    // A contested fine (Efua) waiting for an officer decision
    $cf = $fine($v2, 'PHONE', 'USING A PHONE WHILE DRIVING', 'Spintex Road', 300, 'CONTESTED', 'OFFICER', $kofi, 3, 4);
    q('INSERT INTO contests (fine_id, citizen_id, reason, created_at) VALUES (?,?,?,?)', [$cf, $efua, 'I was a passenger. My brother was driving my car that day and I can show his statement.', $ago(1)]);
    // --- Foreign nationals ---
    $fv = [];
    foreach (DEMO_FOREIGN as $cc => $d) $fv[$cc] = $veh($d['plate'], $foreigner[$cc], $d['type']);
    // Kossi (Togo): one unpaid fine to pay, one paid fine with a receipt
    $fine($fv['TG'], 'SPEEDING', 'SPEEDING', 'Aflao Border Road', 200, 'UNPAID', 'OFFICER', $kofi, 2, 3);
    $tp = $fine($fv['TG'], 'DOUBLE_PARK', 'IMPROPER/DOUBLE PARKING', 'Makola Market', 100, 'PAID', 'OFFICER', $ama, 1, 9);
    $pay($tp, 'PSK1700000000200', DEMO_FOREIGN['TG']['phone'], 100, 'PAID', 'RCP1700000000200', null);
    // Chinedu (Nigeria): a manual MoMo payment waiting for an officer, plus one unpaid fine
    $np = $fine($fv['NG'], 'REDLIGHT', 'JUMPING A RED LIGHT', 'Kwame Nkrumah Circle', 240, 'PENDING', 'OFFICER', $kofi, 1, 2);
    $pay($np, 'MOMO1700000000201', '0245550202', 240, 'PENDING', 'RCP1700000000201', null);
    $fine($fv['NG'], 'PHONE', 'USING A PHONE WHILE DRIVING', 'Spintex Road', 300, 'UNPAID', 'OFFICER', $ama, 2, 1);
    // Awa (Burkina Faso): a contested fine waiting for a decision
    $bc = $fine($fv['BF'], 'SPEEDING', 'SPEEDING', 'N1 Highway, Mallam', 150, 'CONTESTED', 'OFFICER', $ama, 1, 4);
    q('INSERT INTO contests (fine_id, citizen_id, reason, created_at) VALUES (?,?,?,?)', [$bc, $foreigner['BF'], 'I was not driving on that road that day. I can show where the car was parked.', $ago(1)]);
    // Unregistered foreign plate caught by camera: claimed when its owner signs up
    $fine($veh('1234-AB-01', null, 'foreign'), 'SPEEDING', 'SPEEDING (Camera)', 'Tema Motorway', 120, 'REVIEW', 'ANPR', null, 1, 0);
    // SMS outbox samples
    foreach ([['+233242222222', 'GhanaFinePay: fine GH¢200.00 (SPEEDING) on GT-1234-22. Pay or contest within 14 days.', 'LOGGED'], ['+233242222223', 'GhanaFinePay: your contest was received.', 'LOGGED']] as [$to, $m, $st])
        q('INSERT INTO sms_log (to_phone, message, status) VALUES (?,?,?)', [$to, $m, $st]);
    q('UPDATE users SET phone_verified_at=NOW()');
    // One plate request waiting for an officer
    $yaw = $ins('Yaw Test', '0242222224', 'GHA-000000004', 'citizen', null);
    q('UPDATE users SET phone_verified_at=NOW() WHERE user_id=?', [$yaw]);
    q("INSERT INTO ownership_claims (user_id, vehicle_id, vehicle_type) VALUES (?,?,'private')", [$yaw, $v3]);
    q('UPDATE payments p JOIN fines f ON p.fine_id=f.fine_id JOIN vehicles v ON f.vehicle_id=v.vehicle_id SET p.payer_id=v.owner_id');
    q("UPDATE fines SET confidence=0.970, camera_id='CAM-01' WHERE fine_status='REVIEW'");
    q("UPDATE fines SET confidence=0.550 WHERE fine_status='REVIEW' ORDER BY fine_id LIMIT 1");
    // Provider statement for the waiting payments: one agrees, one shows a smaller amount, one is missing
    $line = fn(string $ref, string $net, string $phone, string $amt) => add_statement_line(['ref' => $ref, 'network' => $net, 'phone' => $phone, 'amount' => $amt, 'time' => $ago(2)], 'SIMULATOR');
    $line('0000000002', 'TELECEL', '0245550101', '240'); $line('0000000003', 'AIRTELTIGO', '0207770202', '50');
    db()->commit();
    return true;
}
