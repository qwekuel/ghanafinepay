<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/offences.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/rules.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/hosted.php';

// ------------------------------------------------------------ session
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => env('COOKIE_SECURE', '0') === '1',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('gfp_session');
    session_start();
}
start_session();

/** One-time value that lets our own inline scripts run while the Content-Security-Policy blocks injected ones. */
function csp_nonce(): string {
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(16));
}
if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        . "font-src https://fonts.gstatic.com; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https://checkout.paystack.com");
}

// ------------------------------------------------------------ helpers
function e(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function money(mixed $v): string { return 'GH¢' . number_format((float) $v, 2); }

/**
 * Folder the app is served from, so it works both at a site root (http://localhost:8000/) and in a subfolder
 * (XAMPP: http://localhost/ghanafinepay/public/). Override with APP_BASE in .env if auto-detection is wrong.
 */
function base_path(): string {
    $o = env('APP_BASE');
    if ($o !== null) return '/' . trim($o, '/') === '/' ? '' : '/' . trim($o, '/');
    $s = $_SERVER['SCRIPT_NAME'] ?? '';
    if (preg_match('#^(.*?)/api(/|$)#', $s, $m)) return rtrim($m[1], '/');
    return rtrim(str_replace('\\', '/', dirname($s)), '/');
}
/** URL path inside the app, e.g. u('/login.php') -> /ghanafinepay/public/login.php */
function u(string $path): string { return base_path() . $path; }
/** Full public URL of the app (used for the Paystack callback). APP_URL in .env wins. */
function app_url(): string {
    $e = env('APP_URL');
    if ($e) return rtrim($e, '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_path();
}

function redirect(string $to): never { header('Location: ' . (str_starts_with($to, '/') ? u($to) : $to)); exit; }

function flash(?string $msg = null): ?string {
    if ($msg !== null) { $_SESSION['flash'] = $msg; return null; }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $m;
}

function json_out(mixed $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ------------------------------------------------------------ CSRF
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function csrf_check(): void {
    $sent = $_POST['_csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('Session expired. Go back, refresh the page and try again.');
    }
}

// Online copy: nothing opens without the shared site password
require_site_password();

// ------------------------------------------------------------ auth
function current_user(): ?array { return $_SESSION['user'] ?? null; }

function dashboard_for(string $role): string { return "/$role.php"; }

/** Require a logged-in user (optionally of one of the given roles). */
function require_login(string ...$roles): array {
    $u = current_user();
    if (!$u) redirect('/login.php');
    $row = q_one('SELECT session_version, must_change_password, totp_secret FROM users WHERE user_id=? AND is_active=1', [$u['user_id']]);
    // Signed out when disabled, after a password change elsewhere, or after 30 idle minutes
    if (!$row || (int) $row['session_version'] !== ($u['session_version'] ?? 0) || time() - ($_SESSION['last_seen'] ?? 0) > IDLE_SECONDS) {
        log_out(); redirect('/login.php');
    }
    $_SESSION['last_seen'] = time();
    $mustSetUp = $row['must_change_password'] || ($u['role'] !== 'citizen' && !$row['totp_secret'] && staff_2fa_required());
    if ($mustSetUp && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'account.php') redirect('/account.php');
    if ($roles && !in_array($u['role'], $roles, true)) redirect(dashboard_for($u['role']));
    return $u;
}

function log_in(array $row, ?string $plate): void {
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'user_id' => (int) $row['user_id'], 'full_name' => $row['full_name'], 'phone' => $row['phone'],
        'role' => $row['role'], 'plate_number' => $plate, 'session_version' => (int) $row['session_version'],
    ];
    $_SESSION['last_seen'] = time();
    csrf_token();
}

/** Signs the account in and opens its dashboard. */
function finish_login(array $user): never {
    clear_failures((int) $user['user_id']);
    $veh = q_one('SELECT plate_number FROM vehicles WHERE owner_id=? LIMIT 1', [$user['user_id']]);
    audit((int) $user['user_id'], 'LOGIN', null, null, ['role' => $user['role']], $_SERVER['REMOTE_ADDR'] ?? null);
    log_in($user, $veh['plate_number'] ?? null);
    redirect(dashboard_for($user['role']));
}

function log_out(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function audit(?int $userId, string $action, ?string $table = null, ?int $recordId = null, ?array $details = null, ?string $ip = null): void {
    q('INSERT INTO audit_logs (user_id, action, table_name, record_id, details, ip_address) VALUES (?,?,?,?,?,?)',
        [$userId, $action, $table, $recordId, $details === null ? null : json_encode($details), $ip]);
}

// ------------------------------------------------------------ views
function render_header(string $title = 'GhanaFinePay', ?array $user = null): void {
    require __DIR__ . '/../includes/header.php';
}
function render_footer(): void { require __DIR__ . '/../includes/footer.php'; }

function badge(string $status): string { return '<span class="badge ' . e($status) . '">' . e($status) . '</span>'; }

// ------------------------------------------------------------ domain
/** Find (or create unowned) vehicle by plate; returns vehicle_id. Must run inside a transaction. */
function vehicle_id_for_plate(string $plate, bool $foreign = false): int {
    $v = q_one('SELECT vehicle_id FROM vehicles WHERE plate_number=?', [$plate]);
    if ($v) return (int) $v['vehicle_id'];
    q('INSERT INTO vehicles (plate_number, owner_id, vehicle_type) VALUES (?, NULL, ?)', [$plate, ['dealer' => 'dealer', 'foreign' => 'foreign'][plate_kind($plate, $foreign)] ?? 'private']);
    return (int) db()->lastInsertId();
}

function offence_count_24m(int $vehicleId): int {
    $r = q_one("SELECT COUNT(*) AS cnt FROM fines WHERE vehicle_id=? AND fine_status NOT IN ('CANCELLED','REVIEW') AND created_at >= DATE_SUB(NOW(), INTERVAL 24 MONTH)", [$vehicleId]);
    return (int) $r['cnt'] + 1;
}

// ------------------------------------------------------------ brand
/** Project logo: a neutral "road" mark. The pilot uses no state emblem. */
function brand_mark(): string {
    return '<i><svg viewBox="0 0 100 100" aria-hidden="true"><path fill="#000" d="M30 8h14L34 92H10zM56 8h14l20 84H66zM46 14h8v16h-8zM45 42h10v16H45zM44 70h12v18H44z"/></svg></i>';
}
