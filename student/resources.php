<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('student');
$uid = (int)$user['id'];
$param = static fn(string $name): string => is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : '';
$subjectId = max(0, (int)$param('subject'));
$topicId = max(0, (int)$param('topic'));
$type = in_array($param('type'), ['note', 'video', 'pdf', 'link', 'practice'], true) ? $param('type') : '';
$search = mb_substr($param('q'), 0, 120);
$types = ['note' => 'Notes', 'video' => 'Video', 'pdf' => 'PDF / reference', 'link' => 'Link', 'practice' => 'Practice'];

$subjects = q('SELECT s.id, s.name, s.code FROM subjects s
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student" ORDER BY s.code', [$uid]);
$topics = q('SELECT t.id, t.name, s.code FROM topics t JOIN subjects s ON s.id=t.subject_id
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    ORDER BY s.code, t.sequence', [$uid]);
$sql = 'SELECT r.*, t.name AS topic_name, s.name AS subject_name, s.code AS subject_code,
        tp.status AS topic_status, tp.mastery_score FROM resources r
    JOIN topics t ON t.id=r.topic_id JOIN subjects s ON s.id=t.subject_id
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    LEFT JOIN topic_performance tp ON tp.topic_id=t.id AND tp.user_id=? WHERE 1=1';
$args = [$uid, $uid];
if ($subjectId) { $sql .= ' AND s.id=?'; $args[] = $subjectId; }
if ($topicId) { $sql .= ' AND t.id=?'; $args[] = $topicId; }
if ($type !== '') { $sql .= ' AND r.type=?'; $args[] = $type; }
if ($search !== '') {
    $sql .= ' AND (r.title LIKE ? OR t.name LIKE ? OR r.description LIKE ?)';
    array_push($args, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$sql .= ' ORDER BY CASE tp.status WHEN "weak" THEN 0 WHEN "moderate" THEN 1 WHEN "strong" THEN 3 ELSE 2 END,
    s.code, t.sequence, FIELD(r.difficulty,"easy","medium","hard"), r.id';
$resources = q($sql, $args);

layout_head('Resource Library', 'Build your understanding, one topic at a time.', $user);
?>

<section class="catalog-intro"><div><span class="eyebrow">YOUR STUDY SHELF</span>
  <h2>The right material for your next step.</h2>
  <p class="muted">Explore materials for your enrolled subjects. Topics that need more practice appear first.</p></div>
  <a class="btn btn--ghost" href="<?= e(base_url('student/learning_path.php')) ?>"><?= icon('path', 16) ?>My learning plan</a>
</section>

<div class="card catalog-filters"><form method="get" class="toolbar catalog-filter-form" role="search" aria-label="Find learning resources">
  <div class="grow catalog-search"><label class="form-label" for="resource-search">Search resources</label>
    <input class="input" id="resource-search" name="q" type="search" maxlength="120" value="<?= e($search) ?>" placeholder="Title or topic"></div>
  <div><label class="form-label" for="resource-subject">Subject</label><select class="input" id="resource-subject" name="subject">
    <option value="0">All my subjects</option>
    <?php foreach ($subjects as $subject): ?><option value="<?= (int)$subject['id'] ?>" <?= $subjectId === (int)$subject['id'] ? 'selected' : '' ?>><?= e($subject['name']) ?></option><?php endforeach; ?>
  </select></div>
  <div><label class="form-label" for="resource-topic">Topic</label><select class="input" id="resource-topic" name="topic">
    <option value="0">All topics</option>
    <?php foreach ($topics as $topic): ?><option value="<?= (int)$topic['id'] ?>" <?= $topicId === (int)$topic['id'] ? 'selected' : '' ?>><?= e($topic['code'] . ' · ' . $topic['name']) ?></option><?php endforeach; ?>
  </select></div>
  <div><label class="form-label" for="resource-type">Material type</label><select class="input" id="resource-type" name="type">
    <option value="">All types</option>
    <?php foreach ($types as $value => $label): ?><option value="<?= e($value) ?>" <?= $type === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select></div>
  <div class="catalog-filter-actions"><button class="btn" type="submit">Apply filters</button><a class="btn btn--ghost" href="<?= e(base_url('student/resources.php')) ?>">Reset</a></div>
</form></div>

<div class="catalog-heading"><h2><?= count($resources) ?> <?= count($resources) === 1 ? 'resource' : 'resources' ?></h2><p class="small muted">Start with a topic you want to strengthen</p></div>
<?php if (!$resources): ?>
  <div class="card"><div class="empty"><div class="empty__ico"><?= icon('book', 28) ?></div>
    <h3><?= !$subjects ? 'Your study shelf is waiting' : 'No resources match these filters' ?></h3>
    <p><?= !$subjects ? 'Your college needs to enrol you in your subjects before materials can appear here.' : 'Try another topic or clear your filters to explore your subjects.' ?></p>
    <?php if ($subjects): ?><a class="btn btn--ghost" href="<?= e(base_url('student/resources.php')) ?>">Show all resources</a><?php endif; ?>
  </div></div>
<?php else: ?>
  <div class="grid c3 catalog-grid">
  <?php foreach ($resources as $resource):
    $hasBody = trim((string)$resource['body']) !== '';
    $url = trim((string)$resource['url']);
    $hasUrl = filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    $iconName = match ($resource['type']) { 'video' => 'play', 'practice' => 'edit', 'pdf' => 'results', 'link' => 'external', default => 'book' };
  ?>
    <article class="card catalog-card resource-card">
      <div class="catalog-card__top"><span class="catalog-icon"><?= icon($iconName, 22) ?></span><span class="tag"><?= e($types[$resource['type']] ?? $resource['type']) ?></span></div>
      <div class="eyebrow"><?= e($resource['subject_code']) ?> · <?= e($resource['topic_name']) ?></div>
      <h3><?= e($resource['title']) ?></h3>
      <?php if ($resource['description']): ?><p class="small muted catalog-card__description"><?= e($resource['description']) ?></p><?php endif; ?>
      <div class="catalog-meta"><span><?= icon('clock', 14) ?><?= (int)$resource['est_minutes'] ?> min suggested</span><span><?= e(ucfirst($resource['difficulty'])) ?></span></div>
      <div class="catalog-status">
        <?php if ($resource['topic_status'] === 'weak'): ?><span class="chip is-weak">Recommended for your gaps</span>
        <?php elseif ($resource['topic_status'] === 'moderate'): ?><span class="chip is-moderate">Keep building mastery</span><?php endif; ?>
        <?php if (!$hasBody && !$hasUrl): ?><span class="tag">Overview only</span><?php endif; ?>
      </div>
      <div class="catalog-card__footer"><a class="btn btn--ghost btn--block" href="<?= e(base_url('student/resource.php?id=' . (int)$resource['id'])) ?>"><?= $hasBody ? 'Read material' : ($hasUrl ? 'View resource' : 'View overview') ?><span class="sr-only">: <?= e($resource['title']) ?></span><?= icon('chevron-right', 14) ?></a></div>
    </article>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php layout_foot();
