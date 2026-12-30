<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/offences.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/rules.php';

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

// ------------------------------------------------------------ auth
function current_user(): ?array { return $_SESSION['user'] ?? null; }

function dashboard_for(string $role): string { return "/$role.php"; }

/** Require a logged-in user (optionally of one of the given roles). */
function require_login(string ...$roles): array {
    $u = current_user();
    if (!$u) redirect('/login.php');
    if (!q_one('SELECT user_id FROM users WHERE user_id=? AND is_active=1', [$u['user_id']])) { log_out(); redirect('/login.php'); }
    if ($roles && !in_array($u['role'], $roles, true)) redirect(dashboard_for($u['role']));
    return $u;
}

function log_in(array $row, ?string $plate): void {
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'user_id' => (int) $row['user_id'], 'full_name' => $row['full_name'], 'phone' => $row['phone'],
        'role' => $row['role'], 'plate_number' => $plate,
    ];
    csrf_token();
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
    $r = q_one("SELECT COUNT(*) AS cnt FROM fines WHERE vehicle_id=? AND fine_status <> 'CANCELLED' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 MONTH)", [$vehicleId]);
    return (int) $r['cnt'] + 1;
}

// ------------------------------------------------------------ brand
/**
 * Logo mark. If an official coat-of-arms image exists at public/assets/coat-of-arms.png (or .svg / .webp) it is shown;
 * otherwise the black star from the national flag is drawn on the flag colours.
 */
function brand_mark(): string {
    foreach (['png', 'svg', 'webp'] as $ext) {
        if (is_file(__DIR__ . "/../public/assets/coat-of-arms.$ext"))
            return '<i class="crest"><img src="' . u('/assets/coat-of-arms.' . $ext) . '" alt="Coat of arms of Ghana"></i>';
    }
    return '<i><svg viewBox="0 0 100 100" aria-hidden="true"><polygon fill="#000" points="50.00,0.00 61.23,34.55 97.55,34.55 68.17,55.90 79.39,90.45 50.00,69.10 20.61,90.45 31.83,55.90 2.45,34.55 38.77,34.55"/></svg></i>';
}
