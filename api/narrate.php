<?php
/**
 * The paragraph at the top of a dashboard.
 *
 *   GET ?screen=student|teacher|admin  ->  { text, model, version, cached }
 *
 * Fetched after the page paints rather than rendered with it: the numbers are
 * the page, and they should never wait on a sentence about them.
 *
 * The facts are assembled here, from the viewer's own scope. Nothing the
 * browser sends decides what the model is told.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/AI/Narrator.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated.']);
    exit;
}
session_write_close();

$uid   = (int)$user['id'];
$role  = (string)$user['role'];
$facts = [];

if ($role === 'student') {
    $sum = AnalysisEngine::summary($uid);
    if ((int)$sum['assessed'] === 0) { echo json_encode(['text' => '']); exit; }

    $weakest = q('SELECT t.name AS topic, tp.mastery_score, tp.trend, tp.ai_justification
                    FROM topic_performance tp JOIN topics t ON t.id=tp.topic_id
                   WHERE tp.user_id=? AND tp.questions_seen>0
                   ORDER BY tp.mastery_score ASC LIMIT 3', [$uid]);

    $facts = [
        'average mastery'      => round((float)$sum['avg_mastery']) . '%',
        'topics assessed'      => (int)$sum['assessed'] . ' of ' . (int)$sum['total_topics'],
        'weak topics'          => (int)$sum['weak'],
        'moderate topics'      => (int)$sum['moderate'],
        'strong topics'        => (int)$sum['strong'],
        'quizzes completed'    => (int)$sum['quizzes'],
        'weakest topics'       => implode('; ', array_map(
            static fn($w) => sprintf('%s at %d%% (%s)', $w['topic'], round((float)$w['mastery_score']), $w['trend']),
            $weakest)),
        'open misconceptions'  => (int)qv('SELECT COUNT(*) FROM misconceptions WHERE user_id=? AND status="open"', [$uid], 0),
        'pending path steps'   => (int)qv('SELECT COUNT(*) FROM learning_path_items li
                                             JOIN learning_paths lp ON lp.id=li.path_id
                                            WHERE lp.user_id=? AND lp.status="active" AND li.status="pending"', [$uid], 0),
    ];
} else {
    // Teachers and admins see their cohort, not one student.
    $scope = $role === 'teacher'
        ? 'AND t.subject_id IN (SELECT subject_id FROM enrollments WHERE user_id=' . $uid . ' AND role_in="teacher")'
        : '';

    $weak = q("SELECT t.name AS topic, ROUND(AVG(tp.mastery_score)) avg_mastery,
                      SUM(tp.status='weak') weak_students
                 FROM topic_performance tp JOIN topics t ON t.id=tp.topic_id
                WHERE tp.questions_seen>0 $scope
                GROUP BY t.id ORDER BY avg_mastery ASC LIMIT 5");
    if (!$weak) { echo json_encode(['text' => '']); exit; }

    $facts = [
        'students with results' => (int)qv('SELECT COUNT(DISTINCT user_id) FROM topic_performance', [], 0),
        'attempts this week'    => (int)qv('SELECT COUNT(*) FROM quiz_attempts WHERE status="submitted"
                                             AND submitted_at > DATE_SUB(NOW(), INTERVAL 7 DAY)', [], 0),
        'weakest topics'        => implode('; ', array_map(
            static fn($w) => sprintf('%s averaging %d%% with %d students weak', $w['topic'],
                                     (int)$w['avg_mastery'], (int)$w['weak_students']), $weak)),
        'questions held for review' => (int)qv('SELECT COUNT(*) FROM questions WHERE is_approved=0 AND source="ai"', [], 0),
    ];
}

$text = Narrator::narrate($user, $facts);
echo json_encode(['text' => $text], JSON_UNESCAPED_UNICODE);
