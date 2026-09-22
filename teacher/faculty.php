<?php
/**
 * Faculty Desk — the page a teacher works from.
 *
 * Every student across all three years in one sortable, filterable list.
 * Sorting is server-side against a whitelist so a crafted ?sort= cannot reach
 * the query, and every control is a plain link or a GET form, so the current
 * view is always shareable and bookmarkable.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/ClassAnalytics.php';

$user = require_login('teacher', 'admin');

// ---------------------------------------------------------------- filters --
$year    = (int)($_GET['year'] ?? 0);
$subject = (int)($_GET['subject'] ?? 0);
$type    = trim((string)($_GET['type'] ?? ''));
$status  = trim((string)($_GET['status'] ?? ''));
$search  = trim((string)($_GET['q'] ?? ''));
$sort    = (string)($_GET['sort'] ?? 'marks');
$dir     = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

if (!in_array($year, [0, 1, 2, 3], true)) $year = 0;

/** Sortable columns: label => how to read the value out of a row. */
$SORTS = [
    'name'          => ['Student',       fn($r) => mb_strtolower((string)$r['name'])],
    'year'          => ['Year',          fn($r) => (int)$r['year_level']],
    'type'          => ['Learning type', fn($r) => (string)$r['profile']['label']],
    'marks'         => ['Marks',         fn($r) => (float)$r['marks_pct']],
    'mastery'       => ['Mastery',       fn($r) => (float)$r['mastery']],
    'participation' => ['Participation', fn($r) => (int)$r['participation']],
    'weak'          => ['Weak topics',   fn($r) => (int)$r['weak_count']],
    'active'        => ['Last active',   fn($r) => $r['last_active'] ? strtotime((string)$r['last_active']) : 0],
];
if (!isset($SORTS[$sort])) $sort = 'marks';

// ------------------------------------------------------------------- data --
$subjects = $year
    ? q('SELECT * FROM subjects WHERE year_level=? ORDER BY code', [$year])
    : q('SELECT * FROM subjects ORDER BY year_level, code');

// A subject belongs to one year, so picking a subject implies its year.
if ($subject) {
    $subYear = (int) qv('SELECT year_level FROM subjects WHERE id=?', [$subject], 0);
    if ($subYear && $year && $subYear !== $year) $subject = 0;
}

$rows = ClassAnalytics::perStudent($subject ?: null, $year ?: null);

// ----------------------------------------------------------- apply filters -
$rows = array_values(array_filter($rows, static function (array $r) use ($type, $status, $search) {
    if ($type !== '' && $r['profile']['code'] !== $type) return false;
    if ($status === 'at_risk'   && !($r['attempts'] > 0 && $r['marks_pct'] < WEAK_THRESHOLD)) return false;
    if ($status === 'has_weak'  && (int)$r['weak_count'] === 0) return false;
    if ($status === 'inactive'  && (int)$r['attempts'] > 0) return false;
    if ($status === 'on_track'  && !($r['attempts'] > 0 && $r['marks_pct'] >= STRONG_THRESHOLD)) return false;
    if ($search !== '') {
        $hay = mb_strtolower($r['name'] . ' ' . (string)$r['roll_no'] . ' ' . (string)$r['department']);
        if (!str_contains($hay, mb_strtolower($search))) return false;
    }
    return true;
}));

// ------------------------------------------------------------------- sort --
$key = $SORTS[$sort][1];
usort($rows, static function (array $a, array $b) use ($key, $dir) {
    $x = $key($a); $y = $key($b);
    $c = is_string($x) ? strcmp($x, (string)$y) : $x <=> $y;
    return $dir === 'desc' ? -$c : $c;
});

// ------------------------------------------------------- header summaries --
$yearCounts = [];
foreach (q('SELECT year_level, COUNT(*) AS n FROM users
             WHERE role="student" AND is_active=1 GROUP BY year_level') as $r) {
    $yearCounts[(int)$r['year_level']] = (int)$r['n'];
}
$totalStudents = array_sum($yearCounts);

$shown     = count($rows);
$withMarks = array_values(array_filter($rows, static fn($r) => $r['attempts'] > 0));
$avgMarks  = $withMarks ? array_sum(array_map(static fn($r) => (float)$r['marks_pct'], $withMarks)) / count($withMarks) : 0.0;
$avgPart   = $shown ? array_sum(array_map(static fn($r) => (int)$r['participation'], $rows)) / $shown : 0.0;
$totalWeak = array_sum(array_map(static fn($r) => (int)$r['weak_count'], $rows));
$atRisk    = count(array_filter($rows, static fn($r) => $r['attempts'] > 0 && $r['marks_pct'] < WEAK_THRESHOLD));

/** Build a link that keeps the current view and changes only what is passed. */
function view_url(array $override = []): string
{
    $q = array_merge([
        'year'   => $_GET['year']   ?? '', 'subject' => $_GET['subject'] ?? '',
        'type'   => $_GET['type']   ?? '', 'status'  => $_GET['status']  ?? '',
        'q'      => $_GET['q']      ?? '', 'sort'    => $_GET['sort']    ?? '',
        'dir'    => $_GET['dir']    ?? '',
    ], $override);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    return base_url('teacher/faculty.php' . ($q ? '?' . http_build_query($q) : ''));
}

/** A clickable column header that toggles direction when already active. */
function sort_th(string $key, string $label, string $sort, string $dir, string $extra = ''): string
{
    $active = $sort === $key;
    $next   = ($active && $dir === 'asc') ? 'desc' : 'asc';
    $arrow  = $active ? ($dir === 'asc' ? ' &uarr;' : ' &darr;') : '';
    return sprintf(
        '<th %s><a class="sort-link%s" href="%s">%s%s</a></th>',
        $extra, $active ? ' is-active' : '',
        e(view_url(['sort' => $key, 'dir' => $next])), e($label), $arrow
    );
}

$yearName = [1 => 'First Year (DIT-I)', 2 => 'Second Year (DIT-II)', 3 => 'Third Year (DIT-III)'];

layout_head('Faculty Desk',
            $year ? $yearName[$year] : 'All students across the first, second and third year',
            $user);
?>

<!-- ------------------------------------------------------- year tabs ---- -->
<div class="card">
  <div class="eyebrow" style="margin-bottom:var(--s3)">Choose a year group</div>
  <div class="tabs">
    <a class="tab<?= $year === 0 ? ' is-active' : '' ?>" href="<?= e(view_url(['year' => '', 'subject' => ''])) ?>">
      All years <span class="tab__n"><?= $totalStudents ?></span>
    </a>
    <?php foreach ([1, 2, 3] as $y): ?>
      <a class="tab<?= $year === $y ? ' is-active' : '' ?>" href="<?= e(view_url(['year' => $y, 'subject' => ''])) ?>">
        <?= e($yearName[$y]) ?> <span class="tab__n"><?= (int)($yearCounts[$y] ?? 0) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>

<!-- ------------------------------------------------------- summary ------ -->
<div class="grid c4">
  <div class="stat">
    <div class="stat__label">Students shown</div>
    <div class="stat__value"><?= $shown ?><?php if ($shown !== $totalStudents): ?><small>/<?= $totalStudents ?></small><?php endif; ?></div>
    <div class="stat__meta"><?= $year ? e($yearName[$year]) : 'All three years' ?></div>
  </div>
  <div class="stat gold">
    <div class="stat__label">Average marks</div>
    <div class="stat__value"><?= number_format($avgMarks, 1) ?><small>%</small></div>
    <div class="stat__meta">across <?= e(count_phrase(count($withMarks), 'student')) ?> with results</div>
  </div>
  <div class="stat<?= $avgPart < 60 ? ' weak' : ($avgPart < 85 ? ' moderate' : ' strong') ?>">
    <div class="stat__label">Average participation</div>
    <div class="stat__value"><?= number_format($avgPart, 0) ?><small>%</small></div>
    <div class="stat__meta">of the quizzes available to them</div>
  </div>
  <div class="stat<?= $atRisk > 0 ? ' weak' : ' strong' ?>">
    <div class="stat__label">Need attention</div>
    <div class="stat__value"><?= $atRisk ?></div>
    <div class="stat__meta"><?= e(count_phrase($totalWeak, 'weak topic')) ?> in total</div>
  </div>
</div>

<!-- --------------------------------------------------------- filters ---- -->
<div class="card mt2">
  <form method="get" class="toolbar">
    <input type="hidden" name="year" value="<?= $year ?: '' ?>">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir"  value="<?= e($dir) ?>">

    <div class="grow" style="min-width:220px">
      <label class="form-label" for="q">Search</label>
      <div class="search-wrap">
        <?= icon('search', 16) ?>
        <input class="input" id="q" name="q" value="<?= e($search) ?>" placeholder="Name or roll number">
      </div>
    </div>

    <div style="min-width:190px">
      <label class="form-label" for="subject">Subject</label>
      <select class="input" id="subject" name="subject" onchange="this.form.submit()">
        <option value="0">All subjects</option>
        <?php foreach ($subjects as $sb): ?>
          <option value="<?= (int)$sb['id'] ?>" <?= $subject === (int)$sb['id'] ? 'selected' : '' ?>>
            <?= e($sb['code']) ?> &mdash; <?= e($sb['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div style="min-width:170px">
      <label class="form-label" for="type">Learning type</label>
      <select class="input" id="type" name="type" onchange="this.form.submit()">
        <option value="">Any type</option>
        <?php foreach (LearnerProfile::TYPES as $code => $meta):
              if ($code === 'unassessed') continue; ?>
          <option value="<?= e($code) ?>" <?= $type === $code ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div style="min-width:170px">
      <label class="form-label" for="status">Show</label>
      <select class="input" id="status" name="status" onchange="this.form.submit()">
        <option value="">Everyone</option>
        <option value="at_risk"  <?= $status === 'at_risk'  ? 'selected' : '' ?>>Below <?= WEAK_THRESHOLD ?>% marks</option>
        <option value="has_weak" <?= $status === 'has_weak' ? 'selected' : '' ?>>Has weak topics</option>
        <option value="on_track" <?= $status === 'on_track' ? 'selected' : '' ?>>On track (<?= STRONG_THRESHOLD ?>%+)</option>
        <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Never attempted a quiz</option>
      </select>
    </div>

    <div class="btn-row">
      <button class="btn" type="submit"><?= icon('search', 15) ?>Apply</button>
      <a class="btn btn--ghost" href="<?= e(base_url('teacher/faculty.php')) ?>"><?= icon('refresh', 15) ?>Reset</a>
    </div>
  </form>

  <?php if ($search !== '' || $type !== '' || $status !== '' || $subject): ?>
    <hr class="sep">
    <div class="flex wrap">
      <span class="tiny muted">Filtered by:</span>
      <?php if ($search !== ''): ?>
        <a class="chip neutral" href="<?= e(view_url(['q' => ''])) ?>">Search &ldquo;<?= e($search) ?>&rdquo; &times;</a>
      <?php endif; ?>
      <?php if ($subject): ?>
        <a class="chip neutral" href="<?= e(view_url(['subject' => ''])) ?>">
          <?= e((string) qv('SELECT code FROM subjects WHERE id=?', [$subject], '')) ?> &times;</a>
      <?php endif; ?>
      <?php if ($type !== ''): ?>
        <a class="chip neutral" href="<?= e(view_url(['type' => ''])) ?>">
          <?= e(LearnerProfile::TYPES[$type]['label'] ?? $type) ?> &times;</a>
      <?php endif; ?>
      <?php if ($status !== ''): ?>
        <a class="chip neutral" href="<?= e(view_url(['status' => ''])) ?>">
          <?= e(match ($status) {
                'at_risk'  => 'Below ' . WEAK_THRESHOLD . '% marks',
                'has_weak' => 'Has weak topics',
                'on_track' => 'On track',
                'inactive' => 'Never attempted',
                default    => $status }) ?> &times;</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>

<!-- ----------------------------------------------------------- roster --- -->
<div class="card card--flush">
  <div class="card__pad">
    <div class="card__head" style="margin:0">
      <h2>Students</h2>
      <span class="right muted small">
        Sorted by <b><?= e($SORTS[$sort][0]) ?></b>, <?= $dir === 'asc' ? 'lowest first' : 'highest first' ?>
        &middot; click any column heading to change it
      </span>
    </div>
  </div>

  <?php if (!$rows): ?>
    <div class="empty">
      <div class="empty__ico"><?= icon('search', 24) ?></div>
      <h3>No students match these filters</h3>
      <p>Try widening the year group, clearing the search box, or choosing &ldquo;Everyone&rdquo;.</p>
      <a class="btn btn--ghost" href="<?= e(base_url('teacher/faculty.php')) ?>"><?= icon('refresh', 15) ?>Reset filters</a>
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <?= sort_th('name', 'Student', $sort, $dir) ?>
            <?= sort_th('year', 'Year', $sort, $dir) ?>
            <?= sort_th('type', 'Learning type', $sort, $dir) ?>
            <?= sort_th('marks', 'Marks', $sort, $dir, 'class="num"') ?>
            <?= sort_th('mastery', 'Mastery', $sort, $dir, 'style="width:14%"') ?>
            <?= sort_th('participation', 'Participation', $sort, $dir, 'style="width:14%"') ?>
            <?= sort_th('weak', 'Weak', $sort, $dir, 'class="num"') ?>
            <?= sort_th('active', 'Last active', $sort, $dir) ?>
            <th class="right"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
              $p    = $r['profile'];
              $mCls = $r['marks_pct'] < WEAK_THRESHOLD ? 'is-weak'
                    : ($r['marks_pct'] < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
              $kCls = $r['mastery'] < WEAK_THRESHOLD ? 'is-weak'
                    : ($r['mastery'] < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong');
              $pCls = $r['participation'] < 50 ? 'is-weak'
                    : ($r['participation'] < 80 ? 'is-moderate' : 'is-strong'); ?>
          <tr>
            <td>
              <div class="flex">
                <span class="avatar sm"><?= e($r['avatar_seed'] ?: initials($r['name'])) ?></span>
                <div>
                  <div class="cell-title"><?= e($r['name']) ?></div>
                  <div class="cell-sub"><?= e((string)$r['roll_no']) ?></div>
                </div>
              </div>
            </td>
            <td><span class="tag"><?= e((string)$r['department']) ?></span></td>
            <td>
              <span class="chip <?= $p['tone'] === 'none' ? 'is-none' : 'is-' . e($p['tone']) ?>">
                <?= icon($p['icon'], 12) ?><?= e($p['label']) ?>
              </span>
            </td>
            <td class="num">
              <?php if ($r['attempts'] > 0): ?>
                <span class="chip <?= e($mCls) ?>"><?= number_format($r['marks_pct'], 0) ?>%</span>
                <div class="cell-sub"><?= (int)$r['scored'] ?>/<?= (int)$r['possible'] ?></div>
              <?php else: ?><span class="dim">&mdash;</span><?php endif; ?>
            </td>
            <td>
              <?php if ($r['assessed'] > 0): ?>
                <div class="meter-row">
                  <div class="meter <?= e($kCls) ?>"><span style="width:<?= (float)$r['mastery'] ?>%"></span></div>
                  <span class="val"><?= number_format($r['mastery'], 0) ?>%</span>
                </div>
                <div class="cell-sub"><?= e(count_phrase((int)$r['assessed'], 'topic')) ?> tested</div>
              <?php else: ?><span class="chip is-none">Not assessed</span><?php endif; ?>
            </td>
            <td>
              <div class="meter-row">
                <div class="meter <?= e($pCls) ?>"><span style="width:<?= (int)$r['participation'] ?>%"></span></div>
                <span class="val"><?= (int)$r['participation'] ?>%</span>
              </div>
              <div class="cell-sub"><?= (int)$r['quizzes_done'] ?> of <?= (int)$r['total_quizzes'] ?></div>
            </td>
            <td class="num">
              <?php if ($r['weak_count'] > 0): ?>
                <span class="chip is-weak"><?= (int)$r['weak_count'] ?></span>
              <?php else: ?><span class="dim">0</span><?php endif; ?>
            </td>
            <td class="small muted"><?= e(ago($r['last_active'])) ?></td>
            <td class="right">
              <a class="btn btn--sm btn--ghost"
                 href="<?= e(base_url('teacher/student_detail.php?id=' . (int)$r['id'])) ?>">Open</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- ------------------------------------------------------------ help ---- -->
<div class="card">
  <div class="card__head"><h3>How to use this page</h3></div>
  <div class="grid c3 tight">
    <div>
      <div class="strongtext small">1. Pick a year group</div>
      <p class="small muted mb0">The tabs at the top switch between first, second and third year.
         Everything below updates to match.</p>
    </div>
    <div>
      <div class="strongtext small">2. Narrow it down</div>
      <p class="small muted mb0">Search by name or roll number, or filter by subject, learning
         type, or who needs attention. Active filters appear as chips you can click to remove.</p>
    </div>
    <div>
      <div class="strongtext small">3. Sort by what matters</div>
      <p class="small muted mb0">Click any column heading to sort by it. Click the same heading
         again to reverse the order. The arrow shows which column is in use.</p>
    </div>
  </div>
  <hr class="sep">
  <p class="small muted mb0">
    <b>Marks</b> is the share of available marks a student has earned.
    <b>Mastery</b> blends accuracy with pace, consistency and direction of travel.
    <b>Participation</b> is how many of their year's quizzes they have attempted &mdash; a low
    figure means the other columns are based on very little evidence.
  </p>
</div>

<?php layout_foot();
