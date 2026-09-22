<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';

$user      = require_login('teacher', 'admin');
$subjectId = (int)($_GET['subject'] ?? 0);

$subjects = q('SELECT * FROM subjects ORDER BY code');
$topics   = $subjectId
    ? q('SELECT t.*, s.code AS subject_code FROM topics t JOIN subjects s ON s.id=t.subject_id
          WHERE t.subject_id=? ORDER BY t.sequence', [$subjectId])
    : q('SELECT t.*, s.code AS subject_code FROM topics t JOIN subjects s ON s.id=t.subject_id
          ORDER BY s.code, t.sequence');

$students = q('SELECT id, name, roll_no, avatar_seed FROM users
                WHERE role="student" AND is_active=1 ORDER BY roll_no, name');

// Mastery grid: [user_id][topic_id] => row
$grid = [];
foreach (q('SELECT user_id, topic_id, mastery_score, status, accuracy, attempts
              FROM topic_performance WHERE status<>"unassessed"') as $r) {
    $grid[(int)$r['user_id']][(int)$r['topic_id']] = $r;
}

$summary = AnalysisEngine::classHeatmap($subjectId ?: null);
$byTopic = [];
foreach ($summary as $s) $byTopic[(int)$s['topic_id']] = $s;

/** Mastery -> background colour, interpolated red -> amber -> green. */
function heat_colour(?float $m): string
{
    if ($m === null) return 'background:var(--none-bg); color:var(--none)';
    if ($m < WEAK_THRESHOLD)   return 'background:rgba(198,57,75,' . (0.22 + (1 - $m / WEAK_THRESHOLD) * 0.55) . '); color:#6E1220';
    if ($m < STRONG_THRESHOLD) return 'background:rgba(201,138,18,' . (0.18 + (1 - ($m - WEAK_THRESHOLD) / (STRONG_THRESHOLD - WEAK_THRESHOLD)) * 0.42) . '); color:#6E4A05';
    return 'background:rgba(30,143,95,' . (0.20 + (($m - STRONG_THRESHOLD) / (100 - STRONG_THRESHOLD)) * 0.50) . '); color:#0E4A31';
}

layout_head('Weak-Topic Heatmap', 'Every student against every topic. The darker the red, the bigger the gap.', $user);
?>

<div class="card">
  <form method="get" class="toolbar">
    <div style="min-width:280px">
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
    <div class="flex wrap grow" style="justify-content:flex-end">
      <span class="chip is-weak">Weak &lt; <?= WEAK_THRESHOLD ?>%</span>
      <span class="chip is-moderate">Moderate</span>
      <span class="chip is-strong">Strong <?= STRONG_THRESHOLD ?>%+</span>
      <span class="chip is-none">Not assessed</span>
    </div>
  </form>
</div>

<div class="card card--flush">
  <div class="table-wrap">
    <table class="table" style="font-size:.8rem">
      <thead>
        <tr>
          <th style="position:sticky; left:0; background:var(--surface-2); z-index:2; min-width:160px">Student</th>
          <?php foreach ($topics as $t): ?>
            <th class="center" style="padding:.5rem .25rem">
              <?php /* max-width on a th is ignored under auto table layout, so the
                       labels bled into each other. An inner fixed-width block wraps
                       reliably. */ ?>
              <div style="width:88px; white-space:normal; line-height:1.2; overflow-wrap:break-word">
                <span class="tiny" style="opacity:.65"><?= e($t['subject_code']) ?></span><br>
                <?= e($t['name']) ?>
              </div>
            </th>
          <?php endforeach; ?>
          <th class="num">Avg</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($students as $st):
            $uid  = (int)$st['id'];
            $vals = [];
            foreach ($topics as $t) {
                $cell = $grid[$uid][(int)$t['id']] ?? null;
                if ($cell) $vals[] = (float)$cell['mastery_score'];
            }
            $avg = $vals ? array_sum($vals) / count($vals) : null; ?>
        <tr>
          <td style="position:sticky; left:0; background:#fff; z-index:1">
            <a href="<?= e(base_url('teacher/student_detail.php?id=' . $uid)) ?>" class="flex">
              <span class="avatar sm"><?= e($st['avatar_seed'] ?: initials($st['name'])) ?></span>
              <span><b><?= e($st['name']) ?></b><br><span class="tiny muted"><?= e((string)$st['roll_no']) ?></span></span>
            </a>
          </td>
          <?php foreach ($topics as $t):
                $cell = $grid[$uid][(int)$t['id']] ?? null;
                $m    = $cell ? (float)$cell['mastery_score'] : null; ?>
            <td class="center" style="padding:.3rem">
              <div class="heat" style="<?= heat_colour($m) ?>"
                   title="<?= e($st['name']) ?> - <?= e($t['name']) ?><?= $cell ? ': mastery ' . number_format((float)$m, 0) . '%, accuracy ' . number_format((float)$cell['accuracy'], 0) . '%, ' . (int)$cell['attempts'] . ' attempt(s)' : ': not assessed' ?>">
                <span><?= $cell ? number_format((float)$m, 0) : '&mdash;' ?></span>
              </div>
            </td>
          <?php endforeach; ?>
          <td class="num"><b><?= $avg !== null ? number_format($avg, 0) . '%' : '&mdash;' ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <th style="position:sticky; left:0; background:var(--surface-2); z-index:2">Class average</th>
          <?php foreach ($topics as $t):
                $s = $byTopic[(int)$t['id']] ?? null;
                $m = $s && (int)$s['assessed_students'] > 0 ? (float)$s['avg_mastery'] : null; ?>
            <td class="center" style="padding:.3rem">
              <div class="heat" style="<?= heat_colour($m) ?>"
                   title="<?= e($t['name']) ?>: <?= $s ? (int)$s['weak_students'] . ' weak of ' . (int)$s['assessed_students'] . ' assessed' : 'no data' ?>">
                <span><?= $m !== null ? number_format($m, 0) : '&mdash;' ?></span>
              </div>
            </td>
          <?php endforeach; ?>
          <td></td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<div class="card">
  <div class="card__head"><h3>Reading this heatmap</h3></div>
  <p class="small muted">
    Each cell is one student's mastery of one topic, from 0 to 100.
    Hover over a cell to see the numbers behind it.
  </p>
  <p class="small muted mb0">
    Read it in two directions. A <b>column</b> of red means the whole class is struggling with
    that topic, so it likely needs re-teaching. A <b>row</b> of red means one student is falling
    behind and needs individual help. The last row is the class average for each topic.
  </p>
</div>

<?php layout_foot();
