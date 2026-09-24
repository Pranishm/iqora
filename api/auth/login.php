<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/auth.php';

header('Access-Control-Allow-Origin: https://iqora-seven.vercel.app');
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// Check CSRF token. In standard IQORA it uses $_POST['csrf'] or $_SERVER['HTTP_X_CSRF_TOKEN'].
// Since we are moving to an API, we expect a JSON payload.
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$sentCsrf = $input['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['csrf']) || !is_string($sentCsrf) || !hash_equals($_SESSION['csrf'], $sentCsrf)) {
    http_response_code(419);
    echo json_encode(['success' => false, 'message' => 'Session expired or invalid request token. Please refresh and try again.']);
    exit;
}

if (is_logged_in()) {
    echo json_encode([
        'success' => true,
        'message' => 'Already logged in',
        'role' => current_user()['role'],
        'home' => home_for(current_user()['role'])
    ]);
    exit;
}

$email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
$pass = is_string($input['password'] ?? null) ? $input['password'] : '';

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
    echo json_encode(['success' => false, 'message' => 'Enter a valid email address and your password.']);
    exit;
} 

if (mb_strlen($email) > 160 || strlen($pass) > 4096) {
    echo json_encode(['success' => false, 'message' => 'Those credentials do not match an active account.']);
    exit;
}

if ($u = attempt_login($email, $pass)) {
    echo json_encode([
        'success' => true,
        'message' => 'Welcome back, ' . explode(' ', $u['name'])[0] . '.',
        'role' => $u['role'],
        'home' => home_for($u['role'])
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'We couldn’t sign you in. Check your email and password, then try again.']);
}
