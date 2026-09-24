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

$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
$email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
$pass = is_string($data['password'] ?? null) ? $data['password'] : '';
$roll = is_string($data['roll_no'] ?? null) ? trim($data['roll_no']) : '';
$dept = is_string($data['department'] ?? null) ? trim($data['department']) : '';
$yearLevel = is_numeric($data['year_level'] ?? null) ? (int)$data['year_level'] : 0;

if (strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
    echo json_encode(['success' => false, 'message' => 'Please provide a valid name, email, and a password at least 6 characters long.']);
    exit;
}

$pdo = db();
$exists = qv('SELECT id FROM users WHERE email=?', [strtolower($email)]);
if ($exists) {
    echo json_encode(['success' => false, 'message' => 'That email is already registered.']);
    exit;
}

try {
    $id = register_student($name, $email, $pass, $roll, $dept, $yearLevel);
    attempt_login($email, $pass); // Auto-login after registration
    
    echo json_encode([
        'success' => true,
        'message' => 'Registration successful',
        'session_id' => session_id(),
        'redirect' => home_for('student')
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
