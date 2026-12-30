<?php
// Router for PHP's built-in server:  php -S localhost:8000 -t public public/router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/api/')) { require __DIR__ . '/api/index.php'; return true; }
return false; // let the built-in server serve real files
