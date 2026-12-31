<?php
declare(strict_types=1);
// Manual Mobile Money: the payer reports a transaction ID, and it only settles a fine when the provider's statement agrees.
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/sms.php';

const MOMO_NETWORKS = ['MTN', 'TELECEL', 'AIRTELTIGO'];
const MOMO_PHONE = '/^0(20|50|24|54|27|57|26|56|23|53|28|55|59)\d{7}$/';

function normalize_ref(string $ref): string { return strtoupper((string) preg_replace('/[\s\-]+/', '', $ref)); }
function valid_ref(string $ref): bool { return (bool) preg_match('/^[A-Z0-9]{8,20}$/', $ref); }
function new_receipt(): string { return 'RCP' . date('ymd') . random_int(10000000, 99999999); }

/** Active fine for a ticket number and plate (both must match), or null. */
function find_ticket(string $ticket, string $plate): ?array {
    $ticket = (string) preg_replace('/\D+/', '', $ticket);
    if (strlen($ticket) !== 10) return null;
    return q_one("SELECT f.fine_id, f.ticket_number, f.offence_type, f.location, f.fine_amount, f.fine_status, f.due_date, v.plate_number
                  FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id
                  WHERE f.ticket_number=? AND v.plate_number=? AND f.fine_status <> 'REVIEW'", [$ticket, normalize_plate($plate)]);
}

/** Records a reported payment and holds the fine at PENDING. Returns an error message, or null when saved. */
function submit_momo(int $fineId, string $phone, string $network, string $ref, ?int $payerId, string $channel): ?string {
    $phone = normalize_phone($phone); $ref = normalize_ref($ref);
    if (!in_array($network, MOMO_NETWORKS, true)) return 'Network must be MTN, TELECEL or AIRTELTIGO';
    if (!preg_match(MOMO_PHONE, $phone)) return 'MoMo phone must be 10 digits, e.g. 0241234567';
    if (!valid_ref($ref)) return 'Enter the transaction ID from your MoMo message (8-20 letters or digits)';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Locked, so two clicks cannot create two pending payments
        $fine = q_one('SELECT fine_status, fine_amount FROM fines WHERE fine_id=? FOR UPDATE', [$fineId]);
        $error = null;
        if (!$fine || $fine['fine_status'] !== 'UNPAID') $error = 'This fine is already ' . ($fine['fine_status'] ?? 'closed');
        elseif (q_one("SELECT 1 AS x FROM payments WHERE provider_ref=? AND payment_status='PAID'", [$ref])) $error = 'That transaction ID has already been used';
        if ($error) { $pdo->rollBack(); return $error; }
        q("INSERT INTO payments (fine_id, momo_txn_ref, provider_ref, momo_phone, amount_paid, payment_status, momo_network, payer_id, channel) VALUES (?,?,?,?,?,'PENDING',?,?,?)",
            [$fineId, 'MOMO' . bin2hex(random_bytes(8)), $ref, $phone, $fine['fine_amount'], $network, $payerId, $channel]);
        $paymentId = (int) $pdo->lastInsertId();
        q("UPDATE fines SET fine_status='PENDING' WHERE fine_id=?", [$fineId]);
        q("INSERT INTO audit_logs (user_id, action, table_name, record_id, details) VALUES (?, 'REPORT_PAYMENT', 'payments', ?, ?)",
            [$payerId, $paymentId, json_encode(['provider_ref' => $ref, 'channel' => $channel])]);
        $pdo->commit();
        return null;
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($ex->getMessage());
        return 'The payment could not be saved. Try again.';
    }
}

/**
 * Compares a reported payment with the provider's statement.
 * @param array<string, mixed> $payment
 * @return array{ok: bool, reason: string, statement_id: ?int}
 */
function momo_match(array $payment, bool $lock = false): array {
    $no = fn(string $why): array => ['ok' => false, 'reason' => $why, 'statement_id' => null];
    if (empty($payment['provider_ref'])) return $no('No transaction ID was given');
    $s = q_one('SELECT * FROM momo_statement WHERE provider_ref=?' . ($lock ? ' FOR UPDATE' : ''), [$payment['provider_ref']]);
    if (!$s) return $no('Not on the provider statement');
    if ($s['payment_id'] !== null) return $no('This transaction already settled another fine');
    if (to_minor($s['amount']) !== to_minor($payment['amount_paid'])) return $no('Amount differs: GH¢' . number_format((float) $s['amount'], 2) . ' was received');
    if ($s['network'] !== $payment['momo_network']) return $no('Network differs: the statement says ' . $s['network']);
    if (normalize_phone($s['sender_phone']) !== normalize_phone($payment['momo_phone'])) return $no('Sent from a different number');
    return ['ok' => true, 'reason' => 'Matches the provider statement', 'statement_id' => (int) $s['statement_id']];
}
function to_minor(mixed $ghs): int { return (int) round((float) $ghs * 100); }

/** @param array<string, string> $line Adds one statement line; false when that transaction is already there. */
function add_statement_line(array $line, string $source): bool {
    return q('INSERT IGNORE INTO momo_statement (provider_ref, network, sender_phone, amount, received_at, source) VALUES (?,?,?,?,?,?)',
        [$line['ref'], $line['network'], $line['phone'], $line['amount'], $line['time'], $source])->rowCount() === 1;
}

/**
 * Reads statement lines: transaction ID, network, phone, amount, YYYY-MM-DD HH:MM
 * @return array{added: int, known: int, bad: list<int>}
 */
function import_statement(string $csv): array {
    $out = ['added' => 0, 'known' => 0, 'bad' => []];
    foreach (preg_split('/\R/', trim($csv)) ?: [] as $i => $text) {
        if (trim($text) === '') continue;
        $c = array_map(fn($v) => trim((string) $v), str_getcsv($text, ',', '"', '\\'));
        $time = DateTime::createFromFormat('Y-m-d H:i', $c[4] ?? '');
        $line = ['ref' => normalize_ref($c[0] ?? ''), 'network' => strtoupper($c[1] ?? ''), 'phone' => normalize_phone($c[2] ?? ''), 'amount' => $c[3] ?? '', 'time' => $time ? $time->format('Y-m-d H:i:00') : ''];
        $ok = valid_ref($line['ref']) && in_array($line['network'], MOMO_NETWORKS, true) && preg_match(MOMO_PHONE, $line['phone'])
            && preg_match('/^\d{1,6}(\.\d{1,2})?$/', $line['amount']) && (float) $line['amount'] > 0 && $time;
        if (!$ok) { $out['bad'][] = $i + 1; continue; }
        $out[add_statement_line($line, 'IMPORT') ? 'added' : 'known']++;
    }
    return $out;
}
