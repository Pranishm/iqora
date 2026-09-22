<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
logout();
flash('You have been signed out.', 'info');
redirect('login.php');
