<?php
/** Integration regressions. Creates isolated fixtures and always rolls them back. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/QuizService.php';

function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}
function rejects(callable $action, string $label): void {
    try { $action(); } catch (DomainException $e) { check(true, $label); return; }
    throw new RuntimeException('FAIL: ' . $label);
}

$pdo = db();
$pdo->beginTransaction();
try {
    $tag = bin2hex(random_bytes(6));
    qx('INSERT INTO users (name,email,password_hash,role,year_level) VALUES (?,?,?,"student",1)',
       ['Adaptive test', 'adaptive-' . $tag . '@example.invalid', password_hash('test-only-password', PASSWORD_DEFAULT)]);
    $uid = (int)$pdo->lastInsertId();
    qx('INSERT INTO users (name,email,password_hash,role,year_level) VALUES (?,?,?,"student",1)',
       ['Other test', 'other-' . $tag . '@example.invalid', password_hash('test-only-password', PASSWORD_DEFAULT)]);
    $other = (int)$pdo->lastInsertId();
    qx('INSERT INTO subjects (code,name,semester,year_level) VALUES (?,"Adaptive regression subject",1,1)', ['TEST-' . $tag]);
    $subject = (int)$pdo->lastInsertId();
    qx('INSERT INTO topics (subject_id,name,sequence) VALUES (?,"Regression topic",1)', [$subject]);
    $topic = (int)$pdo->lastInsertId();
    qx('INSERT INTO enrollments (user_id,subject_id,role_in) VALUES (?, ?, "student")', [$uid, $subject]);
    qx('INSERT INTO quizzes (subject_id,topic_id,title,time_limit_sec,is_active,is_diagnostic)
        VALUES (?, ?, "Regression quiz",600,1,1)', [$subject, $topic]);
    $quiz = (int)$pdo->lastInsertId();
    $right = [];
    foreach (['A' => 2, 'B' => 1, 'C' => 3, 'D' => 4] as $answer => $marks) {
        qx('INSERT INTO questions (quiz_id,topic_id,question_text,option_a,option_b,option_c,option_d,
                                   correct_option,marks,expected_sec)
            VALUES (?, ?, "Test question", "One", "Two", "Three", "Four", ?, ?, 45)',
           [$quiz, $topic, $answer, $marks]);
        $right[(int)$pdo->lastInsertId()] = $answer;
    }
    qx('INSERT INTO resources (topic_id,title,type,body,difficulty) VALUES (?,"Test note","note","Example study content","easy")', [$topic]);
    $resource = (int)$pdo->lastInsertId();
    $newAttempt = static function (int $who, int $seconds = 60, string $status = 'in_progress') use ($quiz, $pdo): int {
        qx('INSERT INTO quiz_attempts (user_id,quiz_id,total_marks,started_at,status)
            VALUES (?, ?, 10, DATE_SUB(NOW(), INTERVAL ? SECOND), ?)', [$who, $quiz, $seconds, $status]);
        return (int)$pdo->lastInsertId();
    };

    $attempt = $newAttempt($uid);
    $answers = array_fill_keys(array_keys($right), 'A');
    $malformedId = array_key_last($answers);
    $answers[$malformedId] = ['D'];
    $result = QuizService::submit($uid, $attempt, $answers, array_fill_keys(array_keys($right), 3600));
    check((int)$result['attempt']['score'] === 2 && (float)$result['attempt']['accuracy'] === 25.0,
          'Marks and topic accuracy are graded independently; malformed answers receive no credit');
    check(array_values($result['analysis'])[0]['status'] === 'weak', 'Low accuracy identifies a topic gap');
    check((int)qv('SELECT SUM(time_taken_sec) FROM attempt_answers WHERE attempt_id=?', [$attempt]) === (int)$result['attempt']['time_taken_sec'],
          'Inflated browser question timings cannot exceed the server-recorded duration');
    $path = PathGenerator::activePath($uid);
    check($path !== null && count($path['items']) === 2, 'A weak result automatically creates study and retest steps');
    $study = array_values(array_filter($path['items'], static fn($i) => (int)$i['resource_id'] === $resource))[0];
    $retest = array_values(array_filter($path['items'], static fn($i) => $i['quiz_id'] !== null))[0];
    rejects(static fn() => PathGenerator::completeItem($uid, (int)$retest['id']), 'A retest cannot be manually marked complete');
    rejects(static fn() => PathGenerator::completeItem($other, (int)$study['id']), 'Another student cannot complete a study step');
    PathGenerator::completeItem($uid, (int)$study['id']);
    $pathCount = (int)qv('SELECT COUNT(*) FROM learning_paths WHERE user_id=?', [$uid]);
    $points = (int)qv('SELECT points FROM user_points WHERE user_id=?', [$uid]);
    $again = QuizService::submit($uid, $attempt, $right, []);
    check($again['already_submitted'] && (int)$again['attempt']['score'] === 2,
          'Resubmission cannot replace an already graded answer set');
    check((int)qv('SELECT points FROM user_points WHERE user_id=?', [$uid]) === $points
          && (int)qv('SELECT COUNT(*) FROM learning_paths WHERE user_id=?', [$uid]) === $pathCount,
          'Resubmission cannot duplicate rewards or learning paths');

    PathGenerator::generate($uid);
    $newPath = PathGenerator::activePath($uid);
    $carried = array_values(array_filter($newPath['items'], static fn($i) => (int)$i['resource_id'] === $resource))[0];
    check($carried['status'] === 'done' && $carried['completed_at'] !== null,
          'Regeneration preserves completed resources and their completion times');
    rejects(static fn() => PathGenerator::completeItem($uid, (int)$study['id']), 'Archived path items cannot be modified');

    // An old open quiz cannot count as the fresh retest on a later study plan.
    $oldAttempt = $newAttempt($uid, 60);
    qx('UPDATE quiz_attempts SET status="submitted",accuracy=100,submitted_at=NOW() WHERE id=?', [$oldAttempt]);
    PathGenerator::recordAttempt($uid, ['id' => $oldAttempt]);
    check((int)qv('SELECT COUNT(*) FROM learning_path_items WHERE path_id=? AND quiz_id IS NOT NULL AND status="done"', [$newPath['id']]) === 0,
          'A quiz started before the plan cannot complete its fresh retest');
    qx('DELETE FROM quiz_attempts WHERE id=?', [$oldAttempt]);

    $newRetest = $newAttempt($uid, 0);
    $passed = QuizService::submit($uid, $newRetest, $right, []);
    check((int)qv('SELECT COUNT(*) FROM learning_path_items WHERE path_id=? AND quiz_id=? AND status="done"', [$newPath['id'], $quiz]) === 1,
          'A successful, saved retest completes its matching quiz step automatically');
    check(qv('SELECT status FROM learning_paths WHERE id=?', [$newPath['id']]) === 'completed',
          'The previous path completes after its resources and successful retest are finished');

    for ($i = 0; $i < 8 && qv('SELECT status FROM topic_performance WHERE user_id=? AND topic_id=?', [$uid, $topic]) !== 'strong'; $i++) {
        QuizService::submit($uid, $newAttempt($uid, 0), $right, []);
    }
    check(qv('SELECT status FROM topic_performance WHERE user_id=? AND topic_id=?', [$uid, $topic]) === 'strong',
          'Repeated successful practice improves the topic to strong');
    check(PathGenerator::activePath($uid) === null, 'No obsolete weak-topic path remains after mastery');

    $unauthorised = $newAttempt($other);
    rejects(static fn() => QuizService::submit($other, $unauthorised, $right, []), 'Enrollment is enforced even for a directly submitted attempt');
    rejects(static fn() => QuizService::submit($other, $attempt, $right, []), 'Attempt ownership is enforced');
    $abandoned = $newAttempt($uid, 60, 'abandoned');
    rejects(static fn() => QuizService::submit($uid, $abandoned, $right, []), 'Abandoned attempts cannot be graded');
    $expired = $newAttempt($uid, 700);
    rejects(static fn() => QuizService::submit($uid, $expired, $right, []), 'The server rejects submissions outside the quiz deadline');
    $withdrawn = $newAttempt($uid);
    qx('UPDATE quizzes SET is_active=0 WHERE id=?', [$quiz]);
    rejects(static fn() => QuizService::submit($uid, $withdrawn, $right, []), 'An unpublished quiz cannot receive a new result');
    check($pdo->inTransaction(), 'Services respect the caller transaction so fixtures can be rolled back');
    echo "Adaptive assessment regressions passed. Fixture changes will be rolled back.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
