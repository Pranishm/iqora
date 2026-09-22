<?php
/**
 * JSON endpoint for the chatbot (used when the page is enhanced with fetch()).
 * POST { message } with an X-CSRF-Token header -> { reply, at }
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../lib/Chatbot.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user || $user['role'] !== 'student') {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated as a student.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required.']);
    exit;
}
csrf_check();

$body = json_decode(file_get_contents('php://input') ?: '', true);
$message = trim((string)($body['message'] ?? $_POST['message'] ?? ''));
if ($message === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Message is required.']);
    exit;
}

echo json_encode([
    'reply' => Chatbot::ask((int)$user['id'], mb_substr($message, 0, 1000)),
    'at'    => date('c'),
], JSON_UNESCAPED_UNICODE);
