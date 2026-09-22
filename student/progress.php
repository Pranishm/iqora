<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';

$user = require_login('student');
$uid  = (int)$user['id'];

$sum    = AnalysisEngine::summary($uid);
$report = AnalysisEngine::skillGapReport($uid);

// Group the report by subject.
$bySubject = [];
foreach ($report as $r) $bySubject[$r['subject_name']][] = $r;

// Accuracy over time, for the trend strip.
$timeline = q('SELECT qa.submitted_at, qa.accuracy, t.name AS topic_name
                 FROM quiz_attempts qa
                 JOIN quizzes qz ON qz.id = qa.quiz_id
                 LEFT JOIN topics t ON t.id = qz.topic_id
                WHERE qa.user_id=? AND qa.status="submitted"
                ORDER BY qa.submitted_at ASC', [$uid]);

layout_head('Progress Tracker', 'How well you know each topic, subject by subject.', $user);
?>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Topics Assessed</div>
    <div class="stat__value"><?= (int)$sum['assessed'] ?><small>/<?= (int)$sum['total_topics'] ?></small></div>
    <div class="stat__meta"><?= (int)$sum['total_topics'] - (int)$sum['assessed'] ?> still unassessed</div></div>
  <div class="stat weak"><div class="stat__label">Weak</div>
    <div class="stat__value"><?= (int)$sum['weak'] ?></div>
    <div class="stat__meta">below <?= WEAK_THRESHOLD ?>% mastery</div></div>
  <div class="stat moderate"><div class="stat__label">Moderate</div>
    <div class="stat__value"><?= (int)$sum['moderate'] ?></div>
    <div class="stat__meta"><?= WEAK_THRESHOLD ?>&ndash;<?= STRONG_THRESHOLD - 1 ?>% mastery</div></div>
  <div class="stat strong"><div class="stat__label">Strong</div>
    <div class="stat__value"><?= (int)$sum['strong'] ?></div>
    <div class="stat__meta"><?= STRONG_THRESHOLD ?>%+ mastery</div></div>
</div>

<?php if ($timeline): ?>
<div class="card mt1">
  <div class="card__head"><h2>Accuracy over time</h2>
    <span class="right muted small"><?= count($timeline) ?> attempts</span></div>
  <div style="display:flex; align-items:flex-end; gap:3px; height:130px; padding-top:.5rem">
    <?php foreach ($timeline as $t):
          $a = (float)$t['accuracy'];
          $cls = $a < WEAK_THRESHOLD ? 'var(--weak)' : ($a < STRONG_THRESHOLD ? 'var(--mod)' : 'var(--strong)'); ?>
      <div style="flex:1; min-width:6px; height:<?= max(3, $a) ?>%; background:<?= $cls ?>; border-radius:3px 3px 0 0"
           title="<?= e($t['topic_name'] ?? '') ?> - <?= number_format($a, 0) ?>% on <?= e(date('d M', strtotime((string)$t['submitted_at']))) ?>"></div>
    <?php endforeach; ?>
  </div>
  <div class="flex-between tiny muted mt1">
    <span><?= e(date('d M Y', strtotime((string)$timeline[0]['submitted_at']))) ?></span>
    <span>Hover a bar to see the topic and score</span>
    <span><?= e(date('d M Y', strtotime((string)end($timeline)['submitted_at']))) ?></span>
  </div>
</div>
<?php endif; ?>

<?php if (!$report): ?>
  <div class="card"><div class="empty">
    <div class="empty__ico"><?= icon('progress', 24) ?></div><h3>Nothing to track yet</h3>
    <p class="small">Take a topic quiz and your progress will start appearing here.</p>
    <a class="btn btn--sm" href="<?= e(base_url('student/quizzes.php')) ?>">Browse quizzes</a>
  </div></div>
<?php endif; ?>

<?php foreach ($bySubject as $subjectName => $rows):
      $avg = array_sum(array_map(static fn($r) => (float)$r['mastery_score'], $rows)) / count($rows); ?>
  <div class="card">
    <div class="card__head">
      <h2><?= e($subjectName) ?></h2>
      <span class="tag"><?= e($rows[0]['subject_code']) ?></span>
      <span class="right small muted">subject average <b><?= number_format($avg, 1) ?>%</b></span>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th style="width:26%">Topic</th>
            <th style="width:18%">Mastery</th>
            <th class="num">Accuracy</th><th class="num">Pace</th><th class="num">Consistency</th>
            <th class="num">Attempts</th><th>Trend</th><th>Status</th><th class="right"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><b><?= e($r['topic_name']) ?></b>
                <div class="tiny muted">last attempt <?= e(ago($r['last_attempt_at'])) ?></div></td>
            <td>
              <div class="meter-row">
                <div class="meter <?= e(status_class($r['status'])) ?>"><span style="width:<?= (float)$r['mastery_score'] ?>%"></span></div>
                <span class="val"><?= number_format((float)$r['mastery_score'], 0) ?>%</span>
              </div>
            </td>
            <td class="num"><?= number_format((float)$r['accuracy'], 0) ?>%</td>
            <td class="num"><?= number_format((float)$r['speed_index'], 0) ?>%</td>
            <td class="num"><?= number_format((float)$r['consistency'], 0) ?>%</td>
            <td class="num"><?= (int)$r['attempts'] ?></td>
            <td class="small muted"><?= e(trend_phrase((string)$r['trend'], 'label')) ?></td>
            <td><span class="chip <?= e(status_class($r['status'])) ?>"><?= e(ucfirst($r['status'])) ?></span></td>
            <td class="right">
              <a class="btn btn--sm btn--ghost" href="<?= e(base_url('student/resources.php?topic=' . (int)$r['topic_id'])) ?>">Study</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endforeach; ?>

<?php layout_foot();
