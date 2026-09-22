<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/PathGenerator.php';
require_once __DIR__ . '/../lib/Gamification.php';
require_once __DIR__ . '/../lib/LearnerProfile.php';

$user = require_login('teacher', 'admin');
$sid  = (int)($_GET['id'] ?? 0);

$student = q1('SELECT * FROM users WHERE id=? AND role="student"', [$sid]);
if (!$student) { flash('Student not found.', 'error'); redirect('teacher/faculty.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['reanalyse'])) {
        AnalysisEngine::analyseUser($sid);
        PathGenerator::generate($sid);
        log_activity((int)$user['id'], 'reanalyse_student', 'user', $sid);
        flash('Analysis and learning path regenerated for ' . $student['name'] . '.', 'success');
    } elseif (isset($_POST['nudge'])) {
        notify($sid, 'A note from ' . $user['name'],
               trim((string)$_POST['nudge']) ?: 'Please review your weak topics.', 'reminder', 'student/learning_path.php');
        flash('Note sent to ' . $student['name'] . '.', 'success');
    }
    redirect('teacher/student_detail.php?id=' . $sid);
}

$sum    = AnalysisEngine::summary($sid);
$report = AnalysisEngine::skillGapReport($sid);
$path   = PathGenerator::activePath($sid);
$pts    = Gamification::stats($sid);
$profile     = LearnerProfile::classify($sid);
$psig        = $profile['signals'];
$suggestions = LearnerProfile::suggestions($sid);
$subjects    = LearnerProfile::subjectBreakdown($sid);
$attempts = q('SELECT qa.*, t.name AS topic_name, s.code AS subject_code
                 FROM quiz_attempts qa
                 JOIN quizzes qz ON qz.id=qa.quiz_id
                 JOIN subjects s ON s.id=qz.subject_id
                 LEFT JOIN topics t ON t.id=qz.topic_id
                WHERE qa.user_id=? AND qa.status="submitted"
                ORDER BY qa.submitted_at DESC LIMIT 12', [$sid]);

layout_head($student['name'], ($student['roll_no'] ?: '') . ' - ' . ($student['department'] ?: ''), $user);
?>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Avg Mastery</div>
    <div class="stat__value"><?= number_format($sum['avg_mastery'], 1) ?><small>%</small></div>
    <div class="stat__meta"><?= (int)$sum['assessed'] ?> topics assessed</div></div>
  <div class="stat weak"><div class="stat__label">Weak Topics</div>
    <div class="stat__value"><?= (int)$sum['weak'] ?></div>
    <div class="stat__meta"><?= (int)$sum['moderate'] ?> moderate, <?= (int)$sum['strong'] ?> strong</div></div>
  <div class="stat"><div class="stat__label">Quizzes</div>
    <div class="stat__value"><?= (int)$sum['quizzes'] ?></div>
    <div class="stat__meta"><?= number_format($sum['avg_accuracy'], 1) ?>% avg accuracy</div></div>
  <div class="stat gold"><div class="stat__label">Engagement</div>
    <div class="stat__value">L<?= (int)$pts['level'] ?></div>
    <div class="stat__meta"><?= (int)$pts['points'] ?> pts &middot; <?= (int)$pts['streak_days'] ?>-day streak</div></div>
</div>

<?php if ($psig['topics'] > 0): ?>
<!-- ------------------------------------------------- AI analysis ------ -->
<div class="card mt2" style="border-left:3px solid var(--gold-500)">
  <div class="flex" style="align-items:flex-start; gap:var(--s5)">
    <div class="badge__ico" style="width:52px; height:52px; flex:0 0 52px">
      <?= icon($profile['icon'], 24) ?>
    </div>
    <div class="grow">
      <div class="eyebrow">Learning type</div>
      <h2 style="margin:var(--s1) 0 var(--s2)"><?= e($profile['label']) ?></h2>
      <p class="mb0"><?= e($profile['summary']) ?></p>
      <p class="small muted" style="margin-top:var(--s2)">
        <b>How to help <?= e(explode(' ', (string)$student['name'])[0]) ?>:</b> <?= e($profile['teaching']) ?>
      </p>
    </div>
  </div>

  <hr class="sep">

  <div class="grid c4 tight">
    <?php foreach ([
        ['Accuracy',    $psig['accuracy'],    'How often they answer correctly'],
        ['Pace',        $psig['pace'],        'Their speed against the expected time'],
        ['Consistency', $psig['consistency'], 'How steady their scores are'],
        ['Mastery',     $psig['mastery'],     'The three above, combined'],
      ] as [$lbl, $val, $help]):
      $c = $val < WEAK_THRESHOLD ? 'is-weak' : ($val < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
      <div>
        <div class="stat__label"><?= e($lbl) ?></div>
        <div class="meter-row" style="margin:var(--s2) 0 var(--s1)">
          <div class="meter <?= e($c) ?>"><span style="width:<?= (float)$val ?>%"></span></div>
          <span class="val"><?= number_format((float)$val, 0) ?>%</span>
        </div>
        <div class="tiny muted"><?= e($help) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- --------------------------------- weak topics, subject by subject --- -->
<?php foreach ($subjects as $sub):
      if ($sub['weak_count'] === 0) continue;
      $sAvg = (float)$sub['avg_mastery'];
      $sCls = $sAvg < WEAK_THRESHOLD ? 'is-weak' : ($sAvg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
  <div class="card">
    <div class="card__head">
      <h3><?= e($sub['subject_name']) ?></h3>
      <span class="tag"><?= e($sub['subject_code']) ?></span>
      <span class="chip <?= e($sCls) ?>"><?= number_format($sAvg, 0) ?>% average</span>
      <span class="right muted small">
        <?= (int)$sub['weak_count'] ?> weak of <?= e(count_phrase((int)$sub['assessed'], 'topic')) ?> tested
      </span>
    </div>
    <p class="small muted">Weak topics in teaching order &mdash; the first one is the place to start.</p>
    <?php foreach ($sub['weak'] as $i => $t): ?>
      <div class="step">
        <span class="step__num"><?= $i + 1 ?></span>
        <div class="step__body">
          <div class="step__title"><?= e($t['topic_name']) ?></div>
          <div class="step__meta">
            <span class="chip is-weak">Mastery <?= number_format((float)$t['mastery_score'], 0) ?>%</span>
            <span><?= number_format((float)$t['accuracy'], 0) ?>% correct</span>
            <span class="dim">&middot;</span><span><?= e(attempts_phrase((int)$t['attempts'])) ?></span>
            <span class="dim">&middot;</span><span><?= e(trend_phrase((string)$t['trend'], 'label')) ?></span>
          </div>
        </div>
        <div class="step__action">
          <a class="btn btn--sm btn--ghost"
             href="<?= e(base_url('teacher/resources.php')) ?>"><?= icon('book', 13) ?>Material</a>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
<?php endif; ?>

<div class="grid sidebar-right mt1">
  <div>
    <div class="card">
      <div class="card__head"><h2>Topic breakdown</h2>
        <span class="right muted small">Weakest first</span></div>
      <?php if (!$report): ?>
        <p class="muted small mb0">This student has not taken a quiz yet.</p>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Topic</th><th>Subject</th><th style="width:16%">Mastery</th>
            <th class="num">Accuracy</th><th class="num">Pace</th><th class="num">Consistency</th>
            <th class="num">Attempts</th><th>Trend</th><th>Status</th></tr></thead>
          <tbody>
          <?php foreach ($report as $r): ?>
            <tr>
              <td><b><?= e($r['topic_name']) ?></b></td>
              <td class="small muted"><?= e($r['subject_code']) ?></td>
              <td><div class="meter-row">
                <div class="meter <?= e(status_class($r['status'])) ?>"><span style="width:<?= (float)$r['mastery_score'] ?>%"></span></div>
                <span class="val"><?= number_format((float)$r['mastery_score'], 0) ?>%</span></div></td>
              <td class="num"><?= number_format((float)$r['accuracy'], 0) ?>%</td>
              <td class="num"><?= number_format((float)$r['speed_index'], 0) ?>%</td>
              <td class="num"><?= number_format((float)$r['consistency'], 0) ?>%</td>
              <td class="num"><?= (int)$r['attempts'] ?></td>
              <td class="small muted"><?= e(trend_phrase((string)$r['trend'], 'label')) ?></td>
              <td><span class="chip <?= e(status_class($r['status'])) ?>"><?= e(ucfirst($r['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card__head"><h2>Attempt history</h2></div>
      <?php if (!$attempts): ?>
        <p class="muted small mb0">No quiz attempts recorded.</p>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Topic</th><th class="num">Score</th><th class="num">Accuracy</th>
            <th class="num">Time</th><th>Submitted</th></tr></thead>
          <tbody>
          <?php foreach ($attempts as $a):
                $acc = (float)$a['accuracy'];
                $cls = $acc < WEAK_THRESHOLD ? 'is-weak' : ($acc < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
            <tr>
              <td class="small"><?= e($a['topic_name'] ?? '') ?> <span class="tiny muted"><?= e($a['subject_code']) ?></span></td>
              <td class="num"><?= (int)$a['score'] ?>/<?= (int)$a['total_marks'] ?></td>
              <td class="num"><span class="chip <?= e($cls) ?>"><?= number_format($acc, 0) ?>%</span></td>
              <td class="num mono"><?= e(mmss((int)$a['time_taken_sec'])) ?></td>
              <td class="small muted"><?= e(date('d M Y, H:i', strtotime((string)$a['submitted_at']))) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <div>
    <?php if ($suggestions): ?>
    <div class="card">
      <div class="card__head">
        <h3>Recommended for this student</h3>
        <span class="right muted small"><?= count($suggestions) ?></span>
      </div>
      <?php foreach ($suggestions as $i => $sg): ?>
        <div class="step" style="<?= $i === 0 ? 'padding-top:0' : '' ?>">
          <span class="step__num"><?= icon($sg['icon'], 15) ?></span>
          <div class="step__body">
            <div class="step__title"><?= e($sg['title']) ?></div>
            <div class="step__desc"><?= e($sg['detail']) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card__head"><h3>Current learning path</h3></div>
      <?php if (!$path): ?>
        <p class="muted small">This student has no learning path yet.</p>
      <?php else: ?>
        <div class="meter-row" style="margin-bottom:.6rem">
          <div class="meter gold"><span style="width:<?= (int)$path['progress_pct'] ?>%"></span></div>
          <span class="val"><?= (int)$path['progress_pct'] ?>%</span>
        </div>
        <p class="tiny muted"><?= e((string)$path['summary']) ?></p>
        <div class="tiny muted"><?= (int)$path['done_items'] ?> of <?= (int)$path['total_items'] ?> steps done,
          generated <?= e(ago($path['generated_at'])) ?></div>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Actions</h3></div>
      <form method="post">
        <?= csrf_field() ?>
        <button class="btn btn--ghost btn--block" name="reanalyse" value="1"><?= icon('refresh',15) ?>Rebuild analysis and path</button>
      </form>
      <hr class="sep">
      <form method="post">
        <?= csrf_field() ?>
        <div class="field">
          <label for="nudge">Send a note</label>
          <textarea class="input" id="nudge" name="nudge" rows="3"
                    placeholder="Focus on Normalization before the next test."></textarea>
        </div>
        <button class="btn btn--sm btn--block" type="submit">Send note</button>
      </form>
    </div>
  </div>
</div>

<?php layout_foot();
