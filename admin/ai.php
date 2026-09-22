<?php
/**
 * The AI control room.
 *
 * Everything the platform decided, what it cost, what it got wrong, and every
 * lever a human can pull. The point of this page is that no outcome in HexMind
 * should be unexplainable: pick any task and you can see how often it works,
 * what it spent, and what it said when it failed.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AI/AIService.php';
require_once __DIR__ . '/../lib/AI/AIJobs.php';
require_once __DIR__ . '/../lib/AI/AISettings.php';
require_once __DIR__ . '/../lib/AI/AdminCommand.php';
require_once __DIR__ . '/../lib/AI/Worker.php';

$user = require_login('admin');
$uid  = (int)$user['id'];

$proposal = $_SESSION['ai_proposal'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // ---- plain-language instruction -------------------------------------
    if (isset($_POST['instruct'])) {
        $text = trim((string)$_POST['instruction']);
        if ($text === '') {
            flash('Type what you want changed.', 'warning');
        } else {
            $r = AdminCommand::propose($text, $uid);
            if (!$r['data']['operations']) {
                flash($r['data']['warning'] ?: 'That instruction produced no operation this platform allows.', 'warning');
                unset($_SESSION['ai_proposal']);
            } else {
                $_SESSION['ai_proposal'] = ['instruction' => $text, 'data' => $r['data'], 'meta' => $r['meta']];
            }
        }
        redirect('admin/ai.php');
    }

    if (isset($_POST['apply_proposal']) && $proposal) {
        $log = AdminCommand::apply($proposal['data']['operations'], $uid);
        unset($_SESSION['ai_proposal']);
        flash(implode(' · ', $log), 'success');
        redirect('admin/ai.php');
    }

    if (isset($_POST['discard_proposal'])) {
        unset($_SESSION['ai_proposal']);
        flash('Proposal discarded. Nothing was written.', 'info');
        redirect('admin/ai.php');
    }

    // ---- threshold override (a human always outranks the tuning pass) ----
    if (isset($_POST['set_thresholds'])) {
        $weak   = max(10, min(70, (int)$_POST['weak_threshold']));
        $strong = max($weak + 5, min(95, (int)$_POST['strong_threshold']));
        AISettings::set('weak_threshold', (string)$weak, 'admin', 'Set by ' . $user['name']);
        AISettings::set('strong_threshold', (string)$strong, 'admin', 'Set by ' . $user['name']);
        flash("Thresholds set to $weak / $strong. The tuning pass will not override these.", 'success');
        redirect('admin/ai.php');
    }

    // ---- quarantine review ----------------------------------------------
    if (isset($_POST['approve_question'])) {
        qx('UPDATE questions SET is_approved=1, approved_by=? WHERE id=?', [$uid, (int)$_POST['approve_question']]);
        flash('Question approved and released to students.', 'success');
        redirect('admin/ai.php');
    }
    if (isset($_POST['delete_question'])) {
        qx('DELETE FROM questions WHERE id=? AND is_approved=0', [(int)$_POST['delete_question']]);
        flash('Question deleted. The rejection is kept in the call log as signal for prompt review.', 'info');
        redirect('admin/ai.php');
    }

    // ---- run queued work now --------------------------------------------
    if (isset($_POST['run_jobs'])) {
        [$done, $failed] = Worker::drain(3);
        flash("Ran $done job(s), $failed failed.", $failed ? 'warning' : 'success');
        redirect('admin/ai.php');
    }

    // ---- prompt self-review ---------------------------------------------
    if (isset($_POST['review_prompt'])) {
        $task = (string)$_POST['review_prompt'];
        $spec = Prompts::get($task);
        if ($spec) {
            $fails = q('SELECT error, COUNT(*) n FROM ai_calls
                         WHERE task=? AND status IN ("invalid","fallback") AND error IS NOT NULL
                         GROUP BY error ORDER BY n DESC LIMIT 8', [$task]);
            $total  = (int)qv('SELECT COUNT(*) FROM ai_calls WHERE task=?', [$task], 0);
            $bad    = (int)qv('SELECT COUNT(*) FROM ai_calls WHERE task=? AND status IN ("invalid","fallback")', [$task], 0);
            $system = is_callable($spec['system']) ? '(assembled per call)' : (string)$spec['system'];

            $r = AIService::run('prompt.review', [
                'task' => $task, 'version' => $spec['version'],
                'reject_rate' => $total ? round(100 * $bad / $total) : 0,
                'system' => $system,
                'failures' => implode("\n", array_map(
                    static fn($f) => sprintf('%dx: %s', (int)$f['n'], (string)$f['error']), $fails)) ?: 'none recorded',
            ], ['user_id' => $uid, 'context' => 'prompt.review']);

            $_SESSION['prompt_review'] = ['task' => $task, 'data' => $r['data'], 'meta' => $r['meta']];
        }
        redirect('admin/ai.php');
    }
}

$review = $_SESSION['prompt_review'] ?? null;
unset($_SESSION['prompt_review']);

// ---- figures ------------------------------------------------------------
$today = q1('SELECT COUNT(*) calls,
                    SUM(status IN ("ok","ok_retry")) ok,
                    SUM(status="cache_hit") cached,
                    SUM(status="fallback") fallback,
                    ROUND(SUM(cost_usd),4) spend
               FROM ai_calls WHERE created_at >= CURDATE()') ?? [];

$byTask = q('SELECT task, prompt_version, model, COUNT(*) calls,
                    ROUND(100*SUM(status IN ("ok","ok_retry","cache_hit"))/COUNT(*)) ok_pct,
                    SUM(status="fallback") fallbacks,
                    ROUND(AVG(NULLIF(latency_ms,0))) avg_ms,
                    ROUND(SUM(cost_usd),4) spend,
                    ROUND(AVG(confidence),2) avg_conf
               FROM ai_calls WHERE created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
              GROUP BY task ORDER BY calls DESC');

$recent = q('SELECT * FROM ai_calls ORDER BY id DESC LIMIT 25');
$jobs   = AIJobs::stats();
$due    = q('SELECT job_type, COUNT(*) n FROM ai_jobs WHERE status="queued" GROUP BY job_type ORDER BY n DESC');
$held   = q('SELECT qn.*, t.name AS topic FROM questions qn JOIN topics t ON t.id=qn.topic_id
              WHERE qn.is_approved=0 AND qn.source="ai" ORDER BY qn.id DESC LIMIT 6');
$settings = AISettings::all();
$reports  = q('SELECT * FROM ai_reports ORDER BY id DESC LIMIT 5');

layout_head('AI Control Room', 'Every decision the platform made, what it cost, and every lever you can pull.', $user);
?>

<div class="grid c4">
  <div class="stat"><div class="stat__label">Calls today</div>
    <div class="stat__value"><?= (int)($today['calls'] ?? 0) ?></div>
    <div class="stat__meta"><?= (int)($today['cached'] ?? 0) ?> served from cache</div></div>
  <div class="stat"><div class="stat__label">Fell back to a default</div>
    <div class="stat__value"><?= (int)($today['fallback'] ?? 0) ?></div>
    <div class="stat__meta">out of <?= (int)($today['calls'] ?? 0) ?> attempts</div></div>
  <div class="stat"><div class="stat__label">Spend today</div>
    <div class="stat__value">$<?= number_format((float)($today['spend'] ?? 0), 4) ?></div>
    <div class="stat__meta">budget $<?= number_format(AI_DAILY_BUDGET, 2) ?></div></div>
  <div class="stat"><div class="stat__label">Queue</div>
    <div class="stat__value"><?= (int)$jobs['queued'] ?></div>
    <div class="stat__meta"><?= (int)$jobs['done'] ?> done · <?= (int)$jobs['failed'] ?> failed</div></div>
</div>

<div class="card">
  <div class="card__head"><h2>Models in use</h2></div>
  <div class="card__pad">
    <table class="table">
      <tr><td><b>Reasoning</b><div class="tiny muted">Question writing, learning paths, reports</div></td>
          <td class="mono"><?= e(AI_MODEL) ?></td></tr>
      <tr><td><b>Fast</b><div class="tiny muted">Scoring, classification, interface copy</div></td>
          <td class="mono"><?= e(AI_MODEL_FAST) ?></td></tr>
      <tr><td><b>Judge</b><div class="tiny muted">Independent verification of generated questions</div></td>
          <td class="mono"><?= e(AI_MODEL_JUDGE) ?>
            <?php if (ai_judge_is_independent()): ?>
              <span class="verdict is-strong">independent of the writer</span>
            <?php else: ?>
              <span class="verdict is-weak">same family as the writer — verification is not independent</span>
            <?php endif; ?>
          </td></tr>
      <tr><td><b>Status</b></td>
          <td><?= AI_ENABLED ? '<span class="verdict is-strong">live</span>'
                             : '<span class="verdict is-weak">disabled — every task is serving its stored default</span>' ?></td></tr>
    </table>
  </div>
</div>

<div class="card">
  <div class="card__head"><h2>Tell the platform what to do</h2>
    <span class="right muted">Plain English. Nothing is written until you approve it.</span></div>
  <div class="card__pad">
    <form method="post">
      <?= csrf_field() ?>
      <textarea name="instruction" class="textarea" rows="2" style="width:100%"
        placeholder="Add a subject IT501 Computer Networks for semester 5, with topics for the OSI layers, and write 8 questions for each"><?= e($proposal['instruction'] ?? '') ?></textarea>
      <div style="margin-top:var(--s3)">
        <button class="btn btn--primary" name="instruct" value="1"><?= icon('zap', 15) ?> Work out what that means</button>
      </div>
    </form>

    <?php if ($proposal): ?>
      <div class="ai-note" style="margin-top:var(--s5)">
        <b>Understood as:</b> <?= e($proposal['data']['understood']) ?>
        <?php if (!empty($proposal['data']['warning'])): ?>
          <p class="small" style="margin:6px 0 0"><b>Warning:</b> <?= e($proposal['data']['warning']) ?></p>
        <?php endif; ?>
        <ol style="margin:var(--s3) 0 0">
          <?php foreach ($proposal['data']['operations'] as $op): ?>
            <li><code><?= e($op['op']) ?></code>
              <?= e(implode(', ', array_filter(array_map(
                    static fn($k, $v) => ($v === '' || $v === 0) ? '' : "$k=$v",
                    array_keys($op['data']), array_values($op['data']))))) ?>
              <?php if (!empty($op['why'])): ?><div class="tiny muted"><?= e($op['why']) ?></div><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
        <span class="ai-meta"><span class="dot"></span><?= e($proposal['meta']['model']) ?> ·
          prompt <?= e($proposal['meta']['prompt_version']) ?> ·
          confidence <?= number_format((float)($proposal['data']['confidence'] ?? 0), 2) ?></span>
        <form method="post" style="margin-top:var(--s4); display:flex; gap:var(--s3)">
          <?= csrf_field() ?>
          <button class="btn btn--primary" name="apply_proposal" value="1">Approve and run</button>
          <button class="btn btn--ghost" name="discard_proposal" value="1">Discard</button>
        </form>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid c2">
  <div class="card">
    <div class="card__head"><h2>Thresholds</h2><span class="right muted">Tuned from cohort data; yours wins</span></div>
    <div class="card__pad">
      <form method="post" class="grid tight">
        <?= csrf_field() ?>
        <label>Weak below
          <input class="input" type="number" name="weak_threshold" min="10" max="70"
                 value="<?= (int)AISettings::weakThreshold() ?>"></label>
        <label>Strong at or above
          <input class="input" type="number" name="strong_threshold" min="20" max="95"
                 value="<?= (int)AISettings::strongThreshold() ?>"></label>
        <div><button class="btn btn--primary" name="set_thresholds" value="1">Override</button></div>
      </form>
      <table class="table" style="margin-top:var(--s4)">
        <thead><tr><th>Setting</th><th>Value</th><th>Set by</th><th>Why</th></tr></thead>
        <tbody>
        <?php foreach ($settings as $s): ?>
          <tr><td class="mono"><?= e($s['setting_key']) ?></td>
              <td class="num"><?= e($s['setting_value']) ?></td>
              <td><?= e($s['source']) ?></td>
              <td class="tiny muted"><?= e($s['reason']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card__head"><h2>Background work</h2>
      <form method="post" class="right"><?= csrf_field() ?>
        <button class="btn btn--ghost" name="run_jobs" value="1"><?= icon('refresh', 14) ?> Run 3 now</button>
      </form></div>
    <div class="card__pad">
      <?php if (!$due): ?>
        <p class="muted">Nothing waiting. The platform is up to date.</p>
      <?php else: ?>
        <table class="table">
          <thead><tr><th>Job</th><th class="num">Waiting</th></tr></thead>
          <tbody>
          <?php foreach ($due as $d): ?>
            <tr><td class="mono"><?= e($d['job_type']) ?></td><td class="num"><?= (int)$d['n'] ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
      <p class="tiny muted" style="margin-top:var(--s3)">
        On a server: <code>* * * * * php cron/run_jobs.php</code> and
        <code>0 * * * * php cron/schedule.php</code>.
      </p>
    </div>
  </div>
</div>

<div class="card">
  <div class="card__head"><h2>Per task, last 7 days</h2>
    <span class="right muted">Pick a task to have the platform critique its own prompt</span></div>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Task</th><th>Prompt</th><th>Model</th><th class="num">Calls</th>
                 <th class="num">OK</th><th class="num">Fell back</th><th class="num">Median</th>
                 <th class="num">Spend</th><th class="num">Confidence</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($byTask as $t): ?>
        <tr>
          <td class="mono"><?= e($t['task']) ?></td>
          <td class="mono tiny"><?= e($t['prompt_version']) ?></td>
          <td class="tiny muted"><?= e($t['model']) ?></td>
          <td class="num"><?= (int)$t['calls'] ?></td>
          <td class="num"><?= (int)$t['ok_pct'] ?>%</td>
          <td class="num"><?= (int)$t['fallbacks'] ?></td>
          <td class="num"><?= (int)$t['avg_ms'] ?>ms</td>
          <td class="num">$<?= e($t['spend']) ?></td>
          <td class="num"><?= $t['avg_conf'] === null ? '—' : e($t['avg_conf']) ?></td>
          <td><?php if ((int)$t['fallbacks'] > 0): ?>
            <form method="post"><?= csrf_field() ?>
              <button class="btn btn--ghost small" name="review_prompt" value="<?= e($t['task']) ?>">Review prompt</button>
            </form>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$byTask): ?><tr><td colspan="10" class="muted">No calls yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($review): ?>
<div class="card">
  <div class="card__head"><h2>Prompt review: <code><?= e($review['task']) ?></code></h2>
    <span class="right muted">A suggestion. Nothing is applied automatically.</span></div>
  <div class="card__pad">
    <p><b>Diagnosis.</b> <?= e($review['data']['diagnosis']) ?></p>
    <?php if (!empty($review['data']['expected_improvement'])): ?>
      <p><b>Expected improvement.</b> <?= e($review['data']['expected_improvement']) ?></p>
    <?php endif; ?>
    <?php if (!empty($review['data']['proposed_system'])): ?>
      <p><b>Proposed system prompt</b> — to apply this, edit
        <code>lib/AI/Prompts.php</code> and bump the version:</p>
      <pre class="mono small" style="white-space:pre-wrap; background:rgba(16,21,50,.04); padding:var(--s4); border-radius:var(--r)"><?= e($review['data']['proposed_system']) ?></pre>
    <?php endif; ?>
    <span class="ai-meta"><span class="dot"></span><?= e($review['meta']['model']) ?> ·
      confidence <?= number_format((float)($review['data']['confidence'] ?? 0), 2) ?></span>
  </div>
</div>
<?php endif; ?>

<?php if ($held): ?>
<div class="card">
  <div class="card__head"><h2>Held for review</h2>
    <span class="right muted">The writer and the judge disagreed. Students never see these.</span></div>
  <div class="card__pad">
    <?php foreach ($held as $h): ?>
      <div style="padding:var(--s4) 0; border-bottom:1px solid var(--line-100)">
        <div class="tiny muted"><?= e($h['topic']) ?> · question #<?= (int)$h['id'] ?> · <?= e((string)$h['model']) ?></div>
        <p style="margin:6px 0"><b><?= e($h['question_text']) ?></b></p>
        <div class="small">
          A) <?= e($h['option_a']) ?> · B) <?= e($h['option_b']) ?> ·
          C) <?= e($h['option_c']) ?> · D) <?= e($h['option_d']) ?>
        </div>
        <p class="small muted" style="margin:6px 0"><b>Claimed answer <?= e($h['correct_option']) ?>.</b>
          <?= e($h['explanation']) ?></p>
        <form method="post" style="display:flex; gap:var(--s2)">
          <?= csrf_field() ?>
          <button class="btn btn--ghost small" name="approve_question" value="<?= (int)$h['id'] ?>">Approve</button>
          <button class="btn btn--ghost small" name="delete_question" value="<?= (int)$h['id'] ?>">Delete</button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<div class="grid c2">
  <div class="card">
    <div class="card__head"><h2>What the platform wrote about itself</h2></div>
    <div class="card__pad">
      <?php if (!$reports): ?><p class="muted">No reports yet.</p><?php endif; ?>
      <?php foreach ($reports as $r): ?>
        <div style="padding:var(--s3) 0; border-bottom:1px solid var(--line-100)">
          <b><?= e((string)$r['headline']) ?></b>
          <div class="tiny muted"><?= e($r['period']) ?> · <?= e(ago($r['created_at'])) ?></div>
          <p class="small" style="margin:6px 0 0"><?= nl2br(e(mb_substr((string)$r['body'], 0, 420))) ?></p>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card card--flush">
    <div class="card__head"><h2>Recent calls</h2></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Task</th><th>Status</th><th class="num">ms</th><th>Note</th><th>When</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $c):
          $cls = match ($c['status']) {
              'ok', 'ok_retry', 'cache_hit' => 'is-strong',
              'invalid'                     => 'is-moderate',
              default                       => 'is-weak',
          }; ?>
          <tr>
            <td class="mono tiny"><?= e($c['task']) ?></td>
            <td><span class="verdict <?= $cls ?>"><?= e($c['status']) ?></span></td>
            <td class="num"><?= (int)$c['latency_ms'] ?></td>
            <td class="tiny muted"><?= e(mb_substr((string)$c['error'], 0, 70)) ?></td>
            <td class="tiny muted"><?= e(ago($c['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php layout_foot(); ?>
