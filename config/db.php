<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/** Demo mode: zero-setup SQLite database instead of MySQL (DB_DRIVER=sqlite). */
function is_sqlite(): bool { return env('DB_DRIVER', 'mysql') === 'sqlite'; }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (is_sqlite()) {
        $file = env('SQLITE_PATH', dirname(__DIR__) . '/data/demo.sqlite');
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0775, true);
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        return $pdo;
    }
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', 'localhost'), env('DB_PORT', '3306'), env('DB_NAME', 'ghanafinepay'));
    $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

/** Run a query and return the statement. */
function q(string $sql, array $params = []): PDOStatement {
    if (is_sqlite()) { // tiny MySQL -> SQLite shim, used only by the demo
        $sql = preg_replace('/DATE_ADD\(NOW\(\), INTERVAL (\d+) DAY\)/', "datetime('now','+$1 days')", $sql);
        $sql = str_replace(
            [' FOR UPDATE', 'DATE_SUB(NOW(), INTERVAL 24 MONTH)', 'NOW()', 'INSERT IGNORE'],
            ['', "datetime('now','-24 months')", "datetime('now')", 'INSERT OR IGNORE'], $sql);
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function q_all(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }
function q_one(string $sql, array $params = []): ?array { $r = q($sql, $params)->fetch(); return $r ?: null; }
