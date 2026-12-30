<?php
require_once __DIR__ . '/../lib/app.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') { csrf_check(); log_out(); }
redirect('/login.php');
