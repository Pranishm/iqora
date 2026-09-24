<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../lib/AnalysisEngine.php';
require_once __DIR__ . '/../../lib/PathGenerator.php';
require_once __DIR__ . '/../../lib/LearnerProfile.php';
require_once __DIR__ . '/../../lib/Gamification.php';

header('Content-Type: application/json');

// Ensure user is logged in as student
$user = current_user();
if (!$user || $user['role'] !== 'student') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$uid = (int)$user['id'];

$sum = AnalysisEngine::summary($uid);
$path = PathGenerator::activePath($uid);
$profile = LearnerProfile::classify($uid);
$pts = Gamification::stats($uid);

$next = null;
foreach ($path['items'] ?? [] as $item) { 
    if ($item['status'] !== 'done') { 
        $next = $item; 
        break; 
    } 
}

$recent = q('SELECT qa.*, qz.title, t.name AS topic_name, s.code FROM quiz_attempts qa JOIN quizzes qz ON qz.id=qa.quiz_id LEFT JOIN topics t ON t.id=qz.topic_id JOIN subjects s ON s.id=qz.subject_id WHERE qa.user_id=? AND qa.status="submitted" ORDER BY qa.submitted_at DESC LIMIT 4', [$uid]);

$subjects = q('SELECT s.id,s.code,s.name,COUNT(t.id) AS topic_count,COUNT(tp.id) AS assessed,AVG(tp.mastery_score) AS mastery,COALESCE(SUM(tp.status="weak"),0) AS weak FROM subjects s JOIN enrollments en ON en.subject_id=s.id AND en.user_id=? AND en.role_in="student" LEFT JOIN topics t ON t.subject_id=s.id LEFT JOIN topic_performance tp ON tp.topic_id=t.id AND tp.user_id=? AND tp.status<>"unassessed" GROUP BY s.id,s.code,s.name ORDER BY s.code', [$uid,$uid]);

$week = q('SELECT DATE(submitted_at) AS day, AVG(accuracy) AS accuracy, COUNT(*) AS attempts FROM quiz_attempts WHERE user_id=? AND status="submitted" AND submitted_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) GROUP BY DATE(submitted_at)', [$uid]);

$due = (int)qv('SELECT COUNT(*) FROM reminders WHERE user_id=? AND status="pending" AND due_date<=CURDATE()', [$uid], 0);

$coverage = $sum['total_topics'] ? min(100, round(100 * $sum['assessed'] / $sum['total_topics'])) : 0;
$hello = (int)date('G') < 12 ? 'Good morning' : ((int)date('G') < 17 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim($user['name']))[0];

$nextUrl = $next ? '/student/learning_path.html' : '/student/quizzes.html';
$nextTitle = $next ? ($next['resource_title'] ?: ($next['quiz_title'] ?: $next['topic_name'])) : ($sum['assessed'] ? 'Keep your curiosity going.' : 'Let’s find your starting point.');

echo json_encode([
    'success' => true,
    'user' => [
        'name' => $user['name'],
        'firstName' => $firstName,
        'greeting' => $hello
    ],
    'summary' => $sum,
    'profile' => $profile,
    'gamification' => $pts,
    'next' => $next ? [
        'title' => $nextTitle,
        'url' => $nextUrl,
        'topic_name' => $next['topic_name'] ?? ''
    ] : null,
    'recent' => $recent,
    'subjects' => $subjects,
    'week' => $week,
    'due' => $due,
    'coverage' => $coverage
]);
