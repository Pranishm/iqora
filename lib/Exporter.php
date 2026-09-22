<?php
/**
 * HexMind - performance exports.
 *
 * Scopes:  one student | a chosen set | one year | every year
 * Detail:  summary (a row per student) | detailed (adds every assessed topic
 *          and every quiz attempt for each student)
 * Formats: CSV, Excel (.xlsx), Word (.docx), and a print-ready page the browser
 *          saves as PDF.
 *
 * The .xlsx and .docx writers build the OOXML packages directly with
 * ZipArchive. That keeps the project dependency-free — no Composer, nothing to
 * install on the XAMPP box — at the cost of supporting only the parts of the
 * formats used here: a worksheet of inline strings and numbers, and a document
 * of headings, paragraphs and tables. That is all this export needs.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/LearnerProfile.php';
require_once __DIR__ . '/ClassAnalytics.php';

final class Exporter
{
    /**
     * Collect everything an export needs.
     *
     * @param array{scope:string,year?:int,ids?:array,detailed?:bool} $opts
     */
    public static function gather(array $opts): array
    {
        $scope    = $opts['scope'] ?? 'all';
        $detailed = (bool)($opts['detailed'] ?? false);
        $year     = (int)($opts['year'] ?? 0);
        $ids      = array_values(array_filter(array_map('intval', $opts['ids'] ?? [])));

        $where = ['u.role = "student"', 'u.is_active = 1'];
        $args  = [];
        if ($scope === 'year' && $year)      { $where[] = 'u.year_level = ?'; $args[] = $year; }
        if (in_array($scope, ['student', 'selected'], true) && $ids) {
            $where[] = 'u.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args    = array_merge($args, $ids);
        }

        $students = q('SELECT u.id, u.name, u.roll_no, u.email, u.year_level, u.department, u.last_login
                         FROM users u WHERE ' . implode(' AND ', $where) . '
                        ORDER BY u.year_level, u.roll_no, u.name', $args);

        $rows = [];
        foreach ($students as $st) {
            $uid     = (int)$st['id'];
            $sum     = AnalysisEngine::summary($uid);
            $profile = LearnerProfile::classify($uid);

            $att = q1('SELECT COUNT(*) AS attempts, COUNT(DISTINCT quiz_id) AS quizzes,
                              COALESCE(SUM(score),0) AS scored, COALESCE(SUM(total_marks),0) AS possible,
                              COALESCE(SUM(time_taken_sec),0) AS time_spent,
                              MAX(submitted_at) AS last_active
                         FROM quiz_attempts WHERE user_id=? AND status="submitted"', [$uid]) ?? [];

            $available = (int) qv('SELECT COUNT(*) FROM quizzes qz
                                     JOIN enrollments e ON e.subject_id = qz.subject_id
                                                       AND e.user_id = ? AND e.role_in = "student"
                                    WHERE qz.is_active = 1', [$uid], 0);
            $possible = (int)($att['possible'] ?? 0);

            $row = [
                'id'            => $uid,
                'name'          => (string)$st['name'],
                'roll_no'       => (string)$st['roll_no'],
                'email'         => (string)$st['email'],
                'year_level'    => (int)$st['year_level'],
                'department'    => (string)$st['department'],
                'learning_type' => (string)$profile['label'],
                'attempts'      => (int)($att['attempts'] ?? 0),
                'quizzes_done'  => (int)($att['quizzes'] ?? 0),
                'quizzes_avail' => $available,
                'participation' => $available > 0 ? (int) round(min(100, (int)($att['quizzes'] ?? 0) / $available * 100)) : 0,
                'marks_scored'  => (int)($att['scored'] ?? 0),
                'marks_possible'=> $possible,
                'marks_pct'     => $possible > 0 ? round((int)$att['scored'] / $possible * 100, 1) : 0.0,
                'accuracy'      => round((float)$profile['signals']['accuracy'], 1),
                'pace'          => round((float)$profile['signals']['pace'], 1),
                'consistency'   => round((float)$profile['signals']['consistency'], 1),
                'mastery'       => round((float)$profile['signals']['mastery'], 1),
                'topics_tested' => (int)$sum['assessed'],
                'topics_total'  => (int)$sum['total_topics'],
                'weak'          => (int)$sum['weak'],
                'moderate'      => (int)$sum['moderate'],
                'strong'        => (int)$sum['strong'],
                'time_spent'    => (int)($att['time_spent'] ?? 0),
                'last_active'   => $att['last_active'] ?? null,
            ];

            if ($detailed) {
                $row['topics'] = q(
                    'SELECT s.code AS subject_code, s.name AS subject_name, s.semester,
                            t.name AS topic_name, tp.accuracy, tp.speed_index, tp.consistency,
                            tp.trend, tp.mastery_score, tp.status, tp.attempts, tp.last_attempt_at
                       FROM topic_performance tp
                       JOIN topics t   ON t.id = tp.topic_id
                       JOIN subjects s ON s.id = t.subject_id
                      WHERE tp.user_id = ? AND tp.status <> "unassessed"
                      ORDER BY s.semester, s.code, t.sequence', [$uid]);
                $row['attempts_list'] = q(
                    'SELECT qz.title, qz.cadence, s.code AS subject_code, t.name AS topic_name,
                            qa.score, qa.total_marks, qa.accuracy, qa.time_taken_sec, qa.submitted_at
                       FROM quiz_attempts qa
                       JOIN quizzes qz ON qz.id = qa.quiz_id
                       JOIN subjects s ON s.id = qz.subject_id
                       LEFT JOIN topics t ON t.id = qz.topic_id
                      WHERE qa.user_id = ? AND qa.status = "submitted"
                      ORDER BY qa.submitted_at DESC', [$uid]);
                $row['suggestions'] = LearnerProfile::suggestions($uid);
            }
            $rows[] = $row;
        }

        $yearName = [1 => 'First Year (DIT-I)', 2 => 'Second Year (DIT-II)', 3 => 'Third Year (DIT-III)'];
        $title = match ($scope) {
            'student'  => count($rows) === 1 ? 'Performance Report - ' . $rows[0]['name'] : 'Student Performance Report',
            'selected' => 'Performance Report - Selected Students',
            'year'     => 'Performance Report - ' . ($yearName[$year] ?? 'Year ' . $year),
            default    => 'Performance Report - All Years',
        };

        return [
            'title'     => $title,
            'org'       => APP_ORG,
            'generated' => date('d M Y, H:i'),
            'scope'     => $scope,
            'detailed'  => $detailed,
            'students'  => $rows,
        ];
    }

    /** Summary column layout, shared by every format. */
    private const COLS = [
        ['Roll No', 'roll_no'], ['Name', 'name'], ['Year', 'year_level'], ['Class', 'department'],
        ['Learning Type', 'learning_type'],
        ['Marks Earned', 'marks_scored'], ['Marks Possible', 'marks_possible'], ['Marks %', 'marks_pct'],
        ['Accuracy %', 'accuracy'], ['Pace %', 'pace'], ['Consistency %', 'consistency'], ['Mastery %', 'mastery'],
        ['Quizzes Taken', 'quizzes_done'], ['Quizzes Available', 'quizzes_avail'], ['Participation %', 'participation'],
        ['Topics Tested', 'topics_tested'], ['Weak', 'weak'], ['Moderate', 'moderate'], ['Strong', 'strong'],
    ];

    // ------------------------------------------------------------------ CSV
    public static function csv(array $data): string
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, [$data['title']]);
        fputcsv($fh, [$data['org'] . ' - generated ' . $data['generated']]);
        fputcsv($fh, []);
        fputcsv($fh, array_column(self::COLS, 0));

        foreach ($data['students'] as $s) {
            fputcsv($fh, array_map(static fn($c) => $s[$c[1]] ?? '', self::COLS));
        }

        if ($data['detailed']) {
            foreach ($data['students'] as $s) {
                fputcsv($fh, []);
                fputcsv($fh, [$s['name'] . ' (' . $s['roll_no'] . ') - topic breakdown']);
                fputcsv($fh, ['Semester','Subject','Topic','Accuracy %','Pace %','Consistency %','Trend','Mastery %','Status','Attempts','Last Attempt']);
                foreach ($s['topics'] as $t) {
                    fputcsv($fh, [$t['semester'], $t['subject_code'], $t['topic_name'], $t['accuracy'],
                                  $t['speed_index'], $t['consistency'], $t['trend'], $t['mastery_score'],
                                  $t['status'], $t['attempts'], $t['last_attempt_at']]);
                }
                fputcsv($fh, [$s['name'] . ' (' . $s['roll_no'] . ') - quiz attempts']);
                fputcsv($fh, ['Subject','Quiz','Type','Score','Out Of','Accuracy %','Time (s)','Submitted']);
                foreach ($s['attempts_list'] as $a) {
                    fputcsv($fh, [$a['subject_code'], $a['title'], $a['cadence'], $a['score'],
                                  $a['total_marks'], $a['accuracy'], $a['time_taken_sec'], $a['submitted_at']]);
                }
            }
        }

        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        return "\xEF\xBB\xBF" . $out;      // BOM so Excel opens UTF-8 correctly
    }

    // ----------------------------------------------------------------- XLSX
    public static function xlsx(array $data): string
    {
        $sheets = [['Summary', self::summaryGrid($data)]];
        if ($data['detailed']) {
            foreach ($data['students'] as $i => $s) {
                if ($i >= 20) break;                    // keep the workbook openable
                $sheets[] = [self::sheetName($s['roll_no'] ?: $s['name'], $i), self::studentGrid($s)];
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'hexmind') ?: throw new RuntimeException('No temp file.');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create workbook.');

        $sheetXml = $sheetRels = $overrides = $entries = '';
        foreach ($sheets as $n => [$name, $grid]) {
            $id = $n + 1;
            $zip->addFromString("xl/worksheets/sheet{$id}.xml", self::sheetXml($grid));
            $sheetXml  .= sprintf('<sheet name="%s" sheetId="%d" r:id="rId%d"/>', self::xml($name), $id, $id);
            $sheetRels .= sprintf('<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet%d.xml"/>', $id, $id);
            $overrides .= sprintf('<Override PartName="/xl/worksheets/sheet%d.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', $id);
        }

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
          . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
          . '<Default Extension="xml" ContentType="application/xml"/>'
          . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
          . $overrides . '</Types>');

        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
          . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
          . '</Relationships>');

        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
          . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
          . '<sheets>' . $sheetXml . '</sheets></workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
          . $sheetRels . '</Relationships>');

        $zip->close();
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bin;
    }

    /** Excel sheet names: 31 chars, and none of : \ / ? * [ ] */
    private static function sheetName(string $raw, int $i): string
    {
        $n = preg_replace('/[:\\\\\\/?*\\[\\]]/', '-', $raw) ?? 'Sheet';
        $n = trim(mb_substr($n, 0, 28));
        return $n === '' ? 'Sheet' . ($i + 2) : $n;
    }

    private static function sheetXml(array $grid): string
    {
        $rows = '';
        foreach ($grid as $r => $cells) {
            $cs = '';
            foreach (array_values($cells) as $c => $v) {
                $ref = self::colLetter($c) . ($r + 1);
                if (is_int($v) || is_float($v)) {
                    $cs .= sprintf('<c r="%s"><v>%s</v></c>', $ref, $v);
                } else {
                    $cs .= sprintf('<c r="%s" t="inlineStr"><is><t xml:space="preserve">%s</t></is></c>',
                                   $ref, self::xml((string)$v));
                }
            }
            $rows .= sprintf('<row r="%d">%s</row>', $r + 1, $cs);
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
             . '<sheetData>' . $rows . '</sheetData></worksheet>';
    }

    private static function colLetter(int $i): string
    {
        $s = '';
        for ($n = $i; $n >= 0; $n = intdiv($n, 26) - 1) { $s = chr(65 + $n % 26) . $s; }
        return $s;
    }

    // ----------------------------------------------------------------- DOCX
    public static function docx(array $data): string
    {
        $b = '';
        $b .= self::p($data['title'], 'Heading1');
        $b .= self::p($data['org'] . ' — generated ' . $data['generated']);
        $b .= self::p(count($data['students']) . ' student(s) in this report');

        $b .= self::p('Summary', 'Heading2');
        $b .= self::table(
            ['Roll No','Name','Year','Learning Type','Marks %','Mastery %','Participation %','Weak'],
            array_map(static fn($s) => [
                $s['roll_no'], $s['name'], 'Year ' . $s['year_level'], $s['learning_type'],
                $s['marks_pct'] . '%', $s['mastery'] . '%', $s['participation'] . '%', (string)$s['weak'],
            ], $data['students'])
        );

        if ($data['detailed']) {
            foreach ($data['students'] as $s) {
                $b .= self::p($s['name'] . ' (' . $s['roll_no'] . ')', 'Heading2');
                $b .= self::p(sprintf(
                    'Year %d, %s. Learning type: %s. Marks %s of %s (%s%%). Mastery %s%%. '
                  . 'Accuracy %s%%, pace %s%%, consistency %s%%. Attempted %d of %d quizzes (%d%%).',
                    $s['year_level'], $s['department'], $s['learning_type'],
                    $s['marks_scored'], $s['marks_possible'], $s['marks_pct'], $s['mastery'],
                    $s['accuracy'], $s['pace'], $s['consistency'],
                    $s['quizzes_done'], $s['quizzes_avail'], $s['participation']));

                if ($s['topics']) {
                    $b .= self::p('Topic breakdown', 'Heading3');
                    $b .= self::table(
                        ['Sem','Subject','Topic','Accuracy %','Mastery %','Trend','Status'],
                        array_map(static fn($t) => [
                            (string)$t['semester'], (string)$t['subject_code'], (string)$t['topic_name'],
                            (string)$t['accuracy'], (string)$t['mastery_score'],
                            (string)$t['trend'], ucfirst((string)$t['status']),
                        ], $s['topics'])
                    );
                }
                if ($s['attempts_list']) {
                    $b .= self::p('Quiz attempts', 'Heading3');
                    $b .= self::table(
                        ['Subject','Quiz','Type','Score','Accuracy %','Submitted'],
                        array_map(static fn($a) => [
                            (string)$a['subject_code'], (string)$a['title'], (string)$a['cadence'],
                            $a['score'] . '/' . $a['total_marks'], (string)$a['accuracy'],
                            (string)$a['submitted_at'],
                        ], $s['attempts_list'])
                    );
                }
                if (!empty($s['suggestions'])) {
                    $b .= self::p('Recommended actions', 'Heading3');
                    foreach ($s['suggestions'] as $sg) {
                        $b .= self::p($sg['title'] . ' — ' . $sg['detail']);
                    }
                }
            }
        }

        $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
             . '<w:body>' . $b . '</w:body></w:document>';

        $tmp = tempnam(sys_get_temp_dir(), 'hexmind') ?: throw new RuntimeException('No temp file.');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create document.');

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
          . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
          . '<Default Extension="xml" ContentType="application/xml"/>'
          . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
          . '</Types>');
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
          . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
          . '</Relationships>');
        $zip->addFromString('word/document.xml', $doc);
        $zip->close();

        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bin;
    }

    private static function p(string $text, string $style = ''): string
    {
        $pr = $style ? sprintf('<w:pPr><w:pStyle w:val="%s"/></w:pPr>', $style) : '';
        $rpr = str_starts_with($style, 'Heading') ? '<w:rPr><w:b/></w:rPr>' : '';
        return sprintf('<w:p>%s<w:r>%s<w:t xml:space="preserve">%s</w:t></w:r></w:p>',
                       $pr, $rpr, self::xml($text));
    }

    private static function table(array $head, array $rows): string
    {
        $cell = static fn(string $v, bool $bold = false): string => sprintf(
            '<w:tc><w:tcPr><w:tcBorders>'
          . '<w:top w:val="single" w:sz="4" w:color="CCCCCC"/><w:bottom w:val="single" w:sz="4" w:color="CCCCCC"/>'
          . '<w:left w:val="single" w:sz="4" w:color="CCCCCC"/><w:right w:val="single" w:sz="4" w:color="CCCCCC"/>'
          . '</w:tcBorders></w:tcPr><w:p><w:r>%s<w:t xml:space="preserve">%s</w:t></w:r></w:p></w:tc>',
            $bold ? '<w:rPr><w:b/></w:rPr>' : '', self::xml($v));

        $out = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/></w:tblPr><w:tr>';
        foreach ($head as $h) $out .= $cell((string)$h, true);
        $out .= '</w:tr>';
        foreach ($rows as $r) {
            $out .= '<w:tr>';
            foreach ($r as $v) $out .= $cell((string)$v);
            $out .= '</w:tr>';
        }
        return $out . '</w:tbl>' . self::p('');
    }

    // ------------------------------------------------------------- helpers
    private static function summaryGrid(array $data): array
    {
        $grid = [[$data['title']], [$data['org'] . ' - generated ' . $data['generated']], [], array_column(self::COLS, 0)];
        foreach ($data['students'] as $s) {
            $grid[] = array_map(static fn($c) => $s[$c[1]] ?? '', self::COLS);
        }
        return $grid;
    }

    private static function studentGrid(array $s): array
    {
        $g = [
            [$s['name'] . ' (' . $s['roll_no'] . ')'],
            ['Year', $s['year_level'], 'Class', $s['department'], 'Learning type', $s['learning_type']],
            ['Marks', $s['marks_scored'], 'of', $s['marks_possible'], 'Percent', $s['marks_pct']],
            ['Accuracy %', $s['accuracy'], 'Pace %', $s['pace'], 'Consistency %', $s['consistency'], 'Mastery %', $s['mastery']],
            [],
            ['Semester','Subject','Topic','Accuracy %','Pace %','Consistency %','Trend','Mastery %','Status','Attempts'],
        ];
        foreach ($s['topics'] as $t) {
            $g[] = [(int)$t['semester'], (string)$t['subject_code'], (string)$t['topic_name'],
                    (float)$t['accuracy'], (float)$t['speed_index'], (float)$t['consistency'],
                    (string)$t['trend'], (float)$t['mastery_score'], (string)$t['status'], (int)$t['attempts']];
        }
        $g[] = [];
        $g[] = ['Subject','Quiz','Type','Score','Out of','Accuracy %','Time (s)','Submitted'];
        foreach ($s['attempts_list'] as $a) {
            $g[] = [(string)$a['subject_code'], (string)$a['title'], (string)$a['cadence'],
                    (int)$a['score'], (int)$a['total_marks'], (float)$a['accuracy'],
                    (int)$a['time_taken_sec'], (string)$a['submitted_at']];
        }
        return $g;
    }

    private static function xml(string $s): string
    {
        // Strip control characters XML forbids, then escape.
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s;
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** A safe download filename for a given scope and format. */
    public static function filename(array $data, string $ext): string
    {
        $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $data['title']) ?? 'report');
        return trim($slug, '-') . '-' . date('Ymd-His') . '.' . $ext;
    }
}
