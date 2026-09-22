<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/ClassAnalytics.php';

$user = require_login('admin');

$overview = ClassAnalytics::overview();
$types    = ClassAnalytics::learningTypes();
$health   = ClassAnalytics::contentHealth();
$eng      = ClassAnalytics::engagement();
$actions  = ClassAnalytics::systemRecommendations();
$rows     = ClassAnalytics::perStudent();

$inv = q1('SELECT
    (SELECT COUNT(*) FROM users WHERE role="teacher" AND is_active=1) AS teachers,
    (SELECT COUNT(*) FROM subjects)                                   AS subjects,
    (SELECT COUNT(*) FROM topics)                                     AS topics,
    (SELECT COUNT(*) FROM quizzes WHERE is_active=1)                  AS quizzes,
    (SELECT COUNT(*) FROM questions)                                  AS questions,
    (SELECT COUNT(*) FROM resources)                                  AS resources') ?? [];

layout_head('AI Analytics', 'Platform-wide performance, learning types and content coverage.', $user);
?>

<!-- --------------------------------------------------------- headline -- -->
<div class="grid c4">
  <div class="stat">
    <div class="stat__label">Students</div>
    <div class="stat__value"><?= (int)$overview['students'] ?></div>
    <?php $tn = (int)($inv['teachers'] ?? 0); ?>
    <div class="stat__meta"><?= (int)$overview['active_students'] ?> have attempted a quiz &middot;
         <?= $tn ?> teacher<?= $tn === 1 ? '' : 's' ?></div>
  </div>
  <div class="stat gold">
    <div class="stat__label">Average Marks</div>
    <div class="stat__value"><?= number_format($overview['avg_marks_pct'], 1) ?><small>%</small></div>
    <div class="stat__meta"><?= (int)$overview['marks_scored'] ?> of <?= (int)$overview['marks_possible'] ?> marks earned</div>
  </div>
  <div class="stat<?= $overview['participation'] < 60 ? ' weak' : ($overview['participation'] < 85 ? ' moderate' : ' strong') ?>">
    <div class="stat__label">Quiz Participation</div>
    <div class="stat__value"><?= number_format($overview['participation'], 0) ?><small>%</small></div>
    <div class="stat__meta"><?= e(count_phrase((int)$overview['attempts'], 'attempt')) ?>
         across <?= e(count_phrase((int)$overview['quizzes'], 'quiz', 'quizzes')) ?></div>
  </div>
  <div class="stat<?= $overview['avg_mastery'] < WEAK_THRESHOLD ? ' weak' : ($overview['avg_mastery'] < STRONG_THRESHOLD ? ' moderate' : ' strong') ?>">
    <div class="stat__label">Average Mastery</div>
    <div class="stat__value"><?= number_format($overview['avg_mastery'], 1) ?><small>%</small></div>
    <div class="stat__meta"><?= (int)$overview['weak'] ?> weak &middot; <?= (int)$overview['moderate'] ?> moderate &middot; <?= (int)$overview['strong'] ?> strong</div>
  </div>
</div>

<div class="grid sidebar-right mt2">
  <div>
    <!-- ------------------------------------------- learning types ---- -->
    <div class="card">
      <div class="card__head">
        <h2>Learning types across the platform</h2>
        <span class="right muted small">All <?= e(count_phrase((int)$overview['students'], 'student')) ?></span>
      </div>
      <p class="small muted">
        Derived from accuracy, pace, consistency and trend rather than marks alone, so two
        students on the same score can still be told apart.
      </p>
      <div class="grid c2 tight">
        <?php foreach ($types as $t): ?>
          <div style="border:1px solid var(--line-200); border-radius:var(--r-sm); padding:var(--s4)">
            <div class="flex" style="margin-bottom:var(--s2)">
              <span class="chip <?= $t['tone'] === 'none' ? 'is-none' : 'is-' . e($t['tone']) ?>">
                <?= icon($t['icon'], 13) ?><?= e($t['label']) ?>
              </span>
              <span class="right muted small" style="margin-left:auto">
                <b><?= (int)$t['count'] ?></b> student<?= (int)$t['count'] === 1 ? '' : 's' ?>
              </span>
            </div>
            <div class="small"><?= e($t['summary']) ?></div>
            <div class="tiny dim" style="margin-top:var(--s2)"><?= e(list_phrase($t['students'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- --------------------------------------------- content health -- -->
    <div class="card">
      <div class="card__head">
        <h2>Content coverage</h2>
        <span class="right muted small">Can each topic actually be assessed?</span>
      </div>
      <p class="small muted">
        A topic with no quiz produces no data, so it can never appear as a gap however badly
        students would do on it. A topic with no material means a learning path can only offer
        a re-test with nothing to study in between.
      </p>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Subject</th><th class="num">Topics</th><th class="num">With quiz</th>
            <th class="num">With material</th><th class="num">Questions</th>
            <th class="num">Assessed</th><th style="width:16%">Avg mastery</th></tr></thead>
          <tbody>
          <?php foreach ($health as $h):
                $avg  = (float)$h['avg_mastery'];
                $aCls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
                $full = (int)$h['with_quiz'] === (int)$h['topic_count'];
                $mat  = (int)$h['with_resource'] === (int)$h['topic_count']; ?>
            <tr>
              <td><div class="cell-title"><?= e($h['subject_name']) ?></div>
                  <div class="cell-sub"><?= e($h['subject_code']) ?></div></td>
              <td class="num"><?= (int)$h['topic_count'] ?></td>
              <td class="num"><span class="chip <?= $full ? 'is-strong' : 'is-weak' ?>">
                <?= (int)$h['with_quiz'] ?>/<?= (int)$h['topic_count'] ?></span></td>
              <td class="num"><span class="chip <?= $mat ? 'is-strong' : 'is-moderate' ?>">
                <?= (int)$h['with_resource'] ?>/<?= (int)$h['topic_count'] ?></span></td>
              <td class="num"><?= (int)$h['questions'] ?></td>
              <td class="num"><?= (int)$h['assessed'] ?></td>
              <td>
                <?php if ((int)$h['assessed'] > 0): ?>
                  <div class="meter-row">
                    <div class="meter <?= e($aCls) ?>"><span style="width:<?= $avg ?>%"></span></div>
                    <span class="val"><?= number_format($avg, 0) ?>%</span>
                  </div>
                <?php else: ?><span class="chip is-none">No data</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php
      $gaps = [];
      foreach ($health as $h) foreach ($h['gaps'] as $g) $gaps[] = $g + ['subject_code' => $h['subject_code']];
      if ($gaps): ?>
        <hr class="sep">
        <div class="tiny muted" style="margin-bottom:var(--s2)">Topics needing attention</div>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th>Topic</th><th>Subject</th><th class="num">Quizzes</th>
              <th class="num">Questions</th><th class="num">Material</th><th>Problem</th></tr></thead>
            <tbody>
            <?php foreach ($gaps as $g): ?>
              <tr>
                <td class="cell-title"><?= e($g['topic_name']) ?></td>
                <td class="small muted"><?= e($g['subject_code']) ?></td>
                <td class="num"><?= (int)$g['quizzes'] ?></td>
                <td class="num"><?= (int)$g['questions'] ?></td>
                <td class="num"><?= (int)$g['resources'] ?></td>
                <td>
                  <?php if (!$g['ready']): ?><span class="chip is-weak">Cannot be assessed</span>
                  <?php else: ?><span class="chip is-moderate">No study material</span><?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <!-- ------------------------------------------------- engagement -- -->
    <div class="card card--flush">
      <div class="card__pad">
        <div class="card__head" style="margin:0">
          <h2>Student engagement</h2>
          <span class="right muted small">Lowest marks first</span>
        </div>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Student</th><th>Learning type</th><th class="num">Marks</th>
            <th style="width:14%">Participation</th><th class="num">Weak</th><th>Last active</th></tr></thead>
          <tbody>
          <?php foreach ($rows as $r):
                $p    = $r['profile'];
                $mCls = $r['marks_pct'] < WEAK_THRESHOLD ? 'is-weak'
                      : ($r['marks_pct'] < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
                $pCls = $r['participation'] < 50 ? 'is-weak'
                      : ($r['participation'] < 80 ? 'is-moderate' : 'is-strong'); ?>
            <tr>
              <td><div class="flex">
                <span class="avatar sm"><?= e($r['avatar_seed'] ?: initials($r['name'])) ?></span>
                <div><div class="cell-title"><?= e($r['name']) ?></div>
                     <div class="cell-sub"><?= e((string)$r['roll_no']) ?></div></div>
              </div></td>
              <td><span class="chip <?= $p['tone'] === 'none' ? 'is-none' : 'is-' . e($p['tone']) ?>">
                <?= icon($p['icon'], 12) ?><?= e($p['label']) ?></span></td>
              <td class="num"><?php if ($r['attempts'] > 0): ?>
                <span class="chip <?= e($mCls) ?>"><?= number_format($r['marks_pct'], 0) ?>%</span>
                <?php else: ?><span class="dim">&mdash;</span><?php endif; ?></td>
              <td>
                <div class="meter-row">
                  <div class="meter <?= e($pCls) ?>"><span style="width:<?= (int)$r['participation'] ?>%"></span></div>
                  <span class="val"><?= (int)$r['participation'] ?>%</span>
                </div>
              </td>
              <td class="num"><?php if ($r['weak_count'] > 0): ?>
                <span class="chip is-weak"><?= (int)$r['weak_count'] ?></span>
                <?php else: ?><span class="dim">0</span><?php endif; ?></td>
              <td class="small muted"><?= e(ago($r['last_active'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- ------------------------------------------------ side column ---- -->
  <div>
    <div class="card">
      <div class="card__head">
        <h3>System recommendations</h3>
        <span class="right muted small"><?= count($actions) ?></span>
      </div>
      <?php foreach ($actions as $i => $a): ?>
        <div class="step" style="<?= $i === 0 ? 'padding-top:0' : '' ?>">
          <span class="step__num"><?= icon($a['icon'], 15) ?></span>
          <div class="step__body">
            <div class="step__title"><?= e($a['title']) ?></div>
            <div class="step__desc"><?= e($a['detail']) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Content inventory</h3></div>
      <?php foreach ([
          ['Subjects',  (int)($inv['subjects']  ?? 0)],
          ['Topics',    (int)($inv['topics']    ?? 0)],
          ['Quizzes',   (int)($inv['quizzes']   ?? 0)],
          ['Questions', (int)($inv['questions'] ?? 0)],
          ['Resources', (int)($inv['resources'] ?? 0)],
        ] as [$lbl, $val]): ?>
        <div class="lrow"><div class="lrow__body"><div class="lrow__title"><?= e($lbl) ?></div></div>
          <span class="chip neutral"><?= $val ?></span></div>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Where to look next</h3></div>
      <a class="btn btn--ghost btn--block" href="<?= e(base_url('teacher/analytics.php')) ?>"><?= icon('target',15) ?>Class analysis</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('teacher/heatmap.php')) ?>"><?= icon('grid',15) ?>Weak-topic heatmap</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('teacher/reports.php')) ?>"><?= icon('download',15) ?>Export report</a>
      <a class="btn btn--ghost btn--block mt1" href="<?= e(base_url('admin/subjects.php')) ?>"><?= icon('layers',15) ?>Subjects &amp; topics</a>
    </div>
  </div>
</div>

<?php layout_foot();
