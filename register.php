<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/auth_layout.php';

if (is_logged_in()) redirect(home_for(current_user()['role']));

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name  = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $roll  = trim((string)($_POST['roll_no'] ?? ''));
    $dept  = trim((string)($_POST['department'] ?? ''));
    $year  = filter_var($_POST['year_level'] ?? '', FILTER_VALIDATE_INT);
    $pass  = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');

    if (mb_strlen($name) < 3)                          $errors[] = 'Enter your full name.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))    $errors[] = 'Enter a valid email address.';
    if (mb_strlen($pass) < 8)                          $errors[] = 'Password must be at least 8 characters.';
    if ($pass !== $pass2)                              $errors[] = 'The two passwords do not match.';
    if (!in_array($year, [1, 2, 3], true))              $errors[] = 'Choose your year of study.';
    if (mb_strlen($name) > 120 || mb_strlen($email) > 160
        || mb_strlen($roll) > 40 || mb_strlen($dept) > 120) $errors[] = 'One or more account fields are too long.';
    if (!$errors && qv('SELECT id FROM users WHERE email=?', [$email])) {
        $errors[] = 'That email address is already registered.';
    }

    if (!$errors) {
        try {
            $id = register_student($name, $email, $pass, $roll, $dept ?: 'Information Technology', $year);
            session_regenerate_id(true);
            $_SESSION['uid'] = $id;
            flash('Account created. Start with a topic-wise diagnostic quiz.', 'success');
            redirect('student/quizzes.php');
        } catch (PDOException $ex) {
            $errors[] = $ex->getCode() === '23000'
                ? 'That email address is already registered.'
                : 'Your account could not be created. Please try again.';
        }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Create account &middot; <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(base_url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/css/workspace.css')) ?>">
</head>
<body class="auth-page registration-page">
<div class="auth">
  <?php auth_brand(true); ?>

  <section class="auth__form">
    <div class="auth__form-inner">
      <?php auth_mobile_brand(); ?>
      <span class="auth-form-kicker">A NEW CHAPTER STARTS HERE</span>
      <h2>Create your account</h2>
      <p class="muted small">This form is for students. Staff accounts are created by the administrator.</p>

      <?php if ($errors): ?>
        <div class="alert alert--error" role="alert"><?= e(implode(' ', $errors)) ?></div>
      <?php endif; ?>

      <form method="post">
        <?= csrf_field() ?>
        <div class="field">
          <label for="name">Full name</label>
          <input class="input" id="name" name="name" required minlength="3" maxlength="120" autocomplete="name" value="<?= e($_POST['name'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="email">Email address</label>
          <input class="input" type="email" id="email" name="email" required maxlength="160" autocomplete="username" value="<?= e($_POST['email'] ?? '') ?>">
        </div>
        <div class="grid c2" style="gap:.6rem">
          <div class="field">
            <label for="roll_no">Roll number</label>
            <input class="input" id="roll_no" name="roll_no" maxlength="40" value="<?= e($_POST['roll_no'] ?? '') ?>" placeholder="23IT06">
          </div>
          <div class="field">
            <label for="department">Class / department</label>
            <input class="input" id="department" name="department" maxlength="120" value="<?= e($_POST['department'] ?? 'Information Technology') ?>">
          </div>
        </div>
        <div class="field">
          <label for="year_level">Year of study</label>
          <select class="input" id="year_level" name="year_level" required>
            <option value="">Choose your year</option>
            <?php foreach ([1, 2, 3] as $studyYear): ?>
              <option value="<?= $studyYear ?>" <?= (string)($_POST['year_level'] ?? '') === (string)$studyYear ? 'selected' : '' ?>>Year <?= $studyYear ?></option>
            <?php endforeach; ?>
          </select>
          <div class="hint">Your subjects and quizzes follow your year of study.</div>
        </div>
        <div class="field">
          <label for="password">Password</label>
          <input class="input" type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
          <div class="hint">Minimum 8 characters.</div>
        </div>
        <div class="field">
          <label for="password2">Confirm password</label>
          <input class="input" type="password" id="password2" name="password2" required minlength="8" autocomplete="new-password">
        </div>
        <button class="btn btn--block" type="submit">Create account</button>
      </form>

      <p class="small mt1 center muted">
        Already registered? <a href="<?= e(base_url('login.php')) ?>">Sign in</a>
      </p>
    </div>
  </section>
</div>
<script src="<?= e(base_url('assets/js/app.js')) ?>"></script>
</body>
</html>
