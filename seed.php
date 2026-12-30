<?php
// CLI: php seed.php   -> creates demo users (password 123456) + one sample fine (MySQL/MariaDB)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require_once __DIR__ . '/lib/seed.php';
seed_basic();
echo "Seeded. Logins (password 123456): citizen 0242222222, officer 0241111111, admin 0240000000\n";
