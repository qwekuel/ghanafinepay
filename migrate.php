<?php
// CLI: php migrate.php  -> brings the database up to date without touching existing data.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require_once __DIR__ . '/lib/migrate.php';
$applied = run_migrations();
echo $applied ? 'Applied: ' . implode(', ', $applied) . "\n" : "Database already up to date.\n";
