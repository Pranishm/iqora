<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('admin');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['add_subject'])) {
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        if ($code === '' || $name === '') {
            flash('A subject needs both a code and a name.', 'error');
        } elseif (qv('SELECT id FROM subjects WHERE code=?', [$code])) {
            flash('That subject code already exists.', 'error');
        } else {
            qx('INSERT INTO subjects (code, name, description, department, created_by) VALUES (?,?,?,?,?)',
               [$code, $name, trim((string)($_POST['description'] ?? '')),
                trim((string)($_POST['department'] ?? '')) ?: null, $uid]);
            $sid = (int) db()->lastInsertId();
            // Keep every existing student and teacher enrolled in the new subject.
            qx('INSERT IGNORE INTO enrollments (user_id, subject_id, role_in)
                SELECT id, ?, IF(role="teacher","teacher","student") FROM users WHERE role IN ("student","teacher")', [$sid]);
            log_activity($uid, 'subject_created', 'subject', $sid, $code);
            flash('Subject created and everyone enrolled.', 'success');
        }
    }

    if (isset($_POST['add_topic'])) {
        $subjectId = (int)($_POST['subject_id'] ?? 0);
        $name      = trim((string)($_POST['topic_name'] ?? ''));
        if (!$subjectId || $name === '') {
            flash('Pick a subject and name the topic.', 'error');
        } else {
            $nextSeq = (int) qv('SELECT COALESCE(MAX(sequence),0)+1 FROM topics WHERE subject_id=?', [$subjectId], 1);
            qx('INSERT INTO topics (subject_id, name, description, sequence, difficulty) VALUES (?,?,?,?,?)',
               [$subjectId, $name, trim((string)($_POST['topic_description'] ?? '')), $nextSeq,
                in_array($_POST['topic_difficulty'] ?? '', ['easy','medium','hard'], true) ? $_POST['topic_difficulty'] : 'medium']);
            log_activity($uid, 'topic_created', 'topic', (int)db()->lastInsertId(), $name);
            flash('Topic added at position ' . $nextSeq . '.', 'success');
        }
    }

    if (isset($_POST['delete_topic'])) {
        $tid = (int)$_POST['delete_topic'];
        $inUse = (int) qv('SELECT COUNT(*) FROM attempt_answers WHERE topic_id=?', [$tid], 0);
        if ($inUse > 0) {
            flash('That topic has ' . $inUse . ' recorded answers. Deleting it would destroy assessment history.', 'error');
        } else {
            qx('DELETE FROM topics WHERE id=?', [$tid]);
            log_activity($uid, 'topic_deleted', 'topic', $tid);
            flash('Topic deleted.', 'success');
        }
    }

    redirect('admin/subjects.php');
}

$subjects = q('SELECT s.*,
                      (SELECT COUNT(*) FROM topics t WHERE t.subject_id=s.id)    AS topic_count,
                      (SELECT COUNT(*) FROM quizzes q WHERE q.subject_id=s.id)   AS quiz_count,
                      (SELECT COUNT(*) FROM enrollments e
                        WHERE e.subject_id=s.id AND e.role_in="student")         AS student_count
                 FROM subjects s ORDER BY s.code');

$topics = q('SELECT t.*, s.code AS subject_code, s.name AS subject_name,
                    (SELECT COUNT(*) FROM questions qn WHERE qn.topic_id=t.id)  AS q_count,
                    (SELECT COUNT(*) FROM resources r WHERE r.topic_id=t.id)    AS r_count,
                    (SELECT COUNT(*) FROM attempt_answers aa WHERE aa.topic_id=t.id) AS answer_count
               FROM topics t JOIN subjects s ON s.id=t.subject_id
              ORDER BY s.code, t.sequence');

layout_head('Subjects & Topics', 'The subjects and topics everything else is built around.', $user);
?>

<div class="grid c3">
  <?php foreach ($subjects as $s): ?>
    <div class="card">
      <div class="card__head"><h3><?= e($s['code']) ?></h3>
        <span class="right tiny muted"><?= (int)$s['student_count'] ?> students</span></div>
      <div class="small"><b><?= e($s['name']) ?></b></div>
      <p class="tiny muted"><?= e((string)$s['description']) ?></p>
      <div class="flex tiny muted">
        <span class="tag"><?= (int)$s['topic_count'] ?> topics</span>
        <span class="tag"><?= (int)$s['quiz_count'] ?> quizzes</span>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="card card--flush mt1">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th class="num">#</th><th>Topic</th><th>Subject</th><th>Difficulty</th>
        <th class="num">Questions</th><th class="num">Resources</th><th class="num">Answers</th><th class="right"></th></tr></thead>
      <tbody>
      <?php foreach ($topics as $t): ?>
        <tr>
          <td class="num muted"><?= (int)$t['sequence'] ?></td>
          <td><b><?= e($t['name']) ?></b><div class="tiny muted"><?= e((string)$t['description']) ?></div></td>
          <td class="small muted"><?= e($t['subject_code']) ?></td>
          <td><span class="tag"><?= e($t['difficulty']) ?></span></td>
          <td class="num"><?= (int)$t['q_count'] ?></td>
          <td class="num"><?= (int)$t['r_count'] ?></td>
          <td class="num"><?= (int)$t['answer_count'] ?></td>
          <td class="right">
            <form method="post"><?= csrf_field() ?>
              <button class="btn btn--sm btn--danger" name="delete_topic" value="<?= (int)$t['id'] ?>"
                      <?= (int)$t['answer_count'] > 0 ? 'disabled title="Has assessment history"' : '' ?>
                      data-confirm="Delete the topic &quot;<?= e($t['name']) ?>&quot; and its questions and resources?">
                Delete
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
    <div class="card__head"><h3>Add a subject</h3></div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="grid c2" style="gap:.6rem">
        <div class="field"><label for="code">Code</label>
          <input class="input" id="code" name="code" required placeholder="IT304"></div>
        <div class="field"><label for="department">Department</label>
          <input class="input" id="department" name="department" value="Information Technology"></div>
      </div>
      <div class="field"><label for="name">Name</label>
        <input class="input" id="name" name="name" required placeholder="Operating Systems"></div>
      <div class="field"><label for="description">Description</label>
        <textarea class="input" id="description" name="description" rows="2"></textarea></div>
      <button class="btn btn--block" name="add_subject" value="1">Create subject</button>
    </form>
  </div>

  <div class="card">
    <div class="card__head"><h3>Add a topic</h3></div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="field"><label for="subject_id">Subject</label>
        <select class="input" id="subject_id" name="subject_id" required>
          <option value="">Select a subject...</option>
          <?php foreach ($subjects as $s): ?>
            <option value="<?= (int)$s['id'] ?>"><?= e($s['code']) ?> &mdash; <?= e($s['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="field"><label for="topic_name">Topic name</label>
        <input class="input" id="topic_name" name="topic_name" required></div>
      <div class="field"><label for="topic_description">Description</label>
        <textarea class="input" id="topic_description" name="topic_description" rows="2"></textarea></div>
      <div class="field"><label for="topic_difficulty">Difficulty</label>
        <select class="input" id="topic_difficulty" name="topic_difficulty">
          <option value="easy">Easy</option><option value="medium" selected>Medium</option><option value="hard">Hard</option>
        </select></div>
      <div class="hint" style="margin-bottom:var(--s4)">
        New topics are added to the end of the subject. That order decides which topics a
        learning path asks a student to study first.
      </div>
      <button class="btn btn--block" name="add_topic" value="1">Add topic</button>
    </form>
  </div>
</div>

<?php layout_foot();
