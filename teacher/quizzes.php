<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('teacher', 'admin');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['create_quiz'])) {
        $topicId = (int)($_POST['topic_id'] ?? 0);
        $title   = trim((string)($_POST['title'] ?? ''));
        $topic   = q1('SELECT * FROM topics WHERE id=?', [$topicId]);
        if (!$topic || $title === '') {
            flash('Pick a topic and give the quiz a title.', 'error');
        } else {
            $cadence = in_array($_POST['cadence'] ?? '', ['practice','weekly','monthly'], true)
                        ? $_POST['cadence'] : 'practice';
            $opens   = trim((string)($_POST['opens_on'] ?? ''))  ?: null;
            $closes  = trim((string)($_POST['closes_on'] ?? '')) ?: null;
            if ($opens && $closes && $closes < $opens) { [$opens, $closes] = [$closes, $opens]; }

            qx('INSERT INTO quizzes (subject_id, topic_id, title, description, difficulty, time_limit_sec,
                                     is_diagnostic, cadence, period_label, opens_on, closes_on, created_by)
                VALUES (?,?,?,?,?,?,1,?,?,?,?,?)',
               [(int)$topic['subject_id'], $topicId, $title,
                trim((string)($_POST['description'] ?? '')),
                in_array($_POST['difficulty'] ?? '', ['easy','medium','hard'], true) ? $_POST['difficulty'] : 'medium',
                max(60, min(7200, (int)($_POST['time_limit'] ?? 300))),
                $cadence, trim((string)($_POST['period_label'] ?? '')) ?: null,
                $opens, $closes, $uid]);
            log_activity($uid, 'quiz_created', 'quiz', (int)db()->lastInsertId(), $title);
            flash('Quiz created. Add questions to it below.', 'success');
        }
    }

    if (isset($_POST['add_question'])) {
        $quizId  = (int)($_POST['quiz_id'] ?? 0);
        $quiz    = q1('SELECT * FROM quizzes WHERE id=?', [$quizId]);
        $text    = trim((string)($_POST['question_text'] ?? ''));
        $correct = strtoupper((string)($_POST['correct_option'] ?? ''));
        $opts    = ['a','b','c','d'];
        $missing = false;
        foreach ($opts as $o) if (trim((string)($_POST['option_' . $o] ?? '')) === '') $missing = true;

        if (!$quiz || $text === '' || $missing || !in_array($correct, ['A','B','C','D'], true)) {
            flash('Fill in the question, all four options and mark the correct one.', 'error');
        } else {
            qx('INSERT INTO questions (quiz_id, topic_id, question_text, option_a, option_b, option_c, option_d,
                                       correct_option, explanation, difficulty, marks, expected_sec)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
               [$quizId, (int)$quiz['topic_id'], $text,
                trim((string)$_POST['option_a']), trim((string)$_POST['option_b']),
                trim((string)$_POST['option_c']), trim((string)$_POST['option_d']),
                $correct, trim((string)($_POST['explanation'] ?? '')),
                in_array($_POST['q_difficulty'] ?? '', ['easy','medium','hard'], true) ? $_POST['q_difficulty'] : 'medium',
                max(1, min(10, (int)($_POST['marks'] ?? 1))),
                max(5, min(600, (int)($_POST['expected_sec'] ?? 45)))]);
            log_activity($uid, 'question_added', 'quiz', $quizId);
            flash('Question added.', 'success');
        }
    }

    if (isset($_POST['toggle_quiz'])) {
        $qid    = (int)$_POST['toggle_quiz'];
        $active = (int) qv('SELECT is_active FROM quizzes WHERE id=?', [$qid], 0);
        $qCount = (int) qv('SELECT COUNT(*) FROM questions WHERE quiz_id=?', [$qid], 0);

        if (!$active && $qCount === 0) {
            flash('That quiz has no questions yet, so there is nothing to publish. Add at least one first.', 'error');
        } else {
            qx('UPDATE quizzes SET is_active = 1 - is_active WHERE id=?', [$qid]);
            log_activity($uid, $active ? 'quiz_unpublished' : 'quiz_published', 'quiz', $qid);
            flash($active ? 'Quiz hidden from students.' : 'Quiz published. Students can take it now.', 'success');
        }
    }

    redirect('teacher/quizzes.php');
}

$filter = (string)($_GET['filter'] ?? 'all');
$having = match ($filter) { 'draft' => ' WHERE qz.is_active = 0', 'active' => ' WHERE qz.is_active = 1', default => '' };

$quizzes = q('SELECT qz.*, t.name AS topic_name, s.code AS subject_code, s.year_level, s.semester,
                     (SELECT COUNT(*) FROM questions qn2
                       WHERE qn2.quiz_id = qz.id AND qn2.source = "ai")                    AS ai_count,
                     (SELECT COUNT(*) FROM questions qn WHERE qn.quiz_id=qz.id)           AS q_count,
                     (SELECT COUNT(*) FROM quiz_attempts qa
                       WHERE qa.quiz_id=qz.id AND qa.status="submitted")                   AS attempts,
                     (SELECT COALESCE(ROUND(AVG(qa.accuracy),1),0) FROM quiz_attempts qa
                       WHERE qa.quiz_id=qz.id AND qa.status="submitted")                   AS avg_accuracy
                FROM quizzes qz
                JOIN topics t   ON t.id = qz.topic_id
                JOIN subjects s ON s.id = qz.subject_id'
             . $having
             . ' ORDER BY qz.is_active ASC, s.year_level, s.semester, s.code, t.sequence');

$topics = q('SELECT t.id, t.name, s.code FROM topics t JOIN subjects s ON s.id=t.subject_id ORDER BY s.code, t.sequence');

layout_head('Quizzes & Questions', 'Write quizzes for each topic and see how the class did on them.', $user);
?>

<div class="card">
  <div class="eyebrow" style="margin-bottom:var(--s3)">Show</div>
  <div class="tabs">
    <?php
    $counts = [
      'all'    => (int) qv('SELECT COUNT(*) FROM quizzes'),
      'draft'  => (int) qv('SELECT COUNT(*) FROM quizzes WHERE is_active=0'),
      'active' => (int) qv('SELECT COUNT(*) FROM quizzes WHERE is_active=1'),
    ];
    foreach (['all' => 'All quizzes', 'draft' => 'Drafts to review', 'active' => 'Published'] as $k => $lbl): ?>
      <a class="tab<?= $filter === $k ? ' is-active' : '' ?>"
         href="<?= e(base_url('teacher/quizzes.php' . ($k === 'all' ? '' : '?filter=' . $k))) ?>">
        <?= e($lbl) ?> <span class="tab__n"><?= $counts[$k] ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>

<?php if ($filter === 'draft' && $counts['draft'] > 0): ?>
  <div class="alert alert--warning">
    <?= icon('alert', 16) ?>
    <div>These quizzes are not visible to students. Check the questions are correct, then publish.
         Quizzes generated from a syllabus always start here.</div>
  </div>
<?php endif; ?>

<div class="card card--flush">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Quiz</th><th>Topic</th><th>Cadence</th><th class="num">Questions</th>
        <th class="num">Attempts</th><th class="num">Avg accuracy</th><th>Status</th><th class="right"></th></tr></thead>
      <tbody>
      <?php foreach ($quizzes as $qz):
            $acc = (float)$qz['avg_accuracy'];
            $cls = (int)$qz['attempts'] === 0 ? 'is-none'
                 : ($acc < WEAK_THRESHOLD ? 'is-weak' : ($acc < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong')); ?>
        <tr>
          <td><div class="cell-title"><?= e($qz['title']) ?></div>
              <div class="cell-sub">Year <?= (int)$qz['year_level'] ?> &middot; Sem <?= (int)$qz['semester'] ?>
                &middot; <?= e(mmss((int)$qz['time_limit_sec'])) ?>
                <?php if ((int)$qz['ai_count'] > 0): ?>
                  &middot; <span class="chip gold"><?= (int)$qz['ai_count'] ?> generated</span>
                <?php endif; ?></div></td>
          <td class="small"><?= e($qz['topic_name']) ?> <span class="tiny muted"><?= e($qz['subject_code']) ?></span></td>
          <td>
            <span class="tag"><?= e((string)$qz['cadence']) ?></span>
            <?php if (!empty($qz['period_label'])): ?>
              <div class="cell-sub"><?= e((string)$qz['period_label']) ?></div>
            <?php endif; ?>
          </td>
          <td class="num"><?php if ((int)$qz['q_count'] === 0): ?>
              <span class="chip is-weak">0</span>
            <?php else: ?><?= (int)$qz['q_count'] ?><?php endif; ?></td>
          <td class="num"><?= (int)$qz['attempts'] ?></td>
          <td class="num"><span class="chip <?= e($cls) ?>"><?= (int)$qz['attempts'] ? number_format($acc, 0) . '%' : 'n/a' ?></span></td>
          <td><span class="chip <?= (int)$qz['is_active'] ? 'is-strong' : 'is-moderate' ?>">
            <?= (int)$qz['is_active'] ? 'Published' : 'Draft' ?></span></td>
          <td class="right">
            <form method="post"><?= csrf_field() ?>
              <button class="btn btn--sm <?= (int)$qz['is_active'] ? 'btn--ghost' : 'btn--gold' ?>"
                      name="toggle_quiz" value="<?= (int)$qz['id'] ?>">
                <?= (int)$qz['is_active'] ? 'Unpublish' : 'Publish' ?>
              </button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="grid c2">
  <div class="card">
    <div class="card__head"><h3>Create a quiz</h3></div>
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
      <div class="field">
        <label for="title">Title</label>
        <input class="input" id="title" name="title" required placeholder="Normalization - Retest">
      </div>
      <div class="field">
        <label for="description">Description</label>
        <input class="input" id="description" name="description" placeholder="Short summary shown to students">
      </div>
      <div class="grid c2" style="gap:.6rem">
        <div class="field">
          <label for="difficulty">Difficulty</label>
          <select class="input" id="difficulty" name="difficulty">
            <option value="easy">Easy</option><option value="medium" selected>Medium</option><option value="hard">Hard</option>
          </select>
        </div>
        <div class="field">
          <label for="time_limit">Time limit (seconds)</label>
          <input class="input" type="number" id="time_limit" name="time_limit" value="300" min="60" max="7200">
        </div>
      </div>
      <div class="field">
        <label for="cadence">How often</label>
        <select class="input" id="cadence" name="cadence">
          <option value="practice">Practice &mdash; always available</option>
          <option value="weekly">Weekly test</option>
          <option value="monthly">Monthly test</option>
        </select>
      </div>
      <div class="field">
        <label for="period_label">Period label</label>
        <input class="input" id="period_label" name="period_label" placeholder="Week 3, or September">
        <div class="hint">Shown to students and used to group the leaderboards.</div>
      </div>
      <div class="grid c2" style="gap:.6rem">
        <div class="field">
          <label for="opens_on">Opens on</label>
          <input class="input" type="date" id="opens_on" name="opens_on">
        </div>
        <div class="field">
          <label for="closes_on">Closes on</label>
          <input class="input" type="date" id="closes_on" name="closes_on">
        </div>
      </div>
      <button class="btn btn--block" name="create_quiz" value="1">Create quiz</button>
    </form>
  </div>

  <div class="card">
    <div class="card__head"><h3>Add a question</h3></div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="field">
        <label for="quiz_id">Quiz</label>
        <select class="input" id="quiz_id" name="quiz_id" required>
          <option value="">Select a quiz...</option>
          <?php foreach ($quizzes as $qz): ?>
            <option value="<?= (int)$qz['id'] ?>"><?= e($qz['subject_code']) ?> &mdash; <?= e($qz['title']) ?> (<?= (int)$qz['q_count'] ?> Q)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="question_text">Question</label>
        <textarea class="input" id="question_text" name="question_text" rows="2" required></textarea>
      </div>
      <?php foreach (['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D'] as $k => $lbl): ?>
        <div class="field">
          <label for="option_<?= $k ?>">Option <?= $lbl ?></label>
          <input class="input" id="option_<?= $k ?>" name="option_<?= $k ?>" required>
        </div>
      <?php endforeach; ?>
      <div class="grid c3" style="gap:.6rem">
        <div class="field">
          <label for="correct_option">Correct</label>
          <select class="input" id="correct_option" name="correct_option" required>
            <option value="A">A</option><option value="B">B</option><option value="C">C</option><option value="D">D</option>
          </select>
        </div>
        <div class="field">
          <label for="marks">Marks</label>
          <input class="input" type="number" id="marks" name="marks" value="1" min="1" max="10">
        </div>
        <div class="field">
          <label for="expected_sec">Expected sec</label>
          <input class="input" type="number" id="expected_sec" name="expected_sec" value="45" min="5" max="600">
          <div class="hint">How long a student should reasonably need. Used to judge their pace.</div>
        </div>
      </div>
      <div class="field">
        <label for="explanation">Explanation (shown after submission)</label>
        <input class="input" id="explanation" name="explanation">
      </div>
      <div class="field">
        <label for="q_difficulty">Difficulty</label>
        <select class="input" id="q_difficulty" name="q_difficulty">
          <option value="easy">Easy</option><option value="medium" selected>Medium</option><option value="hard">Hard</option>
        </select>
      </div>
      <button class="btn btn--block" name="add_question" value="1">Add question</button>
    </form>
  </div>
</div>

<?php layout_foot();
