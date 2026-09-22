<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../lib/AnalysisEngine.php';
require_once __DIR__ . '/../lib/LearnerProfile.php';

$user = require_login('student');
$uid  = (int)$user['id'];

$profile     = LearnerProfile::classify($uid);
$signals     = $profile['signals'];
$suggestions = LearnerProfile::suggestions($uid);
$subjects    = LearnerProfile::subjectBreakdown($uid);
$summary     = AnalysisEngine::summary($uid);
$videos      = LearnerProfile::suggestedVideos($uid, 6);

layout_head('AI Analysis', 'What your quiz results say about how you learn, and what to do next.', $user);
?>

<?php if ($signals['topics'] === 0): ?>
  <div class="card">
    <div class="empty">
      <div class="empty__ico"><?= icon('target', 24) ?></div>
      <h3>Nothing to analyse yet</h3>
      <p>Take any topic quiz and HexMind will work out which topics you are weak in,
         what kind of learner you are, and what to study first.</p>
      <a class="btn" href="<?= e(base_url('student/quizzes.php')) ?>"><?= icon('play', 15) ?>Take a quiz</a>
    </div>
  </div>
  <?php layout_foot(); return; ?>
<?php endif; ?>

<!-- ------------------------------------------------ learning type ------ -->
<div class="card" style="border-left:3px solid var(--gold-500)">
  <div class="flex" style="align-items:flex-start; gap:var(--s5)">
    <div class="badge__ico" style="width:56px; height:56px; flex:0 0 56px">
      <?= icon($profile['icon'], 26) ?>
    </div>
    <div class="grow">
      <div class="eyebrow">Your learning type</div>
      <h2 style="margin:var(--s1) 0 var(--s2)"><?= e($profile['label']) ?></h2>
      <p class="mb0"><?= e($profile['summary']) ?></p>
      <p class="small muted" style="margin-top:var(--s2)"><b>What helps:</b> <?= e($profile['teaching']) ?></p>
    </div>
  </div>

  <hr class="sep">

  <div class="grid c4 tight">
    <?php
    $meters = [
      ['Accuracy',    $signals['accuracy'],    'How often you pick the right answer'],
      ['Pace',        $signals['pace'],        'Your speed against the expected time'],
      ['Consistency', $signals['consistency'], 'How steady your scores are between attempts'],
      ['Mastery',     $signals['mastery'],     'The three above, combined'],
    ];
    foreach ($meters as [$label, $val, $help]):
      $cls = $val < WEAK_THRESHOLD ? 'is-weak' : ($val < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
      <div>
        <div class="stat__label"><?= e($label) ?></div>
        <div class="meter-row" style="margin:var(--s2) 0 var(--s1)">
          <div class="meter <?= e($cls) ?>"><span style="width:<?= (float)$val ?>%"></span></div>
          <span class="val"><?= number_format((float)$val, 0) ?>%</span>
        </div>
        <div class="tiny muted"><?= e($help) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="grid sidebar-right">
  <div>
    <!-- ------------------------------ weak topics, subject by subject --- -->
    <?php foreach ($subjects as $sub):
          $avg = (float)$sub['avg_mastery'];
          $cls = $avg < WEAK_THRESHOLD ? 'is-weak' : ($avg < STRONG_THRESHOLD ? 'is-moderate' : 'is-strong'); ?>
      <div class="card">
        <div class="card__head">
          <h2><?= e($sub['subject_name']) ?></h2>
          <span class="tag"><?= e($sub['subject_code']) ?></span>
          <span class="chip <?= e($cls) ?>"><?= number_format($avg, 0) ?>% average</span>
          <span class="right muted small">
            <?= (int)$sub['assessed'] ?> of <?= e(count_phrase((int)$sub['total_topics'], 'topic')) ?> tested
          </span>
        </div>

        <?php if ($sub['weak_count'] === 0): ?>
          <div class="alert alert--success" style="margin:0">
            <?= icon('check', 16) ?>
            <div>No weak topics in this subject. <?= e(count_phrase((int)$sub['assessed'], 'topic')) ?> tested,
                 averaging <?= number_format($avg, 0) ?>% mastery.</div>
          </div>
        <?php else: ?>
          <p class="small muted">
            <?= e(count_phrase((int)$sub['weak_count'], 'weak topic')) ?> in this subject,
            listed in the order you should study them.
          </p>

          <?php foreach ($sub['weak'] as $i => $t): ?>
            <div class="step">
              <span class="step__num"><?= $i + 1 ?></span>
              <div class="step__body">
                <div class="step__title"><?= e($t['topic_name']) ?></div>
                <div class="step__meta">
                  <span class="chip is-weak">Mastery <?= number_format((float)$t['mastery_score'], 0) ?>%</span>
                  <span><?= number_format((float)$t['accuracy'], 0) ?>% correct</span>
                  <span class="dim">&middot;</span>
                  <span><?= e(attempts_phrase((int)$t['attempts'])) ?></span>
                  <span class="dim">&middot;</span>
                  <span><?= e(trend_phrase((string)$t['trend'], 'label')) ?></span>
                </div>
                <div class="step__desc">
                  <?php
                  $tr = trend_phrase((string)$t['trend']);
                  echo e(sprintf('You answered %s%% correctly over %s.',
                        number_format((float)$t['accuracy'], 0), attempts_phrase((int)$t['attempts'])));
                  if ($tr !== '') echo ' ' . e($tr);
                  ?>
                </div>
              </div>
              <div class="step__action">
                <a class="btn btn--sm btn--ghost"
                   href="<?= e(base_url('student/resources.php?topic=' . (int)$t['topic_id'])) ?>">
                  <?= icon('book', 13) ?>Study
                </a>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <?php
        $ok = array_values(array_filter($sub['topics'], static fn($t) => $t['status'] !== 'weak'));
        if ($ok): ?>
          <hr class="sep">
          <div class="tiny muted" style="margin-bottom:var(--s2)">Other topics tested in this subject</div>
          <div class="flex wrap" style="gap:var(--s2)">
            <?php foreach ($ok as $t): ?>
              <span class="chip <?= e(status_class((string)$t['status'])) ?>">
                <?= e($t['topic_name']) ?> &middot; <?= number_format((float)$t['mastery_score'], 0) ?>%
              </span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- ------------------------------------------------- suggestions ----- -->
  <div>
    <div class="card">
      <div class="card__head">
        <h3>What to do next</h3>
        <span class="right muted small"><?= e(count_phrase(count($suggestions), 'suggestion')) ?></span>
      </div>
      <?php foreach ($suggestions as $i => $sg): ?>
        <div class="step" style="<?= $i === 0 ? 'padding-top:0' : '' ?>">
          <span class="step__num"><?= icon($sg['icon'], 15) ?></span>
          <div class="step__body">
            <div class="step__title"><?= e($sg['title']) ?></div>
            <div class="step__desc"><?= e($sg['detail']) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <?php if ($videos): ?>
    <div class="card">
      <div class="card__head">
        <h3>Videos to watch next</h3>
        <span class="right muted small">weakest topic first</span>
      </div>
      <p class="small muted">Picked from the topics you are weakest in, easiest video first.</p>
      <?php foreach ($videos as $v): ?>
        <div class="step">
          <span class="step__num"><?= icon('play', 15) ?></span>
          <div class="step__body">
            <div class="step__title"><?= e((string)$v['title']) ?></div>
            <div class="step__meta">
              <span class="chip <?= e(status_class((string)$v['status'])) ?>">
                <?= e((string)$v['topic_name']) ?> &middot; <?= number_format((float)$v['mastery_score'], 0) ?>%
              </span>
              <span><?= icon('clock', 12) ?> <?= (int)$v['est_minutes'] ?> min</span>
              <span class="dim">&middot;</span><span><?= e((string)$v['difficulty']) ?></span>
            </div>
          </div>
          <div class="step__action">
            <?php if (!empty($v['url'])): ?>
              <a class="btn btn--sm btn--ghost" href="<?= e((string)$v['url']) ?>" target="_blank" rel="noopener">
                <?= icon('external', 13) ?>Watch</a>
            <?php else: ?>
              <a class="btn btn--sm btn--ghost"
                 href="<?= e(base_url('student/resources.php?topic=' . (int)$v['topic_id'])) ?>">Open</a>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <a class="btn btn--ghost btn--block mt2"
         href="<?= e(base_url('student/resources.php?type=video')) ?>"><?= icon('book',15) ?>All videos</a>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card__head"><h3>At a glance</h3></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Topics tested</div></div>
        <span class="chip neutral"><?= (int)$summary['assessed'] ?> of <?= (int)$summary['total_topics'] ?></span></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Weak topics</div></div>
        <span class="chip <?= $summary['weak'] > 0 ? 'is-weak' : 'is-strong' ?>"><?= (int)$summary['weak'] ?></span></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Quizzes completed</div></div>
        <span class="chip neutral"><?= (int)$summary['quizzes'] ?></span></div>
      <div class="lrow"><div class="lrow__body"><div class="lrow__title">Time spent answering</div></div>
        <span class="chip neutral"><?= e(mmss((int)$summary['total_time'])) ?></span></div>
    </div>

    <div class="card">
      <div class="card__head"><h3>How this is worked out</h3></div>
      <p class="small muted mb0">
        Your learning type comes from four things HexMind measures on every quiz: how often you
        answer correctly, how your speed compares with the time each question is expected to take,
        how steady your scores are between attempts, and whether you are getting better or worse.
        Nothing here is guessed &mdash; every suggestion above quotes the numbers behind it.
      </p>
    </div>
  </div>
</div>

<?php layout_foot();
