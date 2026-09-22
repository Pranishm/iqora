<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('student');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id     = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if ($id && in_array($action, ['done', 'dismissed'], true)) {
        qx('UPDATE reminders SET status=? WHERE id=? AND user_id=?', [$action, $id, $uid]);
        flash($action === 'done' ? 'Reminder marked as revised.' : 'Reminder dismissed.', 'success');
    }
    redirect('student/reminders.php');
}

$pending = q('SELECT r.*, t.name AS topic_name, s.code AS subject_code,
                     tp.status AS topic_status, tp.mastery_score
                FROM reminders r
                JOIN topics t   ON t.id = r.topic_id
                JOIN subjects s ON s.id = t.subject_id
                LEFT JOIN topic_performance tp ON tp.topic_id = r.topic_id AND tp.user_id = r.user_id
               WHERE r.user_id=? AND r.status="pending"
               ORDER BY r.due_date ASC', [$uid]);

$past = q('SELECT r.*, t.name AS topic_name FROM reminders r
             JOIN topics t ON t.id = r.topic_id
            WHERE r.user_id=? AND r.status<>"pending"
            ORDER BY r.due_date DESC LIMIT 10', [$uid]);

layout_head('Revision Reminders', 'Nudges to go back over topics before you forget them.', $user);
?>

<?php if (!$pending): ?>
  <div class="card"><div class="empty"><div class="empty__ico"><?= icon('clock', 24) ?></div>
    <h3>No pending reminders</h3>
    <p class="small">A reminder is created automatically whenever a weak topic joins your learning path.</p>
  </div></div>
<?php else: ?>
  <div class="card card--flush">
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Topic</th><th>Reminder</th><th>Mastery</th><th>Due</th><th class="right">Action</th></tr></thead>
        <tbody>
        <?php foreach ($pending as $r):
              $overdue = strtotime((string)$r['due_date']) < strtotime(date('Y-m-d')); ?>
          <tr>
            <td><b><?= e($r['topic_name']) ?></b><div class="tiny muted"><?= e($r['subject_code']) ?></div></td>
            <td class="small"><?= e($r['message']) ?></td>
            <td>
              <?php if ($r['topic_status']): ?>
                <span class="chip <?= e(status_class($r['topic_status'])) ?>"><?= number_format((float)$r['mastery_score'], 0) ?>%</span>
              <?php else: ?><span class="chip is-none">n/a</span><?php endif; ?>
            </td>
            <td class="small <?= $overdue ? '' : 'muted' ?>">
              <?= e(date('d M Y', strtotime((string)$r['due_date']))) ?>
              <?php if ($overdue): ?><span class="chip is-weak">Overdue</span><?php endif; ?>
            </td>
            <td class="right">
              <div class="flex" style="justify-content:flex-end">
                <a class="btn btn--sm btn--ghost" href="<?= e(base_url('student/resources.php?topic=' . (int)$r['topic_id'])) ?>">Revise</a>
                <form method="post"><?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn--sm" name="action" value="done">Done</button>
                </form>
                <form method="post"><?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn--sm btn--ghost" name="action" value="dismissed">Dismiss</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php if ($past): ?>
  <div class="card">
    <div class="card__head"><h3>History</h3></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Topic</th><th>Due</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($past as $r): ?>
          <tr>
            <td class="small"><?= e($r['topic_name']) ?></td>
            <td class="small muted"><?= e(date('d M Y', strtotime((string)$r['due_date']))) ?></td>
            <td><span class="tag"><?= e($r['status']) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php layout_foot();
