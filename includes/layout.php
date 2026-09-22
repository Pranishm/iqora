<?php
/**
 * Shared chrome: sidebar, topbar, flash messages.
 * Call layout_head() at the top of a page and layout_foot() at the bottom.
 */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';

/** Navigation per role: [href, icon, label, optional badge count]. */
function nav_for(array $user): array
{
    $uid = (int)$user['id'];
    return match ($user['role']) {
        'student' => [
            'Learn' => [
                ['student/dashboard.php',     'home',     'Dashboard'],
                ['student/quizzes.php',       'quiz',     'Quizzes'],
                ['student/learning_path.php', 'path',     'Learning Path'],
                ['student/resources.php',     'book',     'Resource Library'],
            ],
            'Track' => [
                ['student/analysis.php',      'target',   'Learning Insights'],
                ['student/progress.php',      'progress', 'My Progress'],
                ['student/results.php',       'results',  'Quiz Results'],
                ['student/achievements.php',  'award',    'Achievements'],
                ['leaderboard.php',           'chart',    'Leaderboard'],
            ],
            'Support' => [
                ['student/chatbot.php',       'chat',     'Study Assistant'],
                ['student/reminders.php',     'clock',    'Study Reminders'],
                ['notifications.php',         'bell',     'Notifications', unread_count($uid)],
            ],
        ],
        'teacher' => [
            'Overview' => [
                ['teacher/dashboard.php',  'home',   'Dashboard'],
                ['teacher/analytics.php',  'target', 'Class Analysis'],
                ['teacher/heatmap.php',    'grid',   'Weak-Topic Heatmap'],
                ['teacher/faculty.php',    'users',  'Faculty Desk'],
            ],
            'Manage' => [
                ['teacher/syllabus.php',   'layers', 'Syllabus Upload'],
                ['teacher/quizzes.php',    'edit',   'Quizzes & Questions'],
                ['teacher/resources.php',  'book',   'Resource Library'],
                ['teacher/reports.php',    'chart',  'Reports'],
                ['leaderboard.php',        'award',  'Leaderboard'],
            ],
            'Support' => [
                ['notifications.php',      'bell',   'Notifications', unread_count($uid)],
            ],
        ],
        default => [
            'Overview' => [
                ['admin/dashboard.php',   'home',     'Dashboard'],
                ['admin/analytics.php',   'target',   'AI Analytics'],
            ],
            // The teacher views already allow admins; they simply had no link.
            'Insights' => [
                ['teacher/analytics.php', 'chart',    'Class Analysis'],
                ['teacher/heatmap.php',   'grid',     'Weak-Topic Heatmap'],
                ['teacher/faculty.php',   'users',    'Faculty Desk'],
                ['teacher/reports.php',   'download', 'Reports'],
                ['leaderboard.php',       'award',    'Leaderboard'],
            ],
            'Manage' => [
                ['admin/users.php',       'users',    'Accounts'],
                ['admin/subjects.php',    'layers',   'Subjects & Topics'],
            ],
            'System' => [
                ['admin/ai.php',          'zap',      'AI Control Room'],
                ['admin/logs.php',        'activity', 'Activity Logs'],
                ['notifications.php',     'bell',     'Notifications', unread_count($uid)],
            ],
        ],
    };
}

function layout_head(string $title, string $subtitle = '', ?array $user = null): void
{
    $user ??= current_user();
    if (!$user) redirect('login.php');

    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $dirName = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $points  = null;
    if ($user['role'] === 'student') {
        require_once __DIR__ . '/../lib/Gamification.php';
        $points = Gamification::stats((int)$user['id']);
    }
    $unread = unread_count((int)$user['id']);
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= e($title) ?> &middot; <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(base_url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/workspace.css')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/glass.css')) ?>">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
</head>
<body class="workspace">
<a class="skip-link" href="#main-content">Skip to content</a>
<div class="shell">

  <button class="nav-backdrop" aria-label="Close navigation" tabindex="-1" hidden></button>
  <aside class="sidebar" id="workspace-nav" aria-label="Main navigation">
    <a class="sidebar__brand" href="<?= e(base_url(home_for($user['role']))) ?>">
      <span class="brand-mark"><?= icon('layers', 24) ?></span>
      <span class="brand-text"><b><?= e(APP_NAME) ?></b><span>Adaptive Learning</span></span>
    </a>

    <div class="workspace-college"><span class="college-icon"><?= icon('book', 17) ?></span><div><b>PSG Polytechnic</b><span><?= $user['role'] === 'student' ? 'Student workspace' : e(ucfirst($user['role'])) . ' workspace' ?></span></div></div>
    <nav class="sidebar__nav" aria-label="Workspace">
      <?php foreach (nav_for($user) as $group => $items): ?>
        <div class="nav-label"><?= e($group) ?></div>
        <?php foreach ($items as $it):
              [$href, $ico, $label] = $it;
              $count  = $it[3] ?? null;
              $isHere = str_ends_with($href, $current)
                     && (str_contains($href, '/') ? str_contains($href, $dirName . '/') : true); ?>
          <a class="nav-item<?= $isHere ? ' is-active' : '' ?>" href="<?= e(base_url($href)) ?>" <?= $isHere ? 'aria-current="page"' : '' ?>>
            <?= icon($ico, 17) ?><span><?= e($label) ?></span>
            <?php if ($count): ?><span class="pill"><?= (int)$count ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>

    <?php if ($user['role'] === 'student'): ?>
    <a class="sidebar-tip" href="<?= e(base_url('student/chatbot.php')) ?>">
      <?= icon('zap', 20) ?><b>A little help goes a long way.</b>
      <span>Your study assistant is here for you.</span><strong>Let’s work it out <?= icon('chevron', 13) ?></strong>
    </a>
    <?php endif; ?>
    <div class="sidebar__foot">
      <div class="avatar"><?= e(initials($user['name'])) ?></div>
      <div class="grow"><b><?= e($user['name']) ?></b><span><?= e($user['roll_no'] ?: ucfirst($user['role'])) ?></span></div>
      <a href="<?= e(base_url('logout.php')) ?>" aria-label="Sign out" title="Sign out"><?= icon('logout', 18) ?></a>
    </div>
  </aside>

  <div class="main">
    <header class="topbar">
      <button class="mobile-menu icon-button" type="button" aria-label="Open navigation" aria-controls="workspace-nav" aria-expanded="false"><?= icon('menu', 21) ?></button>
      <div class="topbar-heading grow"><span class="breadcrumb-label"><?= e(ucfirst($user['role'])) ?> workspace <span>/</span></span>
        <h1><?= e($title) ?></h1>
        <?php if ($subtitle !== ''): ?><div class="sub"><?= e($subtitle) ?></div><?php endif; ?>
      </div>
      <div class="topbar__right">
        <?php if ($user['role'] === 'student'): ?>
        <form class="quick-search" action="<?= e(base_url('student/quizzes.php')) ?>" method="get" role="search">
          <?= icon('search', 16) ?><input name="q" aria-label="Search topics and quizzes" placeholder="Search topics and quizzes…"><kbd>/</kbd>
        </form>
        <?php endif; ?>
        <?php if ($points): ?>
          <span class="chip gold topbar-points" title="Level <?= (int)$points['level'] ?> &mdash; <?= (int)$points['points'] ?> points">
            <?= icon('award', 13) ?>L<?= (int)$points['level'] ?> &middot; <?= (int)$points['points'] ?>
          </span>
          <?php if ($points['streak_days'] > 0): ?>
            <span class="chip neutral" title="Practice streak">
              <?= icon('flame', 13) ?><?= (int)$points['streak_days'] ?>d
            </span>
          <?php endif; ?>
        <?php endif; ?>
        <a class="bell" href="<?= e(base_url('notifications.php')) ?>" title="Notifications">
          <?= icon('bell', 17) ?>
          <?php if ($unread): ?><span class="dot"><?= $unread > 9 ? '9+' : $unread ?></span><?php endif; ?>
        </a>
        <div class="avatar" title="<?= e($user['name']) ?>"><?= e($user['avatar_seed'] ?: initials($user['name'])) ?></div>

      </div>
    </header>

    <main class="content" id="main-content" tabindex="-1">
      <?php if (getenv('HEXMIND_DEMO') === '1'): ?><div class="demo-notice"><?= icon('info', 13) ?> Demo workspace · Sample learning activity. Changes are saved to a separate demo database.</div><?php endif; ?>
      <?php foreach (take_flash() as $f):
            $fi = match ($f['type']) {
                'success' => 'check', 'warning' => 'alert',
                'error'   => 'alert', default   => 'alert',
            }; ?>
        <div class="alert alert--<?= e($f['type']) ?>"><?= icon($fi, 16) ?><div><?= e($f['msg']) ?></div></div>
      <?php endforeach; ?>
<?php
}

function layout_foot(): void
{
    ?>
    </main>
  </div>
</div>
<script src="<?= e(base_url('assets/js/app.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/ai.js')) ?>" data-work-url="<?= e(base_url('api/work.php')) ?>"></script>
</body>
</html>
<?php
}
