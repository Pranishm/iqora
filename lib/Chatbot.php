<?php
/**
 * IQORA - local study assistant with an optional external model.
 *
 * Answers are grounded in the asking student's own analysis data, so the bot
 * can say *which* topics they are weak in rather than giving generic advice.
 *
 * Two answer paths:
 *   1. Built-in intent resolver - always available, no network, no API key.
 *   2. External AI model API - enabled by setting AI_API_ENABLED in config.
 *      The student context assembled below is passed as grounding, and the
 *      built-in resolver is the fallback if the call fails.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/Gamification.php';
require_once __DIR__ . '/../includes/functions.php';

final class Chatbot
{
    public static function ask(int $userId, string $message): string
    {
        $message = trim($message);
        if ($message === '') return 'Ask me anything about your topics, your progress, or what to study next.';

        qx('INSERT INTO chat_messages (user_id, sender, message) VALUES (?,"user",?)', [$userId, $message]);

        $reply = AI_API_ENABLED ? self::askModel($userId, $message) : null;
        if ($reply === null) {
            $reply = self::resolve($userId, $message);
            if (AI_API_ENABLED) {
                $reply = "The external model is unavailable. Here is an answer from the local study assistant:\n\n" . $reply;
            }
        }

        qx('INSERT INTO chat_messages (user_id, sender, message) VALUES (?,"bot",?)', [$userId, $reply]);
        return $reply;
    }

    public static function history(int $userId, int $limit = 40): array
    {
        $limit = max(1, min(200, $limit));
        $rows = q('SELECT sender, message, created_at FROM chat_messages
                    WHERE user_id=? ORDER BY id DESC LIMIT ' . $limit, [$userId]);
        return array_reverse($rows);
    }

    public static function clear(int $userId): void
    {
        qx('DELETE FROM chat_messages WHERE user_id=?', [$userId]);
    }

    // ----------------------------------------------------- intent resolver

    private static function resolve(int $userId, string $msg): string
    {
        $m = mb_strtolower($msg);

        if (self::hits($m, ['hello', 'hi ', 'hey', 'good morning', 'good evening']) || $m === 'hi') {
            $name = (string) qv('SELECT name FROM users WHERE id=?', [$userId], 'there');
            return "Hi " . explode(' ', $name)[0] . ". I can see your quiz results, so I can tell you "
                 . "which topics need work, what to study next, or how your progress is going. "
                 . "I can also show syllabus notes and available resources. What would you like to know?";
        }

        if (self::hits($m, ['weak', 'bad at', 'struggling', 'gap', 'poor',
                            'need work', 'needs work', 'work on', 'improve'])) {
            return self::weakAnswer($userId);
        }

        if (self::hits($m, ['strong', 'good at', 'best topic', 'mastered'])) {
            return self::strongAnswer($userId);
        }

        if (self::hits($m, ['what next', 'study next', 'learning path', 'what should i', 'plan', 'recommend'])) {
            return self::pathAnswer($userId);
        }

        if (self::hits($m, ['progress', 'how am i', 'performance', 'doing', 'mastery', 'overall'])) {
            return self::progressAnswer($userId);
        }

        if (self::hits($m, ['score', 'marks', 'result', 'last quiz', 'accuracy'])) {
            return self::scoreAnswer($userId);
        }

        if (self::hits($m, ['resource', 'material', 'notes', 'video', 'pdf', 'reference'])) {
            return self::resourceAnswer($userId, $msg);
        }

        if (self::hits($m, ['point', 'badge', 'level', 'streak', 'rank', 'leaderboard'])) {
            return self::gamificationAnswer($userId);
        }

        if (self::hits($m, ['remind', 'reminder', 'revision', 'revise'])) {
            return self::reminderAnswer($userId);
        }

        if (self::hits($m, ['help', 'what can you', 'commands', 'options'])) {
            return self::helpAnswer();
        }

        // Fall through: try to match a topic name mentioned in the message.
        $topic = self::matchTopic($msg);
        if ($topic) return self::topicAnswer($userId, $topic);

        return "I did not understand that one. Here are some things you can ask me:\n\n"
             . "Which topics need work?\n"
             . "What should I study next?\n"
             . "How is my progress?\n"
             . "Show me resources for Normalization\n"
             . "Show syllabus notes for Pointers";
    }

    /**
     * Whole-word match, tolerating common inflections.
     *
     * Plain substring matching mis-fired badly: the needle "point" matched
     * "pointers", so "explain pointers" was answered with the student's badge
     * count. Anchoring only the start of the needle had the same bug. The
     * trailing group accepts regular plural/tense endings so "resource" still
     * matches "resources" without "point" reaching "pointers".
     */
    private static function hits(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            $n = trim($n);
            if ($n === '') continue;
            $pattern = '/\b' . preg_quote($n, '/') . '(?:s|es|d|ed|ing)?\b/u';
            if (preg_match($pattern, $haystack)) return true;
        }
        return false;
    }

    // ------------------------------------------------------------ answers

    private static function weakAnswer(int $userId): string
    {
        $weak = AnalysisEngine::weakTopics($userId);
        if (!$weak) {
            $any = qv('SELECT COUNT(*) FROM topic_performance WHERE user_id=? AND status<>"unassessed"', [$userId], 0);
            return $any
                ? "Good news: none of your topics are weak right now. Keep practising and the ones in the middle will move up to strong."
                : "You have not taken a quiz yet, so there is nothing for me to analyse. Take a topic quiz to get an initial estimate of what needs practice.";
        }
        $n = count($weak);
        $lines = [sprintf('%d of your topics %s weak%s',
            $n, $n === 1 ? 'is' : 'are', $n > 5 ? '. Here are the five weakest:' : ':')];
        $lines[] = '';
        foreach (array_slice($weak, 0, 5) as $w) {
            $lines[] = sprintf('%s (%s)', $w['topic_name'], $w['subject_code']);
            $lines[] = sprintf('   %s%% correct, mastery %s%% — %s',
                number_format((float)$w['accuracy'], 0),
                number_format((float)$w['mastery_score'], 0),
                strtolower(trend_phrase((string)$w['trend'], 'label')));
        }
        $lines[] = '';
        $lines[] = 'Your learning path already covers these, in the order you should study them.';
        return implode("\n", $lines);
    }

    private static function strongAnswer(int $userId): string
    {
        $rows = q('SELECT tp.mastery_score, t.name FROM topic_performance tp
                     JOIN topics t ON t.id=tp.topic_id
                    WHERE tp.user_id=? AND tp.status="strong"
                    ORDER BY tp.mastery_score DESC LIMIT 5', [$userId]);
        if (!$rows) {
            return "You have not reached strong mastery (" . STRONG_THRESHOLD . "% or above) in any topic yet. "
                 . "Your learning path is built to get you there.";
        }
        $lines = ['These are your strongest topics:', ''];
        foreach ($rows as $r) {
            $lines[] = sprintf('%s — mastery %s%%', $r['name'], number_format((float)$r['mastery_score'], 0));
        }
        return implode("\n", $lines);
    }

    private static function pathAnswer(int $userId): string
    {
        require_once __DIR__ . '/PathGenerator.php';
        $path = PathGenerator::activePath($userId);
        if (!$path) {
            return "You do not have a learning path yet. Take any topic quiz and I will build one for you automatically.";
        }

        $next = null;
        foreach ($path['items'] as $i) if ($i['status'] !== 'done') { $next = $i; break; }
        if (!$next) {
            return "You have finished every step in your current path. Take another quiz and I will build your next one.";
        }

        $label = $next['resource_title'] ?? $next['quiz_title'] ?? 'the next step';
        $verb  = $next['quiz_id'] ? 'Take' : 'Study';

        $out = sprintf("%s \"%s\", on the topic %s.", $verb, $label, $next['topic_name']);
        if (!empty($next['reason'])) $out .= "\n\n" . $next['reason'];
        $out .= sprintf("\n\nYou have finished %d of %d steps in this path (%d%%).",
            $path['done_items'], $path['total_items'], $path['progress_pct']);
        return $out;
    }

    private static function progressAnswer(int $userId): string
    {
        $s = AnalysisEngine::summary($userId);
        if ($s['assessed'] === 0) {
            return "I have no results for you yet. Take a topic quiz and I will start tracking your progress.";
        }

        $breakdown = list_phrase(array_filter([
            $s['weak']     ? $s['weak']     . ' needing work' : '',
            $s['moderate'] ? $s['moderate'] . ' getting there' : '',
            $s['strong']   ? $s['strong']   . ' strong' : '',
        ]));

        return sprintf(
            "You have been assessed on %d of %d topics, and your average mastery is %s%%.\n\n"
          . "That breaks down as %s.\n\n"
          . "So far you have completed %d quiz%s, answering %s%% correctly overall, with %s spent answering questions.",
            $s['assessed'], $s['total_topics'], number_format($s['avg_mastery'], 1),
            $breakdown,
            $s['quizzes'], $s['quizzes'] === 1 ? '' : 'zes',
            number_format($s['avg_accuracy'], 1), mmss($s['total_time'])
        );
    }

    private static function scoreAnswer(int $userId): string
    {
        $a = q1('SELECT qa.*, qz.title FROM quiz_attempts qa
                   JOIN quizzes qz ON qz.id=qa.quiz_id
                  WHERE qa.user_id=? AND qa.status="submitted"
                  ORDER BY qa.submitted_at DESC LIMIT 1', [$userId]);
        if (!$a) return "You have not finished a quiz yet, so there is no score to show.";
        return sprintf(
            "Your last quiz was \"%s\", %s.\n\nYou scored %d out of %d marks, which is %s%% correct, and finished in %s.",
            $a['title'], ago($a['submitted_at']),
            (int)$a['score'], (int)$a['total_marks'],
            number_format((float)$a['accuracy'], 0), mmss((int)$a['time_taken_sec'])
        );
    }

    private static function gamificationAnswer(int $userId): string
    {
        $st = Gamification::stats($userId);
        $badges = (int) qv('SELECT COUNT(*) FROM user_badges WHERE user_id=?', [$userId], 0);
        $rank = (int) qv('SELECT COUNT(*)+1 FROM user_points up
                            JOIN users u ON u.id=up.user_id AND u.role="student"
                           WHERE up.points > (SELECT COALESCE(points,0) FROM user_points WHERE user_id=?)',
                         [$userId], 1);
        $out = sprintf("You are on level %d with %d points, which puts you %s in the class.",
            $st['level'], $st['points'], $rank === 1 ? 'first' : 'at number ' . $rank);
        $out .= sprintf("\n\nYou have earned %d badge%s.", $badges, $badges === 1 ? '' : 's');
        $out .= $st['streak_days'] > 0
            ? sprintf(" Your practice streak is %d day%s — keep it going.",
                      $st['streak_days'], $st['streak_days'] === 1 ? '' : 's')
            : " You have no practice streak at the moment. Take a quiz today to start one.";
        return $out;
    }

    private static function resourceAnswer(int $userId, string $msg): string
    {
        $topic = self::matchTopic($msg);
        if (!$topic) {
            $weak = AnalysisEngine::weakTopics($userId);
            if (!$weak) return "Tell me which topic you mean and I will list its material. For example: \"resources for Normalization\".";
            $topic = q1('SELECT * FROM topics WHERE id=?', [(int)$weak[0]['topic_id']]);
        }
        $res = q('SELECT title, type, est_minutes, difficulty FROM resources
                   WHERE topic_id=? ORDER BY FIELD(difficulty,"easy","medium","hard") LIMIT 5', [(int)$topic['id']]);
        if (!$res) return "There is no material for " . $topic['name'] . " in the library yet.";
        $lines = ['Here is the material for ' . $topic['name'] . ', easiest first:', ''];
        foreach ($res as $r) {
            $lines[] = sprintf('%s (%s, %s) — about %d minutes',
                $r['title'], $r['type'], $r['difficulty'], (int)$r['est_minutes']);
        }
        return implode("\n", $lines);
    }

    private static function reminderAnswer(int $userId): string
    {
        $rows = q('SELECT r.message, r.due_date, t.name FROM reminders r
                     JOIN topics t ON t.id=r.topic_id
                    WHERE r.user_id=? AND r.status="pending" ORDER BY r.due_date LIMIT 5', [$userId]);
        if (!$rows) return "You have no revision reminders waiting.";
        $lines = ['You have ' . count($rows) . ' topic' . (count($rows) === 1 ? '' : 's') . ' to revise:', ''];
        foreach ($rows as $r) {
            $lines[] = sprintf('%s — due %s', $r['name'], date('j M', strtotime((string)$r['due_date'])));
        }
        return implode("\n", $lines);
    }

    private static function topicAnswer(int $userId, array $topic): string
    {
        $perf = q1('SELECT * FROM topic_performance WHERE user_id=? AND topic_id=?', [$userId, (int)$topic['id']]);
        $out = $topic['name'] . "\n";
        if (!empty($topic['description'])) $out .= $topic['description'] . "\n";
        else $out .= "No faculty-written explanation is available for this topic yet. The local assistant can show your results and library resources.\n";
        $out .= "\n";

        if ($perf && $perf['status'] !== 'unassessed') {
            $trend = trend_phrase((string)$perf['trend']);
            $out .= sprintf("You answered %s%% correctly over %s, so your mastery is %s%% — %s.",
                number_format((float)$perf['accuracy'], 0),
                attempts_phrase((int)$perf['attempts']),
                number_format((float)$perf['mastery_score'], 0),
                strtolower(status_label((string)$perf['status'])));
            if ($trend !== '') $out .= ' ' . $trend;
            $out .= "\n\n";
        } else {
            $out .= "You have not been assessed on this topic yet.\n\n";
        }

        $res = q('SELECT title, type FROM resources WHERE topic_id=? ORDER BY FIELD(difficulty,"easy","medium","hard") LIMIT 3', [(int)$topic['id']]);
        if ($res) {
            $out .= "Start with:\n";
            foreach ($res as $r) $out .= sprintf("%s (%s)\n", $r['title'], $r['type']);
        }
        return rtrim($out);
    }

    private static function helpAnswer(): string
    {
        return "Here is what you can ask me:\n\n"
             . "Which topics need work?\n"
             . "What should I study next?\n"
             . "How is my progress?\n"
             . "What was my last score?\n"
             . "How many points and badges do I have?\n"
             . "Show me resources for a topic\n"
             . "Show syllabus notes for a topic";
    }

    /** Loose match of a topic name (or a distinctive word from it) in free text. */
    private static function matchTopic(string $msg): ?array
    {
        $m = mb_strtolower($msg);
        $topics = q('SELECT * FROM topics');
        $best = null; $bestLen = 0;

        foreach ($topics as $t) {
            $name = mb_strtolower($t['name']);
            if (str_contains($m, $name) && mb_strlen($name) > $bestLen) {
                $best = $t; $bestLen = mb_strlen($name);
            }
        }
        if ($best) return $best;

        // Fall back to significant single words, e.g. "pointers", "normalization".
        foreach ($topics as $t) {
            foreach (preg_split('/[^a-z0-9+]+/i', mb_strtolower($t['name'])) ?: [] as $word) {
                if (mb_strlen($word) >= 5 && str_contains($m, $word) && mb_strlen($word) > $bestLen) {
                    $best = $t; $bestLen = mb_strlen($word);
                }
            }
        }
        return $best;
    }

    // -------------------------------------------------- external AI model

    /** Optional LLM path. Returns null on any failure so the caller falls back. */
    private static function askModel(int $userId, string $message): ?string
    {
        if (!AI_API_ENABLED || AI_API_KEY === '' || !function_exists('curl_init')) return null;

        $ctx = self::groundingContext($userId);
        $payload = [
            'model'      => AI_API_MODEL,
            'max_tokens' => 600,
            'system'     => "You are the IQORA study assistant for a polytechnic student. "
                          . "Answer using ONLY the student data below plus standard subject knowledge. "
                          . "Be concise and concrete. Student data:\n" . $ctx,
            'messages'   => [['role' => 'user', 'content' => $message]],
        ];

        $ch = curl_init(AI_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'content-type: application/json',
                'x-api-key: ' . AI_API_KEY,
                'anthropic-version: 2023-06-01',
            ],
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $code !== 200) return null;
        $json = json_decode((string)$raw, true);
        $text = $json['content'][0]['text'] ?? null;
        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }

    /** Compact snapshot of the student's analysis, passed to the model. */
    private static function groundingContext(int $userId): string
    {
        $s = AnalysisEngine::summary($userId);
        $lines = [sprintf('Assessed topics: %d | avg mastery %.1f%% | weak %d, moderate %d, strong %d | quizzes %d',
            $s['assessed'], $s['avg_mastery'], $s['weak'], $s['moderate'], $s['strong'], $s['quizzes'])];
        foreach (array_slice(AnalysisEngine::skillGapReport($userId), 0, 15) as $r) {
            $lines[] = sprintf('%s / %s: %s, mastery %.0f%%, accuracy %.0f%%, trend %s',
                $r['subject_code'], $r['topic_name'], $r['status'],
                (float)$r['mastery_score'], (float)$r['accuracy'], $r['trend']);
        }
        return implode("\n", $lines);
    }
}
