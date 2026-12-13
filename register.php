<?php
// register.php
require_once 'security.php';
sec_session_start();
require_once 'config.php';
require_once __DIR__ . '/email_check.php';

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error   = '';
$success = '';
$input   = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Rate limit: 10 registration submissions per IP per hour (stops spam sign-ups)
    $reg_key  = sec_rl_key(sec_client_ip());
    $reg_wait = sec_rl_wait($pdo, 'register', $reg_key, 10, 3600);
    if ($reg_wait === 0) { sec_rl_hit($pdo, 'register', $reg_key); }
    $input = [
        'student_number' => trim($_POST['student_number'] ?? ''),
        'first_name'     => properCase(trim($_POST['first_name'] ?? '')),
        'middle_name'    => properCase(trim($_POST['middle_name'] ?? '')),
        'last_name'      => properCase(trim($_POST['last_name'] ?? '')),
        'email'          => trim($_POST['email'] ?? ''),
        'password'       => $_POST['password'] ?? '',
        'confirm'        => $_POST['confirm_password'] ?? '',
        'course_id'      => (int)($_POST['course_id'] ?? 0),
        'batch_year'     => (int)($_POST['batch_year'] ?? 0),
    ];

    if ($reg_wait > 0) {
        $error = 'Too many registration attempts. Please try again in ' . sec_wait_text($reg_wait) . '.';
    }
    $required_check = $input;
    unset($required_check['middle_name']); // optional field, must not block registration
    if ($error !== '') {
        // rate limited: nothing else to check
    } elseif (in_array('', array_map('strval', $required_check), true)) {
        $error = 'Please fill in all required fields.';
    } elseif (!preg_match('/^[0-9]{11}$/', $input['student_number'])) {
        $error = 'Student number must be exactly 11 digits (numbers only).';
    } elseif (email_check_problem($input['email'])) {
        $error = 'Please enter a real email address that can receive mail.';
    } elseif (strlen($input['password']) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($input['password'] !== $input['confirm']) {
        $error = 'Passwords do not match.';
    } elseif ($input['batch_year'] < 1990 || $input['batch_year'] > (int)date('Y')) {
        $error = 'Please enter a valid batch year.';
    } else {
        $check = $pdo->prepare("
            SELECT
                (SELECT COUNT(*) FROM alumni WHERE student_number = ?) AS sn_exists,
                (SELECT COUNT(*) FROM users  WHERE email = ?)          AS em_exists
        ");
        $check->execute([$input['student_number'], $input['email']]);
        $exists = $check->fetch(PDO::FETCH_ASSOC);

        if ($exists['sn_exists']) {
            $error = 'Student number is already registered.';
        } elseif ($exists['em_exists']) {
            $error = 'Email address is already in use.';
        } else {
            try {
                $pdo->beginTransaction();

                $qr_token = bin2hex(random_bytes(32));

                $pdo->prepare("
                    INSERT INTO alumni
                        (student_number, first_name, middle_name, last_name, email, course_id, batch_year, qr_token, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')
                ")->execute([
                    $input['student_number'], $input['first_name'], $input['middle_name'], $input['last_name'],
                    $input['email'], $input['course_id'], $input['batch_year'], $qr_token,
                ]);
                $alumni_id = $pdo->lastInsertId();

                $hashed = password_hash($input['password'], PASSWORD_BCRYPT);

                $pdo->prepare("
                    INSERT INTO users (alumni_id, email, password_hash, role, is_active)
                    VALUES (?, ?, ?, 'alumni', 1)
                ")->execute([$alumni_id, $input['email'], $hashed]);
                $user_id = $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO qr_tokens (alumni_id, token, purpose, status)
                    VALUES (?, ?, 'general', 'active')
                ")->execute([$alumni_id, $qr_token]);

                log_action($pdo, 'alumni', (int)$alumni_id, 'INSERT', null,
                    ['student_number' => $input['student_number'], 'email' => $input['email']], (int)$user_id);

                $pdo->commit();
                header('Location: login.php?registered=1');
                exit;

            } catch (Exception $e) {
                $pdo->rollBack();
                error_log($e->getMessage());
                $error = 'Something went wrong. Please try again.';
            }
        }
    }
}

$courses = $pdo->query("SELECT id, code, name, department FROM courses WHERE is_active = 1 ORDER BY code ASC")
               ->fetchAll(PDO::FETCH_ASSOC);
$years   = range((int)date('Y'), 1990);
$shs_courses     = array_values(array_filter($courses, fn($c) => ($c['department'] ?? '') === 'Senior High School'));
$college_courses = array_values(array_filter($courses, fn($c) => ($c['department'] ?? '') !== 'Senior High School'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sign Up — Alumni Tracer System</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: 'Plus Jakarta Sans', sans-serif;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #0a0a1a;
    position: relative;
    overflow-x: hidden;
    overflow-y: auto;
    padding: 24px 16px;
}

.bg-photo {
    position: fixed;
    inset: 0;
    background-image:
        linear-gradient(135deg, rgba(10, 13, 36, 0.72), rgba(17, 26, 58, 0.72)),
        url('assets/img/bg.jpg');
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    background-color: #1e1b6e;
    filter: brightness(.85) saturate(0.9);
    z-index: 0;
}

/* ── Glass Card ── */
.glass-wrap {
    position: relative; z-index: 10;
    width: 100%; max-width: 520px;
}

.glass-card {
    background: rgba(255,255,255,0.22);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border: 1.5px solid rgba(255,255,255,0.3);
    border-radius: 24px;
    padding: 30px 40px 26px;
    box-shadow: 0 8px 40px rgba(0,0,0,0.2);
}

/* ── Logo ── */
.logo-circle-fallback {
    width: 64px; height: 64px; border-radius: 50%;
    background: linear-gradient(135deg, #1e1b6e, #c0392b);
    display: flex; align-items: center; justify-content: center;
    margin: 0 auto 10px;
    box-shadow: 0 4px 16px rgba(0,0,0,0.15);
}
.logo-circle-fallback svg { width: 30px; height: 30px; color: #fff; }
.logo-circle {
    width: 72px; height: 72px; border-radius: 50%;
    background: #fff; overflow: hidden; margin: 0 auto 10px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.15);
    border: 3px solid rgba(255,255,255,0.6);
}
.logo-circle img { width: 100%; height: 100%; object-fit: cover; }

.card-title {
    font-size: 22px; font-weight: 800;
    color: #fff; text-align: center;
    margin-bottom: 4px; text-shadow: 0 1px 6px rgba(0,0,0,.35);
}
.card-sub {
    text-align: center; font-size: 13px; color: rgba(255,255,255,.88);
    margin-bottom: 18px;
}

/* ── Alert ── */
.alert {
    padding: 10px 14px; border-radius: 10px;
    font-size: 13px; font-weight: 500;
    margin-bottom: 16px;
    display: flex; align-items: center; gap: 8px;
}
.alert-error   { background: #fdecea; border: 1px solid #f5c6c6; color: #7b1a0f; }
.alert-success { background: #e8f5e9; border: 1px solid #a5d6a7; color: #1b5e20; }

/* ── Form rows ── */
.form-row {
    display: grid; grid-template-columns: 1fr 1fr;
    gap: 12px; margin-bottom: 12px; align-items: start;
}
.form-group { margin-bottom: 12px; }

/* ── Inputs ── */
.input-pill {
    width: 100%;
    padding: 11px 40px 11px 18px;
    background: rgba(255,255,255,0.7);
    border: 1.5px solid rgba(255,255,255,0.5);
    border-radius: 999px;
    font-size: 14px;
    font-family: 'Plus Jakarta Sans', sans-serif;
    color: #1a1a2e;
    outline: none;
    transition: border-color .2s, background .2s, box-shadow .2s;
}
.input-pill::placeholder { color: #5f6675; font-size: 13.5px; }
.input-pill:focus {
    background: rgba(255,255,255,0.92);
    border-color: #1e1b6e;
    box-shadow: 0 0 0 3px rgba(30,27,110,0.08);
}
select.input-pill {
    appearance: none;
    -webkit-appearance: none;
    padding-right: 44px;
    cursor: pointer;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23888' stroke-width='2'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 16px center;
}

.input-wrap { position: relative; }
.input-icon {
    position: absolute; right: 16px; top: 50%;
    transform: translateY(-50%);
    color: #bbb; width: 16px; height: 16px;
    pointer-events: none;
}
.toggle-pw {
    position: absolute; right: 14px; top: 50%;
    transform: translateY(-50%);
    background: none; border: none;
    cursor: pointer; color: #aaa; padding: 0;
    display: flex; align-items: center;
}
.toggle-pw:hover { color: #1e1b6e; }
.toggle-pw svg { width: 16px; height: 16px; }

/* ── Password strength ── */
.strength-row {
    display: flex; align-items: center; gap: 10px;
    margin: -2px 8px 14px;
}
.strength-bar {
    flex: 1; height: 5px; background: rgba(255,255,255,.35);
    border-radius: 2px; overflow: hidden;
}
.strength-fill {
    height: 100%; width: 0;
    border-radius: 2px;
    transition: width .3s, background .3s;
}
.strength-label {
    font-size: 11px; font-weight: 700;
    min-width: 76px; text-align: right;
    color: rgba(255,255,255,.85);
}
.pw-hint { font-size: 11px; color: #9ca3af; margin: -6px 8px 14px; }

/* ── Register button ── */
.btn-register {
    width: 100%; padding: 14px;
    background: #6a0dad;
    color: #fff; border: none;
    border-radius: 999px;
    font-size: 15px; font-weight: 700;
    font-family: 'Plus Jakarta Sans', sans-serif;
    cursor: pointer;
    margin-top: 4px; margin-bottom: 14px;
    box-shadow: 0 6px 16px rgba(106,13,173,.25);
    transition: opacity .2s, transform .1s;
    letter-spacing: .3px;
}
.btn-register:hover  { opacity: .9; }
.btn-register:active { transform: scale(.98); }

/* ── Footer ── */
.card-footer {
    text-align: center;
    font-size: 13px; color: rgba(255,255,255,.9);
}
.card-footer a {
    color: #fff; font-weight: 700;
    text-decoration: none;
}
.card-footer a:hover { text-decoration: underline; }

.section-label {
    font-size: 11px; font-weight: 700;
    text-transform: uppercase; letter-spacing: .07em;
    color: rgba(255,255,255,.9); margin-bottom: 8px; margin-top: 14px; text-shadow: 0 1px 4px rgba(0,0,0,.35);
    padding-left: 8px;
}

@media (max-width: 480px) {
    .glass-card { padding: 24px 18px 20px; }
    .form-row   { grid-template-columns: 1fr; }
}
</style>
</head>
<body>

<div class="bg-photo"></div>

<div class="glass-wrap">
    <div class="glass-card">

        <!-- Logo -->
        <div class="logo-circle">
            <img src="assets/img/logo.png" alt="ACC College Tacloban City">
        </div>

        <h2 class="card-title">Sign Up</h2>
        <p class="card-sub">Create your alumni account</p>

        <?php if ($error): ?>
        <div class="alert alert-error">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12" y2="16.5"/>
            </svg>
            <?= htmlspecialchars($error) ?>
        </div>
        <?php endif; ?>

        <form method="POST" novalidate>

            <!-- Personal Info -->
            <p class="section-label" style="margin-top:0;">Personal Information</p>

            <div class="form-row">
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="text" name="first_name"
                               placeholder="First Name"
                               value="<?= htmlspecialchars($input['first_name'] ?? '') ?>" required>
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="text" name="middle_name"
                               placeholder="Middle Name (optional)"
                               value="<?= htmlspecialchars($input['middle_name'] ?? '') ?>">
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="text" name="last_name"
                               placeholder="Last Name"
                               value="<?= htmlspecialchars($input['last_name'] ?? '') ?>" required>
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="text" name="student_number"
                               inputmode="numeric" pattern="[0-9]{11}" minlength="11" maxlength="11"
                               title="Enter exactly 11 digits, numbers only"
                               placeholder="Student Number (11 digits)"
                               oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,11)"
                               value="<?= htmlspecialchars($input['student_number'] ?? '') ?>" required>
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                    </div>
                </div>
            </div>

            <!-- Academic Info -->
            <p class="section-label">Academic Information</p>

            <div class="form-row">
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <select class="input-pill" name="course_id" required>
                            <option value="">Course / Strand</option>
                            <?php foreach ([['College', $college_courses], ['Senior High School', $shs_courses]] as [$grp, $list]): if (!$list) continue; ?>
                            <optgroup label="<?= $grp ?>">
                                <?php foreach ($list as $c): ?>
                                <option value="<?= $c['id'] ?>"
                                    <?= ($input['course_id'] ?? 0) == $c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['code']) ?>
                                </option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <select class="input-pill" name="batch_year" required>
                            <option value="">Batch Year</option>
                            <?php foreach ($years as $y): ?>
                                <option value="<?= $y ?>"
                                    <?= ($input['batch_year'] ?? 0) == $y ? 'selected' : '' ?>>
                                    <?= $y ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Account Info -->
            <p class="section-label">Account Information</p>

            <div class="form-group">
                <div class="input-wrap">
                    <input class="input-pill" type="email" name="email"
                           placeholder="Email Address"
                           value="<?= htmlspecialchars($input['email'] ?? '') ?>"
                           required autocomplete="email">
                    <svg class="input-icon" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                        <polyline points="22,6 12,13 2,6"/>
                    </svg>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="password" id="pw"
                               name="password" placeholder="Password"
                               required autocomplete="new-password"
                               oninput="checkStr(this.value)"
                               style="padding-right:44px;">
                        <button type="button" class="toggle-pw" onclick="togglePw('pw','pwi')">
                            <svg id="pwi" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <div class="input-wrap">
                        <input class="input-pill" type="password" id="cpw"
                               name="confirm_password" placeholder="Confirm Password"
                               required autocomplete="new-password"
                               style="padding-right:44px;">
                        <button type="button" class="toggle-pw" onclick="togglePw('cpw','cpwi')">
                            <svg id="cpwi" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>

            <div class="strength-row">
                <div class="strength-bar"><div class="strength-fill" id="str-fill"></div></div>
                <span class="strength-label" id="str-label">Password strength</span>
            </div>

            <button type="submit" class="btn-register">Register</button>

        </form>

        <div class="card-footer">
            Already have an account? <a href="login.php">Login</a>
        </div>

    </div>
</div>

<script>
function togglePw(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon  = document.getElementById(iconId);
    const show  = input.type === 'password';
    input.type  = show ? 'text' : 'password';
    icon.innerHTML = show
        ? `<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
           <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
           <line x1="1" y1="1" x2="23" y2="23"/>`
        : `<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
           <circle cx="12" cy="12" r="3"/>`;
}

function checkStr(val) {
    let score = 0;
    if (val.length >= 8)           score++;
    if (/[A-Z]/.test(val))         score++;
    if (/[0-9]/.test(val))         score++;
    if (/[^A-Za-z0-9]/.test(val))  score++;

    const levels = [
        { w:'0%',   c:'transparent', t:'' },
        { w:'25%',  c:'#e53935',     t:'Weak' },
        { w:'50%',  c:'#fb8c00',     t:'Fair' },
        { w:'75%',  c:'#fdd835',     t:'Good' },
        { w:'100%', c:'#43a047',     t:'Strong' },
    ];
    const fill  = document.getElementById('str-fill');
    const label = document.getElementById('str-label');
    fill.style.width           = levels[score].w;
    fill.style.backgroundColor = levels[score].c;
    label.textContent          = levels[score].t || 'Password strength';
    label.style.color          = levels[score].t ? levels[score].c : 'rgba(255,255,255,.85)';
}
</script>
</body>
</html>