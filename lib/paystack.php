<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';

// Thin wrapper around the Paystack REST API (cURL).
const PAYSTACK_BASE = 'https://api.paystack.co';

/** Demo mode: no real Paystack calls; a local fake checkout page (demo_checkout.php) stands in for it. */
function demo_mode(): bool { return env('DEMO_MODE', '0') === '1' && env('APP_ENV') !== 'production'; }

function paystack_secret(): string {
    $k = env('PAYSTACK_SECRET_KEY');
    if (!$k) throw new RuntimeException('PAYSTACK_SECRET_KEY is not set in .env');
    // Academic pilot: real money must never move.
    if (!str_starts_with($k, 'sk_test_')) throw new RuntimeException('Pilot accepts Paystack TEST keys (sk_test_...) only');
    return $k;
}

function paystack_call(string $path, ?array $payload = null): array {
    $ch = curl_init(PAYSTACK_BASE . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . paystack_secret(), 'Content-Type: application/json'],
    ];
    // XAMPP on Windows often has no CA bundle configured: fall back to the one XAMPP ships.
    if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
        foreach ([env('CA_BUNDLE'), dirname(PHP_BINARY) . '/extras/ssl/cacert.pem', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca)
            if ($ca && is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
    }
    if ($payload !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = json_encode($payload); }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException("Paystack request failed: $err");
    $body = json_decode($raw, true) ?: [];
    if ($http >= 400 || ($body['status'] ?? true) === false)
        throw new RuntimeException($body['message'] ?? "Paystack error (HTTP $http)");
    return $body['data'] ?? [];
}

/** GHS -> pesewas (GH¢200 -> 20000) */
function to_pesewas(float|int|string $ghs): int { return (int) round((float) $ghs * 100); }

function paystack_initialize(string $email, float|string $amountGhs, string $reference, string $callbackUrl, array $metadata): array {
    if (demo_mode()) {
        $base = app_url();
        return ['authorization_url' => "$base/demo_checkout.php?reference=" . rawurlencode($reference), 'reference' => $reference];
    }
    return paystack_call('/transaction/initialize', [
        'email' => $email,
        'amount' => to_pesewas($amountGhs),
        'currency' => 'GHS',
        'reference' => $reference,
        'callback_url' => $callbackUrl,
        'channels' => ['mobile_money', 'card'],
        'metadata' => $metadata,
    ]);
}

function paystack_verify(string $reference): array {
    if (demo_mode()) {
        $p = q_one('SELECT payment_id, amount_paid FROM payments WHERE momo_txn_ref=?', [$reference]);
        $ev = $p ? q_one("SELECT action FROM audit_logs WHERE table_name='payments' AND record_id=? AND action LIKE 'DEMO_PSK_%' ORDER BY log_id DESC LIMIT 1", [$p['payment_id']]) : null;
        $status = match ($ev['action'] ?? '') { 'DEMO_PSK_APPROVED' => 'success', 'DEMO_PSK_DECLINED' => 'failed', default => 'abandoned' };
        return ['status' => $status, 'currency' => 'GHS', 'amount' => to_pesewas($p['amount_paid'] ?? 0), 'channel' => 'mobile_money'];
    }
    return paystack_call('/transaction/verify/' . rawurlencode($reference));
}

/** Paystack signs every webhook: HMAC-SHA512 of the raw body with your secret key. */
function paystack_valid_signature(string $rawBody, ?string $signature): bool {
    if (!$signature) return false;
    return hash_equals(hash_hmac('sha512', $rawBody, paystack_secret()), $signature);
}

/** @param array<string, mixed> $tx Provider answer. Only the exact amount in cedis settles a fine. */
function paystack_amount_ok(array $tx, float|int|string $expected): bool {
    return ($tx['currency'] ?? '') === 'GHS' && (int) ($tx['amount'] ?? 0) === to_pesewas($expected);
}

/**
 * Confirm a Paystack payment with Paystack itself (never trust the browser) and mark it PAID.
 * Returns ['status'=>..., 'payment_id'=>...] or ['code'=>int, 'error'=>string].
 */
function paystack_settle(string $reference): array {
    $pay = q_one('SELECT payment_id, fine_id, payment_status, amount_paid FROM payments WHERE momo_txn_ref=?', [$reference]);
    if (!$pay) return ['code' => 404, 'error' => 'Payment not found'];
    if ($pay['payment_status'] === 'PAID') return ['status' => 'success', 'payment_id' => (int) $pay['payment_id']];

    $tx = paystack_verify($reference);
    $status = $tx['status'] ?? '';
    if ($status === 'failed') {
        q("UPDATE payments SET payment_status='FAILED' WHERE payment_id=? AND payment_status='PENDING'", [$pay['payment_id']]);
        return ['status' => 'failed', 'payment_id' => (int) $pay['payment_id']];
    }
    if ($status !== 'success') return ['status' => $status, 'payment_id' => (int) $pay['payment_id']]; // abandoned / pending / ongoing

    if (!paystack_amount_ok($tx, $pay['amount_paid'])) {
        error_log("Paystack amount mismatch $reference");
        return ['code' => 409, 'error' => 'Paid amount does not match the fine. Contact support.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lock = q_one("SELECT payment_id FROM payments WHERE payment_id=? AND payment_status <> 'PAID' FOR UPDATE", [$pay['payment_id']]); // a declined try can still succeed later
        if (!$lock) { $pdo->rollBack(); return ['status' => 'success', 'payment_id' => (int) $pay['payment_id']]; } // webhook and redirect raced
        $fine = q_one('SELECT fine_status FROM fines WHERE fine_id=? FOR UPDATE', [$pay['fine_id']]);
        $payable = in_array($fine['fine_status'], ['UNPAID', 'PENDING'], true);
        q("UPDATE payments SET payment_status='PAID', verified_at=NOW(), receipt_number=COALESCE(receipt_number, ?), refund_status=? WHERE payment_id=?", [new_receipt(), $payable ? 'NONE' : 'DUE', $pay['payment_id']]);
        if (!$payable) {
            // Fine already settled, cancelled, contested or in court: leave it alone and flag the money for review/refund.
            q('INSERT INTO audit_logs (action, table_name, record_id, details) VALUES (?,?,?,?)',
                [$fine['fine_status'] === 'PAID' ? 'DUPLICATE_PAYMENT' : 'PAYMENT_NEEDS_REVIEW', 'payments', $pay['payment_id'], json_encode(['reference' => $reference])]);
        } else {
            q("UPDATE fines SET fine_status='PAID' WHERE fine_id=?", [$pay['fine_id']]);
            // Close any manual MoMo claim on the same fine so it cannot be verified as a second payment.
            q("UPDATE payments SET payment_status='FAILED' WHERE fine_id=? AND payment_status='PENDING' AND momo_txn_ref NOT LIKE 'PSK%'", [$pay['fine_id']]);
            q('INSERT INTO audit_logs (action, table_name, record_id, details) VALUES (?,?,?,?)',
                ['PAYSTACK_PAYMENT', 'payments', $pay['payment_id'], json_encode(['reference' => $reference, 'channel' => $tx['channel'] ?? null])]);
        }
        $pdo->commit();
        $ph = q_one('SELECT momo_phone FROM payments WHERE payment_id=?', [$pay['payment_id']]);
        if (!$payable) return ['status' => 'review', 'payment_id' => (int) $pay['payment_id']];
        if ($ph && $payable) send_sms($ph['momo_phone'], 'GhanaFinePay: payment of ' . money($pay['amount_paid']) . ' received. Your fine is PAID. Thank you.', (int) $pay['fine_id']);
        return ['status' => 'success', 'payment_id' => (int) $pay['payment_id']];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
