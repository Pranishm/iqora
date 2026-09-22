<?php
// lib/AIGenerator.php
// Legacy class name retained for compatibility. Syllabus parsing is rule based;
// question generation is handled by QuestionGenerator and resources are faculty curated.

class AIGenerator {

    /** Extract only units and topics actually present in the submitted text. */
    public static function parseSyllabus($raw_text) {
        require_once __DIR__ . '/SyllabusImporter.php';
        $units = [];
        $topics = [];
        foreach (SyllabusImporter::parse((string)$raw_text) as $unit) {
            $units[] = ['unit_no' => $unit['unit_no'], 'title' => $unit['title'], 'description' => ''];
            foreach ($unit['topics'] as $name) {
                $topics[] = ['unit_no' => $unit['unit_no'], 'name' => $name,
                            'description' => '', 'difficulty' => 'medium'];
            }
        }
        return ['units' => $units, 'topics' => $topics];
    }

    /**
     * Parses an "overall" syllabus document that contains multiple subjects
     * across multiple semesters. Detects SEMESTER headers, subject code+name
     * lines, skips "Vide Department" cross-listed subjects, and extracts
     * units/topics from the remaining content.
     *
     * @return array|null  Array of subject structures, or null on failure.
     */
    public static function parseOverallSyllabus($raw_text) {
        $text = str_replace(["\r\n", "\r"], "\n", $raw_text);
        $lines = explode("\n", $text);

        $currentSem  = 0;
        $currentSubj = null;
        $segments     = [];

        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') continue;

            // ---- Detect SEMESTER N ----
            if (preg_match('/^SEMESTER\s*(\d+)/i', $t, $m)) {
                if ($currentSubj) { $segments[] = $currentSubj; $currentSubj = null; }
                $currentSem = (int)$m[1];
                continue;
            }

            if ($currentSem < 1) continue;

            // ---- Detect subject code + name ----
            // Codes look like: X24101, 124302, I242P1, 124E01, I245P1
            if (preg_match('/^([A-Za-z]?\d{2}[A-Za-z0-9]{2,4}[A-Za-z0-9])\s+([A-Z][A-Z\s&,\/\(\)\-\.\']{3,})$/u', $t, $m)) {
                $code = strtoupper(trim($m[1]));
                $name = trim($m[2]);

                // Skip lines that are just numbers (hours patterns like 4004)
                if (preg_match('/^\d+$/', $code)) continue;
                if (strlen($name) < 5) continue;

                if ($currentSubj) $segments[] = $currentSubj;
                $currentSubj = [
                    'code'     => $code,
                    'name'     => $name,
                    'semester' => $currentSem,
                    'year'     => (int)ceil($currentSem / 2),
                    'lines'    => [],
                    'vide'     => false,
                ];
                continue;
            }

            // ---- "Vide Department" = skip this subject ----
            if ($currentSubj && stripos($t, 'Vide Department') !== false) {
                $currentSubj['vide'] = true;
                continue;
            }

            // ---- Collect content lines for the current subject ----
            if ($currentSubj && !$currentSubj['vide']) {
                $currentSubj['lines'][] = $t;
            }
        }
        if ($currentSubj) $segments[] = $currentSubj;

        // ---- Build structured output for each segment ----
        $subjects = [];
        foreach ($segments as $seg) {
            if ($seg['vide'] || empty($seg['lines'])) continue;

            $units = self::extractUnitsFromContent($seg['lines']);
            if (empty($units)) continue;

            $subjects[] = [
                'subject_code' => $seg['code'],
                'subject_name' => self::smartTitleCase($seg['name']),
                'semester'     => $seg['semester'],
                'year_level'   => $seg['year'],
                'units'        => $units,
            ];
        }

        return $subjects ?: null;
    }

    /* ------------------------------------------------------------------ */
    /*  Private helpers for the overall-syllabus parser                    */
    /* ------------------------------------------------------------------ */

    /**
     * Given the content lines of a single subject, detect unit/section
     * boundaries and extract topic names.
     */
    private static function extractUnitsFromContent(array $lines): array {
        $units       = [];
        $currentUnit = null;
        $unitCounter = 0;
        $inRefSection = false;   // flag to skip REFERENCE / TEXTBOOK blocks

        // Roman numeral map
        $roman = ['I'=>1,'II'=>2,'III'=>3,'IV'=>4,'V'=>5,
                  'VI'=>6,'VII'=>7,'VIII'=>8,'IX'=>9,'X'=>10];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;

            // Skip standalone numbers (hours patterns, page totals)
            if (preg_match('/^\d{1,5}$/', $line)) continue;

            // Detect REFERENCE / TEXTBOOK blocks and stop collecting topics
            if (preg_match('/^(REFERENCES?|TEXTBOOKS?|TEXT BOOKS?)\s*:?/i', $line)) {
                $inRefSection = true;
                continue;
            }
            // A new UNIT or EXERCISES heading exits the reference block
            if ($inRefSection && !preg_match('/^(UNIT\b|EXERCISES?\b)/i', $line)) {
                // Skip ISBN, author, publisher lines
                continue;
            }
            $inRefSection = false;

            // Skip metadata lines
            if (preg_match('/^(Total\s*:|Revision and|EXERCISES?\s+FOR)/i', $line)) continue;

            // ---- Pattern 1: UNIT I - Title ----
            if (preg_match('/^UNIT\s*[-–—]?\s*([IVXLC]+|\d+)\s*[:.\\-–—]?\s*(.*)$/i', $line, $m)) {
                if ($currentUnit && !empty($currentUnit['topics'])) $units[] = $currentUnit;

                $tok = strtoupper(trim($m[1]));
                $no  = ctype_digit($tok) ? (int)$tok : ($roman[$tok] ?? ++$unitCounter);
                $unitCounter = $no;
                $title = trim(preg_replace('/\s*[:.\\-–—]+\s*$/', '', $m[2]));

                $currentUnit = ['unit_no' => $no, 'title' => $title ?: "Unit $no", 'topics' => []];
                continue;
            }

            // ---- Pattern 2: ALL-CAPS SECTION HEADER: content... ----
            //  e.g. "INTRODUCTION: Basic Concepts of Operating System..."
            if (preg_match('/^([A-Z][A-Z\s&,\/\(\)\-\']{4,})\s*[:]\s*(.*)$/u', $line, $m)) {
                $header = trim($m[1]);
                $rest   = trim($m[2]);

                // Only treat as a new unit if it looks substantial
                if (strlen($header) >= 5 && str_word_count($header) >= 1) {
                    if ($currentUnit && !empty($currentUnit['topics'])) $units[] = $currentUnit;
                    $unitCounter++;
                    $currentUnit = [
                        'unit_no' => $unitCounter,
                        'title'   => self::smartTitleCase($header),
                        'topics'  => [],
                    ];
                    if ($rest !== '') {
                        self::collectTopics($rest, $currentUnit['topics']);
                    }
                    continue;
                }
            }

            // ---- Pattern 3: "Title: content" in mixed case (Data Structures style) ----
            if ($currentUnit === null
                && preg_match('/^([A-Z][A-Za-z\s,&\-]{4,})\s*:\s*(.+)$/u', $line, $m)) {
                $unitCounter++;
                $currentUnit = [
                    'unit_no' => $unitCounter,
                    'title'   => trim($m[1]),
                    'topics'  => [],
                ];
                self::collectTopics(trim($m[2]), $currentUnit['topics']);
                continue;
            }

            // ---- Default: if we have a current unit, extract topics ----
            if ($currentUnit) {
                self::collectTopics($line, $currentUnit['topics']);
            }
        }

        if ($currentUnit && !empty($currentUnit['topics'])) {
            $units[] = $currentUnit;
        }

        // Limit topics per unit to keep preview readable
        foreach ($units as &$u) {
            if (count($u['topics']) > 15) {
                $u['topics'] = array_slice($u['topics'], 0, 15);
            }
        }
        unset($u);

        return $units;
    }

    /**
     * Extract topic keywords/phrases from a content line.
     * Splits on hyphens and strips hours, descriptions.
     */
    private static function collectTopics(string $text, array &$topics): void {
        // Remove trailing hours like (12)
        $text = preg_replace('/\s*\(\d{1,3}\)\s*$/', '', $text);
        // Remove inline hours
        $text = preg_replace('/\s*\(\d{1,3}\)\s*/', ' ', $text);
        $text = trim($text);
        if (strlen($text) < 3) return;

        // Split on ` - ` or ` – ` or ` — ` (the typical syllabus topic separator)
        $parts = preg_split('/\s*[-–—]\s+/', $text);

        foreach ($parts as $p) {
            $p = trim($p, " \t.:;,*•");
            // Remove leading bullets/numbers
            $p = preg_replace('/^\s*(?:[-*•·]|\(?(?:\d+|[a-z])[.)]\s*)/iu', '', $p);
            $p = trim($p);

            if (strlen($p) < 3 || strlen($p) > 120) continue;
            // Skip lines with too many words (full sentences / descriptions)
            if (str_word_count($p) > 14) continue;
            // Skip reference-like content
            if (preg_match('/(Edition|Pearson|McGraw|Wiley|ISBN|Tata|Press|Publisher|Springer)/i', $p)) continue;
            // Skip author patterns "Firstname Lastname,"
            if (preg_match('/^[A-Z][a-z]+\s+[A-Z]\.?\s/', $p) && strpos($p, ',') !== false) continue;

            // Avoid exact duplicates
            $key = mb_strtolower($p);
            foreach ($topics as $existing) {
                if (mb_strtolower($existing) === $key) continue 2;
            }
            $topics[] = ucfirst($p);
        }
    }

    /** Convert ALL CAPS string to Title Case, preserving common acronyms. */
    private static function smartTitleCase(string $str): string {
        $acronyms = ['SQL','HTML','CSS','PHP','AJAX','XML','API','TCP','IP','UDP',
                     'HTTP','DNS','FTP','SMTP','POP','IMAP','JDBC','JSP','JDK',
                     'VR','AR','MR','XR','IOT','AI','MVC','UML','SRS','GUI',
                     'DBMS','LAN','MAN','WAN','CAN','SAN','OSI','OSPF','BGP',
                     'SNMP','SSL','VPN','UAS','UAV','LED','GPS','MQTT','SPI',
                     'PCA','NMF','CRC','OLED','NFV','SOA','SOA','CORBA',
                     'ACID','CAD','CAED','CRO','BCD','PL'];

        $words = preg_split('/\s+/', mb_strtolower(trim($str)));
        foreach ($words as &$w) {
            $upper = mb_strtoupper($w);
            if (in_array($upper, $acronyms, true)) {
                $w = $upper;
            } else {
                $w = ucfirst($w);
            }
        }
        unset($w);
        return implode(' ', $words);
    }

    /**
     * Compatibility fallback. A topic name alone must never produce invented
     * questions. Use QuestionGenerator with subject context and a configured model.
     */
    public static function generateQuestionsForTopic($topic_name, $count = 5) {
        return [];
    }

    /** No unverified external links are inserted into the resource library. */
    public static function suggestVideos($topic_name) {
        return [];
    }
}
