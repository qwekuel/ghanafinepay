<?php
// CLI: php seed.php          -> migrate, then add test data if the database is empty
//      php seed.php --fresh  -> ERASE all data first (resets the pilot before a presentation)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require_once __DIR__ . '/lib/migrate.php';
require_once __DIR__ . '/lib/seed.php';
if (in_array('--fresh', $argv, true)) {
    if (env('APP_ENV') === 'production') exit("Refusing to erase data when APP_ENV=production.\n");
    drop_all_tables();
}
run_migrations();
echo seed_sample()
    ? "Test data added. Password " . (hosted() ? 'is SEED_PASSWORD from .env' : '123456') . ": citizen 0242222222, officer 0241111111, admin 0240000000\n"
    : "Accounts already exist, nothing added. Use --fresh to reset.\n";
