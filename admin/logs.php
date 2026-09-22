<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user   = require_login('admin');
$action = trim((string)($_GET['action'] ?? ''));
$page   = max(1, (int)($_GET['page'] ?? 1));
$per    = 50;

$where = $action !== '' ? 'WHERE al.action = ?' : '';
$args  = $action !== '' ? [$action] : [];

$total = (int) qv("SELECT COUNT(*) FROM activity_logs al $where", $args, 0);
$pages = max(1, (int) ceil($total / $per));
$page  = min($page, $pages);
$offset = ($page - 1) * $per;

$logs = q("SELECT al.*, u.name AS user_name, u.role
             FROM activity_logs al LEFT JOIN users u ON u.id = al.user_id
             $where
            ORDER BY al.created_at DESC, al.id DESC
            LIMIT $per OFFSET $offset", $args);

$actions = q('SELECT action, COUNT(*) AS n FROM activity_logs GROUP BY action ORDER BY n DESC');

layout_head('Activity Logs', 'Everything that has happened on the platform, newest first.', $user);
?>

<div class="card">
  <form method="get" class="toolbar">
    <div class="grow" style="max-width:340px">
      <label class="form-label" for="action">Action</label>
      <select class="input" id="action" name="action" onchange="this.form.submit()">
        <option value="">All actions</option>
        <?php foreach ($actions as $a): ?>
          <option value="<?= e($a['action']) ?>" <?= $action === $a['action'] ? 'selected' : '' ?>>
            <?= e($a['action']) ?> (<?= (int)$a['n'] ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <a class="btn btn--ghost" href="<?= e(base_url('admin/logs.php')) ?>"><?= icon('refresh',14) ?>Reset</a>
  </form>
</div>

<div class="card card--flush">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Entity</th><th>Detail</th><th>IP</th></tr></thead>
      <tbody>
      <?php foreach ($logs as $l): ?>
        <tr>
          <td class="small mono"><?= e(date('d M Y H:i:s', strtotime((string)$l['created_at']))) ?></td>
          <td class="small"><?= e((string)($l['user_name'] ?? 'system')) ?>
            <?php if ($l['role']): ?><span class="tag"><?= e($l['role']) ?></span><?php endif; ?></td>
          <td><span class="tag"><?= e($l['action']) ?></span></td>
          <td class="small muted"><?= e((string)$l['entity']) ?><?= $l['entity_id'] ? ' #' . (int)$l['entity_id'] : '' ?></td>
          <td class="small muted"><?= e((string)$l['detail']) ?></td>
          <td class="tiny muted"><?= e((string)$l['ip_address']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$logs): ?>
        <tr><td colspan="6" class="center muted small" style="padding:var(--s8)">No log entries match that filter.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($pages > 1): ?>
  <div class="card flex-between">
    <a class="btn btn--ghost btn--sm <?= $page <= 1 ? 'is-disabled' : '' ?>"
       href="<?= e(base_url('admin/logs.php?page=' . ($page - 1) . '&action=' . urlencode($action))) ?>">Previous</a>
    <span class="small muted">Page <?= $page ?> of <?= $pages ?></span>
    <a class="btn btn--ghost btn--sm <?= $page >= $pages ? 'is-disabled' : '' ?>"
       href="<?= e(base_url('admin/logs.php?page=' . ($page + 1) . '&action=' . urlencode($action))) ?>">Next</a>
  </div>
<?php endif; ?>

<?php layout_foot();
