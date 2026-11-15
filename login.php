<?php
// login.php
require_once 'security.php';
sec_session_start();
require_once 'config.php';

// Login rate limit: after too many wrong passwords the visitor must wait.
//  - 5 failures for the same email from the same device/IP  -> wait 15 minutes
//  - 20 failures from the same IP, any email                -> wait 15 minutes
const LOGIN_MAX_PER_ACCOUNT = 5;
const LOGIN_MAX_PER_IP      = 20;
const LOGIN_WINDOW          = 900;

if (isset($_SESSION['user_id'])) {
    header('Location: ' . (match($_SESSION['role']) {
        'admin'      => 'admin/dashboard.php',
        'alumni'     => 'alumni/dashboard.php',
        default      => 'dashboard.php'
    }));
    exit;
}

$error = '';
if (isset($_GET['expired'])) { $error = 'You were signed out because you were inactive. Please log in again.'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $ip      = sec_client_ip();
    $key_acc = sec_rl_key($email, $ip);
    $key_ip  = sec_rl_key($ip);
    $wait    = max(
        sec_rl_wait($pdo, 'login_acc', $key_acc, LOGIN_MAX_PER_ACCOUNT, LOGIN_WINDOW),
        sec_rl_wait($pdo, 'login_ip',  $key_ip,  LOGIN_MAX_PER_IP,      LOGIN_WINDOW)
    );

    if ($wait > 0) {
        $error = 'Too many failed login attempts. Please try again in ' . sec_wait_text($wait) . '.';
    } elseif (empty($email) || empty($password)) {
        $error = 'Please fill in all fields.';
    } else {
        $stmt = $pdo->prepare("
            SELECT u.*, a.id AS alumni_id, a.first_name, a.middle_name, a.last_name, a.status AS alumni_status, a.student_number
            FROM users u
            LEFT JOIN alumni a ON a.id = u.alumni_id
            WHERE u.email = ?
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Always run one password check, even for an unknown email, so response time does not reveal which emails exist.
        $hash_to_check = $user['password_hash'] ?? '$2y$10$usesomesillystringforsaltuMDCj5mXyWm0xuQ3uoY0jQKXWNhQ6';
        $password_ok   = password_verify($password, $hash_to_check) && $user;

        if ($password_ok) {
            if (!$user['is_active']) {
                $error = 'Your account has been deactivated.';
                log_action($pdo, 'users', (int)$user['id'], 'LOGIN_DENIED', null, ['reason' => 'deactivated'], (int)$user['id']);
            } elseif ($user['alumni_id'] && $user['alumni_status'] !== 'active') {
                // Allowlist, not a blocklist: alumni accounts must be exactly
                // 'active' to log in. Anything else (pending, rejected, or an
                // unexpected/invalid value) is blocked by default, not allowed
                // through unless explicitly recognized above.
                $error = match ($user['alumni_status']) {
                    'pending'  => 'Your account is still pending admin approval. Please check back later.',
                    'rejected' => 'Your registration was not approved. Please contact your school\'s alumni office.',
                    default    => 'Your account is not currently active. Please contact your school\'s alumni office.',
                };
                log_action($pdo, 'users', (int)$user['id'], 'LOGIN_DENIED', null, ['reason' => 'alumni status: ' . $user['alumni_status']], (int)$user['id']);
            } else {
                $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
                    ->execute([$user['id']]);

                sec_rl_clear($pdo, 'login_acc', $key_acc);
                // Alumni still using the default password (their student number) must pick a new one first.
                sec_ensure_pw_column($pdo);
                $must_change = !empty($user['alumni_id']) && (
                    !empty($user['must_change_password'])
                    || (isset($user['student_number']) && hash_equals((string)$user['student_number'], $password))
                );
                sec_login_session();   // new session id after login (prevents session fixation)

                $_SESSION['user_id']   = $user['id'];
                $_SESSION['role']      = $user['role'];
                $_SESSION['email']     = $user['email'];
                $_SESSION['alumni_id'] = $user['alumni_id'];
                $_SESSION['full_name'] = $user['alumni_id']
                    ? trim($user['first_name'] . ' ' . ($user['middle_name'] ? $user['middle_name'] . ' ' : '') . $user['last_name'])
                    : 'Administrator';

                log_action($pdo, 'users', (int)$user['id'], 'LOGIN', null, ['role' => $user['role'], 'method' => 'password'], (int)$user['id']);
                if (!empty($user['alumni_id'])) {
                    sec_qr_ensure_use_count($pdo);
                    try { $reset = $pdo->prepare("UPDATE qr_tokens SET use_count = 0 WHERE alumni_id = ?"); $reset->bindValue(1, (int)$user['alumni_id'], PDO::PARAM_INT); $reset->execute(); } catch (Throwable $e) { error_log('qr reset: ' . $e->getMessage()); }
                }
                if ($must_change) {
                    $_SESSION['must_change_pw'] = 1;
                    header('Location: change_password.php');
                    exit;
                }

                header('Location: ' . match($user['role']) {
                    'admin'      => 'admin/dashboard.php',
                    'alumni'     => 'alumni/dashboard.php',
                    default      => 'dashboard.php'
                });
                exit;
            }
        } else {
            sec_rl_hit($pdo, 'login_acc', $key_acc);
            sec_rl_hit($pdo, 'login_ip',  $key_ip);
            $error = 'Invalid email or password.';
            log_action($pdo, 'users', (int)($user['id'] ?? 0), 'LOGIN_FAILED', null, ['email' => substr($email, 0, 100)], isset($user['id']) ? (int)$user['id'] : null);
            $wait_now = sec_rl_wait($pdo, 'login_acc', $key_acc, LOGIN_MAX_PER_ACCOUNT, LOGIN_WINDOW);
            if ($wait_now > 0) {
                $error = 'Too many failed login attempts. Please try again in ' . sec_wait_text($wait_now) . '.';
                log_action($pdo, 'users', (int)($user['id'] ?? 0), 'LOGIN_LOCKED', null, ['email' => substr($email, 0, 100), 'wait_seconds' => $wait_now], isset($user['id']) ? (int)$user['id'] : null);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login — Alumni Tracer System</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: 'Plus Jakarta Sans', sans-serif;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #0a0d24 0%, #111a3a 45%, #0c1024 100%);
    position: relative;
    overflow-x: hidden;
    overflow-y: auto;
}

/* ── Background photo ── */
.bg-photo {
    position: fixed;
    inset: 0;
    background-image:
        linear-gradient(135deg, rgba(10, 13, 36, 0.72), rgba(17, 26, 58, 0.72)),
        url('assets/img/bg.jpg');
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    background-attachment: scroll;
    background-color: #1e1b6e;
    filter: brightness(.85) saturate(0.9);
    z-index: 0;
}

/* ── Glass Card ── */
.glass-wrap {
    position: relative;
    z-index: 10;
    width: 100%;
    max-width: 420px;
    padding: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 100vh;
}

.glass-card {
    background: rgba(255, 255, 255, 0.18);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border: 1.5px solid rgba(255,255,255,0.3);
    border-radius: 24px;
    padding: 40px 36px 36px;
    box-shadow: 0 8px 40px rgba(0,0,0,0.25);
    width: 100%;
}

/* ── Logo ── */
.logo-wrap {
    text-align: center;
    margin-bottom: 6px;
}
.logo-circle {
    width: 80px; height: 80px;
    border-radius: 50%;
    background: #fff;
    display: flex; align-items: center; justify-content: center;
    margin: 0 auto 14px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.15);
    overflow: hidden;
    border: 3px solid rgba(255,255,255,0.6);
}
.logo-circle img {
    width: 100%; height: 100%;
    object-fit: cover;
}
/* Fallback if logo doesn't load */
.logo-circle-fallback {
    width: 80px; height: 80px;
    border-radius: 50%;
    background: linear-gradient(135deg, #1e1b6e, #c0392b);
    display: flex; align-items: center; justify-content: center;
    margin: 0 auto 14px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.2);
    border: 3px solid rgba(255,255,255,0.4);
}
.logo-circle-fallback svg { width: 36px; height: 36px; color: #fff; }

.card-title {
    font-size: 22px; font-weight: 800;
    color: #1a1a2e;
    text-align: center;
    margin-bottom: 24px;
}

/* ── Alert ── */
.alert {
    padding: 10px 14px;
    border-radius: 10px;
    font-size: 13px; font-weight: 500;
    margin-bottom: 16px;
    display: flex; align-items: center; gap: 8px;
}
.alert-error {
    background: rgba(192,57,43,.12);
    border: 1px solid rgba(192,57,43,.3);
    color: #7b1a0f;
}
.alert-success {
    background: rgba(46,125,50,.12);
    border: 1px solid rgba(46,125,50,.3);
    color: #1b5e20;
}

/* ── Inputs ── */
.form-group { margin-bottom: 14px; }

.input-pill {
    width: 100%;
    padding: 13px 48px 13px 18px;
    background: rgba(255,255,255,0.65);
    border: 1.5px solid rgba(255,255,255,0.5);
    border-radius: 999px;
    font-size: 14px;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #1a1a2e;
    outline: none;
    transition: border-color .2s, background .2s, box-shadow .2s;
}
.input-pill::placeholder { color: #6b7280; }
.input-pill:focus {
    background: rgba(255,255,255,0.85);
    border-color: rgba(30,27,110,0.5);
    box-shadow: 0 0 0 3px rgba(30,27,110,0.1);
}

.input-wrap {
    position: relative;
}
.input-icon {
    position: absolute;
    right: 16px; top: 50%;
    transform: translateY(-50%);
    color: #888;
    width: 18px; height: 18px;
    pointer-events: none;
}
.toggle-pw {
    position: absolute;
    right: 16px; top: 50%;
    transform: translateY(-50%);
    background: none; border: none;
    cursor: pointer; color: #888;
    padding: 0; display: flex;
}
.toggle-pw:hover { color: #1e1b6e; }
.toggle-pw svg { width: 18px; height: 18px; }

/* ── Forgot link ── */
.forgot-row {
    text-align: right;
    margin-top: -6px;
    margin-bottom: 14px;
}
.forgot-row a {
    font-size: 12px; font-weight: 600;
    color: #7dd3fc;
    text-decoration: none;
}
.forgot-row a:hover { text-decoration: underline; }

/* ── Buttons ── */
.btn-login {
    width: 100%;
    padding: 14px;
    background: linear-gradient(90deg, #00bcd4, #1565c0);
    color: #fff;
    border: none; border-radius: 999px;
    font-size: 15px; font-weight: 700;
    font-family: 'Plus Jakarta Sans', sans-serif;
    cursor: pointer;
    margin-bottom: 18px;
    transition: opacity .2s, transform .1s;
    letter-spacing: .3px;
}
.btn-login:hover  { opacity: .92; }
.btn-login:active { transform: scale(.98); }

.btn-qr {
    width: 100%;
    padding: 12px;
    background: rgba(255,255,255,0.25);
    border: 1.5px solid rgba(255,255,255,0.45);
    border-radius: 999px;
    font-size: 14px; font-weight: 600;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #1a1a2e;
    cursor: pointer;
    display: flex; align-items: center; justify-content: center; gap: 8px;
    text-decoration: none;
    transition: background .2s;
    margin-bottom: 18px;
}
.btn-qr:hover { background: rgba(255,255,255,0.38); }
.btn-qr svg   { width: 16px; height: 16px; }

/* ── Footer ── */
.card-footer {
    text-align: center;
    font-size: 13px;
    color: rgba(255,255,255,0.6);
}
.card-footer a {
    color: #7dd3fc;
    font-weight: 700;
    text-decoration: none;
}
.card-footer a:hover { text-decoration: underline; }

@media (max-width: 480px) {
    .glass-wrap {
        min-height: auto;
        padding: 20px 12px 24px;
    }

    .glass-card {
        padding: 24px 20px 20px;
        border-radius: 18px;
    }

    .logo-circle,
    .logo-circle-fallback {
        width: 64px;
        height: 64px;
        margin-bottom: 12px;
    }

    .card-title {
        margin-bottom: 18px;
        font-size: 20px;
    }

    .form-group {
        margin-bottom: 10px;
    }

    .forgot-row {
        margin-top: -4px;
        margin-bottom: 12px;
    }

    .btn-login,
    .btn-qr {
        margin-bottom: 12px;
    }

    .card-footer {
        font-size: 12px;
    }
}

@media (max-width: 390px) {
    .glass-card {
        padding: 18px 16px 16px;
    }

    .card-title {
        font-size: 18px;
        margin-bottom: 14px;
    }

    .btn-login {
        padding: 12px;
        font-size: 14px;
    }

    .btn-qr {
        padding: 11px 10px;
        font-size: 13px;
    }
}

@media (max-height: 680px) and (max-width: 480px) {
    .glass-wrap {
        padding-top: 12px;
        padding-bottom: 14px;
    }

    .glass-card {
        padding-top: 20px;
    }

    .form-group,
    .forgot-row,
    .btn-login,
    .btn-qr {
        margin-bottom: 10px;
    }
}
</style>
</head>
<body>

<div class="bg-photo"></div>

<div class="glass-wrap">
    <div class="glass-card">

        <!-- Logo -->
        <div class="logo-wrap">
            <div class="logo-circle">
                <img src="assets/img/logo.png" alt="ACC College Tacloban City">
            </div>
        </div>

        <h2 class="card-title">Login</h2>

        <!-- Error alert -->
        <?php if ($error): ?>
        <div class="alert alert-error">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12" y2="16.5"/>
            </svg>
            <?= htmlspecialchars($error) ?>
        </div>
        <?php endif; ?>

        <!-- Success message (galing sa register redirect) -->
        <?php if (isset($_GET['registered'])): ?>
        <div class="alert alert-success">
            ✓ Account created! It's now pending admin approval — you'll be able to log in once it's reviewed.
        </div>
        <?php endif; ?>

        <?php if (isset($_GET['reset'])): ?>
        <div class="alert alert-success">
            ✓ Your password has been changed. You can now log in with your new password.
        </div>
        <?php endif; ?>

        <?php if (isset($_GET['pending'])): ?>
        <div class="alert alert-error">
            ⏳ Your account is still pending admin approval. Please check back later.
        </div>
        <?php endif; ?>

        <?php if (isset($_GET['rejected'])): ?>
        <div class="alert alert-error">
            Your registration was not approved. Please contact your school's alumni office.
        </div>
        <?php endif; ?>

        <?php if (($_GET['qr_error'] ?? '') === 'invalid'): ?>
        <div class="alert alert-error">
            That QR code is invalid or no longer active. Please log in with your email and password.
        </div>
        <?php elseif (($_GET['qr_error'] ?? '') === 'toomany'): ?>
        <div class="alert alert-error">
            Too many invalid QR scans. Please wait a few minutes, or log in with your email and password.
        </div>
        <?php elseif (($_GET['qr_error'] ?? '') === 'limit'): ?>
        <div class="alert alert-error">
            This QR code has reached its sign-in limit. Please log in with your email and password to refresh it.
        </div>
        <?php elseif (($_GET['qr_error'] ?? '') === 'inactive'): ?>
        <div class="alert alert-error">
            This account isn't active yet — it may still be pending admin approval, or has been deactivated.
        </div>
        <?php endif; ?>

        <form method="POST">

            <!-- Email -->
            <div class="form-group">
                <div class="input-wrap">
                    <input
                        class="input-pill"
                        type="email"
                        name="email"
                        placeholder="Email Address"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        required
                        autocomplete="email"
                    >
                    <svg class="input-icon" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                        <polyline points="22,6 12,13 2,6"/>
                    </svg>
                </div>
            </div>

            <!-- Password -->
            <div class="form-group">
                <div class="input-wrap">
                    <input
                        class="input-pill"
                        type="password"
                        id="pw"
                        name="password"
                        placeholder="Password"
                        required
                        autocomplete="current-password"
                        style="padding-right:48px;"
                    >
                    <button type="button" class="toggle-pw" onclick="togglePw()">
                        <svg id="pw-icon" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="forgot-row">
                <a href="forgot_password.php">Forgot password?</a>
            </div>

            <button type="submit" class="btn-login">Login</button>

        </form>

        <!-- QR Code Login -->
        <a href="qr_login.php" class="btn-qr">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="3" y="3" width="7" height="7"/>
                <rect x="14" y="3" width="7" height="7"/>
                <rect x="14" y="14" width="7" height="7"/>
                <rect x="3" y="14" width="7" height="7"/>
            </svg>
            Login with QR Code
        </a>

        <div class="card-footer">
            Don't have an account? <a href="register.php">Sign Up</a>
        </div>

    </div>
</div>

<script>
function togglePw() {
    const pw   = document.getElementById('pw');
    const icon = document.getElementById('pw-icon');
    const show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    icon.innerHTML = show
        ? `<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
           <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
           <line x1="1" y1="1" x2="23" y2="23"/>`
        : `<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
           <circle cx="12" cy="12" r="3"/>`;
}
</script>
</body>
</html>