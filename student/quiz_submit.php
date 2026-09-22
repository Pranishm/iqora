<?php
/**
 * Quiz & Evaluation service.
 *
 * Grades the attempt, stores the per-question signals the analysis engine needs
 * (correctness + time taken), then runs the full downstream chain:
 * AI analysis -> learning path regeneration -> gamification.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../lib/QuizService.php';

$user = require_login('student');
$uid = (int)$user['id'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('student/quizzes.php');
csrf_check();
$attemptId = (int)($_POST['attempt_id'] ?? 0);
$answers = is_array($_POST['answer'] ?? null) ? $_POST['answer'] : [];
$times = is_array($_POST['time'] ?? null) ? $_POST['time'] : [];
try {
    $result = QuizService::submit($uid, $attemptId, $answers, $times);
} catch (DomainException $ex) {
    flash($ex->getMessage(), 'error');
    redirect('student/quizzes.php');
} catch (Throwable $ex) {
    error_log('HexMind quiz submission failed: ' . $ex->getMessage());
    flash('Your quiz could not be saved. Please try submitting again.', 'error');
    redirect('student/quizzes.php');
}
if (!$result['already_submitted']) {
    $fresh = $result['attempt'];
    flash(sprintf('You scored %d out of %d (%.0f%%). Your topic analysis and study plan have been updated.',
                  (int)$fresh['score'], (int)$fresh['total_marks'], (float)$fresh['accuracy']),
          (float)$fresh['accuracy'] < WEAK_THRESHOLD ? 'warning' : 'success');
    if ($result['reward']['badges']) {
        flash(sprintf('You unlocked %s: %s.',
            count($result['reward']['badges']) === 1 ? 'a new badge' : 'new badges',
            list_phrase(array_column($result['reward']['badges'], 'name'))), 'success');
    }
}
redirect('student/result_detail.php?id=' . $attemptId);
