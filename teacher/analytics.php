<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/ClassAnalytics.php';

$user      = require_login('teacher', 'admin');
$subjectId = (int)($_GET['subject'] ?? 0);
$sid       = $subjectId ?: null;

$subjects  = q('SELECT * FROM subjects ORDER BY code');
$overview  = ClassAnalytics::overview($sid);
$types     = ClassAnalytics::learningTypes($sid);
$rows      = ClassAnalytics::perStudent($sid);
$bySubject = ClassAnalytics::weakTopicsBySubject($sid);
$actions   = ClassAnalytics::recommendations($sid);

layout_head('Class Analysis', 'Marks, participation and learning types across the whole class.', $user);
?>

<div class="card">
  <form method="get" class="toolbar">
    <div class="grow" style="max-width:340px">
      <label class="form-label" for="subject">Subject</label>
      <select class="input" id="subject" name="subject" onchange="this.form.submit()">
        <option value="0">All subjects</option>
        <?php foreach ($subjects as $s): ?>
          <option value="<?= (int)$s['id'] ?>" <?= $subjectId === (int)$s['id'] ? 'selected' : '' ?>>
            <?= e($s['code']) ?> &mdash; <?= e($s['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="btn-row">
      <a class="btn btn--ghost" href="<?= e(base_url('teacher/heatmap.php?subject=' . $subjectId)) ?>"><?= icon('grid',15) ?>Heatmap</a>
      <a class="btn btn--ghost" href="<?= e(base_url('teacher/reports.php?subject=' . $subjectId)) ?>"><?= icon('download',15) ?>Export</a>
      <button type="button" class="btn btn--ghost" onclick="window.print()"><?= icon('results',15) ?>Print</button>
    </div>
  </form>
</div>

<!-- ------------------------------------------------------- headline ----- -->
<div class="grid c4">
  <div class="stat">
    <div class="stat__label">Students</div>
    <div class="stat__value"><?= (int)$overview['students'] ?></div>
    <div class="stat__meta"><?= (int)$overview['active_students'] ?> have attempted a quiz</div>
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
    <!-- --------------------------------------------- learning types --- -->
    <div class="card">
      <div class="card__head">
        <h2>Learning types in this class</h2>
        <span class="right muted small">Based on accuracy, pace, consistency and trend</span>
      </div>
      <p class="small muted">
        Two students on the same mark can need opposite help. A student answering in half the
        expected time and getting things wrong needs to slow down; one taking twice as long and
        still missing them needs the fundamentals re-taught.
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
            <div class="tiny muted" style="margin-top:var(--s2)"><b>What helps:</b> <?= e($t['teaching']) ?></div>
            <div class="tiny dim" style="margin-top:var(--s2)"><?= e(list_phrase($t['students'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- ------------------------------------------------ per student --- -->
    <div class="card card--flush">
      <div class="card__pad">
        <div class="card__head" style="margin:0">
          <h2>Student breakdown</h2>
          <span class="right muted small">Lowest marks first</span>
        </div>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <th>Student</th><th>Learning type</th>
              <th class="num">Marks</th>
              <th style="width:15%">Participation</th>
              <th class="num">Weak</th><th>Start with</th><th class="right"></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r):
                $p    = $r['profile'];
                $mCls = $r['marks_pct'] < WEAK_THRESHOLD ? 'is-weak'
                      : ($r['marks_pct'] < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
                $pCls = $r['participation'] < 50 ? 'is-weak'
                      : ($r['participation'] < 80 ? 'is-moderate' : 'is-strong'); ?>
            <tr>
              <td>
                <div class="flex">
                  <span class="avatar sm"><?= e($r['avatar_seed'] ?: initials($r['name'])) ?></span>
                  <div>
                    <div class="cell-title"><?= e($r['name']) ?></div>
                    <div class="cell-sub"><?= e((string)$r['roll_no']) ?> &middot; <?= e(count_phrase((int)$r['attempts'], 'attempt')) ?></div>
                  </div>
                </div>
              </td>
              <td>
                <span class="chip <?= $p['tone'] === 'none' ? 'is-none' : 'is-' . e($p['tone']) ?>">
                  <?= icon($p['icon'], 12) ?><?= e($p['label']) ?>
                </span>
              </td>
              <td class="num">
                <span class="chip <?= e($mCls) ?>"><?= number_format($r['marks_pct'], 0) ?>%</span>
                <div class="cell-sub"><?= (int)$r['scored'] ?>/<?= (int)$r['possible'] ?></div>
              </td>
              <td>
                <div class="meter-row">
                  <div class="meter <?= e($pCls) ?>"><span style="width:<?= (int)$r['participation'] ?>%"></span></div>
                  <span class="val"><?= (int)$r['participation'] ?>%</span>
                </div>
                <div class="cell-sub"><?= (int)$r['quizzes_done'] ?> of <?= e(count_phrase((int)$r['total_quizzes'], 'quiz', 'quizzes')) ?></div>
              </td>
              <td class="num">
                <?php if ($r['weak_count'] > 0): ?>
                  <span class="chip is-weak"><?= (int)$r['weak_count'] ?></span>
                <?php else: ?><span class="dim">0</span><?php endif; ?>
              </td>
              <td class="small">
                <?php if ($r['lead_gap']): ?>
                  <?= e($r['lead_gap']['topic_name']) ?>
                  <div class="cell-sub"><?= e($r['lead_gap']['subject_code']) ?> &middot;
                       mastery <?= number_format((float)$r['lead_gap']['mastery_score'], 0) ?>%</div>
                <?php else: ?><span class="dim">Nothing weak</span><?php endif; ?>
              </td>
              <td class="right">
                <a class="btn btn--sm btn--ghost"
                   href="<?= e(base_url('teacher/student_detail.php?id=' . (int)$r['id'])) ?>">Open</a>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ------------------------------ weak topics, subject by subject -- -->
    <?php foreach ($bySubject as $sub): ?>
      <div class="card">
        <div class="card__head">
          <h2><?= e($sub['subject_name']) ?></h2>
          <span class="tag"><?= e($sub['subject_code']) ?></span>
          <?php $sCls = $sub['avg_mastery'] < WEAK_THRESHOLD ? 'is-weak'
                      : ($sub['avg_mastery'] < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
          <span class="chip <?= e($sCls) ?>"><?= number_format((float)$sub['avg_mastery'], 0) ?>% class average</span>
          <span class="right muted small"><?= e(count_phrase(count($sub['weak_topics']), 'topic')) ?> with weak students</span>
        </div>

        <?php if (!$sub['weak_topics']): ?>
          <div class="alert alert--success" style="margin:0">
            <?= icon('check', 16) ?><div>No student is weak on any topic in this subject.</div>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th style="width:30%">Topic</th><th class="num">Weak</th><th class="num">Moderate</th>
                <th class="num">Strong</th><th style="width:20%">Class mastery</th><th>Who is weak</th></tr></thead>
              <tbody>
              <?php foreach ($sub['weak_topics'] as $t):
                    $avg  = (float)$t['avg_mastery'];
                    $tCls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
                    $who  = q('SELECT u.name FROM topic_performance tp JOIN users u ON u.id=tp.user_id
                                WHERE tp.topic_id=? AND tp.status="weak" ORDER BY tp.mastery_score',
                              [(int)$t['topic_id']]); ?>
                <tr>
                  <td>
                    <div class="cell-title"><?= e($t['topic_name']) ?></div>
                    <div class="cell-sub">Topic <?= (int)$t['sequence'] ?> in teaching order</div>
                  </td>
                  <td class="num"><span class="chip is-weak"><?= (int)$t['weak'] ?></span></td>
                  <td class="num"><?= (int)$t['moderate'] ?></td>
                  <td class="num"><?= (int)$t['strong'] ?></td>
                  <td>
                    <div class="meter-row">
                      <div class="meter <?= e($tCls) ?>"><span style="width:<?= $avg ?>%"></span></div>
                      <span class="val"><?= number_format($avg, 0) ?>%</span>
                    </div>
                  </td>
                  <td class="small muted"><?= e(list_phrase(array_column($who, 'name'))) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- ----------------------------------------------- recommendations -- -->
  <div>
    <div class="card">
      <div class="card__head">
        <h3>Recommended actions</h3>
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
      <div class="card__head"><h3>Class totals</h3></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Quiz attempts</div></div>
        <span class="chip neutral"><?= (int)$overview['attempts'] ?></span></div>
      <?php /* Average accuracy is deliberately not repeated here: with one mark per
               question it equals the Average Marks tile above, and showing the same
               figure twice under two names reads as a bug. */ ?>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Topic records assessed</div></div>
        <span class="chip neutral"><?= (int)$overview['weak'] + (int)$overview['moderate'] + (int)$overview['strong'] ?></span></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Average time per quiz</div></div>
        <span class="chip neutral"><?= e(mmss((int)$overview['avg_time'])) ?></span></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Weak topic records</div></div>
        <span class="chip <?= $overview['weak'] > 0 ? 'is-weak' : 'is-strong' ?>"><?= (int)$overview['weak'] ?></span></div>
    </div>

    <div class="card">
      <div class="card__head"><h3>About participation</h3></div>
      <p class="small muted mb0">
        Participation counts quizzes attempted out of quizzes available, not classroom
        attendance. It matters because a topic nobody attempts produces no data, so the
        gaps shown here can only be as complete as the quizzes the class has taken.
      </p>
    </div>
  </div>
</div>

<?php layout_foot();
