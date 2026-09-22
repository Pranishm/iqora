<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('student');
$uid  = (int)$user['id'];

$attempts = q('SELECT qa.*, qz.title, t.name AS topic_name, s.code AS subject_code
                 FROM quiz_attempts qa
                 JOIN quizzes qz  ON qz.id = qa.quiz_id
                 JOIN subjects s  ON s.id = qz.subject_id
                 LEFT JOIN topics t ON t.id = qz.topic_id
                WHERE qa.user_id=? AND qa.status="submitted"
                ORDER BY qa.submitted_at DESC', [$uid]);

layout_head('Quiz Results', 'Every quiz you have finished, newest first.', $user);
?>

<?php if (!$attempts): ?>
  <div class="card">
    <div class="empty">
      <div class="empty__ico"><?= icon('results', 24) ?></div>
      <h3>No results yet</h3>
      <p class="small">Finish a topic quiz and your marks and timings will appear here.</p>
      <a class="btn btn--sm" href="<?= e(base_url('student/quizzes.php')) ?>">Browse quizzes</a>
    </div>
  </div>
<?php else: ?>
  <div class="card card--flush">
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Topic</th><th>Subject</th>
            <th class="num">Score</th><th class="num">Accuracy</th>
            <th class="num">Time taken</th><th>Submitted</th><th class="right"></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($attempts as $a):
              $acc = (float)$a['accuracy'];
              $cls = $acc < WEAK_THRESHOLD ? 'is-weak' : ($acc < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
          <tr>
            <td><b><?= e($a['topic_name'] ?? $a['title']) ?></b></td>
            <td class="small muted"><?= e($a['subject_code']) ?></td>
            <td class="num"><?= (int)$a['score'] ?>/<?= (int)$a['total_marks'] ?></td>
            <td class="num"><span class="chip <?= e($cls) ?>"><?= number_format($acc, 0) ?>%</span></td>
            <td class="num mono"><?= e(mmss((int)$a['time_taken_sec'])) ?></td>
            <td class="small muted"><?= e(date('d M Y, H:i', strtotime((string)$a['submitted_at']))) ?></td>
            <td class="right">
              <a class="btn btn--sm btn--ghost" href="<?= e(base_url('student/result_detail.php?id=' . (int)$a['id'])) ?>">Review</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php layout_foot();
