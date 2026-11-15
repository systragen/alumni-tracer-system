<?php
// change_password.php
// Shown right after login to alumni who still have the default password (their student number).
require_once 'config.php';
require_once 'auth_guard.php';
guard('alumni', 'admin');
sec_ensure_pw_column($pdo);

$error = '';
$forced = !empty($_SESSION['must_change_pw']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = (string)($_POST['current_password'] ?? '');
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    $q = $pdo->prepare("SELECT u.password_hash, a.student_number FROM users u LEFT JOIN alumni a ON a.id = u.alumni_id WHERE u.id = ?");
    $q->execute([$_SESSION['user_id']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    $wait = sec_rl_wait($pdo, 'pw_change', sec_rl_key((string)$_SESSION['user_id']), 5, 900);
    if ($wait > 0) {
        $error = 'Too many wrong attempts. Please try again in ' . sec_wait_text($wait) . '.';
    } elseif (!$row || !password_verify($current, $row['password_hash'])) {
        sec_rl_hit($pdo, 'pw_change', sec_rl_key((string)$_SESSION['user_id']));
        $error = 'Your current password is not correct.';
    } elseif (strlen($new) < 8) {
        $error = 'The new password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Za-z]/', $new) || !preg_match('/[0-9]/', $new)) {
        $error = 'The new password must contain at least one letter and one number.';
    } elseif ($new === $current) {
        $error = 'The new password must be different from your current one.';
    } elseif (!empty($row['student_number']) && strcasecmp($new, (string)$row['student_number']) === 0) {
        $error = 'Please do not use your student number as your password.';
    } elseif ($new !== $confirm) {
        $error = 'The new passwords do not match.';
    } else {
        $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?")
            ->execute([password_hash($new, PASSWORD_BCRYPT), $_SESSION['user_id']]);
        sec_rl_clear($pdo, 'pw_change', sec_rl_key((string)$_SESSION['user_id']));
        log_action($pdo, 'users', (int)$_SESSION['user_id'], 'PASSWORD_CHANGE', null, ['forced' => $forced ? 1 : 0]);
        unset($_SESSION['must_change_pw']);
        session_regenerate_id(true);
        header('Location: ' . get_role_home($_SESSION['role']));
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Change Password — Alumni Tracer System</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Plus Jakarta Sans', sans-serif; min-height: 100vh; display: flex; align-items: center; justify-content: center;
       background: linear-gradient(135deg, #0a0d24 0%, #111a3a 45%, #0c1024 100%); padding: 16px; }
.card { background: #fff; border-radius: 20px; padding: 36px 32px; width: 100%; max-width: 420px; box-shadow: 0 8px 40px rgba(0,0,0,.3); }
h1 { font-size: 22px; color: #1e1b6e; margin-bottom: 6px; }
.sub { font-size: 13.5px; color: #64748b; line-height: 1.6; margin-bottom: 22px; }
.note { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; border-radius: 10px; padding: 11px 14px; font-size: 13px; line-height: 1.55; margin-bottom: 18px; }
.err  { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; border-radius: 10px; padding: 11px 14px; font-size: 13px; margin-bottom: 16px; }
label { display: block; font-size: 12.5px; font-weight: 600; color: #334155; margin-bottom: 6px; }
input[type=password] { width: 100%; padding: 12px 14px; border: 1.5px solid #e2e8f0; border-radius: 10px; font: inherit; font-size: 14px; margin-bottom: 14px; }
input[type=password]:focus { outline: none; border-color: #1e1b6e; }
button { width: 100%; padding: 13px; border: 0; border-radius: 10px; background: #1e1b6e; color: #fff; font: inherit; font-weight: 700; font-size: 14.5px; cursor: pointer; }
.hint { font-size: 12px; color: #94a3b8; margin: -6px 0 14px; }
.out { text-align: center; margin-top: 16px; font-size: 13px; }
.out a { color: #64748b; }
</style>
</head>
<body>
<div class="card">
    <h1>Create a new password</h1>
    <p class="sub">Choose a password that only you know.</p>
    <?php if ($forced): ?>
    <div class="note">You are using the default password given to you. For your security, please choose a new one before continuing.</div>
    <?php endif; ?>
    <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="POST" autocomplete="off">
        <?= csrf_field() ?>
        <label for="cp">Current password</label>
        <input type="password" id="cp" name="current_password" required autofocus>
        <label for="np">New password</label>
        <input type="password" id="np" name="new_password" required minlength="8">
        <p class="hint">At least 8 characters, with a letter and a number.</p>
        <label for="rp">Confirm new password</label>
        <input type="password" id="rp" name="confirm_password" required minlength="8">
        <button type="submit">Save new password</button>
    </form>
    <p class="out"><a href="logout.php">Log out</a></p>
</div>
</body>
</html>
