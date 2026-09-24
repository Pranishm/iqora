<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/auth.php';

// Allow Vercel origin specifically
header('Access-Control-Allow-Origin: https://iqora-seven.vercel.app');
header('Access-Control-Allow-Credentials: true');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN');
    exit;
}

echo json_encode([
    'success' => true,
    'csrf' => csrf_token()
]);
