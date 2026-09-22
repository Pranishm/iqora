<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('student');
$uid = (int)$user['id'];
$param = static fn(string $name): string => is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : '';
$subjectId = max(0, (int)$param('subject'));
$topicId = max(0, (int)$param('topic'));
$search = mb_substr($param('q'), 0, 120);
$cadence = in_array($param('cadence'), ['practice', 'weekly', 'monthly'], true) ? $param('cadence') : '';
$availability = in_array($param('availability'), ['all', 'upcoming', 'closed'], true) ? $param('availability') : 'available';
$today = date('Y-m-d');

$subjects = q('SELECT s.id, s.name, s.code FROM subjects s
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    ORDER BY s.code', [$uid]);
$topics = q('SELECT t.id, t.name, t.subject_id, s.code FROM topics t
    JOIN subjects s ON s.id=t.subject_id
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    ORDER BY s.code, t.sequence, t.name', [$uid]);

$sql = 'SELECT qz.*, s.name AS subject_name, s.code AS subject_code, t.name AS topic_name,
        (SELECT COUNT(*) FROM questions qn WHERE qn.quiz_id=qz.id) AS q_count,
        tp.mastery_score, tp.status AS topic_status,
        (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.quiz_id=qz.id AND qa.user_id=? AND qa.status="submitted") AS my_attempts,
        (SELECT MAX(qa.accuracy) FROM quiz_attempts qa WHERE qa.quiz_id=qz.id AND qa.user_id=? AND qa.status="submitted") AS best_accuracy
    FROM quizzes qz
    JOIN subjects s ON s.id=qz.subject_id
    JOIN enrollments e ON e.subject_id=s.id AND e.user_id=? AND e.role_in="student"
    LEFT JOIN topics t ON t.id=qz.topic_id
    LEFT JOIN topic_performance tp ON tp.topic_id=qz.topic_id AND tp.user_id=?
    WHERE qz.is_active=1';
$args = [$uid, $uid, $uid, $uid];
if ($subjectId) { $sql .= ' AND s.id=?'; $args[] = $subjectId; }
if ($topicId) { $sql .= ' AND t.id=?'; $args[] = $topicId; }
if ($cadence !== '') { $sql .= ' AND qz.cadence=?'; $args[] = $cadence; }
if ($search !== '') {
    $sql .= ' AND (qz.title LIKE ? OR t.name LIKE ? OR s.name LIKE ?)';
    array_push($args, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$sql .= ' ORDER BY s.code, COALESCE(t.sequence,0), qz.id';
$quizzes = [];
foreach (q($sql, $args) as $quiz) {
    $state = !empty($quiz['opens_on']) && $quiz['opens_on'] > $today ? 'upcoming'
           : (!empty($quiz['closes_on']) && $quiz['closes_on'] < $today ? 'closed' : 'available');
    $quiz['availability'] = $state;
    if ($availability === 'all' || $availability === $state) $quizzes[] = $quiz;
}

layout_head('Topic Quizzes', 'Find your starting point. Each quiz helps shape what you learn next.', $user);
?>

<section class="catalog-intro">
  <div><span class="eyebrow">ASSESS · UNDERSTAND · IMPROVE</span>
    <h2>A little practice. A clearer picture.</h2>
    <p class="muted">Choose a topic from your subjects. Your answers update your mastery, identify gaps, and shape your personal learning plan.</p>
  </div>
  <a class="btn btn--ghost" href="<?= e(base_url('student/learning_path.php')) ?>"><?= icon('path', 16) ?>My learning plan</a>
</section>

<div class="card catalog-filters">
  <form method="get" class="toolbar catalog-filter-form" role="search" aria-label="Find a quiz">
    <div class="grow catalog-search"><label class="form-label" for="quiz-search">Search quizzes</label>
      <input class="input" id="quiz-search" name="q" type="search" maxlength="120" value="<?= e($search) ?>" placeholder="Topic, quiz or subject">
    </div>
    <div><label class="form-label" for="quiz-subject">Subject</label>
      <select class="input" id="quiz-subject" name="subject">
        <option value="0">All my subjects</option>
        <?php foreach ($subjects as $subject): ?>
          <option value="<?= (int)$subject['id'] ?>" <?= $subjectId === (int)$subject['id'] ? 'selected' : '' ?>><?= e($subject['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label class="form-label" for="quiz-topic">Topic</label>
      <select class="input" id="quiz-topic" name="topic">
        <option value="0">All topics</option>
        <?php foreach ($topics as $topic): ?>
          <option value="<?= (int)$topic['id'] ?>" <?= $topicId === (int)$topic['id'] ? 'selected' : '' ?>><?= e($topic['code'] . ' · ' . $topic['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label class="form-label" for="quiz-cadence">Quiz type</label>
      <select class="input" id="quiz-cadence" name="cadence">
        <option value="">All types</option>
        <?php foreach (['practice' => 'Practice', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $value => $label): ?>
          <option value="<?= e($value) ?>" <?= $cadence === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label class="form-label" for="quiz-availability">Availability</label>
      <select class="input" id="quiz-availability" name="availability">
        <?php foreach (['available' => 'Available now', 'upcoming' => 'Upcoming', 'closed' => 'Closed', 'all' => 'All published'] as $value => $label): ?>
          <option value="<?= e($value) ?>" <?= $availability === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="catalog-filter-actions"><button class="btn" type="submit">Apply filters</button>
      <a class="btn btn--ghost" href="<?= e(base_url('student/quizzes.php')) ?>">Reset</a></div>
  </form>
</div>

<div class="catalog-heading"><h2><?= count($quizzes) ?> <?= count($quizzes) === 1 ? 'quiz' : 'quizzes' ?></h2>
  <p class="small muted"><?= $availability === 'available' ? 'Ready when you are' : 'Published for your enrolled subjects' ?></p></div>

<?php if (!$quizzes): ?>
  <div class="card"><div class="empty"><div class="empty__ico"><?= icon('quiz', 28) ?></div>
    <h3><?= !$subjects ? 'Your subjects are not assigned yet' : 'No quizzes match these filters' ?></h3>
    <p><?= !$subjects ? 'Your college can enrol you in your subjects. Published quizzes will appear here once you are enrolled.' : 'Try another topic, clear your search, or check upcoming quizzes.' ?></p>
    <?php if ($subjects): ?><a class="btn btn--ghost" href="<?= e(base_url('student/quizzes.php?availability=all')) ?>">Show all my quizzes</a><?php endif; ?>
  </div></div>
<?php else: ?>
  <div class="grid c3 catalog-grid">
  <?php foreach ($quizzes as $quiz):
    $status = $quiz['topic_status'] ?? 'unassessed';
    $assessed = $status !== 'unassessed' && $quiz['mastery_score'] !== null;
    $canStart = $quiz['availability'] === 'available' && (int)$quiz['q_count'] > 0;
    $label = $assessed ? ucfirst($status) . ' · ' . number_format((float)$quiz['mastery_score'], 0) . '% mastery' : 'Not assessed';
  ?>
    <article class="card catalog-card quiz-card">
      <div class="catalog-card__top"><span class="catalog-icon"><?= icon('quiz', 22) ?></span>
        <span class="tag"><?= e(ucfirst($quiz['cadence'])) ?><?= $quiz['period_label'] ? ' · ' . e($quiz['period_label']) : '' ?></span></div>
      <div class="eyebrow"><?= e($quiz['subject_code']) ?> · <?= e($quiz['subject_name']) ?></div>
      <h3><?= e($quiz['title']) ?></h3>
      <?php if ($quiz['topic_name'] && $quiz['title'] !== $quiz['topic_name']): ?><p class="small muted catalog-card__topic"><?= e($quiz['topic_name']) ?></p><?php endif; ?>
      <?php if ($quiz['description']): ?><p class="small muted catalog-card__description"><?= e($quiz['description']) ?></p><?php endif; ?>
      <div class="catalog-meta"><span><?= icon('results', 14) ?><?= (int)$quiz['q_count'] ?> questions</span>
        <span><?= icon('clock', 14) ?><?= e(mmss((int)$quiz['time_limit_sec'])) ?></span>
        <span><?= e(ucfirst($quiz['difficulty'])) ?></span></div>
      <div class="catalog-status"><span class="chip <?= e(status_class($status)) ?>"><?= e($label) ?></span></div>
      <?php if ($quiz['my_attempts']): ?><p class="tiny muted"><?= (int)$quiz['my_attempts'] ?> <?= (int)$quiz['my_attempts'] === 1 ? 'attempt' : 'attempts' ?> · Best accuracy <?= number_format((float)$quiz['best_accuracy'], 0) ?>%</p><?php endif; ?>
      <?php if ($quiz['opens_on'] || $quiz['closes_on']): ?>
        <p class="tiny muted catalog-dates"><?php if ($quiz['opens_on']): ?>Opens <?= e(date('j M Y', strtotime($quiz['opens_on']))) ?><?php endif; ?><?php if ($quiz['closes_on']): ?><?= $quiz['opens_on'] ? ' · ' : '' ?>Closes <?= e(date('j M Y', strtotime($quiz['closes_on']))) ?><?php endif; ?></p>
      <?php endif; ?>
      <div class="catalog-card__footer">
        <?php if ($canStart): ?><a class="btn <?= $status === 'weak' ? 'btn--gold' : '' ?> btn--block" href="<?= e(base_url('student/quiz.php?id=' . (int)$quiz['id'])) ?>"><?= icon('play', 14) ?><?= $quiz['my_attempts'] ? 'Retake quiz' : 'Start quiz' ?><span class="sr-only">: <?= e($quiz['title']) ?></span></a>
        <?php else: ?><span class="catalog-unavailable"><?= $quiz['availability'] === 'upcoming' ? 'Opens soon' : ($quiz['availability'] === 'closed' ? 'Quiz closed' : 'Questions being prepared') ?></span><?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php layout_foot();
