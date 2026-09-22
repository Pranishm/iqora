<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('teacher', 'admin');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['add_resource'])) {
        $topicId = (int)($_POST['topic_id'] ?? 0);
        $title   = trim((string)($_POST['title'] ?? ''));
        $type    = (string)($_POST['type'] ?? 'note');
        $url     = trim((string)($_POST['url'] ?? ''));

        if (!$topicId || $title === '') {
            flash('Pick a topic and give the resource a title.', 'error');
        } elseif ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
            flash('That URL is not valid.', 'error');
        } else {
            qx('INSERT INTO resources (topic_id, title, type, url, description, difficulty, est_minutes, added_by)
                VALUES (?,?,?,?,?,?,?,?)',
               [$topicId, $title,
                in_array($type, ['note','video','pdf','link','practice'], true) ? $type : 'note',
                $url !== '' ? $url : null,
                trim((string)($_POST['description'] ?? '')),
                in_array($_POST['difficulty'] ?? '', ['easy','medium','hard'], true) ? $_POST['difficulty'] : 'medium',
                max(1, min(600, (int)($_POST['est_minutes'] ?? 10))), $uid]);
            log_activity($uid, 'resource_added', 'resource', (int)db()->lastInsertId(), $title);
            flash('Resource added to the library.', 'success');
        }
    } elseif (isset($_POST['delete_resource'])) {
        $rid = (int)$_POST['delete_resource'];
        qx('DELETE FROM resources WHERE id=?', [$rid]);
        log_activity($uid, 'resource_deleted', 'resource', $rid);
        flash('Resource removed.', 'success');
    }
    redirect('teacher/resources.php');
}

$resources = q('SELECT r.*, t.name AS topic_name, s.code AS subject_code,
                       u.name AS added_by_name,
                       (SELECT COUNT(*) FROM learning_path_items li WHERE li.resource_id=r.id) AS in_paths
                  FROM resources r
                  JOIN topics t   ON t.id = r.topic_id
                  JOIN subjects s ON s.id = t.subject_id
                  LEFT JOIN users u ON u.id = r.added_by
                 ORDER BY s.code, t.sequence, FIELD(r.difficulty,"easy","medium","hard")');
$topics = q('SELECT t.id, t.name, s.code FROM topics t JOIN subjects s ON s.id=t.subject_id ORDER BY s.code, t.sequence');

layout_head('Resource Library', 'Study material for each topic. Learning paths always offer the easiest first.', $user);
?>

<div class="grid sidebar-right">
  <div class="card card--flush">
    <div style="padding:.9rem 1.1rem 0">
      <div class="search-wrap"><?= icon('search', 16) ?><input class="input" placeholder="Filter resources..." data-filter="#resTable"></div>
    </div>
    <div class="table-wrap">
      <table class="table" id="resTable">
        <thead><tr><th>Resource</th><th>Topic</th><th>Type</th><th>Level</th>
          <th class="num">Est.</th><th class="num">In paths</th><th class="right"></th></tr></thead>
        <tbody>
        <?php foreach ($resources as $r): ?>
          <tr>
            <td><b><?= e($r['title']) ?></b>
              <?php if ($r['description']): ?><div class="tiny muted"><?= e($r['description']) ?></div><?php endif; ?>
              <div class="tiny muted">added by <?= e((string)($r['added_by_name'] ?? 'system')) ?></div></td>
            <td class="small"><?= e($r['topic_name']) ?><div class="tiny muted"><?= e($r['subject_code']) ?></div></td>
            <td><span class="tag"><?= e($r['type']) ?></span></td>
            <td class="small muted"><?= e($r['difficulty']) ?></td>
            <td class="num small"><?= (int)$r['est_minutes'] ?>m</td>
            <td class="num"><?= (int)$r['in_paths'] ?></td>
            <td class="right">
              <div class="flex" style="justify-content:flex-end">
                <?php if (!empty($r['url'])): ?>
                  <a class="btn btn--sm btn--ghost" href="<?= e($r['url']) ?>" target="_blank" rel="noopener">Open</a>
                <?php endif; ?>
                <form method="post"><?= csrf_field() ?>
                  <button class="btn btn--sm btn--danger" name="delete_resource" value="<?= (int)$r['id'] ?>"
                          data-confirm="Delete &quot;<?= e($r['title']) ?>&quot;? Any learning-path step using it keeps the topic but loses the link.">
                    Delete
                  </button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card__head"><h3>Add a resource</h3></div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="field">
        <label for="topic_id">Topic</label>
        <select class="input" id="topic_id" name="topic_id" required>
          <option value="">Select a topic...</option>
          <?php foreach ($topics as $t): ?>
            <option value="<?= (int)$t['id'] ?>"><?= e($t['code']) ?> &mdash; <?= e($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label for="title">Title</label>
        <input class="input" id="title" name="title" required></div>
      <div class="field"><label for="type">Type</label>
        <select class="input" id="type" name="type">
          <option value="note">Note</option><option value="video">Video</option>
          <option value="pdf">PDF</option><option value="practice">Practice</option><option value="link">Link</option>
        </select></div>
      <div class="field"><label for="url">URL (optional)</label>
        <input class="input" id="url" name="url" type="url" placeholder="https://..."></div>
      <div class="field"><label for="description">Description</label>
        <textarea class="input" id="description" name="description" rows="2"></textarea></div>
      <div class="grid c2" style="gap:.6rem">
        <div class="field"><label for="difficulty">Level</label>
          <select class="input" id="difficulty" name="difficulty">
            <option value="easy">Easy</option><option value="medium" selected>Medium</option><option value="hard">Hard</option>
          </select></div>
        <div class="field"><label for="est_minutes">Minutes</label>
          <input class="input" type="number" id="est_minutes" name="est_minutes" value="10" min="1" max="600"></div>
      </div>
      <button class="btn btn--block" name="add_resource" value="1">Add to library</button>
    </form>
  </div>
</div>

<?php layout_foot();
