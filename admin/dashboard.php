<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('admin');

$t = q1('SELECT
    (SELECT COUNT(*) FROM users WHERE role="student")        AS students,
    (SELECT COUNT(*) FROM users WHERE role="teacher")        AS teachers,
    (SELECT COUNT(*) FROM subjects)                          AS subjects,
    (SELECT COUNT(*) FROM topics)                            AS topics,
    (SELECT COUNT(*) FROM quizzes)                           AS quizzes,
    (SELECT COUNT(*) FROM questions)                         AS questions,
    (SELECT COUNT(*) FROM resources)                         AS resources,
    (SELECT COUNT(*) FROM quiz_attempts WHERE status="submitted") AS attempts,
    (SELECT COUNT(*) FROM learning_paths WHERE status="active")   AS paths,
    (SELECT COUNT(*) FROM user_badges)                       AS badges,
    (SELECT COUNT(*) FROM activity_logs)                     AS logs') ?? [];

$recentLogs = q('SELECT al.*, u.name AS user_name, u.role
                   FROM activity_logs al LEFT JOIN users u ON u.id = al.user_id
                  ORDER BY al.created_at DESC LIMIT 12');

$byDay = q('SELECT DATE(submitted_at) AS d, COUNT(*) AS n
              FROM quiz_attempts WHERE status="submitted" AND submitted_at IS NOT NULL
             GROUP BY DATE(submitted_at) ORDER BY d ASC LIMIT 30');
$maxDay = max(array_map(static fn($r) => (int)$r['n'], $byDay ?: [['n' => 1]]));

layout_head('Admin Dashboard', 'What is on the platform, and what people are doing on it.', $user);
?>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Students</div>
    <div class="stat__value"><?= (int)($t['students'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($t['teachers'] ?? 0) ?> teachers</div></div>
  <div class="stat"><div class="stat__label">Content</div>
    <div class="stat__value"><?= (int)($t['topics'] ?? 0) ?><small> topics</small></div>
    <div class="stat__meta"><?= (int)($t['subjects'] ?? 0) ?> subjects &middot; <?= (int)($t['resources'] ?? 0) ?> resources</div></div>
  <div class="stat gold"><div class="stat__label">Assessments</div>
    <div class="stat__value"><?= (int)($t['attempts'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($t['quizzes'] ?? 0) ?> quizzes &middot; <?= (int)($t['questions'] ?? 0) ?> questions</div></div>
  <div class="stat strong"><div class="stat__label">Active Paths</div>
    <div class="stat__value"><?= (int)($t['paths'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($t['badges'] ?? 0) ?> badges awarded</div></div>
</div>

<?php if ($byDay): ?>
<div class="card mt1">
  <div class="card__head"><h2>Quiz submissions per day</h2></div>
  <div style="display:flex; align-items:flex-end; gap:4px; height:110px">
    <?php foreach ($byDay as $d): ?>
      <div style="flex:1; min-width:8px; height:<?= max(4, (int)$d['n'] / $maxDay * 100) ?>%; background:var(--navy-700); border-radius:3px 3px 0 0"
           title="<?= e(date('d M Y', strtotime((string)$d['d']))) ?>: <?= (int)$d['n'] ?> submissions"></div>
    <?php endforeach; ?>
  </div>
  <div class="flex-between tiny muted mt1">
    <span><?= e(date('d M', strtotime((string)$byDay[0]['d']))) ?></span>
    <span>peak <?= $maxDay ?> per day</span>
    <span><?= e(date('d M', strtotime((string)end($byDay)['d']))) ?></span>
  </div>
</div>
<?php endif; ?>

<div class="card" style="border-left:3px solid var(--gold-500)">
  <div class="flex" style="align-items:flex-start; gap:var(--s4)">
    <span class="badge__ico" style="width:44px;height:44px;flex:0 0 44px"><?= icon('target', 21) ?></span>
    <div class="grow">
      <h3 style="margin:0 0 var(--s1)">AI Analytics</h3>
      <p class="small muted mb0">Learning types across every student, content coverage gaps and
         platform-wide recommendations.</p>
    </div>
    <a class="btn btn--gold" href="<?= e(base_url('admin/analytics.php')) ?>"><?= icon('chevron',14) ?>Open</a>
  </div>
</div>

<div class="card">
  <div class="card__head"><h2>Recent activity</h2>
    <span class="right"><a class="small" href="<?= e(base_url('admin/logs.php')) ?>">Full log (<?= (int)($t['logs'] ?? 0) ?>)</a></span></div>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>When</th><th>User</th><th>Action</th><th>Entity</th><th>Detail</th></tr></thead>
      <tbody>
      <?php foreach ($recentLogs as $l): ?>
        <tr>
          <td class="small muted"><?= e(ago($l['created_at'])) ?></td>
          <td class="small"><?= e((string)($l['user_name'] ?? 'system')) ?>
            <?php if ($l['role']): ?><span class="tag"><?= e($l['role']) ?></span><?php endif; ?></td>
          <td><span class="tag"><?= e($l['action']) ?></span></td>
          <td class="small muted"><?= e((string)$l['entity']) ?><?= $l['entity_id'] ? ' #' . (int)$l['entity_id'] : '' ?></td>
          <td class="small muted"><?= e((string)$l['detail']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php layout_foot();
