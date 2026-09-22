<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/Chatbot.php';

$user = require_login('student');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['clear'])) {
        Chatbot::clear($uid);
        flash('Conversation cleared.', 'success');
    } else {
        $msg = trim((string)($_POST['message'] ?? ''));
        if ($msg !== '') Chatbot::ask($uid, mb_substr($msg, 0, 1000));
    }
    redirect('student/chatbot.php');
}

$history = Chatbot::history($uid);

layout_head('Study Assistant', 'Ask about your results, study plan and syllabus resources.', $user);
?>

<div class="grid sidebar-right">
  <div>
    <div class="chat">
      <div class="chat__log" id="chatLog">
        <?php if (!$history): ?>
          <div class="msg bot">
            <span class="avatar sm gold">Hx</span>
            <div class="msg__bubble">Hi, I am the HexMind study assistant.

I can see your quiz results, so I can tell you which topics need work, what to study next, and how your progress is going.

Pick one of the questions below, or type your own.</div>
          </div>
        <?php endif; ?>

        <?php foreach ($history as $m): ?>
          <div class="msg <?= $m['sender'] === 'bot' ? 'bot' : 'user' ?>">
            <?php if ($m['sender'] === 'bot'): ?>
              <span class="avatar sm gold">Hx</span>
            <?php else: ?>
              <span class="avatar sm"><?= e($user['avatar_seed'] ?: initials($user['name'])) ?></span>
            <?php endif; ?>
            <div class="msg__bubble"><?= e($m['message']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="chat__suggest">
        <button type="button" class="suggest">Which topics are weak?</button>
        <button type="button" class="suggest">What should I study next?</button>
        <button type="button" class="suggest">How is my progress?</button>
        <button type="button" class="suggest">What was my last score?</button>
        <button type="button" class="suggest">How many points do I have?</button>
      </div>

      <form class="chat__form" method="post">
        <?= csrf_field() ?>
        <input class="input" id="chatInput" name="message" autocomplete="off" required
               placeholder="Ask about a topic, your gaps, or what to do next..." autofocus>
        <button class="btn" type="submit"><?= icon('send',15) ?>Send</button>
      </form>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="card__head"><h3>What it can answer</h3></div>
      <ul class="small muted" style="padding-left:1.1rem; margin:0">
        <li>Which of your topics are weak</li>
        <li>What to study next</li>
        <li>How your progress is going</li>
        <li>Your last quiz result</li>
        <li>Your points, level, streak and badges</li>
        <li>What material is available for a topic</li>
        <li><?= AI_API_ENABLED ? 'Subject explanations from the configured external model' : 'Faculty-written syllabus notes, where available' ?></li>
      </ul>
    </div>

    <div class="card">
      <div class="card__head"><h3>How it works</h3></div>
      <p class="small muted">
        The study assistant uses your own quiz results to explain which topics need practice
        and which resources are available.
      </p>
      <p class="small muted mb0">
        <?php if (!AI_API_ENABLED): ?>
          <b>Local study assistant.</b> This mode uses rules and saved course data.
          It can summarize progress and find resources, but cannot generate new explanations.
        <?php else: ?>
          <b>External AI configured: <?= e(AI_API_MODEL) ?>.</b> Your message and a summary of
          your learning results are sent to this model for an answer. Check explanations
          against your course material. If the model is unavailable, the local assistant answers.
        <?php endif; ?>
      </p>
    </div>

    <div class="card">
      <div class="card__head"><h3>Conversation</h3></div>
      <form method="post">
        <?= csrf_field() ?>
        <button class="btn btn--ghost btn--block" name="clear" value="1"
                data-confirm="Delete this conversation history?"><?= icon('trash',15) ?>Clear history</button>
      </form>
    </div>
  </div>
</div>

<?php layout_foot();
