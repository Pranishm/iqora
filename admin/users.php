<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/layout.php';

$user = require_login('admin');
$uid  = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['create_user'])) {
        $name  = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role  = (string)($_POST['role'] ?? 'student');
        $pass  = (string)($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 8) {
            flash('Name, a valid email and a password of at least 8 characters are required.', 'error');
        } elseif (qv('SELECT id FROM users WHERE email=?', [$email])) {
            flash('That email is already registered.', 'error');
        } else {
            qx('INSERT INTO users (name,email,password_hash,role,roll_no,department,avatar_seed)
                VALUES (?,?,?,?,?,?,?)',
               [$name, $email, password_hash($pass, PASSWORD_DEFAULT),
                in_array($role, ['student','teacher','admin'], true) ? $role : 'student',
                trim((string)($_POST['roll_no'] ?? '')) ?: null,
                trim((string)($_POST['department'] ?? '')) ?: null,
                initials($name)]);
            $newId = (int) db()->lastInsertId();
            if ($role === 'student') {
                qx('INSERT INTO user_points (user_id) VALUES (?)', [$newId]);
                qx('INSERT IGNORE INTO enrollments (user_id, subject_id, role_in) SELECT ?, id, "student" FROM subjects', [$newId]);
            } elseif ($role === 'teacher') {
                qx('INSERT IGNORE INTO enrollments (user_id, subject_id, role_in) SELECT ?, id, "teacher" FROM subjects', [$newId]);
            }
            log_activity($uid, 'user_created', 'user', $newId, $role);
            flash(ucfirst($role) . ' account created.', 'success');
        }
    }

    if (isset($_POST['toggle_active'])) {
        $target = (int)$_POST['toggle_active'];
        if ($target === $uid) {
            flash('You cannot deactivate your own account.', 'error');
        } else {
            qx('UPDATE users SET is_active = 1 - is_active WHERE id=?', [$target]);
            log_activity($uid, 'user_toggled', 'user', $target);
            flash('Account status updated.', 'success');
        }
    }

    if (isset($_POST['reset_password'])) {
        $target = (int)$_POST['reset_password'];
        $newPass = (string)($_POST['new_password'] ?? '');
        if (mb_strlen($newPass) < 8) {
            flash('The new password must be at least 8 characters.', 'error');
        } else {
            qx('UPDATE users SET password_hash=? WHERE id=?', [password_hash($newPass, PASSWORD_DEFAULT), $target]);
            log_activity($uid, 'password_reset', 'user', $target);
            flash('Password reset.', 'success');
        }
    }

    redirect('admin/users.php');
}

$users = q('SELECT u.*,
                   (SELECT COUNT(*) FROM quiz_attempts qa WHERE qa.user_id=u.id AND qa.status="submitted") AS attempts,
                   (SELECT COALESCE(points,0) FROM user_points up WHERE up.user_id=u.id) AS points
              FROM users u ORDER BY FIELD(u.role,"admin","teacher","student"), u.name');

layout_head('Users', 'Every account on the platform, grouped by role.', $user);
?>

<div class="grid sidebar-right">
  <div class="card card--flush">
    <div style="padding:.9rem 1.1rem 0">
      <div class="search-wrap"><?= icon('search', 16) ?><input class="input" placeholder="Filter users..." data-filter="#userTable"></div>
    </div>
    <div class="table-wrap">
      <table class="table" id="userTable">
        <thead><tr><th>User</th><th>Role</th><th>Roll / Dept</th><th class="num">Attempts</th>
          <th class="num">Points</th><th>Last login</th><th>Status</th><th class="right"></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td><div class="flex">
              <span class="avatar sm"><?= e($u['avatar_seed'] ?: initials($u['name'])) ?></span>
              <div><b><?= e($u['name']) ?></b><div class="tiny muted"><?= e($u['email']) ?></div></div>
            </div></td>
            <td><span class="tag"><?= e($u['role']) ?></span></td>
            <td class="small muted"><?= e((string)$u['roll_no']) ?><br><?= e((string)$u['department']) ?></td>
            <td class="num"><?= (int)$u['attempts'] ?></td>
            <td class="num"><?= (int)$u['points'] ?></td>
            <td class="small muted"><?= e(ago($u['last_login'])) ?></td>
            <td><span class="chip <?= (int)$u['is_active'] ? 'is-strong' : 'is-none' ?>">
              <?= (int)$u['is_active'] ? 'Active' : 'Disabled' ?></span></td>
            <td class="right">
              <form method="post"><?= csrf_field() ?>
                <button class="btn btn--sm btn--ghost" name="toggle_active" value="<?= (int)$u['id'] ?>"
                        <?= (int)$u['id'] === $uid ? 'disabled title="You cannot disable your own account"' : '' ?>>
                  <?= (int)$u['is_active'] ? 'Disable' : 'Enable' ?>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="card__head"><h3>Create an account</h3></div>
      <form method="post">
        <?= csrf_field() ?>
        <div class="field"><label for="name">Full name</label>
          <input class="input" id="name" name="name" required></div>
        <div class="field"><label for="email">Email</label>
          <input class="input" type="email" id="email" name="email" required></div>
        <div class="field"><label for="role">Role</label>
          <select class="input" id="role" name="role">
            <option value="student">Student</option><option value="teacher">Teacher</option><option value="admin">Admin</option>
          </select></div>
        <div class="grid c2" style="gap:.6rem">
          <div class="field"><label for="roll_no">Roll no</label>
            <input class="input" id="roll_no" name="roll_no"></div>
          <div class="field"><label for="department">Department</label>
            <input class="input" id="department" name="department" value="Information Technology"></div>
        </div>
        <div class="field"><label for="password">Password</label>
          <input class="input" type="password" id="password" name="password" required minlength="8">
          <div class="hint">Minimum 8 characters.</div></div>
        <button class="btn btn--block" name="create_user" value="1">Create account</button>
      </form>
    </div>

    <div class="card">
      <div class="card__head"><h3>Reset a password</h3></div>
      <form method="post">
        <?= csrf_field() ?>
        <div class="field"><label for="reset_target">Account</label>
          <select class="input" id="reset_target" name="reset_password" required>
            <option value="">Select a user...</option>
            <?php foreach ($users as $u): ?>
              <option value="<?= (int)$u['id'] ?>"><?= e($u['name']) ?> (<?= e($u['role']) ?>)</option>
            <?php endforeach; ?>
          </select></div>
        <div class="field"><label for="new_password">New password</label>
          <input class="input" type="password" id="new_password" name="new_password" required minlength="8"></div>
        <button class="btn btn--ghost btn--block" type="submit"
                data-confirm="Reset this password?">Reset password</button>
      </form>
    </div>
  </div>
</div>

<?php layout_foot();
