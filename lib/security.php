<?php
declare(strict_types=1);
// Account security: phone format, passwords, lockout, one-time codes, staff two-step sign-in, plate claims.
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/hosted.php';

const MAX_FAILED_LOGINS = 5;
const LOCK_MINUTES = 15;
const MAX_IP_FAILURES = 20;
const CODE_MINUTES = 10;
const IDLE_SECONDS = 1800;

/** One stored form per number: Ghana numbers as 0XXXXXXXXX, others as +<country><number>. */
function normalize_phone(string $phone): string {
    $p = (string) preg_replace('/[\s\-()]+/', '', trim($phone));
    return str_starts_with($p, '+233') ? '0' . substr($p, 4) : $p;
}

/** Why a new password is not acceptable, or null when it is fine. */
function password_problem(string $password): ?string {
    if (strlen($password) < 8) return 'Password needs at least 8 characters';
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) return 'Password needs both letters and numbers';
    return null;
}
function hash_password(string $password): string { return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]); }

// ---- lockout ---------------------------------------------------------------
function is_locked(array $user): bool {
    return (bool) q_one('SELECT 1 AS x FROM users WHERE user_id=? AND locked_until > NOW()', [$user['user_id']]);
}
function ip_blocked(string $ip): bool {
    $n = q_one("SELECT COUNT(*) AS n FROM audit_logs WHERE action='LOGIN_FAILED' AND ip_address=? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)", [$ip]);
    return (int) $n['n'] >= MAX_IP_FAILURES;
}
function record_failure(?array $user, string $ip): void {
    q("INSERT INTO audit_logs (user_id, action, ip_address) VALUES (?, 'LOGIN_FAILED', ?)", [$user['user_id'] ?? null, $ip]);
    if (!$user) return;
    q('UPDATE users SET failed_logins = failed_logins + 1 WHERE user_id=?', [$user['user_id']]);
    q('UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL ' . LOCK_MINUTES . ' MINUTE), failed_logins = 0 WHERE user_id=? AND failed_logins >= ' . MAX_FAILED_LOGINS, [$user['user_id']]);
}
function clear_failures(int $userId): void { q('UPDATE users SET failed_logins=0, locked_until=NULL WHERE user_id=?', [$userId]); }

// ---- one-time codes (SMS) --------------------------------------------------
/** The pilot has no real SMS, so codes may be shown on screen. Never in production. */
function show_codes(): bool { return env('PILOT_SHOW_CODES', '0') === '1' && env('APP_ENV') !== 'production'; }

/** Sends a new code (at most 3 per 15 minutes). Older codes for the same purpose stop working. */
function send_code(array $user, string $purpose): void {
    $recent = q_one('SELECT COUNT(*) AS n FROM otp_codes WHERE user_id=? AND purpose=? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$user['user_id'], $purpose]);
    if ((int) $recent['n'] >= 3) return;
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE otp_codes SET used=TRUE WHERE user_id=? AND purpose=?', [$user['user_id'], $purpose]);
    q('INSERT INTO otp_codes (user_id, purpose, code_hash, expires_at) VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL ' . CODE_MINUTES . ' MINUTE))',
        [$user['user_id'], $purpose, password_hash($code, PASSWORD_BCRYPT, ['cost' => 8])]);
    send_sms($user['phone'], "GhanaFinePay: your code is $code. It expires in " . CODE_MINUTES . ' minutes.', null, 'GhanaFinePay: your code is ******.');
    // Online, only a new sign-up sees its code: a reset code on screen would let anyone take over an account
    if (show_codes() && $user['role'] === 'citizen' && ($purpose === 'VERIFY' || !hosted())) $_SESSION['pilot_code'] = $code; // never for staff: anyone could read it
}

/** True once for the right, unexpired code. A code dies after 5 wrong tries. */
function check_code(int $userId, string $purpose, string $code): bool {
    $row = q_one('SELECT code_id, code_hash FROM otp_codes WHERE user_id=? AND purpose=? AND used=FALSE AND attempts < 5 AND expires_at > NOW() ORDER BY code_id DESC LIMIT 1', [$userId, $purpose]);
    if (!$row) return false;
    if (!password_verify($code, $row['code_hash'])) {
        q('UPDATE otp_codes SET attempts = attempts + 1 WHERE code_id=?', [$row['code_id']]);
        return false;
    }
    return q('UPDATE otp_codes SET used=TRUE WHERE code_id=? AND used=FALSE', [$row['code_id']])->rowCount() === 1;
}

// ---- two-step sign-in (authenticator app, RFC 6238) ------------------------
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
function totp_new_secret(): string {
    $s = '';
    for ($i = 0; $i < 32; $i++) $s .= BASE32[random_int(0, 31)];
    return $s;
}
function totp_code(string $secret, int $step): string {
    $bits = '';
    foreach (str_split($secret) as $c) $bits .= str_pad(decbin((int) strpos(BASE32, $c)), 5, '0', STR_PAD_LEFT);
    $key = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $key .= chr((int) bindec($byte));
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;
    return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
}
/** The time step the code belongs to (one step of clock drift allowed), or null. */
function totp_match(string $secret, string $code, ?int $time = null): ?int {
    $now = intdiv($time ?? time(), 30);
    foreach ([$now - 1, $now, $now + 1] as $step) if (hash_equals(totp_code($secret, $step), $code)) return $step;
    return null;
}
/** Checks a signed-in code and refuses the same code twice. */
function totp_login(array $user, string $code): bool {
    $step = totp_match((string) $user['totp_secret'], $code);
    if ($step === null) return false;
    return q('UPDATE users SET totp_last_step=? WHERE user_id=? AND (totp_last_step IS NULL OR totp_last_step < ?)', [$step, $user['user_id'], $step])->rowCount() === 1;
}
function staff_2fa_required(): bool {
    return env('REQUIRE_STAFF_2FA', env('APP_ENV') === 'production' ? '1' : '0') === '1';
}

// ---- rate limits -----------------------------------------------------------
/** Counts one hit; false once $max is passed within $seconds. */
function allow_hit(string $what, string $who, int $max, int $seconds): bool {
    $bucket = hash('sha256', "$what|$who");
    if (random_int(1, 100) === 1) q('DELETE FROM rate_limits WHERE resets_at < NOW()');
    q('INSERT INTO rate_limits (bucket, hits, resets_at) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND))
       ON DUPLICATE KEY UPDATE hits = IF(resets_at < NOW(), 1, hits + 1), resets_at = IF(resets_at < NOW(), VALUES(resets_at), resets_at)', [$bucket, $seconds]);
    return (int) q_one('SELECT hits FROM rate_limits WHERE bucket=?', [$bucket])['hits'] <= $max;
}

// ---- plate ownership -------------------------------------------------------
/** Ask an officer to link a plate to an account. Run inside a transaction. */
function claim_plate(int $userId, string $plate, string $type, bool $foreign): void {
    $vehicleId = vehicle_id_for_plate($plate, $foreign);
    if (q_one("SELECT 1 AS x FROM ownership_claims WHERE user_id=? AND vehicle_id=? AND status='PENDING'", [$userId, $vehicleId])) return;
    q('INSERT INTO ownership_claims (user_id, vehicle_id, vehicle_type) VALUES (?,?,?)', [$userId, $vehicleId, $type]);
}
