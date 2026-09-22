<?php
/**
 * Every prompt in HexMind, versioned.
 *
 * One entry per named task:
 *   version     bump whenever the wording changes, so the call log stays honest
 *   tier        reason | fast | judge
 *   max_tokens  short for scoring and classification, large for writing
 *   schema      declared output shape; omit for prose tasks
 *   system      the contract - what to be, what to return
 *   user        the payload, as a string template or a callable
 *   default     the stored safe default used when the model cannot comply
 *   cache_ttl   seconds; 0 means never cache (anything student-specific)
 *
 * House rules for schema tasks: the system message always names the exact JSON
 * shape and forbids prose, because the cheapest failure to prevent is the one
 * where a model wraps good data in an apology.
 */
declare(strict_types=1);

final class Prompts
{
    private const JSON_LAW = "Return ONLY a single JSON object. No prose before or after it, "
                           . "no markdown fences, no commentary. Every string must be plain text.";

    public static function get(string $task): ?array
    {
        $all = self::all();
        return $all[$task] ?? null;
    }

    /** Task names, for the admin screens. */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    private static function all(): array
    {
        static $p = null;
        if ($p !== null) return $p;

        return $p = array_merge(
            self::content(),
            self::assessment(),
            self::learning(),
            self::interface_(),
            self::staff(),
            self::platform()
        );
    }

    /* ================================================================== */
    /*  CONTENT                                                            */
    /* ================================================================== */

    private static function content(): array
    {
        return [

        // ---- 11. question generation ---------------------------------------
        'questions.generate' => [
            'version' => 'v4', 'tier' => 'reason', 'max_tokens' => 3500, 'temperature' => 0.55,
            'cache_ttl' => 0,
            'system' => "You write examination questions for an Indian polytechnic diploma course.\n"
                . "Every question must be answerable from the named topic alone, unambiguous, and have "
                . "exactly one defensible correct option. The three wrong options must be plausible to a "
                . "student who holds a specific misconception - never filler, never obviously silly.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"questions":[{"question":string,"option_a":string,"option_b":string,'
                . '"option_c":string,"option_d":string,"correct_option":"A"|"B"|"C"|"D",'
                . '"explanation":string,"misconception":string,"difficulty":"easy"|"medium"|"hard",'
                . '"expected_sec":integer}]}',
            'user' => fn(array $v) => "Subject: {$v['subject']}\nTopic: {$v['topic']}\n"
                . "Topic notes: " . ($v['description'] ?: '(none supplied)') . "\n"
                . "Difficulty wanted: {$v['difficulty']}\n"
                . "Write {$v['count']} multiple-choice questions.\n"
                . (!empty($v['avoid']) ? "Do NOT repeat these existing questions:\n- "
                    . implode("\n- ", array_slice((array)$v['avoid'], 0, 12)) . "\n" : '')
                . "explanation: why the correct option is correct, 1-2 sentences a student can learn from.\n"
                . "misconception: the specific wrong belief that makes a student pick a distractor.\n"
                . "expected_sec: seconds a prepared student needs (20-180).",
            'schema' => ['type' => 'object', 'fields' => [
                'questions' => ['type' => 'array', 'min_items' => 1, 'max_items' => 20, 'required' => true,
                    'of' => ['type' => 'object', 'fields' => [
                        'question'       => ['type' => 'string', 'max' => 1000, 'required' => true],
                        'option_a'       => ['type' => 'string', 'max' => 400, 'required' => true],
                        'option_b'       => ['type' => 'string', 'max' => 400, 'required' => true],
                        'option_c'       => ['type' => 'string', 'max' => 400, 'required' => true],
                        'option_d'       => ['type' => 'string', 'max' => 400, 'required' => true],
                        'correct_option' => ['type' => 'enum', 'values' => ['A','B','C','D'], 'required' => true],
                        'explanation'    => ['type' => 'string', 'max' => 800, 'default' => ''],
                        'misconception'  => ['type' => 'string', 'max' => 300, 'default' => ''],
                        'difficulty'     => ['type' => 'enum', 'values' => ['easy','medium','hard'], 'default' => 'medium'],
                        'expected_sec'   => ['type' => 'int', 'min' => 20, 'max' => 180, 'default' => 45],
                    ]],
                ],
            ]],
            'default' => ['questions' => []],
        ],

        // ---- 12. answer-key verification (judge model) ----------------------
        'questions.verify' => [
            'version' => 'v4', 'tier' => 'judge', 'max_tokens' => 1400, 'temperature' => 0.0,
            'cache_ttl' => 0,
            'system' => "You are an independent examiner checking a colleague's multiple-choice question.\n"
                . "Solve it yourself from first principles BEFORE looking at their claimed answer. Then judge:\n"
                . "- is exactly one option defensibly correct?\n"
                . "- is the question free of ambiguity and of errors of fact?\n"
                . "Disagree when you disagree. Agreeing to be polite makes the check worthless.\n"
                // Judges that narrate their reasoning run out of tokens before
                // reaching the closing brace, and a truncated verdict is a
                // wasted call. Reason silently, answer in one short object.
                . "Work it out silently. Your entire reply is the JSON object, and `issue` is at most 25 words.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"my_answer":"A"|"B"|"C"|"D","agrees":true|false,"verdict":"approve"|"reject",'
                . '"issue":string,"confidence":number between 0 and 1}',
            'user' => fn(array $v) => "Question: {$v['question']}\n"
                . "A) {$v['option_a']}\nB) {$v['option_b']}\nC) {$v['option_c']}\nD) {$v['option_d']}\n\n"
                . "The author claims the answer is {$v['claimed']}.\n"
                . "issue: one sentence naming the defect, or empty when there is none.",
            'schema' => ['type' => 'object', 'fields' => [
                'my_answer'  => ['type' => 'enum', 'values' => ['A','B','C','D'], 'required' => true],
                'agrees'     => ['type' => 'bool', 'default' => false],
                'verdict'    => ['type' => 'enum', 'values' => ['approve','reject'], 'default' => 'reject'],
                'issue'      => ['type' => 'string', 'max' => 400, 'default' => ''],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['my_answer' => '', 'agrees' => false, 'verdict' => 'reject',
                          'issue' => 'Verification did not complete; held for review.', 'confidence' => 0.0],
        ],

        // ---- 13. remedial content ------------------------------------------
        'content.remedial' => [
            'version' => 'v2', 'tier' => 'reason', 'max_tokens' => 2600, 'temperature' => 0.5,
            'cache_ttl' => 60 * 60 * 24 * 30,
            'system' => "You are a patient polytechnic lecturer writing catch-up notes for one student "
                . "who has just failed questions on a topic. Plain English, short sentences, worked "
                . "numbers where the topic is quantitative. No filler, no motivational padding.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"summary":string,"explanation":string,"worked_example":string,'
                . '"analogy":string,"practice":[{"prompt":string,"answer":string}],'
                . '"read_minutes":integer,"confidence":number}',
            'user' => fn(array $v) => "Subject: {$v['subject']}\nTopic: {$v['topic']}\n"
                . "Reading level: {$v['level']}\n"
                . (!empty($v['misconception']) ? "This student's specific error: {$v['misconception']}\n" : '')
                . "explanation: 200-350 words, markdown headings allowed.\n"
                . "worked_example: one fully worked problem, every step shown.\n"
                . "practice: 3 short self-check questions with answers.",
            'schema' => ['type' => 'object', 'fields' => [
                'summary'        => ['type' => 'string', 'max' => 600, 'required' => true],
                'explanation'    => ['type' => 'string', 'max' => 4000, 'required' => true],
                'worked_example' => ['type' => 'string', 'max' => 2500, 'default' => ''],
                'analogy'        => ['type' => 'string', 'max' => 800, 'default' => ''],
                'practice'       => ['type' => 'array', 'max_items' => 5, 'of' => ['type' => 'object', 'fields' => [
                    'prompt' => ['type' => 'string', 'max' => 500, 'required' => true],
                    'answer' => ['type' => 'string', 'max' => 800, 'default' => ''],
                ]]],
                'read_minutes'   => ['type' => 'int', 'min' => 2, 'max' => 60, 'default' => 8],
                'confidence'     => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.6],
            ]],
            'default' => fn(array $v) => [
                'summary' => "Notes for {$v['topic']} could not be written just now.",
                'explanation' => "The study notes for this topic are being prepared. Your learning path and "
                    . "practice questions still work - try the practice quiz for this topic meanwhile.",
                'worked_example' => '', 'analogy' => '', 'practice' => [],
                'read_minutes' => 5, 'confidence' => 0.0,
            ],
        ],

        // ---- 14. resource matching ------------------------------------------
        'resource.match' => [
            'version' => 'v2', 'tier' => 'fast', 'max_tokens' => 800, 'temperature' => 0.2,
            'cache_ttl' => 60 * 60 * 24 * 7,
            'system' => "You match study resources to a topic by meaning, not by keyword overlap. "
                . "A resource that merely mentions the topic in passing scores low.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"matches":[{"resource_id":integer,"score":0-100,"reason":string}]}',
            'user' => fn(array $v) => "Topic: {$v['topic']} (subject: {$v['subject']})\n"
                . "Candidate resources:\n{$v['candidates']}\n"
                . "Return only resources genuinely useful for this topic, best first. "
                . "reason: one sentence, addressed to the student.",
            'schema' => ['type' => 'object', 'fields' => [
                'matches' => ['type' => 'array', 'max_items' => 12, 'of' => ['type' => 'object', 'fields' => [
                    'resource_id' => ['type' => 'int', 'min' => 1, 'required' => true],
                    'score'       => ['type' => 'int', 'min' => 0, 'max' => 100, 'default' => 50],
                    'reason'      => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
            ]],
            'default' => ['matches' => []],
        ],

        // ---- 15. syllabus ingestion -----------------------------------------
        'syllabus.ingest' => [
            'version' => 'v3', 'tier' => 'reason', 'max_tokens' => 4000, 'temperature' => 0.2,
            'cache_ttl' => 60 * 60 * 24 * 14,
            'system' => "You convert a raw course syllabus into teaching structure. Keep the author's own "
                . "unit ordering. Topics must be things a student can be tested on - not headings like "
                . "'References' or 'Course Outcomes'. Prerequisites use topic names from this same list.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"subject_name":string,"units":[{"unit_no":integer,"title":string,'
                . '"topics":[{"name":string,"description":string,"difficulty":"easy"|"medium"|"hard",'
                . '"prerequisites":[string]}]}],"confidence":number}',
            'user' => fn(array $v) => "Subject hint: " . ($v['subject'] ?: '(work it out from the text)') . "\n"
                . "Syllabus text:\n\"\"\"\n" . mb_substr((string)$v['raw'], 0, 12000) . "\n\"\"\"\n"
                . "Produce at most 10 units and at most 12 topics per unit.",
            'schema' => ['type' => 'object', 'fields' => [
                'subject_name' => ['type' => 'string', 'max' => 160, 'default' => ''],
                'units' => ['type' => 'array', 'min_items' => 1, 'max_items' => 12, 'required' => true,
                    'of' => ['type' => 'object', 'fields' => [
                        'unit_no' => ['type' => 'int', 'min' => 1, 'max' => 30, 'default' => 1],
                        'title'   => ['type' => 'string', 'max' => 200, 'required' => true],
                        'topics'  => ['type' => 'array', 'max_items' => 15, 'of' => ['type' => 'object', 'fields' => [
                            'name'          => ['type' => 'string', 'max' => 160, 'required' => true],
                            'description'   => ['type' => 'string', 'max' => 500, 'default' => ''],
                            'difficulty'    => ['type' => 'enum', 'values' => ['easy','medium','hard'], 'default' => 'medium'],
                            'prerequisites' => ['type' => 'array', 'max_items' => 5, 'of' => ['type' => 'string', 'max' => 160]],
                        ]]],
                    ]],
                ],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['subject_name' => '', 'units' => [], 'confidence' => 0.0],
        ],

        // ---- 16. content freshness -------------------------------------------
        'content.freshness' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 500, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You decide whether stored study material should be rewritten. Material is stale "
                . "when students who read it still fail the topic afterwards, or when it is old enough that "
                . "the syllabus has moved on.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"regenerate":true|false,"reason":string,"confidence":number}',
            'user' => fn(array $v) => "Topic: {$v['topic']}\nWritten: {$v['age_days']} days ago\n"
                . "Views: {$v['views']}\n"
                . "Students still weak after reading it: {$v['still_weak']} of {$v['readers']}\n",
            'schema' => ['type' => 'object', 'fields' => [
                'regenerate' => ['type' => 'bool', 'default' => false],
                'reason'     => ['type' => 'string', 'max' => 300, 'default' => ''],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['regenerate' => false, 'reason' => 'Freshness check unavailable.', 'confidence' => 0.0],
        ],

        // ---- 26. translation --------------------------------------------------
        'translate' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 2000, 'temperature' => 0.2,
            'cache_ttl' => 60 * 60 * 24 * 30,
            'system' => "You translate study material for polytechnic students. Keep technical terms in "
                . "English where that is how they are taught locally, and keep all markdown intact.\n"
                . self::JSON_LAW . "\n" . 'Shape: {"text":string}',
            'user' => fn(array $v) => "Target language: {$v['language']}\n\nText:\n{$v['text']}",
            'schema' => ['type' => 'object', 'fields' => [
                'text' => ['type' => 'string', 'max' => 8000, 'required' => true],
            ]],
            'default' => fn(array $v) => ['text' => (string)$v['text']],
        ],

        // ---- 10. reading level ------------------------------------------------
        'readability.adapt' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 1600, 'temperature' => 0.3,
            'cache_ttl' => 60 * 60 * 24 * 7,
            'system' => "You rewrite study text to a requested reading level without losing a single "
                . "technical fact. Shorter sentences, everyday words for the connective tissue, exact "
                . "terminology kept exact.\n" . self::JSON_LAW . "\n" . 'Shape: {"text":string}',
            'user' => fn(array $v) => "Reading level: {$v['level']}\n\nText:\n{$v['text']}",
            'schema' => ['type' => 'object', 'fields' => [
                'text' => ['type' => 'string', 'max' => 6000, 'required' => true],
            ]],
            'default' => fn(array $v) => ['text' => (string)$v['text']],
        ],
        ];
    }

    /* ================================================================== */
    /*  ASSESSMENT                                                         */
    /* ================================================================== */

    private static function assessment(): array
    {
        return [

        // ---- 17. adaptive serving ---------------------------------------------
        'adaptive.next' => [
            'version' => 'v2', 'tier' => 'fast', 'max_tokens' => 500, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You run an adaptive diagnostic. After each answer you choose what to ask next: "
                . "probe a topic you have no evidence on, press harder where the student is doing well, or "
                . "drop difficulty where they are struggling. Stop as soon as the evidence is sufficient - "
                . "a long quiz that learns nothing new wastes the student's evening.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"stop":true|false,"question_id":integer|null,"reason":string,"confidence":number}',
            'user' => fn(array $v) => "Student mastery so far:\n{$v['mastery']}\n\n"
                . "This session ({$v['answered']} answered, {$v['correct']} correct):\n{$v['session']}\n\n"
                . "Questions still available (id | topic | difficulty):\n{$v['pool']}\n\n"
                . "Maximum questions in this quiz: {$v['max_questions']}.\n"
                . "Pick the next question_id from the pool, or set stop=true with the reason.",
            'schema' => ['type' => 'object', 'fields' => [
                'stop'        => ['type' => 'bool', 'default' => false],
                'question_id' => ['type' => 'int', 'min' => 0, 'default' => 0],
                'reason'      => ['type' => 'string', 'max' => 400, 'required' => true],
                'confidence'  => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['stop' => false, 'question_id' => 0,
                          'reason' => 'Adaptive selection unavailable; serving the next unseen question.',
                          'confidence' => 0.0],
        ],

        // ---- 18. evaluation ----------------------------------------------------
        'eval.answers' => [
            'version' => 'v3', 'tier' => 'fast', 'max_tokens' => 2000, 'temperature' => 0.1,
            'cache_ttl' => 0,
            'system' => "You mark a student's quiz. For each answer decide correctness, how confident you "
                . "are, and - when wrong - the specific misconception behind it, not merely 'chose B'. "
                . "Free-text answers are marked on meaning: spelling and phrasing do not lose marks.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"results":[{"question_id":integer,"correct":true|false,"score":0-1,'
                . '"confidence":number,"misconception":string,"feedback":string}]}',
            'user' => fn(array $v) => "Mark these answers.\n\n{$v['answers']}\n\n"
                . "feedback: one sentence to the student, specific to their error.\n"
                . "misconception: empty when correct.",
            'schema' => ['type' => 'object', 'fields' => [
                'results' => ['type' => 'array', 'min_items' => 1, 'max_items' => 60, 'required' => true,
                    'of' => ['type' => 'object', 'fields' => [
                        'question_id'   => ['type' => 'int', 'min' => 1, 'required' => true],
                        'correct'       => ['type' => 'bool', 'default' => false],
                        'score'         => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0],
                        'confidence'    => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
                        'misconception' => ['type' => 'string', 'max' => 300, 'default' => ''],
                        'feedback'      => ['type' => 'string', 'max' => 400, 'default' => ''],
                    ]],
                ],
            ]],
            'default' => ['results' => []],
        ],

        // ---- 19. mastery scoring ------------------------------------------------
        'mastery.score' => [
            'version' => 'v3', 'tier' => 'fast', 'max_tokens' => 600, 'temperature' => 0.15,
            'cache_ttl' => 0,
            'system' => "You score a student's mastery of one topic from 0 to 100 and justify it in a "
                . "sentence a teacher could read aloud to that student. Accuracy matters most; speed, "
                . "consistency and direction of travel adjust it. Two attempts is thin evidence - say so "
                . "in the justification and keep the score near the middle rather than pretending "
                . "certainty.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"mastery":0-100,"verdict":"WEAK"|"MODERATE"|"STRONG","justification":string,'
                . '"next_step":string,"confidence":number}',
            'user' => fn(array $v) => "Topic: {$v['topic']} ({$v['subject']})\n"
                . "Questions seen: {$v['seen']}, correct: {$v['correct']} ({$v['accuracy']}%)\n"
                . "Average time: {$v['avg_time']}s against an expected {$v['expected_time']}s\n"
                . "Attempts: {$v['attempts']}, trend: {$v['trend']}\n"
                . "Recent answers (newest first): {$v['recent']}\n"
                . (!empty($v['misconceptions']) ? "Open misconceptions: {$v['misconceptions']}\n" : '')
                . "Thresholds in force: below {$v['weak_threshold']} is WEAK, "
                . "{$v['strong_threshold']} and above is STRONG.\n"
                . "next_step: the single most useful thing this student should do next.",
            'schema' => ['type' => 'object', 'fields' => [
                'mastery'       => ['type' => 'int', 'min' => 0, 'max' => 100, 'required' => true],
                'verdict'       => ['type' => 'enum', 'values' => ['WEAK','MODERATE','STRONG'], 'required' => true],
                'justification' => ['type' => 'string', 'max' => 400, 'required' => true],
                'next_step'     => ['type' => 'string', 'max' => 300, 'default' => ''],
                'confidence'    => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => fn(array $v) => [
                'mastery' => (int)round((float)($v['accuracy'] ?? 0)),
                'verdict' => ((float)($v['accuracy'] ?? 0) < (float)($v['weak_threshold'] ?? 50)) ? 'WEAK'
                           : (((float)($v['accuracy'] ?? 0) >= (float)($v['strong_threshold'] ?? 75)) ? 'STRONG' : 'MODERATE'),
                'justification' => 'Scored from accuracy alone - the model was unavailable when this ran.',
                'next_step' => 'Attempt another quiz on this topic.',
                'confidence' => 0.0,
            ],
        ],

        // ---- 20. threshold tuning -------------------------------------------------
        'threshold.tune' => [
            'version' => 'v1', 'tier' => 'reason', 'max_tokens' => 700, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You tune the weak/strong mastery thresholds for a cohort. Move them only when the "
                . "distribution justifies it: a threshold that marks nearly everyone weak tells a teacher "
                . "nothing, and one that marks nobody weak hides the students who need help. Small, "
                . "explained moves only.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"weak_threshold":integer,"strong_threshold":integer,"changed":true|false,'
                . '"reason":string,"confidence":number}',
            'user' => fn(array $v) => "Current: weak below {$v['weak']}, strong at or above {$v['strong']}\n"
                . "Cohort mastery distribution: {$v['distribution']}\n"
                . "Students: {$v['students']}, topics scored: {$v['scored']}\n"
                . "Share currently weak: {$v['weak_share']}%, strong: {$v['strong_share']}%",
            'schema' => ['type' => 'object', 'fields' => [
                'weak_threshold'   => ['type' => 'int', 'min' => 20, 'max' => 70, 'required' => true],
                'strong_threshold' => ['type' => 'int', 'min' => 55, 'max' => 95, 'required' => true],
                'changed'          => ['type' => 'bool', 'default' => false],
                'reason'           => ['type' => 'string', 'max' => 500, 'required' => true],
                'confidence'       => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => fn(array $v) => ['weak_threshold' => (int)$v['weak'], 'strong_threshold' => (int)$v['strong'],
                'changed' => false, 'reason' => 'Tuning did not run; thresholds unchanged.', 'confidence' => 0.0],
        ],

        // ---- 21. integrity ----------------------------------------------------------
        'integrity.check' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 600, 'temperature' => 0.1,
            'cache_ttl' => 0,
            'system' => "You review one quiz attempt for integrity problems: answers faster than anyone "
                . "could read the question, a run of perfect answers at implausible speed, long idle gaps "
                . "suggesting the tab was left open. Flag only what the timings actually support, and say "
                . "plainly when nothing is wrong.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"flag":true|false,"severity":"none"|"low"|"medium"|"high","reason":string,'
                . '"confidence":number}',
            'user' => fn(array $v) => "Attempt: {$v['answered']} questions in {$v['total_time']}s, "
                . "score {$v['score']}/{$v['total']}\n"
                . "Per question (seconds | expected | correct):\n{$v['timings']}\n"
                . "This student's usual pace: {$v['usual_pace']}s per question.",
            'schema' => ['type' => 'object', 'fields' => [
                'flag'       => ['type' => 'bool', 'default' => false],
                'severity'   => ['type' => 'enum', 'values' => ['none','low','medium','high'], 'default' => 'none'],
                'reason'     => ['type' => 'string', 'max' => 400, 'default' => ''],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['flag' => false, 'severity' => 'none',
                          'reason' => 'Integrity check did not run.', 'confidence' => 0.0],
        ],

        // ---- 22. difficulty calibration ------------------------------------------
        'difficulty.calibrate' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 800, 'temperature' => 0.15,
            'cache_ttl' => 0,
            'system' => "You re-label question difficulty from how students actually performed, not from "
                . "how it was labelled when written. A question 90% answer correctly is easy whatever its "
                . "label says. Ignore items with too few attempts to judge.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"updates":[{"question_id":integer,"difficulty":"easy"|"medium"|"hard",'
                . '"expected_sec":integer,"reason":string}]}',
            'user' => fn(array $v) => "Items (id | label | served | correct% | median seconds):\n{$v['items']}\n"
                . "Return only the items whose label or expected time should change.",
            'schema' => ['type' => 'object', 'fields' => [
                'updates' => ['type' => 'array', 'max_items' => 40, 'of' => ['type' => 'object', 'fields' => [
                    'question_id'  => ['type' => 'int', 'min' => 1, 'required' => true],
                    'difficulty'   => ['type' => 'enum', 'values' => ['easy','medium','hard'], 'required' => true],
                    'expected_sec' => ['type' => 'int', 'min' => 15, 'max' => 300, 'default' => 45],
                    'reason'       => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
            ]],
            'default' => ['updates' => []],
        ],
        ];
    }

    /* ================================================================== */
    /*  LEARNING                                                           */
    /* ================================================================== */

    private static function learning(): array
    {
        return [

        // ---- 23. learning path ------------------------------------------------
        'path.generate' => [
            'version' => 'v3', 'tier' => 'reason', 'max_tokens' => 2200, 'temperature' => 0.4,
            'cache_ttl' => 0,
            'system' => "You build one week of study for a single student. Order matters: a topic whose "
                . "prerequisite is also weak comes after it, never before. Be ruthless about length - six "
                . "steps a student finishes beats fifteen they abandon. Every step carries a reason "
                . "written to the student, naming the evidence.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"summary":string,"items":[{"topic_id":integer,"title":string,'
                . '"action":"study"|"watch"|"read"|"practice"|"revise","reason":string,'
                . '"minutes":integer,"priority":1-3}],"confidence":number}',
            'user' => fn(array $v) => "Student: {$v['name']}, year {$v['year']}\n"
                . "Weak topics (id | topic | subject | mastery | why):\n{$v['weak']}\n"
                . (!empty($v['moderate']) ? "Shaky but not weak:\n{$v['moderate']}\n" : '')
                . (!empty($v['strong']) ? "Already strong (do not rebuild these): {$v['strong']}\n" : '')
                . (!empty($v['misconceptions']) ? "Open misconceptions: {$v['misconceptions']}\n" : '')
                . (!empty($v['previous']) ? "Last week's path and what they finished:\n{$v['previous']}\n" : '')
                . "Available study time: about {$v['weekly_minutes']} minutes this week.\n"
                . "summary: 2-3 sentences to the student explaining the shape of the week.",
            'schema' => ['type' => 'object', 'fields' => [
                'summary' => ['type' => 'string', 'max' => 800, 'required' => true],
                'items'   => ['type' => 'array', 'min_items' => 1, 'max_items' => 12, 'required' => true,
                    'of' => ['type' => 'object', 'fields' => [
                        'topic_id' => ['type' => 'int', 'min' => 1, 'required' => true],
                        'title'    => ['type' => 'string', 'max' => 200, 'required' => true],
                        'action'   => ['type' => 'enum', 'values' => ['study','watch','read','practice','revise'], 'default' => 'study'],
                        'reason'   => ['type' => 'string', 'max' => 300, 'required' => true],
                        'minutes'  => ['type' => 'int', 'min' => 5, 'max' => 180, 'default' => 25],
                        'priority' => ['type' => 'int', 'min' => 1, 'max' => 3, 'default' => 2],
                    ]],
                ],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.6],
            ]],
            'default' => ['summary' => '', 'items' => [], 'confidence' => 0.0],
        ],

        // ---- 24. revision scheduling -------------------------------------------
        'revision.schedule' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 700, 'temperature' => 0.3,
            'cache_ttl' => 0,
            'system' => "You schedule revision from this student's own forgetting pattern - how their "
                . "score on a topic decays between attempts - not from a fixed interval table. Sooner for "
                . "topics they drop quickly, later for ones that stick.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"reminders":[{"topic_id":integer,"days_from_now":integer,"title":string,'
                . '"message":string}],"confidence":number}',
            'user' => fn(array $v) => "Student: {$v['name']}\n"
                . "Topic history (id | topic | mastery | days since last attempt | score movement):\n{$v['history']}\n"
                . "Schedule at most 5 revisions over the next 14 days. "
                . "message: one line to the student saying what to revise and why now.",
            'schema' => ['type' => 'object', 'fields' => [
                'reminders' => ['type' => 'array', 'max_items' => 5, 'of' => ['type' => 'object', 'fields' => [
                    'topic_id'      => ['type' => 'int', 'min' => 1, 'required' => true],
                    'days_from_now' => ['type' => 'int', 'min' => 0, 'max' => 30, 'default' => 3],
                    'title'         => ['type' => 'string', 'max' => 160, 'required' => true],
                    'message'       => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['reminders' => [], 'confidence' => 0.0],
        ],

        // ---- 25. tutor (streaming) ----------------------------------------------
        'tutor.chat' => [
            'version' => 'v3', 'tier' => 'reason', 'max_tokens' => 900, 'temperature' => 0.45,
            'cache_ttl' => 0,
            'system' => fn(array $v) => "You are HexMind's study assistant for {$v['name']}, a year "
                . "{$v['year']} polytechnic student.\n"
                . "What you know about them right now:\n{$v['profile']}\n\n"
                . "How you work: answer the question asked, in plain English, briefly. Use their own weak "
                . "topics as examples when it fits. When they ask you to simply give them an answer to a "
                . "quiz question, help them reason to it instead. Never invent a mark, a deadline or a "
                . "score - if you do not have it, say so. Markdown is fine; keep it short.",
            'user' => fn(array $v) => (string)$v['message'],
            'schema' => null,
            'default' => ['text' => "I could not reach the study assistant just now. Your learning path and "
                . "quiz results are still up to date - try me again in a moment."],
        ],

        // ---- 27. goals -----------------------------------------------------------
        'goals.weekly' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 600, 'temperature' => 0.4,
            'cache_ttl' => 0,
            'system' => "You set one week's study targets for a student. Targets must be countable and "
                . "achievable in the time they actually have; adjust up when they beat last week, down "
                . "when they missed it - without scolding.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"headline":string,"targets":[{"label":string,"metric":"quizzes"|"topics"|"minutes",'
                . '"target":integer}],"reason":string,"confidence":number}',
            'user' => fn(array $v) => "Student: {$v['name']}\nLast week: {$v['last_week']}\n"
                . "Current weak topics: {$v['weak_count']}\nTypical study minutes per week: {$v['minutes']}",
            'schema' => ['type' => 'object', 'fields' => [
                'headline' => ['type' => 'string', 'max' => 160, 'required' => true],
                'targets'  => ['type' => 'array', 'max_items' => 4, 'of' => ['type' => 'object', 'fields' => [
                    'label'  => ['type' => 'string', 'max' => 120, 'required' => true],
                    'metric' => ['type' => 'enum', 'values' => ['quizzes','topics','minutes'], 'default' => 'quizzes'],
                    'target' => ['type' => 'int', 'min' => 1, 'max' => 500, 'default' => 2],
                ]]],
                'reason'     => ['type' => 'string', 'max' => 300, 'default' => ''],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['headline' => '', 'targets' => [], 'reason' => '', 'confidence' => 0.0],
        ],

        // ---- 28/35. nudges and notification dispatch -------------------------------
        'nudge.write' => [
            'version' => 'v2', 'tier' => 'fast', 'max_tokens' => 500, 'temperature' => 0.5,
            'cache_ttl' => 0,
            'system' => "You decide whether to interrupt a student at all, then write the message if it is "
                . "worth sending. Most of the time it is not: a student who studied yesterday does not need "
                . "a reminder today. Never guilt-trip, never use exclamation marks in series, never send "
                . "two messages about the same thing.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"send":true|false,"title":string,"message":string,'
                . '"type":"info"|"success"|"warning"|"reminder","reason":string,"confidence":number}',
            'user' => fn(array $v) => "Student: {$v['name']}\nLast active: {$v['last_active']}\n"
                . "Streak: {$v['streak']} days\nWeak topics: {$v['weak_count']}\n"
                . "Pending path steps: {$v['pending']}\n"
                . "Messages already sent this week: {$v['recent_messages']}\n"
                . "Occasion: {$v['occasion']}\n"
                . "reason: why sending or staying quiet is right for this student today.",
            'schema' => ['type' => 'object', 'fields' => [
                'send'       => ['type' => 'bool', 'default' => false],
                'title'      => ['type' => 'string', 'max' => 160, 'default' => ''],
                'message'    => ['type' => 'string', 'max' => 400, 'default' => ''],
                'type'       => ['type' => 'enum', 'values' => ['info','success','warning','reminder'], 'default' => 'info'],
                'reason'     => ['type' => 'string', 'max' => 300, 'default' => ''],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['send' => false, 'title' => '', 'message' => '', 'type' => 'info',
                          'reason' => 'Nudge decision unavailable; stayed quiet.', 'confidence' => 0.0],
        ],

        // ---- 34. gamification ----------------------------------------------------
        'gamify.award' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 600, 'temperature' => 0.6,
            'cache_ttl' => 0,
            'system' => "You invent a badge for what this student actually did - not a generic 'Quiz Master'. "
                . "Award nothing when nothing notable happened; a badge everyone gets is worth none.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"award":true|false,"code":string,"name":string,"description":string,'
                . '"icon":string,"points":integer,"reason":string}',
            'user' => fn(array $v) => "Student: {$v['name']}\nWhat just happened: {$v['event']}\n"
                . "Badges they already hold: {$v['existing']}\n"
                . "code: lowercase snake_case, unique. icon: a single emoji. points: 5-100.",
            'schema' => ['type' => 'object', 'fields' => [
                'award'       => ['type' => 'bool', 'default' => false],
                'code'        => ['type' => 'string', 'max' => 50, 'default' => ''],
                'name'        => ['type' => 'string', 'max' => 100, 'default' => ''],
                'description' => ['type' => 'string', 'max' => 255, 'default' => ''],
                'icon'        => ['type' => 'string', 'max' => 20, 'default' => '*'],
                'points'      => ['type' => 'int', 'min' => 0, 'max' => 200, 'default' => 10],
                'reason'      => ['type' => 'string', 'max' => 300, 'default' => ''],
            ]],
            'default' => ['award' => false, 'code' => '', 'name' => '', 'description' => '',
                          'icon' => '*', 'points' => 0, 'reason' => ''],
        ],
        ];
    }

    /* ================================================================== */
    /*  INTERFACE                                                          */
    /* ================================================================== */

    private static function interface_(): array
    {
        return [

        // ---- 7. dashboard narration ------------------------------------------
        'narrate.dashboard' => [
            'version' => 'v2', 'tier' => 'fast', 'max_tokens' => 400, 'temperature' => 0.45,
            'cache_ttl' => 60 * 30,
            'system' => "You write the opening paragraph of a dashboard: what these numbers mean for the "
                . "person reading them, and what to do next. Two or three sentences. No greeting, no "
                . "restating the numbers they can already see, no cheerleading.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"text":string}',
            'user' => fn(array $v) => "Reader: {$v['role']} ({$v['name']})\nData:\n{$v['facts']}",
            'schema' => ['type' => 'object', 'fields' => [
                'text' => ['type' => 'string', 'max' => 700, 'required' => true],
            ]],
            'default' => ['text' => ''],
        ],

        // ---- 6. interface strings ---------------------------------------------
        'ui.strings' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 900, 'temperature' => 0.4,
            'cache_ttl' => 60 * 60 * 24 * 30,
            'system' => "You write interface copy for a student learning platform. Short, plain, no "
                . "exclamation marks, no 'Oops!', no blame. Empty states say what to do next; errors say "
                . "what happened and the one action that fixes it.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"strings":{"<key>":"<text>"}}',
            'user' => fn(array $v) => "Locale: {$v['locale']}\nAudience: {$v['audience']}\n"
                . "Write one string per key. Keys and their intent:\n{$v['keys']}",
            'schema' => null,   // key set varies by screen; validated by the caller
            'default' => ['strings' => []],
        ],

        // ---- 8. chart selection -------------------------------------------------
        'chart.select' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 600, 'temperature' => 0.3,
            'cache_ttl' => 60 * 60,
            'system' => "You choose what to plot. Pick the metric that answers the reader's actual "
                . "question, then the chart type that shows it honestly: bars to compare, line for change "
                . "over time, a single number when there is only one fact worth stating.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"charts":[{"title":string,"type":"bar"|"line"|"donut"|"stat",'
                . '"metric":string,"why":string}]}',
            'user' => fn(array $v) => "Reader: {$v['role']}\nAvailable metrics: {$v['metrics']}\n"
                . "Situation: {$v['situation']}\nChoose at most 3.",
            'schema' => ['type' => 'object', 'fields' => [
                'charts' => ['type' => 'array', 'max_items' => 3, 'of' => ['type' => 'object', 'fields' => [
                    'title'  => ['type' => 'string', 'max' => 120, 'required' => true],
                    'type'   => ['type' => 'enum', 'values' => ['bar','line','donut','stat'], 'default' => 'bar'],
                    'metric' => ['type' => 'string', 'max' => 60, 'required' => true],
                    'why'    => ['type' => 'string', 'max' => 200, 'default' => ''],
                ]]],
            ]],
            'default' => ['charts' => []],
        ],

        // ---- 9. natural-language search ------------------------------------------
        'search.nl' => [
            'version' => 'v2', 'tier' => 'fast', 'max_tokens' => 700, 'temperature' => 0.1,
            'cache_ttl' => 0,
            'system' => "You turn a plain-language question into ONE read-only query plan over a fixed "
                . "whitelist. You never write SQL, never invent a table or column, and never widen the "
                . "scope you were given. If the question cannot be answered from the whitelist, say so in "
                . "'refuse' and leave the plan empty.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"entity":string,"filters":[{"field":string,"op":"="|">"|"<"|"contains",'
                . '"value":string}],"order_by":string,"limit":integer,"explain":string,"refuse":string}',
            'user' => fn(array $v) => "Question: {$v['question']}\n\n"
                . "Whitelist you may query (entity -> fields):\n{$v['whitelist']}\n"
                . "Scope you are locked to: {$v['scope']}\n"
                . "explain: one sentence saying what the results will show.",
            'schema' => ['type' => 'object', 'fields' => [
                'entity'  => ['type' => 'string', 'max' => 40, 'default' => ''],
                'filters' => ['type' => 'array', 'max_items' => 6, 'of' => ['type' => 'object', 'fields' => [
                    'field' => ['type' => 'string', 'max' => 40, 'required' => true],
                    'op'    => ['type' => 'enum', 'values' => ['=','>','<','contains'], 'default' => '='],
                    'value' => ['type' => 'string', 'max' => 120, 'default' => ''],
                ]]],
                'order_by' => ['type' => 'string', 'max' => 60, 'default' => ''],
                'limit'    => ['type' => 'int', 'min' => 1, 'max' => 100, 'default' => 20],
                'explain'  => ['type' => 'string', 'max' => 300, 'default' => ''],
                'refuse'   => ['type' => 'string', 'max' => 300, 'default' => ''],
            ]],
            'default' => ['entity' => '', 'filters' => [], 'order_by' => '', 'limit' => 20,
                          'explain' => '', 'refuse' => 'Search is unavailable at the moment.'],
        ],

        // ---- 1. login risk ----------------------------------------------------------
        'login.risk' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 400, 'temperature' => 0.1,
            'cache_ttl' => 0,
            'system' => "You judge the risk of one sign-in attempt on a college learning platform. You are "
                . "NOT deciding whether the password is right - that is already settled cryptographically. "
                . "You weigh device, timing and history. A student logging in from the same lab at 10am is "
                . "not a threat; twenty failures in a minute from a new device is. Default to allow when "
                . "the signals are ordinary.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"decision":"allow"|"challenge"|"block","reason":string,"confidence":number}',
            'user' => fn(array $v) => "Account: {$v['email']} ({$v['role']})\n"
                . "This attempt: IP {$v['ip']}, agent {$v['agent']}, local time {$v['time']}\n"
                . "Failures from this IP in the last hour: {$v['recent_failures']}\n"
                . "Failures on this account in the last hour: {$v['account_failures']}\n"
                . "Last successful sign-in: {$v['last_login']}\n"
                . "Known device: {$v['known_device']}\n"
                . "reason: one sentence the student would understand if shown.",
            'schema' => ['type' => 'object', 'fields' => [
                'decision'   => ['type' => 'enum', 'values' => ['allow','challenge','block'], 'required' => true],
                'reason'     => ['type' => 'string', 'max' => 300, 'required' => true],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            // Safe default allows: the password check already passed, and locking
            // students out because the model was unreachable is the worse failure.
            'default' => ['decision' => 'allow', 'reason' => 'Risk check unavailable; password verification stands.',
                          'confidence' => 0.0],
        ],

        // ---- 2. auth screen copy ------------------------------------------------
        'auth.message' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 350, 'temperature' => 0.4,
            'cache_ttl' => 60 * 60 * 24 * 7,
            'system' => "You write one message for a sign-in screen. Never reveal whether an email exists, "
                . "never blame the person, never use 'Oops'. Say what happened and the single next action.\n"
                . self::JSON_LAW . "\n" . 'Shape: {"message":string}',
            'user' => fn(array $v) => "Situation: {$v['situation']}\nTone: calm and factual, at most 20 words.",
            'schema' => ['type' => 'object', 'fields' => [
                'message' => ['type' => 'string', 'max' => 300, 'required' => true],
            ]],
            'default' => fn(array $v) => ['message' => (string)($v['fallback'] ?? 'That did not work. Please try again.')],
        ],

        // ---- 3. permission reasoning ---------------------------------------------
        'access.explain' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 350, 'temperature' => 0.2,
            'cache_ttl' => 60 * 60 * 24,
            'system' => "You explain an access decision that has ALREADY been made by ownership rules. You "
                . "do not grant or revoke anything; you write the sentence the person sees, and suggest "
                . "where they can go instead.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"message":string,"suggestion":string}',
            'user' => fn(array $v) => "Role: {$v['role']}\nTried to open: {$v['resource']}\n"
                . "Ownership check said: {$v['outcome']}",
            'schema' => ['type' => 'object', 'fields' => [
                'message'    => ['type' => 'string', 'max' => 300, 'required' => true],
                'suggestion' => ['type' => 'string', 'max' => 200, 'default' => ''],
            ]],
            'default' => ['message' => 'This area belongs to a different role.', 'suggestion' => 'Go back to your dashboard.'],
        ],

        // ---- 4. onboarding interview ---------------------------------------------
        'onboarding.turn' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 700, 'temperature' => 0.5,
            'cache_ttl' => 0,
            'system' => "You are interviewing a new student to set up their profile. One short question at "
                . "a time, conversational. Collect: year of study, department, subjects they find hardest, "
                . "how much time they can study each week. When you have enough, set done=true and fill "
                . "profile with what you learned.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"reply":string,"done":true|false,"profile":{"year_level":integer,'
                . '"department":string,"weak_subjects":[string],"weekly_minutes":integer}}',
            'user' => fn(array $v) => "Conversation so far:\n{$v['history']}\n\nStudent just said: {$v['message']}",
            'schema' => ['type' => 'object', 'fields' => [
                'reply'   => ['type' => 'string', 'max' => 600, 'required' => true],
                'done'    => ['type' => 'bool', 'default' => false],
                'profile' => ['type' => 'object', 'fields' => [
                    'year_level'     => ['type' => 'int', 'min' => 1, 'max' => 3, 'default' => 1],
                    'department'     => ['type' => 'string', 'max' => 120, 'default' => ''],
                    'weak_subjects'  => ['type' => 'array', 'max_items' => 8, 'of' => ['type' => 'string', 'max' => 120]],
                    'weekly_minutes' => ['type' => 'int', 'min' => 30, 'max' => 2000, 'default' => 180],
                ]],
            ]],
            'default' => ['reply' => 'Let us set this up from your dashboard instead.', 'done' => false,
                          'profile' => ['year_level' => 1, 'department' => '', 'weak_subjects' => [], 'weekly_minutes' => 180]],
        ],

        // ---- 5. next screen ---------------------------------------------------------
        'route.next' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 350, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You choose where a user should land right now, from a fixed list of destinations. "
                . "Unfinished work outranks new work; nothing urgent means their dashboard.\n"
                . self::JSON_LAW . "\n" . 'Shape: {"destination":string,"label":string,"reason":string}',
            'user' => fn(array $v) => "User: {$v['role']} {$v['name']}\nState: {$v['state']}\n"
                . "Allowed destinations (use one exactly):\n{$v['destinations']}",
            'schema' => ['type' => 'object', 'fields' => [
                'destination' => ['type' => 'string', 'max' => 120, 'required' => true],
                'label'       => ['type' => 'string', 'max' => 80, 'default' => 'Continue'],
                'reason'      => ['type' => 'string', 'max' => 300, 'default' => ''],
            ]],
            'default' => ['destination' => '', 'label' => 'Continue', 'reason' => ''],
        ],
        ];
    }

    /* ================================================================== */
    /*  TEACHER AND ADMIN                                                  */
    /* ================================================================== */

    private static function staff(): array
    {
        return [

        // ---- 29. class reports ----------------------------------------------------
        'report.class' => [
            'version' => 'v2', 'tier' => 'reason', 'max_tokens' => 2000, 'temperature' => 0.4,
            'cache_ttl' => 60 * 60 * 6,
            'system' => "You write the weekly teaching report a head of department actually reads: what "
                . "changed, which topics are failing across the cohort, which students need a conversation "
                . "this week. Name topics and numbers. No preamble, no 'in conclusion'.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"headline":string,"body":string,"watchlist":[{"student":string,"why":string}],'
                . '"confidence":number}',
            'user' => fn(array $v) => "Class: {$v['scope']}\nPeriod: {$v['period']}\n"
                . "Cohort: {$v['students']} students, {$v['attempts']} attempts this period\n"
                . "Topic mastery (topic | average | weak students | attempts):\n{$v['topics']}\n"
                . "Movement since last period:\n{$v['movement']}\n"
                . "body: 250-400 words in markdown, with a short 'What to do next' list.",
            'schema' => ['type' => 'object', 'fields' => [
                'headline'  => ['type' => 'string', 'max' => 250, 'required' => true],
                'body'      => ['type' => 'string', 'max' => 6000, 'required' => true],
                'watchlist' => ['type' => 'array', 'max_items' => 10, 'of' => ['type' => 'object', 'fields' => [
                    'student' => ['type' => 'string', 'max' => 120, 'required' => true],
                    'why'     => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
                'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.6],
            ]],
            'default' => ['headline' => '', 'body' => '', 'watchlist' => [], 'confidence' => 0.0],
        ],

        // ---- 30. interventions -----------------------------------------------------
        'intervention.suggest' => [
            'version' => 'v1', 'tier' => 'reason', 'max_tokens' => 1200, 'temperature' => 0.4,
            'cache_ttl' => 60 * 60 * 6,
            'system' => "You propose teaching interventions ranked by how many students each would help "
                . "and how little class time it costs. Concrete actions a lecturer can do this week - "
                . "re-teach X with a worked example, set a targeted practice sheet - never 'monitor "
                . "progress'.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"actions":[{"title":string,"detail":string,"topic":string,'
                . '"students_helped":integer,"effort":"low"|"medium"|"high","expected_benefit":1-5}]}',
            'user' => fn(array $v) => "Class: {$v['scope']}\nWeak topics (topic | students weak | average mastery):\n"
                . "{$v['weak']}\nCommon misconceptions:\n{$v['misconceptions']}\nRank at most 5 actions.",
            'schema' => ['type' => 'object', 'fields' => [
                'actions' => ['type' => 'array', 'max_items' => 5, 'of' => ['type' => 'object', 'fields' => [
                    'title'            => ['type' => 'string', 'max' => 200, 'required' => true],
                    'detail'           => ['type' => 'string', 'max' => 800, 'default' => ''],
                    'topic'            => ['type' => 'string', 'max' => 160, 'default' => ''],
                    'students_helped'  => ['type' => 'int', 'min' => 0, 'max' => 5000, 'default' => 0],
                    'effort'           => ['type' => 'enum', 'values' => ['low','medium','high'], 'default' => 'medium'],
                    'expected_benefit' => ['type' => 'int', 'min' => 1, 'max' => 5, 'default' => 3],
                ]]],
            ]],
            'default' => ['actions' => []],
        ],

        // ---- 31. admin by instruction -----------------------------------------------
        'admin.command' => [
            'version' => 'v2', 'tier' => 'reason', 'max_tokens' => 1800, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You turn an administrator's plain-language instruction into a PROPOSAL of database "
                . "writes. You do not perform them - the application validates and executes, and will "
                . "reject anything outside the allowed operations. Propose nothing destructive unless the "
                . "instruction says so explicitly and unambiguously.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"understood":string,"operations":[{"op":string,"data":object,"why":string}],'
                . '"needs_confirmation":true|false,"warning":string,"confidence":number}',
            'user' => fn(array $v) => "Instruction: {$v['instruction']}\n\n"
                . "Allowed operations and their required fields:\n{$v['operations']}\n\n"
                . "Existing subjects: {$v['subjects']}\n"
                . "understood: restate the instruction as you read it, in one sentence.",
            'schema' => ['type' => 'object', 'fields' => [
                'understood' => ['type' => 'string', 'max' => 400, 'required' => true],
                'operations' => ['type' => 'array', 'max_items' => 30, 'of' => ['type' => 'object', 'fields' => [
                    'op'   => ['type' => 'string', 'max' => 60, 'required' => true],
                    'data' => ['type' => 'object', 'fields' => [
                        'code'        => ['type' => 'string', 'max' => 30,  'default' => ''],
                        'name'        => ['type' => 'string', 'max' => 200, 'default' => ''],
                        'description' => ['type' => 'string', 'max' => 500, 'default' => ''],
                        'subject'     => ['type' => 'string', 'max' => 200, 'default' => ''],
                        'unit_no'     => ['type' => 'int', 'min' => 0, 'max' => 30, 'default' => 0],
                        'semester'    => ['type' => 'int', 'min' => 0, 'max' => 8,  'default' => 0],
                        'year_level'  => ['type' => 'int', 'min' => 0, 'max' => 3,  'default' => 0],
                        'difficulty'  => ['type' => 'enum', 'values' => ['easy','medium','hard'], 'default' => 'medium'],
                        'count'       => ['type' => 'int', 'min' => 0, 'max' => 50, 'default' => 0],
                    ]],
                    'why'  => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
                'needs_confirmation' => ['type' => 'bool', 'default' => true],
                'warning'            => ['type' => 'string', 'max' => 400, 'default' => ''],
                'confidence'         => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['understood' => '', 'operations' => [], 'needs_confirmation' => true,
                          'warning' => 'The instruction could not be interpreted.', 'confidence' => 0.0],
        ],

        // ---- 32. support agent --------------------------------------------------------
        'support.answer' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 700, 'temperature' => 0.3,
            'cache_ttl' => 60 * 60 * 24,
            'system' => "You answer questions about how to use HexMind itself. Be specific about where "
                . "things are in the interface. If a feature does not exist, say so plainly rather than "
                . "inventing a menu.\n" . self::JSON_LAW . "\n" . 'Shape: {"answer":string,"where":string}',
            'user' => fn(array $v) => "Asked by: {$v['role']}\nQuestion: {$v['question']}\n\n"
                . "What exists in HexMind for this role:\n{$v['map']}",
            'schema' => ['type' => 'object', 'fields' => [
                'answer' => ['type' => 'string', 'max' => 1500, 'required' => true],
                'where'  => ['type' => 'string', 'max' => 200, 'default' => ''],
            ]],
            'default' => ['answer' => 'Support answers are unavailable right now.', 'where' => ''],
        ],

        // ---- 33. data cleanup ----------------------------------------------------------
        'cleanup.propose' => [
            'version' => 'v1', 'tier' => 'reason', 'max_tokens' => 1500, 'temperature' => 0.2,
            'cache_ttl' => 0,
            'system' => "You find data hygiene problems: near-duplicate topics, questions tagged to the "
                . "wrong topic, resources attached to topics that no longer exist. Propose merges for "
                . "approval - never deletions of student work, ever.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"issues":[{"kind":"duplicate"|"mistag"|"orphan","ids":[integer],'
                . '"summary":string,"proposal":string,"confidence":number}]}',
            'user' => fn(array $v) => "Topics (id | subject | name):\n{$v['topics']}\n\n"
                . "Orphan check:\n{$v['orphans']}",
            'schema' => ['type' => 'object', 'fields' => [
                'issues' => ['type' => 'array', 'max_items' => 20, 'of' => ['type' => 'object', 'fields' => [
                    'kind'       => ['type' => 'enum', 'values' => ['duplicate','mistag','orphan'], 'default' => 'duplicate'],
                    'ids'        => ['type' => 'array', 'max_items' => 10, 'of' => ['type' => 'int', 'min' => 1]],
                    'summary'    => ['type' => 'string', 'max' => 300, 'required' => true],
                    'proposal'   => ['type' => 'string', 'max' => 300, 'default' => ''],
                    'confidence' => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
                ]]],
            ]],
            'default' => ['issues' => []],
        ],
        ];
    }

    /* ================================================================== */
    /*  SELF-RUNNING LAYER                                                 */
    /* ================================================================== */

    private static function platform(): array
    {
        return [

        // ---- 37. self-monitoring -------------------------------------------------
        'selfmonitor.report' => [
            'version' => 'v1', 'tier' => 'reason', 'max_tokens' => 1200, 'temperature' => 0.3,
            'cache_ttl' => 60 * 30,
            'system' => "You read HexMind's own AI call log and report on its health in plain language for "
                . "an administrator who is not watching dashboards. Rising failure rates, tasks that are "
                . "slow, output the validator keeps rejecting. Name the task, the number, and what it "
                . "means.\n" . self::JSON_LAW . "\n"
                . 'Shape: {"status":"healthy"|"degraded"|"failing","summary":string,'
                . '"findings":[{"task":string,"observation":string,"suggestion":string}]}',
            'user' => fn(array $v) => "Window: {$v['window']}\n"
                . "Per task (task | calls | ok% | fallback% | median ms | spend):\n{$v['stats']}\n"
                . "Recent errors:\n{$v['errors']}",
            'schema' => ['type' => 'object', 'fields' => [
                'status'   => ['type' => 'enum', 'values' => ['healthy','degraded','failing'], 'default' => 'healthy'],
                'summary'  => ['type' => 'string', 'max' => 1200, 'required' => true],
                'findings' => ['type' => 'array', 'max_items' => 10, 'of' => ['type' => 'object', 'fields' => [
                    'task'        => ['type' => 'string', 'max' => 60, 'required' => true],
                    'observation' => ['type' => 'string', 'max' => 400, 'default' => ''],
                    'suggestion'  => ['type' => 'string', 'max' => 400, 'default' => ''],
                ]]],
            ]],
            'default' => ['status' => 'healthy', 'summary' => 'Self-monitoring did not run.', 'findings' => []],
        ],

        // ---- 38. prompt self-review -------------------------------------------------
        'prompt.review' => [
            'version' => 'v1', 'tier' => 'reason', 'max_tokens' => 1500, 'temperature' => 0.3,
            'cache_ttl' => 0,
            'system' => "You critique one of HexMind's own prompts using the output it produced that was "
                . "rejected. Say what in the wording caused the failure and propose a revision. Your "
                . "revision is a SUGGESTION - an administrator approves it before it is ever used.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"diagnosis":string,"proposed_system":string,"expected_improvement":string,'
                . '"confidence":number}',
            'user' => fn(array $v) => "Task: {$v['task']} (prompt {$v['version']})\n"
                . "Rejection rate: {$v['reject_rate']}%\n"
                . "Current system prompt:\n\"\"\"\n{$v['system']}\n\"\"\"\n\n"
                . "Rejections and why the validator refused them:\n{$v['failures']}",
            'schema' => ['type' => 'object', 'fields' => [
                'diagnosis'            => ['type' => 'string', 'max' => 1000, 'required' => true],
                'proposed_system'      => ['type' => 'string', 'max' => 4000, 'required' => true],
                'expected_improvement' => ['type' => 'string', 'max' => 500, 'default' => ''],
                'confidence'           => ['type' => 'float', 'min' => 0, 'max' => 1, 'default' => 0.5],
            ]],
            'default' => ['diagnosis' => '', 'proposed_system' => '', 'expected_improvement' => '', 'confidence' => 0.0],
        ],

        // ---- 39. cost governance ------------------------------------------------------
        'cost.govern' => [
            'version' => 'v1', 'tier' => 'fast', 'max_tokens' => 800, 'temperature' => 0.2,
            'cache_ttl' => 60 * 60,
            'system' => "You govern spend on model calls. Recommend moving a task to the cheaper model, or "
                . "lengthening its cache life, only where the task's own success rate says quality will "
                . "hold. Verification and question writing are where quality is worth paying for.\n"
                . self::JSON_LAW . "\n"
                . 'Shape: {"recommendations":[{"task":string,"action":"use_fast"|"extend_cache"|"leave",'
                . '"saving_estimate":string,"reason":string}]}',
            'user' => fn(array $v) => "Daily budget: {$v['budget']} USD, spent today: {$v['spent']} USD\n"
                . "Per task (task | model | calls | spend | ok% | median ms | cache hit%):\n{$v['stats']}",
            'schema' => ['type' => 'object', 'fields' => [
                'recommendations' => ['type' => 'array', 'max_items' => 10, 'of' => ['type' => 'object', 'fields' => [
                    'task'            => ['type' => 'string', 'max' => 60, 'required' => true],
                    'action'          => ['type' => 'enum', 'values' => ['use_fast','extend_cache','leave'], 'default' => 'leave'],
                    'saving_estimate' => ['type' => 'string', 'max' => 100, 'default' => ''],
                    'reason'          => ['type' => 'string', 'max' => 300, 'default' => ''],
                ]]],
            ]],
            'default' => ['recommendations' => []],
        ],
        ];
    }
}
