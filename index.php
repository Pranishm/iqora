<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
$u = current_user();
redirect($u ? home_for($u['role']) : 'login.php');
