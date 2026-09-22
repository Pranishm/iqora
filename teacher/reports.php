<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';

$user      = require_login('teacher', 'admin');
$subjectId = (int)($_GET['subject'] ?? 0);
$yearFilter = (int)($_GET['year'] ?? 0);
$studentFilter = (int)($_GET['student'] ?? 0);
$export    = ($_GET['export'] ?? '') === 'csv';

$subjects = q('SELECT * FROM subjects ORDER BY code');
$all_students = q('SELECT id, name, roll_no FROM users WHERE role="student" ORDER BY name');

$where = [];
$args = [];
if ($subjectId) { $where[] = 't.subject_id = ?'; $args[] = $subjectId; }
if ($yearFilter) { $where[] = 'u.year_level = ?'; $args[] = $yearFilter; }
if ($studentFilter) { $where[] = 'u.id = ?'; $args[] = $studentFilter; }

$where_clause = $where ? 'AND ' . implode(' AND ', $where) : '';

$rows = q("SELECT u.name AS student, u.roll_no, s.code AS subject_code, t.name AS topic,
                  tp.accuracy, tp.speed_index, tp.consistency, tp.trend,
                  tp.mastery_score, tp.status, tp.attempts, tp.last_attempt_at
             FROM topic_performance tp
             JOIN users u    ON u.id = tp.user_id
             JOIN topics t   ON t.id = tp.topic_id
             JOIN subjects s ON s.id = t.subject_id
            WHERE tp.status <> 'unassessed' $where_clause
            ORDER BY u.roll_no, s.code, t.sequence", $args);

// ---- CSV export (the Report Generation service) --------------------------
if ($export) {
    log_activity((int)$user['id'], 'report_exported', 'subject', $subjectId ?: null, count($rows) . ' rows');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hexmind-report-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Student', 'Roll No', 'Subject', 'Topic', 'Accuracy %', 'Pace %',
                   'Consistency %', 'Trend', 'Mastery %', 'Status', 'Attempts', 'Last Attempt']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['student'], $r['roll_no'], $r['subject_code'], $r['topic'],
                       $r['accuracy'], $r['speed_index'], $r['consistency'], $r['trend'],
                       $r['mastery_score'], $r['status'], $r['attempts'], $r['last_attempt_at']]);
    }
    fclose($out);
    exit;
}

$heat = AnalysisEngine::classHeatmap($subjectId ?: null);
$assessed = array_values(array_filter($heat, static fn($h) => (int)$h['assessed_students'] > 0));

$overall = q1("SELECT COUNT(*) AS records,
                      COALESCE(ROUND(AVG(tp.mastery_score),1),0) AS avg_mastery,
                      SUM(tp.status='weak')     AS weak,
                      SUM(tp.status='moderate') AS moderate,
                      SUM(tp.status='strong')   AS strong
                 FROM topic_performance tp
                 JOIN topics t ON t.id = tp.topic_id
                 JOIN users u ON u.id = tp.user_id
                WHERE tp.status <> 'unassessed' $where_clause", $args) ?? [];

layout_head('Reports', 'A summary of class performance that you can export or print.', $user);
?>

<div class="card">
  <form method="get" class="toolbar">
    <div class="grow" style="max-width:200px">
      <label class="form-label" for="subject">Subject</label>
      <select class="input" id="subject" name="subject" onchange="this.form.submit()">
        <option value="0">All subjects</option>
        <?php foreach ($subjects as $s): ?>
          <option value="<?= (int)$s['id'] ?>" <?= $subjectId === (int)$s['id'] ? 'selected' : '' ?>>
            <?= e($s['code']) ?> &mdash; <?= e($s['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="grow" style="max-width:150px">
      <label class="form-label" for="year">Year</label>
      <select class="input" id="year" name="year" onchange="this.form.submit()">
        <option value="0">All years</option>
        <option value="1" <?= $yearFilter === 1 ? 'selected' : '' ?>>Year 1</option>
        <option value="2" <?= $yearFilter === 2 ? 'selected' : '' ?>>Year 2</option>
        <option value="3" <?= $yearFilter === 3 ? 'selected' : '' ?>>Year 3</option>
      </select>
    </div>
    <div class="grow" style="max-width:200px">
      <label class="form-label" for="student">Student</label>
      <select class="input" id="student" name="student" onchange="this.form.submit()">
        <option value="0">All students</option>
        <?php foreach ($all_students as $st): ?>
          <option value="<?= (int)$st['id'] ?>" <?= $studentFilter === (int)$st['id'] ? 'selected' : '' ?>>
            <?= e($st['name']) ?> (<?= e($st['roll_no']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="btn-row" style="align-items: flex-end;">
      <button type="button" class="btn btn--gold" onclick="exportToExcel()"><?= icon('download',15) ?>Excel</button>
      <button type="button" class="btn btn--gold" onclick="exportToPDF()"><?= icon('download',15) ?>PDF</button>
      <a class="btn btn--ghost"
         href="<?= e(base_url('teacher/reports.php?export=csv&subject=' . $subjectId . '&year=' . $yearFilter . '&student=' . $studentFilter)) ?>">CSV</a>
    </div>
  </form>
</div>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Records</div>
    <div class="stat__value"><?= (int)($overall['records'] ?? 0) ?></div>
    <div class="stat__meta">one per student, per topic</div></div>
  <div class="stat gold"><div class="stat__label">Average Mastery</div>
    <div class="stat__value"><?= number_format((float)($overall['avg_mastery'] ?? 0), 1) ?><small>%</small></div>
    <div class="stat__meta">across everything shown below</div></div>
  <div class="stat weak"><div class="stat__label">Weak</div>
    <div class="stat__value"><?= (int)($overall['weak'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($overall['moderate'] ?? 0) ?> moderate</div></div>
  <div class="stat strong"><div class="stat__label">Strong</div>
    <div class="stat__value"><?= (int)($overall['strong'] ?? 0) ?></div>
    <div class="stat__meta"><?= STRONG_THRESHOLD ?>% mastery or above</div></div>
</div>

<div class="card mt1">
  <div class="card__head"><h2>Topic summary</h2>
    <span class="right muted small"><?= count($assessed) ?> topics with results</span></div>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Topic</th><th>Subject</th><th class="num">Assessed</th>
        <th class="num">Weak</th><th class="num">Moderate</th><th class="num">Strong</th>
        <th style="width:18%">Avg mastery</th><th class="num">Avg accuracy</th></tr></thead>
      <tbody>
      <?php foreach ($assessed as $h):
            $avg = (float)$h['avg_mastery'];
            $cls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
        <tr>
          <td><b><?= e($h['topic_name']) ?></b></td>
          <td class="small muted"><?= e($h['subject_code']) ?></td>
          <td class="num"><?= (int)$h['assessed_students'] ?></td>
          <td class="num"><?= (int)$h['weak_students'] ?></td>
          <td class="num"><?= (int)$h['moderate_students'] ?></td>
          <td class="num"><?= (int)$h['strong_students'] ?></td>
          <td><div class="meter-row">
            <div class="meter <?= e($cls) ?>"><span style="width:<?= $avg ?>%"></span></div>
            <span class="val"><?= number_format($avg, 0) ?>%</span></div></td>
          <td class="num"><?= number_format((float)$h['avg_accuracy'], 0) ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card__head"><h2>Full record</h2>
    <span class="right muted small"><?= count($rows) ?> rows</span></div>
  <div class="table-wrap">
    <table class="table" id="full-record-table">
      <thead><tr><th>Student</th><th>Roll</th><th>Subject</th><th>Topic</th>
        <th class="num">Accuracy</th><th class="num">Pace</th><th class="num">Consistency</th>
        <th>Trend</th><th class="num">Mastery</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="small"><?= e($r['student']) ?></td>
          <td class="small muted"><?= e((string)$r['roll_no']) ?></td>
          <td class="small muted"><?= e($r['subject_code']) ?></td>
          <td class="small"><?= e($r['topic']) ?></td>
          <td class="num"><?= number_format((float)$r['accuracy'], 0) ?>%</td>
          <td class="num"><?= number_format((float)$r['speed_index'], 0) ?>%</td>
          <td class="num"><?= number_format((float)$r['consistency'], 0) ?>%</td>
          <td class="small muted"><?= e(trend_phrase((string)$r['trend'], 'label')) ?></td>
          <td class="num"><b><?= number_format((float)$r['mastery_score'], 0) ?>%</b></td>
          <td><span class="chip <?= e(status_class($r['status'])) ?>"><?= e(ucfirst($r['status'])) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function exportToExcel() {
    var wb = XLSX.utils.table_to_book(document.getElementById('full-record-table'), {sheet:"Report"});
    XLSX.writeFile(wb, 'hexmind-report.xlsx');
}
function exportToPDF() {
    var element = document.getElementById('full-record-table');
    html2pdf().from(element).save('hexmind-report.pdf');
}
</script>

<?php layout_foot();
