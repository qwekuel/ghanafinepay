<?php
// CLI: php reset-2fa.php 0240000000  -> turns off two-step sign-in and unlocks an account (lost phone).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit('Run from the command line.');
require_once __DIR__ . '/lib/security.php';
$phone = normalize_phone($argv[1] ?? '');
$done = q('UPDATE users SET totp_secret=NULL, failed_logins=0, locked_until=NULL, session_version=session_version+1 WHERE phone=?', [$phone])->rowCount();
echo $done ? "Reset done for $phone\n" : "No account with that number\n";
