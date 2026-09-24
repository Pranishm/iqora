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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Basic CSRF check
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $sentCsrf = $input['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!empty($_SESSION['csrf']) && is_string($sentCsrf) && hash_equals($_SESSION['csrf'], $sentCsrf)) {
        logout();
        echo json_encode(['success' => true, 'message' => 'Logged out successfully']);
        exit;
    }
}

echo json_encode(['success' => false, 'message' => 'Invalid request']);
