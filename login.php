<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/auth_layout.php';
if (is_logged_in()) redirect(home_for(current_user()['role']));
$error = '';
$email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pass = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
        $error = 'Enter a valid email address and your password.';
    } elseif (mb_strlen($email) > 160 || strlen($pass) > 4096) {
        $error = 'Those credentials do not match an active account.';
    } elseif ($u = attempt_login($email, $pass)) {
        flash('Welcome back, ' . explode(' ', $u['name'])[0] . '.', 'success');
        $intended = $_SESSION['intended'] ?? null;
        unset($_SESSION['intended']);
        if (is_string($intended) && str_starts_with($intended, base_url(''))
            && !str_starts_with($intended, '//') && !str_contains($intended, '\\')
            && !preg_match('/[\r\n]/', $intended)) {
            header('Location: ' . $intended); exit;
        }
        redirect(home_for($u['role']));
    } else {
        $error = 'We couldn’t sign you in. Check your email and password, then try again.';
    }
}
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light"><meta name="description" content="Your personal learning workspace. Discover topic gaps, follow a tailored study plan, and make progress with HexMind.">
<title>Welcome back · <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(base_url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/workspace.css')) ?>">
</head><body class="auth-page">
<a class="skip-link" href="#sign-in">Skip to sign in</a>
<main class="auth">
  <?php auth_brand(); ?>
  <section class="auth__form" id="sign-in">
    <div class="auth__form-inner">
      <?php auth_mobile_brand(); ?>
      <span class="auth-form-kicker">YOUR LEARNING WORKSPACE</span>
      <h2>Welcome back<span class="greeting-dot">.</span></h2>
      <p class="muted small auth-intro">A fresh start. A little progress. Let’s get to it.</p>
      <?php foreach (take_flash() as $f): ?><div role="status" class="alert alert--<?= e($f['type']) ?>"><?= e($f['msg']) ?></div><?php endforeach; ?>
      <?php if ($error): ?><div class="alert alert--error" role="alert" id="login-error"><?= icon('alert',16) ?><span><?= e($error) ?></span></div><?php endif; ?>
      <form method="post" class="auth-login-form">
        <?= csrf_field() ?>
        <div class="field"><label for="email">College email address</label>
          <div class="input-with-icon"><span><?= icon('mail',17) ?></span><input class="input" type="email" id="email" name="email" required maxlength="160" autocomplete="username" value="<?= e($email) ?>" placeholder="you@college.edu" <?= $error ? 'aria-describedby="login-error"' : '' ?>></div>
        </div>
        <div class="field"><label for="password">Password</label>
          <div class="password-field input-with-icon"><span><?= icon('lock',17) ?></span><input class="input" type="password" id="password" name="password" required maxlength="4096" autocomplete="current-password" placeholder="Enter your password"><button class="password-toggle" type="button" aria-label="Show password" aria-controls="password" aria-pressed="false" data-password-toggle="password"><?= icon('eye',17) ?></button></div>
        </div>
        <div class="login-help"><span><?= icon('lock',12) ?>Your progress, safely saved.</span><button type="button" class="help-toggle" aria-expanded="false" aria-controls="account-help">Need help signing in?</button></div>
        <div id="account-help" class="account-help" hidden>Students can create an account below. For an existing account or staff access, contact your college administrator to check your email and account status.</div>
        <button class="btn btn--block auth-submit" type="submit">Sign in to your workspace <?= icon('arrow',17) ?></button>
      </form>
      <p class="auth-register">New to HexMind? <a href="<?= e(base_url('register.php')) ?>">Create your account <?= icon('arrow',13) ?></a></p>
      <div class="auth-divider"><span>EXPLORE BEFORE YOU SIGN UP</span></div>
      <div class="demo-box"><b>Take a look around</b><p class="small">Try a sample account to explore your workspace.</p><div class="demo-actions">
        <button type="button" data-demo-email="pranish@hexmind.local" data-demo-password="student123"><?= icon('book',15) ?>Student</button>
        <button type="button" data-demo-email="ravi@hexmind.local" data-demo-password="teacher123"><?= icon('users',15) ?>Teacher</button>
        <button type="button" data-demo-email="admin@hexmind.local" data-demo-password="admin123"><?= icon('grid',15) ?>Admin</button>
      </div><p class="demo-help">Choose a role to fill the form, then select Sign in.</p></div>
      <p class="auth-privacy"><?= icon('layers',12) ?>Learn at your pace. Grow in your own way.</p>
    </div>
  </section>
</main>
<script src="<?= e(base_url('assets/js/app.js')) ?>"></script>
</body></html>
