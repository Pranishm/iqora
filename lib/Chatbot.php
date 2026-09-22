<?php
/**
 * The study assistant.
 *
 * The tutor is the one place where the student talks to the model directly, so
 * it is the one place where what the model knows about them matters most: its
 * system prompt carries their mastery scores, their open misconceptions and
 * their current path, assembled fresh on every turn. That is what separates
 * "study harder" from "you are still treating current and voltage as the same
 * quantity - here is why they are not".
 *
 * Replies stream, because a student watching a blank box for eight seconds
 * assumes it is broken.
 */
declare(strict_types=1);
require_once __DIR__ . '/AnalysisEngine.php';
require_once __DIR__ . '/AI/AIService.php';
require_once __DIR__ . '/../includes/functions.php';

final class Chatbot
{
    /** Blocking ask, used by the no-JavaScript form post and the JSON endpoint. */
    public static function ask(int $userId, string $message): string
    {
        $message = trim($message);
        if ($message === '') {
            return 'Ask me anything about your topics, your progress, or what to study next.';
        }

        qx('INSERT INTO chat_messages (user_id, sender, message) VALUES (?,"user",?)', [$userId, $message]);

        $r = AIService::run('tutor.chat', self::vars($userId, $message),
                            ['user_id' => $userId, 'context' => 'tutor']);
        $reply = trim((string)($r['data']['text'] ?? ''));
        if ($reply === '') $reply = self::unavailable($userId);

        qx('INSERT INTO chat_messages (user_id, sender, message, model) VALUES (?,"bot",?,?)',
           [$userId, $reply, $r['meta']['model']]);
        return $reply;
    }

    /**
     * Streaming ask. $onDelta receives each chunk as it arrives; the complete
     * reply is stored once the stream ends.
     */
    public static function stream(int $userId, string $message, callable $onDelta): string
    {
        $message = trim($message);
        if ($message === '') return '';

        qx('INSERT INTO chat_messages (user_id, sender, message) VALUES (?,"user",?)', [$userId, $message]);

        $r = AIService::stream('tutor.chat', self::vars($userId, $message), $onDelta,
                               ['user_id' => $userId]);
        $reply = trim((string)($r['data']['text'] ?? ''));
        if ($reply === '') $reply = self::unavailable($userId);

        qx('INSERT INTO chat_messages (user_id, sender, message, model) VALUES (?,"bot",?,?)',
           [$userId, $reply, $r['meta']['model']]);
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

    /* ------------------------------------------------------------------ */

    /** Prompt variables: who is asking, what we know, and the recent turns. */
    private static function vars(int $userId, string $message): array
    {
        $user = q1('SELECT name, year_level FROM users WHERE id=?', [$userId]) ?? ['name' => 'there', 'year_level' => 1];

        return [
            'name'    => (string)$user['name'],
            'year'    => (int)$user['year_level'],
            'message' => $message,
            'profile' => self::profile($userId),
            'history' => self::turns($userId),
        ];
    }

    /**
     * What the tutor knows. Facts only, straight from the tables - never an
     * opinion, so the model cannot cite one back as if the platform said it.
     */
    public static function profile(int $userId): string
    {
        $lines = [];

        $topics = q('SELECT t.name AS topic, s.name AS subject, tp.mastery_score, tp.status,
                            tp.trend, tp.ai_justification, tp.ai_next_step
                       FROM topic_performance tp
                       JOIN topics t   ON t.id = tp.topic_id
                       JOIN subjects s ON s.id = t.subject_id
                      WHERE tp.user_id=? AND tp.questions_seen > 0
                      ORDER BY tp.mastery_score ASC LIMIT 12', [$userId]);
        if ($topics) {
            $lines[] = 'Mastery by topic (weakest first):';
            foreach ($topics as $t) {
                $lines[] = sprintf('- %s (%s): %d%%, %s, %s. %s', $t['topic'], $t['subject'],
                    round((float)$t['mastery_score']), $t['status'], $t['trend'],
                    (string)($t['ai_justification'] ?: ''));
            }
        } else {
            $lines[] = 'This student has not completed a quiz yet, so there is no mastery data.';
        }

        $misc = q('SELECT m.label, m.times_seen, t.name AS topic
                     FROM misconceptions m JOIN topics t ON t.id=m.topic_id
                    WHERE m.user_id=? AND m.status="open"
                    ORDER BY m.times_seen DESC LIMIT 6', [$userId]);
        if ($misc) {
            $lines[] = '';
            $lines[] = 'Open misconceptions found in their answers:';
            foreach ($misc as $m) {
                $lines[] = sprintf('- %s: %s (seen %d times)', $m['topic'], $m['label'], (int)$m['times_seen']);
            }
        }

        $path = q('SELECT li.status, li.title, li.reason, li.minutes, t.name AS topic
                     FROM learning_path_items li
                     JOIN learning_paths lp ON lp.id=li.path_id
                     JOIN topics t ON t.id=li.topic_id
                    WHERE lp.user_id=? AND lp.status="active"
                    ORDER BY li.sequence LIMIT 8', [$userId]);
        if ($path) {
            $lines[] = '';
            $lines[] = 'Their current learning path:';
            foreach ($path as $p) {
                $lines[] = sprintf('- [%s] %s (%s, %d min): %s', $p['status'],
                    $p['title'] ?: $p['topic'], $p['topic'], (int)$p['minutes'], (string)$p['reason']);
            }
        }

        return implode("\n", $lines);
    }

    /** Recent turns, oldest first, as chat messages for the model. */
    private static function turns(int $userId, int $limit = 8): array
    {
        $rows = q('SELECT sender, message FROM chat_messages WHERE user_id=?
                    ORDER BY id DESC LIMIT ' . (int)$limit, [$userId]);
        $out = [];
        foreach (array_reverse($rows) as $r) {
            $out[] = ['role' => $r['sender'] === 'user' ? 'user' : 'assistant',
                      'content' => mb_substr((string)$r['message'], 0, 2000)];
        }
        return $out;
    }

    /**
     * What the student sees when the model cannot be reached: their own data,
     * which is still true, and no pretence that this is an answer.
     */
    private static function unavailable(int $userId): string
    {
        $weak = q('SELECT t.name AS topic, tp.mastery_score FROM topic_performance tp
                     JOIN topics t ON t.id=tp.topic_id
                    WHERE tp.user_id=? AND tp.status="weak"
                    ORDER BY tp.mastery_score ASC LIMIT 3', [$userId]);
        $reply = "I could not reach the study assistant just now, so this is straight from your results "
               . "rather than an answer to what you asked.";
        if ($weak) {
            $reply .= "\n\nYour weakest topics are:\n";
            foreach ($weak as $w) {
                $reply .= sprintf("- %s (%d%%)\n", $w['topic'], round((float)$w['mastery_score']));
            }
            $reply .= "\nYour learning path has the steps for these. Ask me again in a moment.";
        }
        return $reply;
    }
}
