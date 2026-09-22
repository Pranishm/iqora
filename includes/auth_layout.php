<?php
declare(strict_types=1);
require_once __DIR__ . '/icons.php';

/** Shared, self-contained authentication brand panel. */
function auth_brand(bool $register = false): void { ?>
<section class="auth__brand" aria-label="About HexMind">
  <a class="auth__logo" href="<?= e(base_url('login.php')) ?>"><span class="brand-mark"><?= icon('layers', 24) ?></span><span>HexMind</span></a>
  <div class="auth__tagline">A BETTER WAY TO LEARN</div>
  <h1>Your next<br>breakthrough<br><em>starts here.</em></h1>
  <p>A learning space that understands where you are, finds the gaps, and helps you move forward. One topic at a time.</p>
  <div class="auth-journey"><div class="journey-label">YOUR PERSONAL PATH TO PROGRESS</div>
    <div class="journey-step"><span class="n">01</span><span>Discover what you know</span><?= icon('quiz', 15) ?></div>
    <div class="journey-step"><span class="n">02</span><span>Build on what you need</span><?= icon('book', 15) ?></div>
    <div class="journey-step"><span class="n"><?= icon('check', 13) ?></span><span>See how far you’ve come</span><?= icon('progress', 15) ?></div>
  </div>
  <div class="auth-brand-foot"><?= icon('book', 16) ?><span>PSG Polytechnic College, Coimbatore<br><small>Built for curious minds. Designed for your growth.</small></span></div>
</section>
<?php }
function auth_mobile_brand(): void { ?>
<a class="auth-mobile-logo" href="<?= e(base_url('login.php')) ?>"><span class="brand-mark"><?= icon('layers', 23) ?></span>HexMind</a>
<?php }
