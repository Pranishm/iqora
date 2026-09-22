<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';

$user = require_login('student');
$uid  = (int)$user['id'];
$id   = (int)($_GET['id'] ?? 0);

$attempt = q1('SELECT qa.*, qz.title, qz.time_limit_sec, qz.topic_id,
                      t.name AS topic_name, s.name AS subject_name, s.code AS subject_code
                 FROM quiz_attempts qa
                 JOIN quizzes qz ON qz.id = qa.quiz_id
                 JOIN topics   t ON t.id = qz.topic_id
                 JOIN subjects s ON s.id = qz.subject_id
                WHERE qa.id=? AND qa.user_id=? AND qa.status="submitted"', [$id, $uid]);
if (!$attempt) { flash('Result not found.', 'error'); redirect('student/results.php'); }

$rows = q('SELECT aa.*, qn.question_text, qn.option_a, qn.option_b, qn.option_c, qn.option_d,
                  qn.correct_option, qn.explanation, qn.marks, qn.expected_sec
             FROM attempt_answers aa
             JOIN questions qn ON qn.id = aa.question_id
            WHERE aa.attempt_id = ? ORDER BY aa.id', [$id]);

$perf = q1('SELECT * FROM topic_performance WHERE user_id=? AND topic_id=?', [$uid, (int)$attempt['topic_id']]);
$acc  = (float)$attempt['accuracy'];
$accCls = $acc < WEAK_THRESHOLD ? 'weak' : ($acc < STRONG_THRESHOLD ? 'moderate' : 'strong');

layout_head('Result: ' . $attempt['topic_name'],
            $attempt['subject_code'] . ' - submitted ' . date('d M Y, H:i', strtotime((string)$attempt['submitted_at'])),
            $user);
?>

<div class="grid c4">
  <div class="stat <?= e($accCls) ?>">
    <div class="stat__label">Score</div>
    <div class="stat__value"><?= (int)$attempt['score'] ?><small>/<?= (int)$attempt['total_marks'] ?></small></div>
    <div class="stat__meta">marks earned, <?= number_format($acc, 0) ?>% correct</div>
  </div>
  <div class="stat">
    <div class="stat__label">Time Taken</div>
    <div class="stat__value" style="font-size:1.5rem"><?= e(mmss((int)$attempt['time_taken_sec'])) ?></div>
    <div class="stat__meta">out of <?= e(mmss((int)$attempt['time_limit_sec'])) ?> allowed</div>
  </div>
  <div class="stat <?= $perf ? e($perf['status']) : '' ?>">
    <div class="stat__label">Topic Mastery</div>
    <div class="stat__value"><?= $perf ? number_format((float)$perf['mastery_score'], 0) : '--' ?><small>%</small></div>
    <div class="stat__meta"><?= $perf
        ? e(status_label((string)$perf['status'])) . ' &middot; ' . e(trend_phrase((string)$perf['trend'], 'label'))
        : 'Not analysed yet' ?></div>
  </div>
  <div class="stat gold">
    <div class="stat__label">Questions Right</div>
    <div class="stat__value"><?= count(array_filter($rows, static fn($r) => (int)$r['is_correct'] === 1)) ?><small>/<?= count($rows) ?></small></div>
    <div class="stat__meta">questions answered correctly</div>
  </div>
</div>

<?php if ($perf): ?>
<div class="card mt1">
  <div class="card__head"><h2>What this result tells us</h2></div>
  <div class="grid c4" style="gap:.8rem">
    <div>
      <div class="stat__label">Accuracy</div>
      <div class="meter-row mt1"><div class="meter is-<?= e($perf['status']) ?>"><span style="width:<?= (float)$perf['accuracy'] ?>%"></span></div><span class="val"><?= number_format((float)$perf['accuracy'], 0) ?>%</span></div>
    </div>
    <div>
      <div class="stat__label">Pace</div>
      <div class="meter-row mt1"><div class="meter"><span style="width:<?= (float)$perf['speed_index'] ?>%"></span></div><span class="val"><?= number_format((float)$perf['speed_index'], 0) ?>%</span></div>
      <div class="tiny muted"><?= number_format((float)$perf['avg_time_sec'], 0) ?>s per question on average</div>
    </div>
    <div>
      <div class="stat__label">Consistency</div>
      <div class="meter-row mt1"><div class="meter"><span style="width:<?= (float)$perf['consistency'] ?>%"></span></div><span class="val"><?= number_format((float)$perf['consistency'], 0) ?>%</span></div>
      <div class="tiny muted">across <?= e(attempts_phrase((int)$perf['attempts'])) ?></div>
    </div>
    <div>
      <div class="stat__label">Overall mastery</div>
      <div class="meter-row mt1"><div class="meter is-<?= e($perf['status']) ?>"><span style="width:<?= (float)$perf['mastery_score'] ?>%"></span></div><span class="val"><?= number_format((float)$perf['mastery_score'], 0) ?>%</span></div>
      <div class="tiny muted"><?= e(trend_phrase((string)$perf['trend'], 'label')) ?></div>
    </div>
  </div>
  <hr class="sep">
  <p class="small muted mb0">
    Your mastery score starts from how many answers you got right. It is then reduced if you
    were slow, inconsistent between attempts, or scoring worse over time &mdash; so answering
    quickly can never make up for answering wrongly. Under <?= WEAK_THRESHOLD ?>% counts as weak,
    <?= STRONG_THRESHOLD ?>% or more counts as strong.
    <?php if ($perf['status'] === 'weak'): ?>
      This topic is now at the top of your
      <a href="<?= e(base_url('student/learning_path.php')) ?>">learning path</a>.
    <?php endif; ?>
  </p>
</div>
<?php endif; ?>

<div class="card mt1">
  <div class="card__head"><h2>Question review</h2><span class="right muted small">Your answer next to the correct one</span></div>

  <?php foreach ($rows as $i => $r):
        $picked  = $r['selected_option'];
        $correct = strtoupper((string)$r['correct_option']);
        $slow    = (int)$r['time_taken_sec'] > (int)$r['expected_sec']; ?>
    <div class="review-q">
      <div class="flex-between" style="margin-bottom:var(--s2)">
        <span class="tag">Q<?= $i + 1 ?></span>
        <div class="flex">
          <span class="tiny muted">
            You took <?= (int)$r['time_taken_sec'] ?>s<?= $slow ? ', longer than the ' : ', within the ' ?><?= (int)$r['expected_sec'] ?>s expected
          </span>
          <span class="chip <?= (int)$r['is_correct'] === 1 ? 'is-strong' : 'is-weak' ?>">
            <?= (int)$r['is_correct'] === 1 ? 'Correct' : ($picked === null ? 'Not answered' : 'Incorrect') ?>
          </span>
        </div>
      </div>
      <div class="q-text" style="font-size:.95rem"><?= e($r['question_text']) ?></div>

      <?php foreach (['A' => 'option_a', 'B' => 'option_b', 'C' => 'option_c', 'D' => 'option_d'] as $k => $col):
            $cls = '';
            if ($k === $correct)                       $cls = 'correct';
            elseif ($picked === $k)                    $cls = 'wrong'; ?>
        <div class="opt static <?= e($cls) ?>">
          <span class="key"><?= e($k) ?>.</span>
          <span><?= e($r[$col]) ?></span>
          <?php if ($k === $correct): ?><span class="chip is-strong" style="margin-left:auto">Correct answer</span>
          <?php elseif ($picked === $k): ?><span class="chip is-weak" style="margin-left:auto">You chose this</span><?php endif; ?>
        </div>
      <?php endforeach; ?>

      <?php if (!empty($r['explanation'])): ?>
        <div class="alert alert--info" style="margin:var(--s3) 0 0">
          <?= icon('alert', 15) ?><div><b>Why:</b> <?= e($r['explanation']) ?></div>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <div class="btn-row mt2">
    <a class="btn btn--ghost btn--sm" href="<?= e(base_url('student/results.php')) ?>"><?= icon('results',14) ?>All results</a>
    <a class="btn btn--sm" href="<?= e(base_url('student/learning_path.php')) ?>"><?= icon('path',14) ?>Open learning path</a>
    <a class="btn btn--gold btn--sm" href="<?= e(base_url('student/quiz.php?id=' . (int)$attempt['quiz_id'])) ?>"><?= icon('refresh',14) ?>Retake this quiz</a>
  </div>
</div>

<?php layout_foot();
