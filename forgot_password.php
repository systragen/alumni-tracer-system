<?php
// forgot_password.php
// Step 1 of password reset: the user enters their email and we send a one-time link.
// Security notes:
//  - The page ALWAYS shows the same message, whether or not the email exists.
//  - Only a SHA-256 hash of the token is stored; the real token only travels by email.
//  - Links expire after 60 minutes and work once. Max 3 requests per account per hour.
session_start();
require_once 'config.php';
require_once 'password_reset_helper.php';

if (isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

const RESET_LINK_MINUTES = 60;
const RESET_MAX_PER_HOUR = 3;

$sent  = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } else {
        $email = trim($_POST['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            try {
                $stmt = $pdo->prepare("
                    SELECT u.id, u.email, a.first_name
                    FROM users u LEFT JOIN alumni a ON a.id = u.alumni_id
                    WHERE u.email = ? AND u.is_active = 1 LIMIT 1
                ");
                $stmt->execute([$email]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($user) {
                    $now = date('Y-m-d H:i:s');
                    $recent = $pdo->prepare("SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > ?");
                    $recent->execute([$user['id'], date('Y-m-d H:i:s', time() - 3600)]);

                    if ((int)$recent->fetchColumn() < RESET_MAX_PER_HOUR) {
                        $token = bin2hex(random_bytes(32));          // sent by email only
                        $hash  = hash('sha256', $token);             // stored in the database

                        // Older unused links stop working as soon as a new one is requested
                        $pdo->prepare("UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL")
                            ->execute([$now, $user['id']]);

                        $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at, ip_address, created_at)
                                       VALUES (?,?,?,?,?)")
                            ->execute([$user['id'], $hash, date('Y-m-d H:i:s', time() + RESET_LINK_MINUTES * 60),
                                       $_SERVER['REMOTE_ADDR'] ?? null, $now]);

                        $link = rtrim(defined('SYSTEM_URL') ? SYSTEM_URL : '', '/') . '/reset_password.php?token=' . $token;
                        $result = sendPasswordResetEmail($user['email'], $user['first_name'] ?: 'there', $link, RESET_LINK_MINUTES);
                        if ($result !== true) error_log('[PasswordReset] Email failed: ' . $result);
                        if (defined('DEBUG_RESET_LINKS') && DEBUG_RESET_LINKS) error_log('[PasswordReset][DEBUG] ' . $link);
                    }
                }
                $sent = true;   // same answer whether or not the account exists
            } catch (Throwable $e) {
                error_log('[PasswordReset] ' . $e->getMessage());
                $error = 'We could not process your request right now. Please try again later.';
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
<meta name="referrer" content="no-referrer">
<title>Forgot Password — Alumni Tracer System</title>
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
    color: #1a1a2e;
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

.hint { font-size: 12.5px; color: rgba(255,255,255,.75); text-align:center; margin-bottom:18px; line-height:1.6; }
</style>
</head>
<body>

<div class="bg-photo"></div>

<div class="glass-wrap">
    <div class="glass-card">

        <div class="logo-wrap">
            <div class="logo-circle">
                <img src="assets/img/logo.png" alt="ACC College Tacloban City">
            </div>
        </div>

        <h2 class="card-title">Forgot Password</h2>

        <?php if ($error): ?>
        <div class="alert alert-error">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12" y2="16.5"/>
            </svg>
            <?= htmlspecialchars($error) ?>
        </div>
        <?php endif; ?>

        <?php if ($sent): ?>
        <div class="alert alert-success">
            ✓ If that email belongs to an account, we've sent a link to reset the password. It expires in <?= RESET_LINK_MINUTES ?> minutes. Please also check your spam folder.
        </div>
        <div class="card-footer"><a href="login.php">&larr; Back to Login</a></div>
        <?php else: ?>
        <p class="hint">Enter the email you use for your account and we'll send you a link to set a new password.</p>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <div class="form-group">
                <div class="input-wrap">
                    <input class="input-pill" type="email" name="email" placeholder="Email Address"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required autocomplete="email" autofocus>
                    <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                        <polyline points="22,6 12,13 2,6"/>
                    </svg>
                </div>
            </div>
            <button type="submit" class="btn-login">Send Reset Link</button>
        </form>
        <div class="card-footer"><a href="login.php">&larr; Back to Login</a></div>
        <?php endif; ?>

    </div>
</div>
</body>
</html>
