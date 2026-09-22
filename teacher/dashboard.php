<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/Leaderboard.php';

$user = require_login('teacher', 'admin');

$totals = q1('SELECT
        (SELECT COUNT(*) FROM users WHERE role="student" AND is_active=1)              AS students,
        (SELECT COUNT(*) FROM quiz_attempts WHERE status="submitted")                  AS attempts,
        (SELECT COUNT(*) FROM topic_performance WHERE status="weak")                   AS weak_records,
        (SELECT COALESCE(ROUND(AVG(mastery_score),1),0) FROM topic_performance
          WHERE status<>"unassessed")                                                  AS avg_mastery,
        (SELECT COUNT(*) FROM learning_paths WHERE status="active")                    AS active_paths') ?? [];

$heat = AnalysisEngine::classHeatmap();
// Topics the cohort struggles with most.
$problem = array_values(array_filter($heat, static fn($h) => (int)$h['assessed_students'] > 0));
usort($problem, static fn($a, $b) => [$a['avg_mastery'], -$a['weak_students']] <=> [$b['avg_mastery'], -$b['weak_students']]);

$strugglers = q('SELECT u.id, u.name, u.roll_no, u.avatar_seed,
                        COUNT(tp.id)                               AS assessed,
                        SUM(tp.status="weak")                      AS weak,
                        COALESCE(ROUND(AVG(tp.mastery_score),1),0) AS avg_mastery,
                        (SELECT COUNT(*) FROM quiz_attempts qa
                          WHERE qa.user_id=u.id AND qa.status="submitted") AS attempts
                   FROM users u
                   LEFT JOIN topic_performance tp ON tp.user_id=u.id AND tp.status<>"unassessed"
                  WHERE u.role="student" AND u.is_active=1
                  GROUP BY u.id, u.name, u.roll_no, u.avatar_seed
                  HAVING assessed > 0
                  ORDER BY avg_mastery ASC LIMIT 6');

$recent = q('SELECT qa.*, u.name AS student, t.name AS topic_name, s.code AS subject_code
               FROM quiz_attempts qa
               JOIN users u    ON u.id = qa.user_id
               JOIN quizzes qz ON qz.id = qa.quiz_id
               JOIN subjects s ON s.id = qz.subject_id
               LEFT JOIN topics t ON t.id = qz.topic_id
              WHERE qa.status="submitted"
              ORDER BY qa.submitted_at DESC LIMIT 8');

layout_head('Teacher Dashboard', 'How the whole class is performing, topic by topic.', $user);
?>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Active Students</div>
    <div class="stat__value"><?= (int)($totals['students'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($totals['active_paths'] ?? 0) ?> with an active learning path</div></div>
  <div class="stat"><div class="stat__label">Quiz Attempts</div>
    <div class="stat__value"><?= (int)($totals['attempts'] ?? 0) ?></div>
    <div class="stat__meta">finished across all topics</div></div>
  <div class="stat weak"><div class="stat__label">Weak Records</div>
    <div class="stat__value"><?= (int)($totals['weak_records'] ?? 0) ?></div>
    <div class="stat__meta">a student rated weak on a topic</div></div>
  <div class="stat gold"><div class="stat__label">Cohort Mastery</div>
    <div class="stat__value"><?= number_format((float)($totals['avg_mastery'] ?? 0), 1) ?><small>%</small></div>
    <div class="stat__meta">averaged over every topic assessed</div></div>
</div>

<div class="grid sidebar-right mt1">
  <div>
    <div class="card">
      <div class="card__head">
        <h2>Topics the class finds hardest</h2>
        <span class="right"><a class="small" href="<?= e(base_url('teacher/heatmap.php')) ?>">Full heatmap</a></span>
      </div>
      <?php if (!$problem): ?>
        <p class="muted small mb0">No students have taken a quiz yet.</p>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Topic</th><th>Subject</th><th style="width:20%">Cohort mastery</th>
            <th class="num">Weak</th><th class="num">Moderate</th><th class="num">Strong</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($problem, 0, 8) as $h):
                $avg = (float)$h['avg_mastery'];
                $cls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
            <tr>
              <td><b><?= e($h['topic_name']) ?></b></td>
              <td class="small muted"><?= e($h['subject_code']) ?></td>
              <td>
                <div class="meter-row">
                  <div class="meter <?= e($cls) ?>"><span style="width:<?= $avg ?>%"></span></div>
                  <span class="val"><?= number_format($avg, 0) ?>%</span>
                </div>
              </td>
              <td class="num"><?php if ((int)$h['weak_students'] > 0): ?>
                <span class="chip is-weak"><?= (int)$h['weak_students'] ?></span>
              <?php else: ?><span class="dim">0</span><?php endif; ?></td>
              <td class="num"><?= (int)$h['moderate_students'] ?></td>
              <td class="num"><?= (int)$h['strong_students'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card__head"><h2>Recent submissions</h2></div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Student</th><th>Topic</th><th class="num">Score</th><th class="num">Accuracy</th><th>When</th></tr></thead>
          <tbody>
          <?php foreach ($recent as $r):
                $acc = (float)$r['accuracy'];
                $cls = $acc < WEAK_THRESHOLD ? 'is-weak' : ($acc < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
            <tr>
              <td><a href="<?= e(base_url('teacher/student_detail.php?id=' . (int)$r['user_id'])) ?>"><?= e($r['student']) ?></a></td>
              <td class="small"><?= e($r['topic_name'] ?? '') ?> <span class="tiny muted"><?= e($r['subject_code']) ?></span></td>
              <td class="num"><?= (int)$r['score'] ?>/<?= (int)$r['total_marks'] ?></td>
              <td class="num"><span class="chip <?= e($cls) ?>"><?= number_format($acc, 0) ?>%</span></td>
              <td class="small muted"><?= e(ago($r['submitted_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="card__head"><h3>Students needing attention</h3></div>
      <?php foreach ($strugglers as $s):
            $avg = (float)$s['avg_mastery'];
            $cls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
        <a class="lrow" href="<?= e(base_url('teacher/student_detail.php?id=' . (int)$s['id'])) ?>">
          <span class="avatar sm"><?= e($s['avatar_seed'] ?: initials($s['name'])) ?></span>
          <div class="lrow__body">
            <div class="lrow__title"><?= e($s['name']) ?></div>
            <div class="lrow__meta"><?= e((string)$s['roll_no']) ?> &middot; <?= (int)$s['weak'] ?> weak topics</div>
          </div>
          <span class="chip <?= e($cls) ?>"><?= number_format($avg, 0) ?>%</span>
        </a>
      <?php endforeach; ?>
      <a class="btn btn--ghost btn--block mt2" href="<?= e(base_url('teacher/faculty.php')) ?>"><?= icon('users',15) ?>Faculty Desk</a>
    </div>

    <div class="card">
      <div class="card__head"><h3>Top Performers (Leaderboard)</h3></div>
      <?php foreach ([1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year'] as $y => $yName):
            $top_students = Leaderboard::forYear($y, null, 3);
            if ($top_students): ?>
        <div style="margin-bottom: var(--s3);">
          <div class="eyebrow" style="margin-bottom: var(--s1);"><?= $yName ?></div>
          <?php foreach ($top_students as $idx => $ts):
                $m = Leaderboard::medal((int)$ts['rank']); ?>
            <a class="lrow" href="<?= e(base_url('teacher/student_detail.php?id=' . (int)$ts['user_id'])) ?>">
              <span class="avatar sm <?= e($m['class']) ?>"><?= e($ts['avatar_seed'] ?: initials($ts['name'])) ?></span>
              <div class="lrow__body">
                <div class="lrow__title"><?= e($ts['name']) ?></div>
                <div class="lrow__meta"><?= (int)$ts['score'] ?> marks &middot; <?= number_format((float)$ts['accuracy'], 0) ?>% correct</div>
              </div>
              <span class="chip <?= e($m['class']) ?>"><?= e($m['label']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; endforeach; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Quick actions</h3></div>
      <a class="btn btn--ghost btn--block" href="<?= e(base_url('teacher/analytics.php')) ?>"><?= icon('target',15) ?>Class analysis</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('teacher/heatmap.php')) ?>"><?= icon('grid',15) ?>Weak-topic heatmap</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('teacher/quizzes.php')) ?>"><?= icon('edit',15) ?>Manage quizzes</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('teacher/reports.php')) ?>"><?= icon('download',15) ?>Generate report</a>
    </div>
  </div>
</div>

<?php layout_foot();
