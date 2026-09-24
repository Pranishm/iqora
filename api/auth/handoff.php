<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';

if (!empty($_GET['session_id'])) {
    // If a session is already active, destroy it to avoid conflicts
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    
    session_id($_GET['session_id']);
    session_start();
    
    // Explicitly set the cookie for the Render domain so the browser sends it on future requests
    $p = session_get_cookie_params();
    setcookie(session_name(), session_id(), time() + 86400, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
}

$redirect = $_GET['redirect'] ?? 'student/dashboard.php';
// Prevent open redirects
if (!preg_match('/^[a-zA-Z0-9_\-\/]+\.php$/', $redirect)) {
    $redirect = 'student/dashboard.php';
}

header('Location: /' . ltrim($redirect, '/'));
exit;
