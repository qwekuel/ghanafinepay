<?php
declare(strict_types=1);
// Tests use their own database and a throwaway local web server. They ERASE that database on every run.
foreach (['DB_NAME' => 'ghanafinepay_test', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_USER' => 'root', 'DB_PASSWORD' => '',
          'DEMO_MODE' => '1', 'APP_ENV' => 'testing', 'ANPR_API_KEY' => 'test-key', 'APP_URL' => 'http://127.0.0.1:8899',
          'PAYSTACK_SECRET_KEY' => 'sk_test_unused', 'AT_USERNAME' => 'unused', 'PILOT_SHOW_CODES' => '1', 'REQUIRE_STAFF_2FA' => '0', 'USSD_KEY' => 'test-ussd', 'AT_API_KEY' => ''] as $key => $default) {
    if (getenv($key) === false) putenv("$key=$default");
}
if (!str_ends_with((string) getenv('DB_NAME'), '_test')) { fwrite(STDERR, "DB_NAME must end in _test\n"); exit(1); }

require __DIR__ . '/Client.php';
require __DIR__ . '/../lib/migrate.php';
require __DIR__ . '/../lib/offences.php';
require __DIR__ . '/../lib/security.php';
require __DIR__ . '/../lib/seed.php';
require __DIR__ . '/../lib/paystack.php';
require __DIR__ . '/../lib/ussd.php';

$server = new PDO(sprintf('mysql:host=%s;port=%s', getenv('DB_HOST'), getenv('DB_PORT')), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'));
$server->exec('CREATE DATABASE IF NOT EXISTS `' . getenv('DB_NAME') . '` CHARACTER SET utf8mb4');
$server = null;

$root = dirname(__DIR__);
$web = proc_open([PHP_BINARY, '-S', '127.0.0.1:8899', '-t', "$root/public", "$root/public/router.php"],
    [1 => ['file', sys_get_temp_dir() . '/gfp-test-server.log', 'w'], 2 => ['file', sys_get_temp_dir() . '/gfp-test-server.log', 'a']], $pipes, $root);
register_shutdown_function(static function () use ($web) { proc_terminate($web); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8899); $i++) usleep(100000);
