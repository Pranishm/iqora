<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

header('Content-Type: application/json');

$input = file_get_contents('php://input');
$data = json_decode($input, true);

$email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
$pass = is_string($data['password'] ?? null) ? $data['password'] : '';

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
    echo json_encode(['success' => false, 'message' => 'Enter a valid email address and your password.']);
    exit;
}

if (mb_strlen($email) > 160 || strlen($pass) > 4096) {
    echo json_encode(['success' => false, 'message' => 'Those credentials do not match an active account.']);
    exit;
}

$user = attempt_login($email, $pass);

if ($user) {
    echo json_encode([
        'success' => true,
        'message' => 'Login successful',
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'role' => $user['role']
        ],
        'session_id' => session_id(),
        'redirect' => home_for($user['role'])
    ]);
} else {
    echo json_encode([
        'success' => false,
        'message' => 'We couldn’t sign you in. Check your email and password, then try again.'
    ]);
}
