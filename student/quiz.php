<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';

$user = require_login('student');
$uid  = (int)$user['id'];
$quizId = (int)($_GET['id'] ?? 0);

$quiz = q1('SELECT qz.*, t.name AS topic_name, s.name AS subject_name, s.code AS subject_code
              FROM quizzes qz
              LEFT JOIN topics t ON t.id = qz.topic_id
              JOIN subjects s ON s.id = qz.subject_id
             WHERE qz.id = ? AND qz.is_active = 1
               AND (qz.opens_on IS NULL OR qz.opens_on <= CURDATE())
               AND (qz.closes_on IS NULL OR qz.closes_on >= CURDATE())
               AND EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id=?
                            AND e.subject_id=qz.subject_id AND e.role_in="student")', [$quizId, $uid]);
if (!$quiz) { flash('That quiz is not available.', 'error'); redirect('student/quizzes.php'); }

$questions = q('SELECT id, question_text, option_a, option_b, option_c, option_d, marks, expected_sec
                  FROM questions WHERE quiz_id = ? ORDER BY id', [$quizId]);
if (!$questions) { flash('That quiz has no questions yet.', 'warning'); redirect('student/quizzes.php'); }

// Reopening an active quiz keeps its server start time and cannot extend
// the deadline. Serialize creation with submissions and other tabs.
$totalMarks = array_sum(array_map(static fn($q) => max(0, (int)$q['marks']), $questions));
$pdo = db();
$pdo->beginTransaction();
try {
    q1('SELECT id FROM users WHERE id=? FOR UPDATE', [$uid]);
    qx('UPDATE quiz_attempts SET status="abandoned"
         WHERE user_id=? AND quiz_id=? AND status="in_progress"
           AND TIMESTAMPDIFF(SECOND, started_at, NOW())>?',
       [$uid, $quizId, max(0, (int)$quiz['time_limit_sec']) + 30]);
    $active = q1('SELECT id, GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, NOW())) AS elapsed
                   FROM quiz_attempts WHERE user_id=? AND quiz_id=? AND status="in_progress"
                  ORDER BY id DESC LIMIT 1 FOR UPDATE', [$uid, $quizId]);
    if ($active) {
        $attemptId = (int)$active['id'];
        $remaining = max(1, (int)$quiz['time_limit_sec'] - (int)$active['elapsed']);
    } else {
        qx('INSERT INTO quiz_attempts (user_id, quiz_id, total_marks, status) VALUES (?,?,?,"in_progress")',
           [$uid, $quizId, $totalMarks]);
        $attemptId = (int)$pdo->lastInsertId();
        $remaining = (int)$quiz['time_limit_sec'];
        log_activity($uid, 'quiz_started', 'quiz', $quizId, $quiz['title']);
    }
    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('HexMind quiz start failed: ' . $ex->getMessage());
    flash('The quiz could not be started. Please try again.', 'error');
    redirect('student/quizzes.php');
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($quiz['title']) ?> &middot; <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(base_url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/workspace.css')) ?>">
</head>
<body class="quiz-page">
<div class="main">
  <header class="topbar">
    <a class="flex" href="<?= e(base_url('student/quizzes.php')) ?>" style="color:var(--ink-400)"
       title="Leave the quiz"><?= icon('logout', 18) ?></a>
    <div class="grow">
      <h1><?= e($quiz['topic_name'] ?: $quiz['title']) ?></h1>
      <div class="sub"><?= e($quiz['subject_code']) ?> &middot; <?= e($quiz['subject_name']) ?> &middot;
           <?= count($questions) ?> questions &middot; <?= (int)$totalMarks ?> marks</div>
    </div>
    <div class="topbar__right">
      <div class="right">
        <div class="eyebrow">Time remaining</div>
        <div class="timer" id="timer">--:--</div>
      </div>
    </div>
  </header>

  <main class="content quiz-shell">
    <form method="post" action="<?= e(base_url('student/quiz_submit.php')) ?>" id="quizForm">
      <?= csrf_field() ?>
      <input type="hidden" name="attempt_id" value="<?= (int)$attemptId ?>">
      <input type="hidden" name="elapsed"    id="elapsed" value="0">

      <div class="card">
        <div class="flex-between wrap">
          <div class="q-nav" id="qnav"></div>
          <div class="small muted"><b id="answeredCount">0</b> of <?= count($questions) ?> answered</div>
        </div>
      </div>

      <?php foreach ($questions as $i => $qn): ?>
        <section class="q-card q-slide" data-index="<?= $i ?>" <?= $i > 0 ? 'hidden' : '' ?>>
          <div class="flex-between">
            <span class="eyebrow">Question <?= $i + 1 ?> of <?= count($questions) ?></span>
            <span class="tag"><?= (int)$qn['marks'] ?> mark<?= (int)$qn['marks'] === 1 ? '' : 's' ?></span>
          </div>
          <div class="q-text"><?= e($qn['question_text']) ?></div>
          <input type="hidden" name="time[<?= (int)$qn['id'] ?>]" class="q-time" value="0">
          <?php foreach (['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D'] as $k => $label): ?>
            <label class="opt">
              <input type="radio" name="answer[<?= (int)$qn['id'] ?>]" value="<?= e(strtoupper($k)) ?>">
              <span class="key"><?= e($label) ?>.</span>
              <span><?= e($qn['option_' . $k]) ?></span>
            </label>
          <?php endforeach; ?>

          <div class="flex-between mt2">
            <button type="button" class="btn btn--ghost js-prev" <?= $i === 0 ? 'disabled' : '' ?>>Previous</button>
            <?php if ($i === count($questions) - 1): ?>
              <button type="submit" class="btn btn--gold" id="submitBtn"><?= icon('check',15) ?>Submit &amp; analyse</button>
            <?php else: ?>
              <button type="button" class="btn js-next">Next question<?= icon('chevron',14) ?></button>
            <?php endif; ?>
          </div>
        </section>
      <?php endforeach; ?>

      <div class="card center">
        <p class="small muted">
          You can revisit any question using the navigator above. The quiz submits automatically
          when the timer runs out.
        </p>
        <button type="submit" class="btn"><?= icon('check',15) ?>Submit &amp; analyse</button>
      </div>
    </form>
  </main>
</div>

<script>
window.HEXMIND_QUIZ = { limit: <?= $remaining ?> };
</script>
<script src="<?= e(base_url('assets/js/quiz.js')) ?>"></script>
</body>
</html>
