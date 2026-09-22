<?php
/**
 * Leaderboards, shown to students and faculty alike.
 *
 * A student always sees their own year group and cannot switch to another —
 * there is no reason for a first-year to rank against third-years, and it would
 * leak other cohorts' results. Faculty and admins can look at any year.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/lib/Leaderboard.php';

$user     = require_login();
$isStaff  = in_array($user['role'], ['teacher', 'admin'], true);
$ownYear  = (int)($user['year_level'] ?? 0);

$year    = $isStaff ? (int)($_GET['year'] ?? 0) : $ownYear;
$cadence = (string)($_GET['cadence'] ?? '');
if (!in_array($cadence, ['', 'weekly', 'monthly', 'practice'], true)) $cadence = '';
if (!in_array($year, [0, 1, 2, 3], true)) $year = 0;

$quizId  = (int)($_GET['quiz'] ?? 0);
$quizzes = Leaderboard::quizzesWithResults($year ?: null, $cadence ?: null, 25);

// Default to the most recent quiz that has results.
if (!$quizId && $quizzes) $quizId = (int)$quizzes[0]['id'];
$selected = null;
foreach ($quizzes as $qz) if ((int)$qz['id'] === $quizId) { $selected = $qz; break; }
if (!$selected && $quizzes) { $selected = $quizzes[0]; $quizId = (int)$selected['id']; }

$board    = $quizId ? Leaderboard::forQuiz($quizId, 25) : [];
$standing = Leaderboard::forYear($year ?: null, $cadence ?: null, 15);
$mine     = $isStaff ? null : Leaderboard::positionOf((int)$user['id'], $quizId);

$yearName = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year'];

function lb_url(array $override = []): string
{
    $q = array_merge([
        'year' => $_GET['year'] ?? '', 'cadence' => $_GET['cadence'] ?? '', 'quiz' => $_GET['quiz'] ?? '',
    ], $override);
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    return base_url('leaderboard.php' . ($q ? '?' . http_build_query($q) : ''));
}

layout_head('Leaderboard',
            $isStaff
              ? ($year ? $yearName[$year] . ' standings' : 'Standings across every year')
              : 'How you and your classmates are doing',
            $user);
?>

<div class="card">
  <div class="flex wrap" style="gap:var(--s5)">
    <?php if ($isStaff): ?>
      <div>
        <div class="eyebrow" style="margin-bottom:var(--s2)">Year group</div>
        <div class="tabs">
          <a class="tab<?= $year === 0 ? ' is-active' : '' ?>" href="<?= e(lb_url(['year'=>'','quiz'=>''])) ?>">All years</a>
          <?php foreach ([1,2,3] as $y): ?>
            <a class="tab<?= $year === $y ? ' is-active' : '' ?>" href="<?= e(lb_url(['year'=>$y,'quiz'=>''])) ?>">
              <?= e($yearName[$y]) ?></a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
    <div>
      <div class="eyebrow" style="margin-bottom:var(--s2)">Test type</div>
      <div class="tabs">
        <a class="tab<?= $cadence === '' ? ' is-active' : '' ?>" href="<?= e(lb_url(['cadence'=>'','quiz'=>''])) ?>">All</a>
        <a class="tab<?= $cadence === 'weekly' ? ' is-active' : '' ?>" href="<?= e(lb_url(['cadence'=>'weekly','quiz'=>''])) ?>">Weekly</a>
        <a class="tab<?= $cadence === 'monthly' ? ' is-active' : '' ?>" href="<?= e(lb_url(['cadence'=>'monthly','quiz'=>''])) ?>">Monthly</a>
        <a class="tab<?= $cadence === 'practice' ? ' is-active' : '' ?>" href="<?= e(lb_url(['cadence'=>'practice','quiz'=>''])) ?>">Practice</a>
      </div>
    </div>
  </div>
</div>

<?php if (!$quizzes): ?>
  <div class="card"><div class="empty">
    <div class="empty__ico"><?= icon('award', 24) ?></div>
    <h3>No results yet</h3>
    <p>Once students have attempted a quiz in this group, the rankings will appear here.</p>
  </div></div>
  <?php layout_foot(); return; ?>
<?php endif; ?>

<div class="grid sidebar-right">
  <div>
    <!-- ------------------------------------------- top three podium --- -->
    <div class="card">
      <div class="card__head">
        <h2><?= e((string)$selected['title']) ?></h2>
        <span class="tag"><?= e((string)$selected['subject_code']) ?></span>
        <span class="tag"><?= e((string)$selected['cadence']) ?></span>
        <?php if (!empty($selected['period_label'])): ?>
          <span class="chip neutral"><?= e((string)$selected['period_label']) ?></span>
        <?php endif; ?>
        <span class="right muted small">
          <?= e(count_phrase((int)$selected['sat'], 'student')) ?> sat it &middot;
          class average <?= number_format((float)$selected['avg_accuracy'], 0) ?>%
        </span>
      </div>

      <?php $top3 = array_slice($board, 0, 3); ?>
      <div class="podium">
        <?php foreach ($top3 as $r):
              $m = Leaderboard::medal((int)$r['rank']); ?>
          <div class="podium__slot <?= e($m['class']) ?>">
            <div class="podium__rank"><?= e($m['label']) ?></div>
            <span class="avatar"><?= e($r['avatar_seed'] ?: initials((string)$r['name'])) ?></span>
            <div class="podium__name"><?= e((string)$r['name']) ?></div>
            <div class="podium__roll"><?= e((string)$r['roll_no']) ?></div>
            <div class="podium__score"><?= (int)$r['score'] ?><span>/<?= (int)$r['total_marks'] ?></span></div>
            <div class="podium__meta">
              <?= number_format((float)$r['accuracy'], 0) ?>% correct in <?= e(mmss((int)$r['time_taken_sec'])) ?>
            </div>
            <?php if ($r['is_tied']): ?><div class="tiny muted">tied</div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <p class="small muted" style="margin-top:var(--s4)">
        Ranked on marks. Where two students score the same, the faster attempt places higher.
        Only a student's best attempt at a quiz counts, so retaking never costs anyone a place.
      </p>
    </div>

    <!-- ------------------------------------------------ full board ---- -->
    <div class="card card--flush">
      <div class="card__pad"><div class="card__head" style="margin:0">
        <h3>Full result</h3>
        <span class="right muted small"><?= e(count_phrase(count($board), 'student')) ?></span>
      </div></div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th class="num">Place</th><th>Student</th><th class="num">Marks</th>
            <th class="num">Correct</th><th class="num">Time</th><th>Submitted</th></tr></thead>
          <tbody>
          <?php foreach ($board as $r):
                $isMe = !$isStaff && (int)$r['user_id'] === (int)$user['id'];
                $m    = Leaderboard::medal((int)$r['rank']); ?>
            <tr<?= $isMe ? ' style="background:#F5F7FE"' : '' ?>>
              <td class="num">
                <?php if ((int)$r['rank'] <= 3): ?>
                  <span class="medal <?= e($m['class']) ?>"><?= e($m['label']) ?></span>
                <?php else: ?><span class="muted"><?= (int)$r['rank'] ?></span><?php endif; ?>
              </td>
              <td>
                <div class="flex">
                  <span class="avatar sm"><?= e($r['avatar_seed'] ?: initials((string)$r['name'])) ?></span>
                  <div>
                    <div class="cell-title"><?= e((string)$r['name']) ?><?= $isMe ? ' <span class="tiny dim">(you)</span>' : '' ?></div>
                    <div class="cell-sub"><?= e((string)$r['roll_no']) ?></div>
                  </div>
                </div>
              </td>
              <td class="num"><b><?= (int)$r['score'] ?></b>/<?= (int)$r['total_marks'] ?></td>
              <td class="num"><?= number_format((float)$r['accuracy'], 0) ?>%</td>
              <td class="num mono"><?= e(mmss((int)$r['time_taken_sec'])) ?></td>
              <td class="small muted"><?= e(ago($r['submitted_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div>
    <?php if (!$isStaff): ?>
      <div class="card" style="border-left:3px solid var(--gold-500)">
        <div class="card__head"><h3>Your place</h3></div>
        <?php if ($mine): ?>
          <div class="stat__value" style="font-size:2.2rem">
            <?= (int)$mine['rank'] ?><small> of <?= count($board) ?></small>
          </div>
          <p class="small muted mb0">
            You scored <?= (int)$mine['score'] ?> of <?= (int)$mine['total_marks'] ?> marks
            (<?= number_format((float)$mine['accuracy'], 0) ?>% correct) in <?= e(mmss((int)$mine['time_taken_sec'])) ?>.
            <?php if ((int)$mine['rank'] > 3 && $top3): ?>
              Top place went to <?= e((string)$top3[0]['name']) ?> with <?= (int)$top3[0]['score'] ?> marks.
            <?php endif; ?>
          </p>
        <?php else: ?>
          <p class="small muted mb0">You have not attempted this quiz yet, so you are not on this board.</p>
          <a class="btn btn--gold btn--sm mt1" href="<?= e(base_url('student/quizzes.php')) ?>">
            <?= icon('play',13) ?>Take a quiz</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card__head">
        <h3>Overall standings</h3>
        <span class="right muted small"><?= $cadence !== '' ? e(ucfirst($cadence)) : 'All tests' ?></span>
      </div>
      <?php foreach ($standing as $r):
            $isMe = !$isStaff && (int)$r['user_id'] === (int)$user['id']; ?>
        <div class="lrow<?= $isMe ? ' is-me' : '' ?>">
          <span class="lrow__rank"><?= (int)$r['rank'] ?></span>
          <span class="avatar sm <?= (int)$r['rank'] === 1 ? 'gold' : '' ?>">
            <?= e($r['avatar_seed'] ?: initials((string)$r['name'])) ?></span>
          <div class="lrow__body">
            <div class="lrow__title"><?= e((string)$r['name']) ?><?= $isMe ? ' <span class="tiny dim">(you)</span>' : '' ?></div>
            <div class="lrow__meta"><?= e(count_phrase((int)$r['quizzes'], 'quiz', 'quizzes')) ?>
              &middot; <?= number_format((float)$r['accuracy'], 0) ?>% correct</div>
          </div>
          <span class="chip gold"><?= (int)$r['score'] ?></span>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Other results</h3></div>
      <?php foreach (array_slice($quizzes, 0, 12) as $qz): ?>
        <a class="lrow<?= (int)$qz['id'] === $quizId ? ' is-me' : '' ?>" href="<?= e(lb_url(['quiz' => (int)$qz['id']])) ?>">
          <div class="lrow__body">
            <div class="lrow__title"><?= e((string)$qz['title']) ?></div>
            <div class="lrow__meta">
              <?= e((string)$qz['subject_code']) ?> &middot; <?= e((string)$qz['cadence']) ?>
              &middot; <?= e(count_phrase((int)$qz['sat'], 'student')) ?>
            </div>
          </div>
          <span class="chip neutral"><?= number_format((float)$qz['avg_accuracy'], 0) ?>%</span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<?php layout_foot();
