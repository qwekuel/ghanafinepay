<?php
declare(strict_types=1);
// Online copy of the pilot (APP_ENV=hosted). Payments stay simulated, but the whole site sits behind one shared
// password so the public, and search engines, cannot mistake it for a real fine service.

function hosted(): bool { return env('APP_ENV') === 'hosted'; }
function seed_password(): string { return hosted() ? (string) env('SEED_PASSWORD') : '123456'; }

/** @return list<string> Settings that are missing or still have a published value. */
function hosted_problems(): array {
    $bad = [];
    foreach (['SITE_PASSWORD' => 10, 'SEED_PASSWORD' => 10, 'ANPR_API_KEY' => 20] as $name => $length)
        if (strlen((string) env($name)) < $length || str_starts_with((string) env($name), 'change_me')) $bad[] = $name;
    if (env('COOKIE_SECURE') !== '1') $bad[] = 'COOKIE_SECURE';
    return $bad;
}

const SITE_COOKIE = 'gfp_site';
const SITE_HOURS = 12;
function site_signature(string $expires): string { return hash_hmac('sha256', "site|$expires", (string) env('SITE_PASSWORD')); }
function site_open(): bool {
    $parts = explode('.', is_string($_COOKIE[SITE_COOKIE] ?? null) ? $_COOKIE[SITE_COOKIE] : '');
    return count($parts) === 2 && ctype_digit($parts[0]) && (int) $parts[0] > time() && hash_equals(site_signature($parts[0]), $parts[1]);
}
/** Remembers this browser. Changing SITE_PASSWORD closes the site to everyone again. */
function open_site(): void {
    $expires = (string) (time() + SITE_HOURS * 3600);
    setcookie(SITE_COOKIE, $expires . '.' . site_signature($expires), ['expires' => (int) $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}

/** Visitors get a short message; the details go to the server log only. */
function hide_errors(): void {
    ini_set('display_errors', '0');
    set_exception_handler(static function (Throwable $e): void {
        error_log((string) $e);
        // 2002/2006: no answer, 1045: wrong login, 1049: no such database, 1146: tables not created yet
        $waiting = $e instanceof PDOException && preg_match('/\[(2002|2006|1045|1049)\]|42S02/', $e->getMessage());
        if (!headers_sent()) { http_response_code($waiting ? 503 : 500); header('Content-Type: text/plain; charset=utf-8'); }
        echo $waiting ? "The database is not ready yet. Wait a minute and reload.\nIf this stays, check the MySQL service, the DB_ settings and the deploy log."
            : 'Something went wrong. Please try again.';
    });
}

/** The camera, USSD and Paystack addresses are left out: each checks its own key. */
function require_site_password(): void {
    if (!hosted() || PHP_SAPI === 'cli') return;
    hide_errors();
    header('X-Robots-Tag: noindex, nofollow');
    header('Strict-Transport-Security: max-age=86400');
    $page = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_ends_with($page, '/api/index.php')) return;
    if ($bad = hosted_problems()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('This demo is not set up yet. Check these settings in .env: ' . implode(', ', $bad));
    }
    if (!site_open() && basename($page) !== 'gate.php') redirect('/gate.php');
}
