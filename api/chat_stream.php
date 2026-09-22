<?php
/**
 * Server-sent events for the tutor.
 *
 *   POST { message } with an X-CSRF-Token header
 *   -> event stream of {"delta":"..."} frames, then {"done":true}
 *
 * Streaming is the one place a model reply is sent to the browser as it is
 * produced. Everything else returns validated JSON, because everything else
 * ends up in the database.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../lib/Chatbot.php';

$user = current_user();
if (!$user || $user['role'] !== 'student') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Not authenticated as a student.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'POST required.']);
    exit;
}
csrf_check();

$body    = json_decode(file_get_contents('php://input') ?: '', true);
$message = trim((string)($body['message'] ?? $_POST['message'] ?? ''));
if ($message === '') {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Message is required.']);
    exit;
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');          // nginx would otherwise hold the stream
while (ob_get_level() > 0) ob_end_flush();

// The session is only needed for the identity check above, and holding its
// lock would block every other request this student makes while they wait.
session_write_close();

$send = static function (array $frame): void {
    echo 'data: ' . json_encode($frame, JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
};

try {
    $reply = Chatbot::stream((int)$user['id'], mb_substr($message, 0, 1000),
                             static fn(string $delta) => $send(['delta' => $delta]));
    $send(['done' => true, 'reply' => $reply]);
} catch (Throwable $e) {
    error_log('HexMind chat stream failed: ' . $e->getMessage());
    $send(['error' => 'The study assistant stopped unexpectedly. Please ask again.']);
}
