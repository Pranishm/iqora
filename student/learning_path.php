<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/PathGenerator.php';

$user = require_login('student');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['complete_item'])) {
        try {
            $finished = PathGenerator::completeItem($uid, (int)$_POST['complete_item']);
            flash($finished ? 'That was the last step - your learning path is complete.' : 'Study step marked complete.', 'success');
        } catch (DomainException $ex) {
            flash($ex->getMessage(), 'warning');
        }
    } elseif (isset($_POST['regenerate'])) {
        $id = PathGenerator::generate($uid);
        flash($id ? 'Learning path updated. Completed study resources have been kept.'
                  : 'There are no assessed topics to revise right now. Try a new topic quiz to keep learning.', 'success');
    }
    redirect('student/learning_path.php');
}

$path = PathGenerator::activePath($uid);
$assessment = AnalysisEngine::summary($uid);
$allStrong = $assessment['assessed'] > 0 && $assessment['strong'] === $assessment['assessed'];
$history = q('SELECT * FROM learning_paths WHERE user_id=? AND status<>"active" ORDER BY generated_at DESC LIMIT 5', [$uid]);

layout_head('My Learning Path', 'Built from your quiz results, in the order you should study.', $user);
?>

<?php if (!$path): ?>
  <div class="card">
    <div class="empty">
      <div class="empty__ico"><?= icon('path', 24) ?></div>
      <h3><?= $allStrong ? 'Your assessed topics are strong' : 'Your next study plan starts with a quiz' ?></h3>
      <p class="small"><?= $allStrong
          ? 'You have no weak or moderate topics to revise right now. Assess another topic or practise again to keep your knowledge fresh.'
          : 'Take a topic quiz and HexMind will identify what to revise and build your study steps.' ?></p>
      <a class="btn" href="<?= e(base_url('student/quizzes.php')) ?>"><?= icon('play',15) ?>Browse quizzes</a>
    </div>
  </div>
<?php else: ?>

  <div class="card">
    <div class="card__head">
      <h2>Current Path</h2>
      <span class="right muted small">Generated <?= e(ago($path['generated_at'])) ?></span>
    </div>
    <p class="muted small"><?= e((string)$path['summary']) ?></p>
    <div class="meter-row">
      <div class="meter gold lg"><span style="width:<?= (int)$path['progress_pct'] ?>%"></span></div>
      <span class="val"><?= (int)$path['progress_pct'] ?>%</span>
      <span class="small muted"><?= (int)$path['done_items'] ?> of <?= (int)$path['total_items'] ?> steps complete</span>
      <form method="post" style="margin-left:auto">
        <?= csrf_field() ?>
        <button class="btn btn--ghost btn--sm" name="regenerate" value="1"
                data-confirm="Rebuild your path from the latest analysis? The current one is archived.">
          <?= icon('refresh',13) ?>Regenerate
        </button>
      </form>
    </div>
  </div>

  <?php
  // Group the steps by topic so each gap reads as one block of work.
  $byTopic = [];
  foreach ($path['items'] as $it) $byTopic[(int)$it['topic_id']][] = $it;
  ?>

  <?php foreach ($byTopic as $topicId => $items):
        $first = $items[0];
        $done  = count(array_filter($items, static fn($i) => $i['status'] === 'done')); ?>
    <div class="card">
      <div class="card__head">
        <h3><?= e($first['topic_name']) ?></h3>
        <span class="tag"><?= e($first['subject_code']) ?></span>
        <?php if ($first['topic_status']): ?>
          <span class="chip <?= e(status_class($first['topic_status'])) ?>">
            <?= e(ucfirst($first['topic_status'])) ?> &middot; <?= number_format((float)$first['mastery_score'], 0) ?>%
          </span>
        <?php endif; ?>
        <span class="right muted small"><?= $done ?>/<?= count($items) ?> done</span>
      </div>

      <?php if (!empty($first['reason'])): ?>
        <p class="small muted" style="margin-top:calc(var(--s2) * -1)"><b>Why this topic:</b> <?= e((string)$first['reason']) ?></p>
      <?php endif; ?>

      <?php foreach ($items as $it):
            $isDone = $it['status'] === 'done';
            $title  = $it['resource_title'] ?? $it['quiz_title'] ?? 'Step'; ?>
        <div class="step <?= $isDone ? 'is-done' : '' ?>">
          <span class="step__num"><?= $isDone
                ? icon('check', 15)
                : icon($it['quiz_id'] ? 'quiz' : match ($it['action_type']) {
                        'watch' => 'play', 'read' => 'results', 'practice' => 'edit', default => 'book' }, 15) ?></span>
          <div class="step__body">
            <div class="step__title"><?= e($title) ?></div>
            <div class="step__meta">
              <span class="tag"><?= e($it['action_type']) ?></span>
              <?php if ($it['resource_type']): ?>
                <span><?= e(strtoupper((string)$it['resource_type'])) ?></span>
                <span class="dim">&middot;</span><span><?= e((string)$it['resource_difficulty']) ?></span>
                <span class="dim">&middot;</span><span><?= icon('clock', 12) ?> <?= (int)$it['est_minutes'] ?> min</span>
              <?php elseif ($it['quiz_id']): ?>
                <span>Completes automatically after a new retest scores <?= STRONG_THRESHOLD ?>% or higher</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($it['resource_desc'])): ?>
              <div class="step__desc"><?= e((string)$it['resource_desc']) ?></div>
            <?php endif; ?>
          </div>
          <div class="step__action">
            <?php if ($it['quiz_id']): ?>
              <a class="btn btn--sm btn--gold" href="<?= e(base_url('student/quiz.php?id=' . (int)$it['quiz_id'])) ?>"><?= icon('play',13) ?>Take quiz</a>
            <?php else: ?>
              <a class="btn btn--sm btn--ghost" href="<?= e(base_url('student/resource.php?id=' . (int)$it['resource_id'])) ?>"><?= icon('book',13) ?>Study material</a>
            <?php endif; ?>
            <?php if (!$isDone && !$it['quiz_id'] && $it['resource_id']): ?>
              <form method="post">
                <?= csrf_field() ?>
                <button class="btn btn--sm btn--ghost" name="complete_item" value="<?= (int)$it['id'] ?>"><?= icon('check',13) ?>Done</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($history): ?>
  <div class="card">
    <div class="card__head"><h3>Previous paths</h3></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Generated</th><th class="num">Weak topics</th><th>Status</th><th>Summary</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
          <tr>
            <td class="small"><?= e(date('d M Y, H:i', strtotime((string)$h['generated_at']))) ?></td>
            <td class="num"><?= (int)$h['weak_count'] ?></td>
            <td><span class="tag"><?= e($h['status']) ?></span></td>
            <td class="small muted"><?= e((string)$h['summary']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php layout_foot();
