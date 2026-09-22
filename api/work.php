<?php
/**
 * Browser-driven queue drain.
 *
 *   POST (X-CSRF-Token) -> { done, failed, queued }
 *
 * On a server with cron, cron/run_jobs.php does this work and this endpoint
 * simply finds nothing to do. On a demo laptop with no cron, the pages a
 * student is already looking at keep the queue moving: one job per call, so a
 * page never waits on more than a single model call.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../lib/AI/Worker.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required.']);
    exit;
}
csrf_check();

// Long enough for one model call, short enough that the browser does not give
// up on the request first.
set_time_limit(120);
ignore_user_abort(true);
session_write_close();

$limit = max(1, min(3, (int)($_GET['n'] ?? 1)));
[$done, $failed] = Worker::drain($limit);
$stats = AIJobs::stats();

echo json_encode(['done' => $done, 'failed' => $failed, 'queued' => $stats['queued']]);
