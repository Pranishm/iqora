<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('student');
$uid = (int)$user['id'];
$id = is_string($_GET['id'] ?? null) ? max(0, (int)$_GET['id']) : 0;
$resource = q1('SELECT r.*, t.name AS topic_name, t.subject_id, s.name AS subject_name, s.code AS subject_code,
        tp.mastery_score, tp.status AS topic_status FROM resources r
    JOIN topics t ON t.id=r.topic_id JOIN subjects s ON s.id=t.subject_id
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    LEFT JOIN topic_performance tp ON tp.topic_id=t.id AND tp.user_id=? WHERE r.id=?', [$uid, $uid, $id]);

if (!$resource) {
    http_response_code(404);
    layout_head('Resource not found', 'This material is not available in your enrolled subjects.', $user);
    ?><div class="card"><div class="empty"><div class="empty__ico"><?= icon('book', 28) ?></div>
      <h2>Let’s find another resource</h2><p>The resource may have been removed or belong to another subject.</p>
      <a class="btn" href="<?= e(base_url('student/resources.php')) ?>">Back to resource library</a></div></div><?php
    layout_foot();
    exit;
}

$body = trim((string)$resource['body']);
$url = trim((string)$resource['url']);
$hasUrl = filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
$host = strtolower((string)parse_url($url, PHP_URL_HOST));
$path = (string)parse_url($url, PHP_URL_PATH);
$isVideoSearch = in_array($host, ['youtube.com', 'www.youtube.com'], true) && $path === '/results';
$externalLabel = $isVideoSearch ? 'Browse video search results' : ($resource['type'] === 'video' ? 'Open video resource' : ($resource['type'] === 'pdf' && !str_ends_with(strtolower($path), '.pdf') ? 'Open reference website' : 'Open external resource'));
$today = date('Y-m-d');
$quiz = q1('SELECT qz.id, qz.title FROM quizzes qz WHERE qz.topic_id=? AND qz.subject_id=? AND qz.is_active=1
    AND (qz.opens_on IS NULL OR qz.opens_on<=?) AND (qz.closes_on IS NULL OR qz.closes_on>=?)
    AND EXISTS (SELECT 1 FROM questions qn WHERE qn.quiz_id=qz.id)
    ORDER BY qz.is_diagnostic DESC, qz.id LIMIT 1', [(int)$resource['topic_id'], (int)$resource['subject_id'], $today, $today]);

layout_head('Study Resource', $resource['subject_name'] . ' · ' . $resource['topic_name'], $user);
?>
<div class="resource-breadcrumb"><a class="small" href="<?= e(base_url('student/resources.php?subject=' . (int)$resource['subject_id'])) ?>">← Back to resource library</a></div>
<div class="grid sidebar-right resource-layout">
  <article class="card resource-reader">
    <div class="eyebrow"><?= e($resource['subject_code']) ?> · <?= e($resource['topic_name']) ?></div>
    <h2><?= e($resource['title']) ?></h2>
    <div class="catalog-meta"><span><?= e(ucfirst($resource['type'])) ?></span><span><?= e(ucfirst($resource['difficulty'])) ?></span><span><?= icon('clock', 14) ?><?= (int)$resource['est_minutes'] ?> min suggested</span></div>
    <?php if ($resource['description']): ?><section class="resource-section"><h3>Resource overview</h3><p><?= nl2br(e($resource['description'])) ?></p></section><?php endif; ?>
    <?php if ($body !== ''): ?>
      <section class="resource-section"><h3>Study material</h3><div class="resource-body"><?= nl2br(e($body)) ?></div></section>
    <?php endif; ?>
    <?php if ($hasUrl): ?>
      <section class="resource-section"><h3><?= $isVideoSearch ? 'Explore videos on this topic' : 'Continue with this resource' ?></h3>
        <p class="small muted"><?= $isVideoSearch ? 'This resource links to a topic search. Choose a result that matches your syllabus.' : 'The linked material opens on the provider’s website in a new tab.' ?></p>
        <a class="btn" href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><?= icon('external', 15) ?><?= e($externalLabel) ?><span class="sr-only"> (opens in a new tab)</span></a>
        <p class="tiny muted resource-source"><?= e($host) ?></p>
      </section>
    <?php elseif ($body === ''): ?>
      <div class="alert alert--info resource-section"><?= icon('book', 18) ?><div><b>Full material has not been attached yet.</b><br>The overview is available above. You can practise this topic with an available quiz or explore related resources.</div></div>
    <?php endif; ?>
  </article>
  <aside>
    <div class="card"><div class="card__head"><h3>Make it stick</h3></div>
      <p class="small muted">Use this study routine for <?= e($resource['topic_name']) ?>.</p>
      <ol class="resource-guidance"><li>Review the available material and write down the main ideas in your own words.</li><li>Try an example without looking at your notes.</li><li>Take a topic quiz to check what you understand and update your learning plan.</li></ol>
      <?php if ($quiz): ?><a class="btn btn--gold btn--block" href="<?= e(base_url('student/quiz.php?id=' . (int)$quiz['id'])) ?>"><?= icon('play', 14) ?>Practise this topic</a>
      <?php else: ?><p class="small muted">There is no published quiz available for this topic yet.</p><?php endif; ?>
    </div>
    <div class="card"><h3>Your next step</h3><p class="small muted">Keep working through the topics in your personal learning plan.</p>
      <a class="btn btn--ghost btn--block" href="<?= e(base_url('student/learning_path.php')) ?>"><?= icon('path', 15) ?>Open learning plan</a>
      <a class="resource-related small" href="<?= e(base_url('student/resources.php?topic=' . (int)$resource['topic_id'])) ?>">More resources for this topic →</a>
    </div>
  </aside>
</div>
<?php layout_foot();
