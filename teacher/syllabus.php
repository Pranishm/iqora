<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/SyllabusImporter.php';

$user = require_login('teacher', 'admin');
$uid  = (int)$user['id'];

$preview = $_SESSION['syllabus_preview'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // ---- step 1: parse and show a preview, committing nothing ----
    if (isset($_POST['analyse'])) {
        // Clear any stale preview from a previous attempt
        unset($_SESSION['syllabus_preview'], $_SESSION['syllabus_preview_overall']);

        $subjectId = (string)($_POST['subject_id'] ?? '');
        $raw       = (string)($_POST['syllabus'] ?? '');
        $name      = 'pasted text';

        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            if ((int)$_FILES['file']['size'] > 5 * 1024 * 1024) {
                flash('That file is larger than 5 MB. Paste the text instead.', 'error');
                redirect('teacher/syllabus.php');
            }
            $name = (string) $_FILES['file']['name'];
            $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($ext === 'docx') {
                $raw = extract_docx_text($_FILES['file']['tmp_name']);
                if ($raw === null) {
                    flash('Failed to extract text from the .docx file. Save it as .txt or paste it.', 'error');
                    redirect('teacher/syllabus.php');
                }
            } elseif ($ext === 'pdf') {
                $raw = extract_pdf_text($_FILES['file']['tmp_name']);
                if ($raw === null) {
                    flash('Failed to extract text from the PDF file.', 'error');
                    redirect('teacher/syllabus.php');
                }
            } else {
                $raw = (string) file_get_contents($_FILES['file']['tmp_name']);
                if (!mb_check_encoding($raw, 'UTF-8')) {
                    flash('That file is not plain text. Save the syllabus as .txt, or paste it into the box.', 'error');
                    redirect('teacher/syllabus.php');
                }
            }
        }

        if ($subjectId === '' || trim($raw) === '') {
            flash('Choose a subject (or Overall) and provide the syllabus.', 'error');
        } elseif ($subjectId === 'all') {
            $parsed_subjects = AIGenerator::parseOverallSyllabus($raw);
            if (!$parsed_subjects) {
                flash('No subjects could be detected in the overall syllabus.', 'warning');
            } else {
                $_SESSION['syllabus_preview_overall'] = [
                    'source' => $name, 'raw' => $raw, 'subjects' => $parsed_subjects,
                    'per_topic' => max(1, min(10, (int)($_POST['per_topic'] ?? 4))),
                ];
            }
        } else {
            $units = SyllabusImporter::parse($raw);
            if (!$units) {
                flash('No units could be read from that text. Check the format shown below.', 'warning');
            } else {
                $_SESSION['syllabus_preview'] = [
                    'subject_id' => $subjectId, 'source' => $name,
                    'raw' => $raw, 'units' => $units,
                    'per_topic' => max(1, min(10, (int)($_POST['per_topic'] ?? 4))),
                ];
            }
        }
        redirect('teacher/syllabus.php');
    }

    // ---- step 2: commit the previewed syllabus ----
    if (isset($_POST['confirm'])) {
        if ($preview) {
            try {
                $r = SyllabusImporter::import(
                    (int)$preview['subject_id'], $preview['units'], $uid,
                    (string)$preview['source'], (string)$preview['raw'],
                    (int)$preview['per_topic']
                );
                unset($_SESSION['syllabus_preview']);
                flash(sprintf(
                    'Imported %s, %s and %s. Every generated quiz is a draft — review the questions, then publish.',
                    count_phrase($r['units'], 'unit'), count_phrase($r['topics'], 'topic'),
                    count_phrase($r['questions'], 'question')
                ), 'success');
                redirect('teacher/quizzes.php?filter=draft');
            } catch (Throwable $ex) {
                flash('Import failed: ' . $ex->getMessage(), 'error');
            }
        } elseif (isset($_SESSION['syllabus_preview_overall'])) {
            $po = $_SESSION['syllabus_preview_overall'];
            try {
                $r = SyllabusImporter::importOverall(
                    $po['subjects'], $uid,
                    (string)$po['source'], (string)$po['raw'],
                    (int)$po['per_topic']
                );
                unset($_SESSION['syllabus_preview_overall']);
                flash(sprintf(
                    'Imported %s, %s and %s across all detected subjects.',
                    count_phrase($r['units'], 'unit'), count_phrase($r['topics'], 'topic'),
                    count_phrase($r['questions'], 'question')
                ), 'success');
                redirect('teacher/quizzes.php?filter=draft');
            } catch (Throwable $ex) {
                flash('Overall import failed: ' . $ex->getMessage(), 'error');
            }
        }
        redirect('teacher/syllabus.php');
    }

    if (isset($_POST['discard'])) {
        unset($_SESSION['syllabus_preview']);
        unset($_SESSION['syllabus_preview_overall']);
        flash('Preview discarded. Nothing was saved.', 'info');
        redirect('teacher/syllabus.php');
    }
}

$subjects = q('SELECT * FROM subjects ORDER BY year_level, semester, code');
$imports  = q('SELECT si.*, s.code, s.name AS subject_name, u.name AS by_name
                 FROM syllabus_imports si
                 JOIN subjects s ON s.id = si.subject_id
                 LEFT JOIN users u ON u.id = si.uploaded_by
                ORDER BY si.created_at DESC LIMIT 10');

layout_head('Syllabus Upload', 'Upload a subject syllabus once. HexMind creates the units, topics and draft quizzes.', $user);
?>

<?php if ($preview):
      $sub  = q1('SELECT * FROM subjects WHERE id=?', [(int)$preview['subject_id']]);
      $tCnt = array_sum(array_map(static fn($u) => count($u['topics']), $preview['units'])); ?>

  <div class="alert alert--warning">
    <?= icon('alert', 16) ?>
    <div><b>Nothing has been saved yet.</b> Check the units and topics below, then confirm.</div>
  </div>

  <div class="card" style="border-left:3px solid var(--gold-500)">
    <div class="card__head">
      <h2>Preview: <?= e((string)$sub['code']) ?> <?= e((string)$sub['name']) ?></h2>
      <span class="tag">Semester <?= (int)$sub['semester'] ?></span>
      <span class="right muted small">from <?= e((string)$preview['source']) ?></span>
    </div>
    <p class="small muted">
      <?= e(count_phrase(count($preview['units']), 'unit')) ?> and
      <?= e(count_phrase($tCnt, 'topic')) ?> were read. Confirming creates them and
      prepares draft quizzes for each topic. <?= AI_API_ENABLED
          ? 'The configured model will attempt to write questions for faculty review.'
          : 'Add your own questions before publishing; no external model is configured.' ?>
    </p>

    <?php foreach ($preview['units'] as $u): ?>
      <div class="step">
        <span class="step__num"><?= (int)$u['unit_no'] ?></span>
        <div class="step__body">
          <div class="step__title"><?= e((string)$u['title']) ?></div>
          <div class="flex wrap" style="margin-top:var(--s2); gap:6px">
            <?php foreach ($u['topics'] as $t): ?>
              <span class="chip neutral"><?= e((string)$t) ?></span>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>

    <hr class="sep">
    <form method="post" class="btn-row">
      <?= csrf_field() ?>
      <button class="btn btn--gold" name="confirm" value="1"><?= icon('check',15) ?>Create these units and topics</button>
      <button class="btn btn--ghost" name="discard" value="1"><?= icon('trash',15) ?>Discard</button>
    </form>
  </div>
<?php elseif (isset($_SESSION['syllabus_preview_overall'])): 
      $po = $_SESSION['syllabus_preview_overall']; ?>
  <div class="alert alert--warning">
    <?= icon('alert', 16) ?>
    <div><b>Nothing has been saved yet.</b> Check the auto-detected subjects below, then confirm.</div>
  </div>

  <div class="card" style="border-left:3px solid var(--gold-500)">
    <div class="card__head">
      <h2>Preview: Overall Syllabus</h2>
      <span class="right muted small">from <?= e((string)$po['source']) ?></span>
    </div>
    <p class="small muted">
      Found <?= e(count_phrase(count($po['subjects']), 'subject')) ?>. Confirming creates them, units, and topics.
    </p>

    <?php foreach ($po['subjects'] as $subj): ?>
      <div style="margin-bottom: var(--s4);">
        <div class="eyebrow" style="margin-bottom: var(--s1);"><?= e($subj['subject_code']) ?> &mdash; <?= e($subj['subject_name']) ?> (Sem <?= (int)$subj['semester'] ?>)</div>
        <?php foreach ($subj['units'] as $u): ?>
          <div class="step" style="padding-top: var(--s1); padding-bottom: var(--s1);">
            <span class="step__num"><?= (int)$u['unit_no'] ?></span>
            <div class="step__body">
              <div class="step__title"><?= e((string)$u['title']) ?></div>
              <div class="flex wrap" style="margin-top:var(--s2); gap:6px">
                <?php foreach ($u['topics'] as $t): ?>
                  <span class="chip neutral"><?= e((string)$t) ?></span>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>

    <hr class="sep">
    <form method="post" class="btn-row">
      <?= csrf_field() ?>
      <button class="btn btn--gold" name="confirm" value="1"><?= icon('check',15) ?>Import everything</button>
      <button class="btn btn--ghost" name="discard" value="1"><?= icon('trash',15) ?>Discard</button>
    </form>
  </div>
<?php endif; ?>

<div class="grid sidebar-right">
  <div>
    <div class="card">
      <div class="card__head"><h2>Upload a syllabus</h2></div>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="grid c2" style="gap:var(--s4)">
          <div class="field">
            <label for="subject_id">Subject</label>
            <select class="input" id="subject_id" name="subject_id" required>
              <option value="">Choose a subject...</option>
              <option value="all" style="font-weight: bold;">⭐ Overall Syllabus (Auto-detect all subjects)</option>
              <optgroup label="Specific Subjects">
              <?php $yr = 0; foreach ($subjects as $s):
                    if ((int)$s['year_level'] !== $yr): $yr = (int)$s['year_level']; ?>
                      <optgroup label="Year <?= $yr ?>">
                    <?php endif; ?>
                <option value="<?= (int)$s['id'] ?>">
                  Sem <?= (int)$s['semester'] ?> &mdash; <?= e($s['code']) ?> <?= e($s['name']) ?>
                </option>
              <?php endforeach; ?>
              </optgroup>
            </select>
          </div>
          <div class="field">
            <label for="per_topic">Questions per topic</label>
            <input class="input" type="number" id="per_topic" name="per_topic" value="4" min="1" max="10">
            <div class="hint">Generated as a draft you review before publishing.</div>
          </div>
        </div>

        <div class="field">
          <label for="syllabus">Paste the syllabus</label>
          <textarea class="input" id="syllabus" name="syllabus" rows="14"
                    placeholder="UNIT I - Introduction to Web Technology&#10;Internet basics and protocols&#10;Client server architecture&#10;&#10;UNIT II : HTML and CSS&#10;HTML document structure&#10;Forms and tables"></textarea>
        </div>

        <div class="field">
          <label for="file">...or upload a text, .docx, or .pdf file</label>
          <input class="input" type="file" id="file" name="file" accept=".txt,text/plain,.docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.pdf,application/pdf">
          <div class="hint">Text (.txt), Word (.docx), or PDF (.pdf) up to 5 MB.</div>
        </div>

        <button class="btn btn--block" name="analyse" value="1"><?= icon('search',15) ?>Read the syllabus</button>
      </form>
    </div>

    <?php if ($imports): ?>
      <div class="card card--flush">
        <div class="card__pad"><div class="card__head" style="margin:0"><h3>Recent uploads</h3></div></div>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th>Subject</th><th>Source</th><th class="num">Units</th><th class="num">Topics</th>
              <th class="num">Questions</th><th>Generated by</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($imports as $im): ?>
              <tr>
                <td><div class="cell-title"><?= e($im['code']) ?></div>
                    <div class="cell-sub"><?= e($im['subject_name']) ?></div></td>
                <td class="small muted"><?= e((string)$im['source_name']) ?></td>
                <td class="num"><?= (int)$im['units_created'] ?></td>
                <td class="num"><?= (int)$im['topics_created'] ?></td>
                <td class="num"><?= (int)$im['questions_created'] ?></td>
                <td><span class="chip <?= $im['generator'] === 'ai' ? 'is-strong' : 'neutral' ?>">
                  <?= $im['generator'] === 'ai' ? 'AI model drafts' : 'Manual drafts' ?></span></td>
                <td class="small muted"><?= e(ago($im['created_at'])) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div>
    <div class="card">
      <div class="card__head"><h3>Expected format</h3></div>
      <p class="small muted">Start each unit with the word <b>UNIT</b> and its number, then list the
         topics beneath it &mdash; one per line, or comma separated.</p>
      <pre class="small" style="background:var(--surface-2); border:1px solid var(--line-200);
           border-radius:var(--r-sm); padding:var(--s3); overflow-x:auto; margin:0">UNIT I - Introduction
Internet basics and protocols
Client server architecture

UNIT II : HTML and CSS
HTML document structure
Forms and tables

Unit-III JavaScript
Variables, Functions, DOM</pre>
      <p class="tiny muted" style="margin-top:var(--s3)">
        Roman numerals or digits both work, as do <code>-</code>, <code>:</code> and <code>.</code>
        after the number. Bullets and numbering on topic lines are stripped automatically.
        Long sentences are treated as prose and skipped.
      </p>
    </div>

    <div class="card">
      <div class="card__head"><h3>How questions are generated</h3></div>
      <?php if (AI_API_ENABLED && AI_API_KEY !== ''): ?>
        <div class="alert alert--success" style="margin:0 0 var(--s3)">
          <?= icon('check',16) ?><div>An external model is configured: <b><?= e(AI_API_MODEL) ?></b>.
          HexMind will request subject questions. Verify every question and answer before publishing.</div>
        </div>
        <p class="small muted mb0">If the service is unavailable or returns invalid questions,
          the quiz remains an empty draft for you to complete manually.</p>
      <?php else: ?>
        <div class="alert alert--warning" style="margin:0 0 var(--s3)">
          <?= icon('alert',16) ?>
          <div><b>No external model is configured.</b> Quiz drafts will be empty until faculty
          add subject questions and correct answers.</div>
        </div>
        <p class="small muted">
          Syllabus parsing uses document headings and topic lists. Review the extracted content,
          then write questions that assess understanding before publishing each draft.
        </p>
        <p class="small muted mb0">
          An administrator can configure an external model to prepare question drafts.
          Existing published quizzes work without this connection.
        </p>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card__head"><h3>Nothing goes live by itself</h3></div>
      <p class="small muted mb0">
        Every quiz created here starts as a <b>draft</b>. Students cannot see it until you open
        <a href="<?= e(base_url('teacher/quizzes.php?filter=draft')) ?>">Quizzes &amp; Questions</a>,
        check the questions and publish it.
      </p>
    </div>
  </div>
</div>

<?php layout_foot();
