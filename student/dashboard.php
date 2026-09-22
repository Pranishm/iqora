<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/PathGenerator.php';
require_once __DIR__ . '/../lib/LearnerProfile.php';
require_once __DIR__ . '/../lib/Gamification.php';
require_once __DIR__ . '/../lib/AI/Narrator.php';
$user = require_login('student');
$uid = (int)$user['id'];
$sum = AnalysisEngine::summary($uid);
$path = PathGenerator::activePath($uid);
$profile = LearnerProfile::classify($uid);
$pts = Gamification::stats($uid);
$report = AnalysisEngine::skillGapReport($uid);
$next = null;
foreach ($path['items'] ?? [] as $item) { if ($item['status'] !== 'done') { $next = $item; break; } }
$recent = q('SELECT qa.*, qz.title, t.name AS topic_name, s.code FROM quiz_attempts qa JOIN quizzes qz ON qz.id=qa.quiz_id LEFT JOIN topics t ON t.id=qz.topic_id JOIN subjects s ON s.id=qz.subject_id WHERE qa.user_id=? AND qa.status="submitted" ORDER BY qa.submitted_at DESC LIMIT 4', [$uid]);
$subjects = q('SELECT s.id,s.code,s.name,COUNT(t.id) AS topic_count,COUNT(tp.id) AS assessed,AVG(tp.mastery_score) AS mastery,COALESCE(SUM(tp.status="weak"),0) AS weak FROM subjects s JOIN enrollments en ON en.subject_id=s.id AND en.user_id=? AND en.role_in="student" LEFT JOIN topics t ON t.subject_id=s.id LEFT JOIN topic_performance tp ON tp.topic_id=t.id AND tp.user_id=? AND tp.status<>"unassessed" GROUP BY s.id,s.code,s.name ORDER BY s.code', [$uid,$uid]);
$week = q('SELECT DATE(submitted_at) AS day, AVG(accuracy) AS accuracy, COUNT(*) AS attempts FROM quiz_attempts WHERE user_id=? AND status="submitted" AND submitted_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) GROUP BY DATE(submitted_at)', [$uid]);
$byDay = array_column($week, null, 'day');
$due = (int)qv('SELECT COUNT(*) FROM reminders WHERE user_id=? AND status="pending" AND due_date<=CURDATE()', [$uid], 0);
$coverage = $sum['total_topics'] ? min(100, round(100 * $sum['assessed'] / $sum['total_topics'])) : 0;
$hello = (int)date('G') < 12 ? 'Good morning' : ((int)date('G') < 17 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim($user['name']))[0];
$nextUrl = $next ? 'student/learning_path.php' : 'student/quizzes.php';
$nextTitle = $next ? ($next['resource_title'] ?: ($next['quiz_title'] ?: $next['topic_name'])) : ($sum['assessed'] ? 'Keep your curiosity going.' : 'Let’s find your starting point.');
layout_head('Dashboard', '', $user);
?>
<section class="page-intro">
  <div><div class="eyebrow">YOUR LEARNING, A LITTLE CLEARER</div><h1><?= e($hello) ?>, <?= e($firstName) ?><span class="greeting-dot">.</span></h1><p>Small steps today. Stronger understanding tomorrow.</p></div>
  <a class="btn btn--ghost" href="<?= e(base_url('student/progress.php')) ?>"><?= icon('progress',16) ?>My progress<?= icon('chevron',13) ?></a>
</section>
<p class="ai-note" data-ai-narrate="<?= e(base_url('api/narrate.php')) ?>" hidden></p>
<div class="dashboard-top">
  <section class="focus-card">
    <div class="focus-copy"><div class="focus-kicker"><span class="live-dot"></span><?= $next ? 'YOUR PERSONALIZED NEXT STEP' : 'A LEARNING PATH THAT STARTS WITH YOU' ?></div>
      <h2><?= e($nextTitle) ?></h2>
      <p><?= $next ? e('Build confidence in ' . $next['topic_name'] . ' with a focused step chosen from your results.') : ($sum['assessed'] ? 'Explore an unassessed topic, strengthen what you know, and discover what to learn next.' : 'A short topic quiz helps us understand what you know and where a little practice will help.') ?></p>
      <a class="btn focus-button" href="<?= e(base_url($nextUrl)) ?>"><?= $next ? 'Continue learning' : 'Take a diagnostic quiz' ?><?= icon('arrow',17) ?></a>
      <span class="focus-note"><?= icon('refresh',13) ?>Your plan adapts after every quiz</span>
    </div>
    <div class="focus-art" aria-hidden="true"><div class="orbit orbit--one"></div><div class="orbit orbit--two"></div><div class="orbit-core"><?= icon('layers',46) ?></div><span class="orbit-node node-book"><?= icon('book',22) ?></span><span class="orbit-node node-check"><?= icon('check',20) ?></span><span class="orbit-node node-spark"><?= icon('zap',19) ?></span><span class="orbit-label">Made for your mind.</span></div>
  </section>
  <section class="coverage-card"><div class="section-caption">YOUR LEARNING MAP<?= icon('target',17) ?></div><div class="coverage-ring" style="--coverage:<?= $coverage ?>"><div><strong><?= (int)$sum['assessed'] ?><small>/<?= (int)$sum['total_topics'] ?></small></strong><span>topics explored</span></div></div><p><?= $sum['assessed'] ? 'Every assessment makes your path more personal.' : 'Your first quiz is the first piece of the picture.' ?></p><a href="<?= e(base_url('student/analysis.php')) ?>">Explore your insights <?= icon('arrow',14) ?></a></section>
</div>
<section class="metric-grid" aria-label="Learning statistics">
  <article class="metric-card"><span class="metric-icon mint"><?= icon('target',19) ?></span><span class="metric-label">Average mastery</span><div class="metric-value"><?= $sum['assessed'] ? number_format($sum['avg_mastery'],0) . '<small>%</small>' : '—' ?></div><span class="metric-note"><?= $sum['assessed'] ? 'Across your assessed topics' : 'Take a quiz to get started' ?></span></article>
  <article class="metric-card"><span class="metric-icon peach"><?= icon('book',19) ?></span><span class="metric-label">Topics to strengthen</span><div class="metric-value"><?= $sum['assessed'] ? (int)$sum['weak'] : '—' ?></div><span class="metric-note"><?= $sum['assessed'] ? (int)$sum['moderate'] . ' developing · ' . (int)$sum['strong'] . ' strong' : 'We’ll discover these together' ?></span></article>
  <article class="metric-card"><span class="metric-icon lavender"><?= icon('quiz',19) ?></span><span class="metric-label">Quizzes completed</span><div class="metric-value"><?= (int)$sum['quizzes'] ?></div><span class="metric-note"><?= $sum['quizzes'] ? number_format($sum['avg_accuracy'],0) . '% average accuracy' : 'Your next step starts here' ?></span></article>
  <article class="metric-card"><span class="metric-icon butter"><?= icon('flame',19) ?></span><span class="metric-label">Learning streak</span><div class="metric-value"><?= (int)$pts['streak_days'] ?><small>days</small></div><span class="metric-note">Level <?= (int)$pts['level'] ?> · <?= (int)$pts['points'] ?> points earned</span></article>
</section>
<section class="subject-section"><div class="section-heading"><div><h2>Your subjects</h2><p>A clear next step in every subject.</p></div><a class="text-link" href="<?= e(base_url('student/quizzes.php')) ?>">View all quizzes <?= icon('arrow',15) ?></a></div>
<div class="subject-grid">
<?php foreach ($subjects as $index => $s): $tone=['mint','lavender','peach','butter'][$index%4]; ?>
<a class="subject-card" href="<?= e(base_url('student/quizzes.php?subject='.(int)$s['id'])) ?>">
  <div class="subject-top"><span class="subject-symbol <?= $tone ?>"><?= icon(['layers','quiz','path','book'][$index%4],23) ?></span><span class="subject-code"><?= e($s['code']) ?></span><?= icon('chevron',17) ?></div>
  <h3><?= e($s['name']) ?></h3><p><?= (int)$s['topic_count'] ?> topics <span>·</span> <?= (int)$s['assessed'] ?> assessed</p>
  <div class="subject-score"><span><?= $s['mastery'] === null ? 'Ready to explore' : 'Topic mastery' ?></span><b><?= $s['mastery'] === null ? '—' : number_format((float)$s['mastery'],0).'%' ?></b></div>
  <div class="meter"><span style="width:<?= $s['mastery'] === null ? 0 : (float)$s['mastery'] ?>%"></span></div>
  <div class="subject-footer"><?php if ((int)$s['weak']): ?><span class="status-dot peach-dot"></span><?= (int)$s['weak'] ?> <?= (int)$s['weak'] === 1 ? 'topic needs' : 'topics need' ?> a little attention<?php elseif ((int)$s['assessed']): ?><span class="status-dot mint-dot"></span>Keep building your understanding<?php else: ?><span class="status-dot"></span>Start with a short diagnostic<?php endif; ?></div>
</a>
<?php endforeach; ?>
<?php if (!$subjects): ?><div class="card empty"><h3>Your classroom is getting ready</h3><p>Your college administrator can add subjects for your year.</p></div><?php endif; ?>
</div></section>
<div class="dashboard-lower">
<section class="panel activity-panel"><div class="section-heading"><div><h2>A week of progress</h2><p>Your daily average quiz accuracy.</p></div><span class="date-tag">Last 7 days</span></div>
  <div class="activity-chart" role="img" aria-label="Quiz accuracy during the last seven days; days without attempts are marked with a dash.">
  <?php for($i=6;$i>=0;$i--): $day=date('Y-m-d',strtotime('-'.$i.' days')); $d=$byDay[$day] ?? null; ?>
  <div class="chart-day"><div class="chart-track"><div class="chart-bar <?= $i===0 ? 'today' : '' ?>" style="height:<?= $d ? max(3,(float)$d['accuracy']) : 0 ?>%" title="<?= e($day) ?>: <?= $d ? number_format((float)$d['accuracy'],0).'% from '.(int)$d['attempts'].' quiz attempts' : 'No quiz attempts' ?>"><span><?= $d ? number_format((float)$d['accuracy'],0).'%' : '' ?></span></div><?php if(!$d): ?><span class="chart-no-data">—</span><?php endif; ?></div><span class="chart-day-label"><?= e(date('D',strtotime($day))) ?></span></div>
  <?php endfor; ?>
  </div><div class="chart-footer"><span><i></i>Quiz accuracy</span><a href="<?= e(base_url('student/progress.php')) ?>">See your full journey <?= icon('arrow',14) ?></a></div>
</section>
<section class="panel insight-panel"><div class="section-heading"><h2>A little learning insight</h2><?= icon('zap',20) ?></div><span class="insight-pill"><?= $sum['assessed'] ? 'BASED ON YOUR RESULTS' : 'GETTING TO KNOW YOU' ?></span>
<h3><?= $sum['assessed'] ? e($profile['label']) : 'Your potential starts here.' ?></h3><p><?= $sum['assessed'] ? e($profile['summary']) : 'There’s no one-size-fits-all way to learn. Your first quiz helps us shape a plan around you.' ?></p>
<?php $judged = null; foreach ($report as $rw) { if (!empty($rw['ai_justification'])) { $judged = $rw; break; } } ?>
<?php if ($judged): ?>
  <div class="ai-note" style="margin:var(--s3) 0">
    <span class="verdict is-<?= e(strtolower((string)$judged['ai_verdict'])) ?>"><?= e($judged['ai_verdict']) ?></span>
    <b style="margin-left:6px"><?= e($judged['topic_name']) ?></b>
    <p style="margin:6px 0 0"><?= e($judged['ai_justification']) ?></p>
    <?php if (!empty($judged['ai_next_step'])): ?>
      <p style="margin:6px 0 0" class="small"><b>Next:</b> <?= e($judged['ai_next_step']) ?></p>
    <?php endif; ?>
    <span class="ai-meta"><span class="dot"></span>judged <?= e(ago($judged['ai_scored_at'])) ?></span>
  </div>
<?php endif; ?>
<?php if ($sum['assessed']): ?><div class="insight-evidence"><span>Accuracy<strong><?= number_format($profile['signals']['accuracy'],0) ?>%</strong></span><span>Pace index<strong><?= number_format($profile['signals']['pace'],0) ?>%</strong></span></div><p class="tiny muted">A pattern in your current results, not a fixed label. It changes as you learn.</p><?php endif; ?>
<a class="text-link" href="<?= e(base_url('student/analysis.php')) ?>">Understand your learning <?= icon('arrow',15) ?></a>
</section>
</div>
<div class="dashboard-bottom">
<section class="panel"><div class="section-heading"><h2>Recently completed</h2><a class="text-link" href="<?= e(base_url('student/results.php')) ?>">All results <?= icon('arrow',15) ?></a></div>
<?php if (!$recent): ?><div class="dashboard-empty"><?= icon('quiz',28) ?><h3>Your progress story starts next.</h3><p>Completed quizzes and feedback will appear here.</p><a href="<?= e(base_url('student/quizzes.php')) ?>">Find your first quiz <?= icon('arrow',14) ?></a></div><?php endif; ?>
<?php foreach($recent as $a): ?><a class="recent-quiz" href="<?= e(base_url('student/result_detail.php?id='.(int)$a['id'])) ?>"><span class="recent-icon"><?= icon('check',18) ?></span><span class="grow"><b><?= e($a['topic_name'] ?: $a['title']) ?></b><small><?= e($a['code']) ?> · <?= e(ago($a['submitted_at'])) ?></small></span><span class="result-score"><?= number_format((float)$a['accuracy'],0) ?><small>%</small></span><?= icon('chevron',16) ?></a><?php endforeach; ?>
</section>
<a class="reminder-card" href="<?= e(base_url('student/reminders.php')) ?>"><span class="metric-icon butter"><?= icon('clock',21) ?></span><h3>Make it a habit.</h3><p><?= $due ? $due.' revision '.($due===1?'reminder is':'reminders are').' ready. A quick revisit helps your learning stick.' : 'A little revision goes a long way. We’ll schedule reminders around the topics you practise.' ?></p><strong><?= $due ? 'View revision reminders' : 'Your study reminders' ?> <?= icon('arrow',16) ?></strong></a>
</div>
<footer class="dashboard-footer"><span><?= icon('layers',15) ?> Made for curious minds.</span><span>PSG Polytechnic College · HexMind</span></footer>
<?php layout_foot(); ?>
