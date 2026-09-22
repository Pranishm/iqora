<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';

$user = require_login();
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['mark_all'])) {
        qx('UPDATE notifications SET is_read=1 WHERE user_id=?', [$uid]);
        flash('All notifications marked as read.', 'success');
    } elseif (isset($_POST['clear'])) {
        qx('DELETE FROM notifications WHERE user_id=? AND is_read=1', [$uid]);
        flash('Read notifications cleared.', 'success');
    }
    redirect('notifications.php');
}

$items = q('SELECT * FROM notifications WHERE user_id=? ORDER BY is_read ASC, created_at DESC LIMIT 100', [$uid]);
$unread = count(array_filter($items, static fn($n) => (int)$n['is_read'] === 0));

// Opening the page marks everything seen.
if ($unread > 0) qx('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0', [$uid]);

layout_head('Notifications', $unread > 0 ? $unread . ' new' : 'You are all caught up.', $user);
?>

<div class="card">
  <div class="card__head">
    <h2>Inbox</h2>
    <div class="right flex">
      <form method="post"><?= csrf_field() ?>
        <button class="btn btn--ghost btn--sm" name="mark_all" value="1">Mark all read</button></form>
      <form method="post"><?= csrf_field() ?>
        <button class="btn btn--ghost btn--sm" name="clear" value="1"
                data-confirm="Delete all read notifications?">Clear read</button></form>
    </div>
  </div>

  <?php if (!$items): ?>
    <div class="empty"><div class="empty__ico"><?= icon('bell', 24) ?></div><h3>Nothing here yet</h3>
      <p class="small">Quiz results, learning path updates and new badges will show up here.</p></div>
  <?php else: ?>
    <?php foreach ($items as $n):
          $cls = match ($n['type']) { 'success' => 'is-strong', 'warning' => 'is-moderate', 'reminder' => 'is-weak', default => 'neutral' }; ?>
      <div class="step" style="<?= (int)$n['is_read'] === 0 ? 'background:var(--surface-2);margin:0 -1.25rem;padding-left:1.25rem;padding-right:1.25rem' : '' ?>">
        <span class="chip <?= e($cls) ?>" style="height:fit-content"><?= e(ucfirst($n['type'])) ?></span>
        <div class="step__body">
          <div class="step__title"><?= e($n['title']) ?></div>
          <div class="step__meta"><?= e($n['message']) ?></div>
        </div>
        <div class="step__action">
          <span class="tiny muted"><?= e(ago($n['created_at'])) ?></span>
          <?php if (!empty($n['link'])): ?>
            <a class="btn btn--sm btn--ghost" href="<?= e(base_url((string)$n['link'])) ?>">Open</a>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php layout_foot();
