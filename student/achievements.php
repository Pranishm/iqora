<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/Gamification.php';

$user = require_login('student');
$uid  = (int)$user['id'];

$stats  = Gamification::stats($uid);
$badges = Gamification::badgesOf($uid);
$board  = Gamification::leaderboard(10);
$earned = array_values(array_filter($badges, static fn($b) => $b['awarded_at'] !== null));

layout_head('Achievements', 'Your points, level, practice streak and badges.', $user);
?>

<div class="grid c4">
  <div class="stat gold"><div class="stat__label">Level</div>
    <div class="stat__value"><?= (int)$stats['level'] ?></div>
    <div class="stat__meta"><?= (int)$stats['points'] ?> total points</div></div>
  <div class="stat"><div class="stat__label">Next Level</div>
    <div class="stat__value" style="font-size:1.4rem"><?= (int)$stats['level_progress'] ?><small>%</small></div>
    <div class="meter gold lg mt1"><span style="width:<?= (int)$stats['level_progress'] ?>%"></span></div></div>
  <div class="stat strong"><div class="stat__label">Practice Streak</div>
    <div class="stat__value"><?= (int)$stats['streak_days'] ?><small> days</small></div>
    <div class="stat__meta">last active <?= e($stats['last_activity'] ? date('d M', strtotime((string)$stats['last_activity'])) : 'never') ?></div></div>
  <div class="stat"><div class="stat__label">Badges Earned</div>
    <div class="stat__value"><?= count($earned) ?><small>/<?= count($badges) ?></small></div>
    <div class="stat__meta">Keep practising to unlock more</div></div>
</div>

<div class="grid sidebar-right mt1">
  <div class="card">
    <div class="card__head"><h2>Badges</h2>
      <span class="right muted small"><?= count($earned) ?> unlocked</span></div>
    <div class="badge-grid">
      <?php foreach ($badges as $b): $has = $b['awarded_at'] !== null; ?>
        <div class="badge <?= $has ? '' : 'locked' ?>" title="<?= e($b['description']) ?>">
          <div class="badge__ico"><?= icon((string)$b['icon'], 21) ?></div>
          <div class="badge__name"><?= e($b['name']) ?></div>
          <div class="badge__desc"><?= e($b['description']) ?></div>
          <?php if ($has): ?>
            <div class="tiny muted" style="margin-top:.35rem"><?= e(ago($b['awarded_at'])) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card">
    <div class="card__head"><h3>Class Leaderboard</h3></div>
    <?php foreach ($board as $i => $row):
          $isMe = (int)$row['id'] === $uid; ?>
      <div class="lrow<?= $isMe ? ' is-me' : '' ?>">
        <span class="lrow__rank"><?= $i + 1 ?></span>
        <span class="avatar sm <?= $i === 0 ? 'gold' : '' ?>"><?= e($row['avatar_seed'] ?: initials($row['name'])) ?></span>
        <div class="lrow__body">
          <div class="lrow__title"><?= e($row['name']) ?><?= $isMe ? ' <span class="tiny dim">(you)</span>' : '' ?></div>
          <div class="lrow__meta"><?= (int)$row['badge_count'] ?> badges &middot; Level <?= (int)$row['level'] ?></div>
        </div>
        <span class="chip gold"><?= (int)$row['points'] ?></span>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php layout_foot();
