<?php
require_once __DIR__ . '/../lib/app.php';
$u = current_user();
redirect($u ? dashboard_for($u['role']) : '/login.php');
