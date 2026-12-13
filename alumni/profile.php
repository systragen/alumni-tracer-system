<?php
// alumni/profile.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../email_check.php';
guard('alumni');

$active_page = 'profile';
$alumni_id   = $_SESSION['alumni_id'];
$msg = ''; $msg_type = '';

// ── Handle POST ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_ok()) {
        $msg = 'Your session expired. Please reload the page and try again.'; $msg_type = 'error';
        $action = '';
    }

    if ($action === 'upload_photo') {
        if (empty($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
            $msg = 'Please choose a photo to upload.';
            $msg_type = 'error';
        } else {
            $file = $_FILES['profile_photo'];
            $max_size = 3 * 1024 * 1024; // 3MB

            if ($file['size'] > $max_size) {
                $msg = 'Photo is too large. Maximum size is 3MB.';
                $msg_type = 'error';
            } else {
                // Verify it's actually an image, not just a renamed file
                $info = @getimagesize($file['tmp_name']);
                $allowed_types = [
                    IMAGETYPE_JPEG => 'jpg',
                    IMAGETYPE_PNG  => 'png',
                    IMAGETYPE_WEBP => 'webp',
                ];

                if ($info === false || !isset($allowed_types[$info[2]])) {
                    $msg = 'Please upload a valid JPG, PNG, or WEBP image.';
                    $msg_type = 'error';
                } else {
                    $ext = $allowed_types[$info[2]];
                    $new_filename = 'alumni_' . $alumni_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $upload_dir = __DIR__ . '/../assets/uploads/profiles/';
                    $upload_path = $upload_dir . $new_filename;

                    if (!is_dir($upload_dir)) {
                        @mkdir($upload_dir, 0755, true);
                    }

                    if (move_uploaded_file($file['tmp_name'], $upload_path)) {
                        // Remove the old photo file, if one exists
                        $old = $pdo->prepare("SELECT profile_photo FROM alumni WHERE id = ?");
                        $old->execute([$alumni_id]);
                        $old_photo = $old->fetchColumn();
                        if ($old_photo && file_exists($upload_dir . $old_photo)) {
                            @unlink($upload_dir . $old_photo);
                        }

                        $pdo->prepare("UPDATE alumni SET profile_photo = ? WHERE id = ?")
                            ->execute([$new_filename, $alumni_id]);

                        $msg = 'Profile photo updated!';
                        $msg_type = 'success';
                    } else {
                        $msg = 'Failed to save the uploaded photo. Please try again.';
                        $msg_type = 'error';
                    }
                }
            }
        }
    }

    if ($action === 'update_profile') {
        $first_name = properCase(trim($_POST['first_name'] ?? ''));
        $middle_name = properCase(trim($_POST['middle_name'] ?? ''));
        $last_name  = properCase(trim($_POST['last_name']  ?? ''));
        $email      = trim($_POST['email']       ?? '');

        if (empty($first_name) || empty($last_name) || empty($email)) {
            $msg = 'Please fill in all required fields.'; $msg_type = 'error';
        } elseif (email_check_problem($email)) {
            $msg = 'Please enter a real email address that can receive mail.'; $msg_type = 'error';
        } else {
            // Changing the email changes how the account is recovered, so ask for the current password first.
            $cur = $pdo->prepare("SELECT email FROM alumni WHERE id=?");
            $cur->execute([$alumni_id]);
            $email_changed = strcasecmp((string)$cur->fetchColumn(), $email) !== 0;
            $pw_ok = true;
            if ($email_changed) {
                $pwq = $pdo->prepare("SELECT password_hash FROM users WHERE alumni_id=?");
                $pwq->execute([$alumni_id]);
                $hash = $pwq->fetchColumn();
                $pw_ok = $hash && password_verify((string)($_POST['email_password'] ?? ''), $hash);
            }
            if (!$pw_ok) {
                $msg = 'To change your email, please enter your current password.'; $msg_type = 'error';
            } else {
                $chk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM alumni WHERE email=? AND id!=?) + (SELECT COUNT(*) FROM users WHERE email=? AND (alumni_id IS NULL OR alumni_id!=?))");
                $chk->execute([$email, $alumni_id, $email, $alumni_id]);
                if ($chk->fetchColumn() > 0) {
                    $msg = 'Email is already in use by another account.'; $msg_type = 'error';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $pdo->prepare("UPDATE alumni SET first_name=?, middle_name=?, last_name=?, email=? WHERE id=?")
                            ->execute([$first_name, $middle_name, $last_name, $email, $alumni_id]);

                        $user_update = $pdo->prepare("UPDATE users SET email=? WHERE id=? AND alumni_id=?");
                        $user_update->execute([$email, $_SESSION['user_id'], $alumni_id]);
                        if ($email_changed && $user_update->rowCount() !== 1) {
                            throw new RuntimeException('The linked login account email was not updated.');
                        }

                        log_action($pdo, 'alumni', (int)$alumni_id, 'UPDATE', null,
                            ['first_name'=>$first_name,'middle_name'=>$middle_name,'last_name'=>$last_name,'email'=>$email]);
                        $pdo->commit();

                        $_SESSION['full_name'] = trim($first_name . ' ' . ($middle_name ? $middle_name . ' ' : '') . $last_name);
                        $_SESSION['email']     = $email;
                        $msg = 'Profile updated successfully!'; $msg_type = 'success';
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('Alumni profile update failed: ' . $e->getMessage());
                        $msg = 'Could not update your profile. Please try again.';
                        $msg_type = 'error';
                    }
                }
            }
        }
    }

    if ($action === 'remove_photo') {
        $old = $pdo->prepare("SELECT profile_photo FROM alumni WHERE id = ?");
        $old->execute([$alumni_id]);
        $old_photo = $old->fetchColumn();
        if ($old_photo) {
            $old_path = __DIR__ . '/../assets/uploads/profiles/' . $old_photo;
            if (is_file($old_path)) @unlink($old_path);
        }
        $pdo->prepare("UPDATE alumni SET profile_photo = NULL WHERE id = ?")->execute([$alumni_id]);
        $msg = 'Profile photo removed.'; $msg_type = 'success';
    }

    if ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password']     ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE alumni_id=?");
        $stmt->execute([$alumni_id]);
        $u = $stmt->fetch();

        if (!$u || !password_verify($current, $u['password_hash'])) {
            $msg = 'Current password is incorrect.'; $msg_type = 'error';
        } elseif (strlen($new) < 8) {
            $msg = 'New password must be at least 8 characters.'; $msg_type = 'error';
        } elseif ($new !== $confirm) {
            $msg = 'Passwords do not match.'; $msg_type = 'error';
        } else {
            $pdo->prepare("UPDATE users SET password_hash=? WHERE alumni_id=?")
                ->execute([password_hash($new, PASSWORD_BCRYPT), $alumni_id]);
            session_regenerate_id(true); // new session id after a password change
            log_action($pdo, 'users', (int)$_SESSION['user_id'], 'UPDATE', null, ['password'=>'changed']);
            $msg = 'Password changed successfully!'; $msg_type = 'success';
        }
    }
}

// ── Fetch data ──
$stmt = $pdo->prepare("
    SELECT a.*, c.code AS course_code, c.name AS course_name
    FROM alumni a LEFT JOIN courses c ON c.id=a.course_id
    WHERE a.id=?
");
$stmt->execute([$alumni_id]);
$alumni = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

if (!empty($alumni)) {
    $_SESSION['course_code'] = $alumni['course_code'] ?? '';
    $_SESSION['batch_year']  = $alumni['batch_year']  ?? '';
}

$emp_count = $pdo->prepare("SELECT COUNT(*) FROM employment WHERE alumni_id=?");
$emp_count->execute([$alumni_id]);
$emp_total = $emp_count->fetchColumn();

$srv_count = $pdo->prepare("SELECT COUNT(*) FROM surveys WHERE alumni_id=?");
$srv_count->execute([$alumni_id]);
$srv_total = $srv_count->fetchColumn();

$survey_this_year_check = $pdo->prepare("SELECT COUNT(*) FROM surveys WHERE alumni_id=? AND survey_year=?");
$survey_this_year_check->execute([$alumni_id, date('Y')]);
$survey_this_year = $survey_this_year_check->fetchColumn() > 0;

$full_name = $_SESSION['full_name'] ?? 'Alumni';
$initials  = strtoupper(
    substr($alumni['first_name'] ?? 'A', 0, 1) .
    substr($alumni['middle_name'] ?? 'A', 0, 1) .
    substr($alumni['last_name']  ?? 'A', 0, 1)
);
?>
<?php
$page_title = "My Profile";
ob_start(); ?>
<style>
.main { margin-left: var(--sidebar-w); flex: 1; display: flex; flex-direction: column; min-height: 100vh; }

.btn-outline-white:hover { background: rgba(255,255,255,.2); }

.stats-grid {
    display: grid; grid-template-columns: repeat(4,1fr);
    gap: 16px; margin-bottom: 22px;
}

.stat-card {
    background: var(--white); border-radius: var(--card-radius);
    padding: 18px 16px; display: flex; align-items: center; gap: 12px;
    box-shadow: var(--shadow);
    transition: transform .2s, box-shadow .2s;
}

.stat-card:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(30,27,110,.12); }

.stat-icon {
    width: 46px; height: 46px; border-radius: 12px;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}

.stat-icon svg { width: 22px; height: 22px; }

.icon-blue  { background: var(--blue-bg);  color: var(--blue);  }

.icon-green { background: var(--green-bg); color: var(--green); }

.icon-red   { background: var(--red-bg);   color: var(--red);   }

.icon-amber { background: var(--amber-bg); color: var(--amber); }

.stat-label { font-size: 11px; color: var(--text-light); font-weight: 500; }

.stat-value { font-size: 20px; font-weight: 800; color: var(--text-dark); line-height: 1.1; margin-top: 2px; }

.stat-sub   { font-size: 11px; margin-top: 1px; }

.sub-green  { color: var(--green); font-weight: 600; }

.sub-red    { color: var(--red);   font-weight: 600; }

.main-grid {
    display: grid; grid-template-columns: 2fr 1fr;
    gap: 18px; margin-bottom: 20px;
}

.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }

.form-group { display: flex; flex-direction: column; margin-bottom: 14px; }

.form-label { font-size: 12px; font-weight: 600; color: var(--text-mid); margin-bottom: 5px; }

.input-field {
    padding: 9px 13px; border: 1.5px solid #e4e6ec; border-radius: 9px;
    font-size: 13px; color: var(--text-dark);
    font-family: 'Plus Jakarta Sans', sans-serif;
    transition: border-color .2s, box-shadow .2s; background: #fff; width: 100%;
}

.input-field:focus {
    outline: none; border-color: var(--blue);
    box-shadow: 0 0 0 3px rgba(30,27,110,.08);
}

.btn-primary:hover { opacity: .85; }

.btn-secondary:hover { background: #e4e6ec; }

.btn-full { width: 100%; }

.btn-sm { padding: 7px 14px; font-size: 12px; }

.alert {
    padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 500;
    margin-bottom: 14px; display: flex; align-items: center; gap: 8px;
}

@media (max-width: 1100px) {
    .stats-grid { grid-template-columns: repeat(2,1fr); }
    .main-grid  { grid-template-columns: 1fr; }
    .form-row   { grid-template-columns: 1fr; }
}

@media (max-width: 768px) {
    .sidebar { transform: translateX(-100%); }
    .sidebar.open { transform: translateX(0); box-shadow: 4px 0 32px rgba(0,0,0,.25); }
    .sidebar-overlay.show { display: block; }
    .sidebar-close { display: block; }
    .main { margin-left: 0; }
    .hamburger { display: block; }
    .topbar { padding: 0 16px; }
    .content { padding: 16px; }
    .welcome-actions { display: none; }
    .stats-grid { grid-template-columns: 1fr 1fr; gap: 10px; }
    .form-row   { grid-template-columns: 1fr; }
}

@media (max-width: 480px) {
    .stats-grid { grid-template-columns: 1fr; }
}
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <!-- Alert -->
        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>" style="margin-bottom:18px;">
            <?php if ($msg_type === 'success'): ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="20 6 9 17 4 12"/>
                </svg>
            <?php else: ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12" y2="16.5"/>
                </svg>
            <?php endif; ?>
            <?= htmlspecialchars($msg) ?>
        </div>
        <?php endif; ?>

        <!-- ── WELCOME BANNER ── -->
        <div class="welcome-banner">
            <div class="welcome-avatar"><?= avatarHtml($alumni['profile_photo'] ?? null, $initials) ?></div>
            <div class="welcome-text">
                <h2><?= htmlspecialchars($alumni['first_name'] ?? $full_name) ?>'s Profile 👤</h2>
                <p>
                    <?= htmlspecialchars($alumni['course_name'] ?? '') ?>
                    · Batch <?= $alumni['batch_year'] ?? '' ?>
                    · <?= htmlspecialchars($alumni['student_number'] ?? '') ?>
                </p>
            </div>
        </div>

        <!-- ── STAT CARDS ── -->
        <div class="stats-grid">

            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                        <circle cx="12" cy="7" r="4"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Student No.</div>
                    <div class="stat-value" style="font-size:15px;margin-top:3px;">
                        <?= htmlspecialchars($alumni['student_number'] ?? '—') ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">ID Number</div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
                        <path d="M6 12v5c3 3 9 3 12 0v-5"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Course</div>
                    <div class="stat-value" style="font-size:16px;margin-top:3px;">
                        <?= htmlspecialchars($alumni['course_code'] ?? '—') ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">Batch <?= $alumni['batch_year'] ?? '' ?></div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon icon-green">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/>
                        <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Jobs Logged</div>
                    <div class="stat-value"><?= $emp_total ?></div>
                    <div class="stat-sub" style="color:var(--text-light);">Employment records</div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= ($alumni['status'] ?? '') === 'active' ? 'icon-green' : 'icon-red' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Account Status</div>
                    <div class="stat-value" style="font-size:16px;margin-top:3px;">
                        <?= ucfirst($alumni['status'] ?? 'Active') ?>
                    </div>
                    <div class="stat-sub <?= ($alumni['status'] ?? '') === 'active' ? 'sub-green' : 'sub-red' ?>">
                        <?= ($alumni['status'] ?? '') === 'active' ? '● Active account' : '● Inactive' ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- ── MAIN TWO-COLUMN GRID ── -->
        <div class="main-grid">

            <!-- LEFT: Edit Profile + Change Password -->
            <div style="display:flex;flex-direction:column;gap:18px;">

                <!-- Edit Profile -->
                <div class="card">
                    <div class="card-head">
                        <h3>Edit Profile Information</h3>
                        <span class="chip chip-blue">Personal Info</span>
                    </div>
                    <form method="POST" style="padding:20px 22px;">
                        <input type="hidden" name="action" value="update_profile">
                        <?= csrf_field() ?>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">First Name *</label>
                                <input class="input-field" type="text" name="first_name"
                                       value="<?= htmlspecialchars($alumni['first_name'] ?? '') ?>"
                                       placeholder="First Name" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Middle Name</label>
                                <input class="input-field" type="text" name="middle_name"
                                       value="<?= htmlspecialchars($alumni['middle_name'] ?? '') ?>"
                                       placeholder="Middle Name (optional)">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Last Name *</label>
                                <input class="input-field" type="text" name="last_name"
                                       value="<?= htmlspecialchars($alumni['last_name'] ?? '') ?>"
                                       placeholder="Last Name" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Email Address *</label>
                                <input class="input-field" type="email" name="email"
                                       value="<?= htmlspecialchars($alumni['email'] ?? '') ?>"
                                       placeholder="your@email.com" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Current Password <span style="font-weight:400;color:var(--text-light);">(only needed if you change your email)</span></label>
                            <input class="input-field" type="password" name="email_password" autocomplete="current-password" placeholder="Current password">
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Student Number</label>
                                <input class="input-field" type="text"
                                       value="<?= htmlspecialchars($alumni['student_number'] ?? '') ?>"
                                       readonly style="background:#f9fafb;color:var(--text-light);cursor:not-allowed;">
                                <small style="font-size:11px;color:var(--text-light);margin-top:3px;display:block;">Cannot be changed</small>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Batch Year</label>
                                <input class="input-field" type="text"
                                       value="<?= htmlspecialchars($alumni['batch_year'] ?? '') ?>"
                                       readonly style="background:#f9fafb;color:var(--text-light);cursor:not-allowed;">
                                <small style="font-size:11px;color:var(--text-light);margin-top:3px;display:block;">Cannot be changed</small>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Course</label>
                                <input class="input-field" type="text"
                                       value="<?= htmlspecialchars(($alumni['course_code'] ?? '') . ' — ' . ($alumni['course_name'] ?? '')) ?>"
                                       readonly style="background:#f9fafb;color:var(--text-light);cursor:not-allowed;">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Member Since</label>
                                <input class="input-field" type="text"
                                       value="<?= !empty($alumni['created_at']) ? date('F Y', strtotime($alumni['created_at'])) : '—' ?>"
                                       readonly style="background:#f9fafb;color:var(--text-light);cursor:not-allowed;">
                            </div>
                        </div>

                        <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:10px;border-top:1px solid #f0f2f5;margin-top:2px;">
                            <button type="reset" class="btn-secondary btn-sm">Reset</button>
                            <button type="submit" class="btn-primary btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="13" height="13">
                                    <polyline points="20 6 9 17 4 12"/>
                                </svg>
                                Save Changes
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Change Password -->
                <div class="card">
                    <div class="card-head">
                        <h3>Change Password</h3>
                        <span class="chip chip-amber">Security</span>
                    </div>
                    <form method="POST" style="padding:20px 22px;">
                        <input type="hidden" name="action" value="change_password">
                        <?= csrf_field() ?>

                        <div class="form-group">
                            <label class="form-label">Current Password *</label>
                            <div style="position:relative;">
                                <input class="input-field" type="password" id="cur-pw" name="current_password"
                                       placeholder="Enter current password" style="padding-right:42px;" required>
                                <button type="button" onclick="togglePw('cur-pw','cur-icon')"
                                        style="position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-light);">
                                    <svg id="cur-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                        <circle cx="12" cy="12" r="3"/>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">New Password * (min 8 chars)</label>
                                <div style="position:relative;">
                                    <input class="input-field" type="password" id="new-pw" name="new_password"
                                           placeholder="New password" style="padding-right:42px;"
                                           oninput="checkStrength(this.value)" required>
                                    <button type="button" onclick="togglePw('new-pw','new-icon')"
                                            style="position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-light);">
                                        <svg id="new-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                            <circle cx="12" cy="12" r="3"/>
                                        </svg>
                                    </button>
                                </div>
                                <div style="height:4px;background:#e8eaf0;border-radius:2px;overflow:hidden;margin-top:6px;">
                                    <div id="str-fill" style="height:100%;width:0;border-radius:2px;transition:width .3s,background .3s;"></div>
                                </div>
                                <span id="str-label" style="font-size:11px;font-weight:600;display:block;margin-top:2px;"></span>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Confirm New Password *</label>
                                <div style="position:relative;">
                                    <input class="input-field" type="password" id="con-pw" name="confirm_password"
                                           placeholder="Re-enter password" style="padding-right:42px;" required>
                                    <button type="button" onclick="togglePw('con-pw','con-icon')"
                                            style="position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--text-light);">
                                        <svg id="con-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                            <circle cx="12" cy="12" r="3"/>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:10px;border-top:1px solid #f0f2f5;margin-top:2px;">
                            <button type="reset" class="btn-secondary btn-sm"
                                    onclick="document.getElementById('str-fill').style.width='0';document.getElementById('str-label').textContent='';">
                                Clear
                            </button>
                            <button type="submit" class="btn-primary btn-sm">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="13" height="13">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                </svg>
                                Change Password
                            </button>
                        </div>
                    </form>
                </div>

            </div><!-- end left col -->

            <!-- RIGHT: Profile Summary + Quick Links -->
            <div style="display:flex;flex-direction:column;gap:18px;">

                <!-- Profile Summary — mirrors QR card -->
                <div class="card">
                    <div class="card-head">
                        <h3>Profile Summary</h3>
                        <span class="chip <?= ($alumni['status'] ?? '') === 'active' ? 'chip-green' : 'chip-gray' ?>">
                            <?= ucfirst($alumni['status'] ?? 'active') ?>
                        </span>
                    </div>

                    <!-- Avatar block — mirrors qr-wrap -->
                    <div style="display:flex;flex-direction:column;align-items:center;padding:22px 20px 16px;gap:10px;">
                        <div style="width:80px;height:80px;border-radius:50%;overflow:hidden;
                                    background:var(--sidebar-bg);color:#fff;
                                    font-size:28px;font-weight:800;
                                    display:flex;align-items:center;justify-content:center;
                                    box-shadow:0 4px 16px rgba(30,27,110,.2);">
                            <?= avatarHtml($alumni['profile_photo'] ?? null, $initials) ?>
                        </div>

                        <form method="POST" enctype="multipart/form-data" id="photo-form" style="margin:0;">
                            <input type="hidden" name="action" value="upload_photo">
                            <?= csrf_field() ?>
                            <input type="file" name="profile_photo" id="photo-input" accept="image/jpeg,image/png,image/webp" style="display:none;" onchange="document.getElementById('photo-form').submit();">
                            <button type="button" class="btn-secondary btn-sm" onclick="document.getElementById('photo-input').click();">
                                <?= !empty($alumni['profile_photo']) ? 'Change Photo' : 'Upload Photo' ?>
                            </button>
                        </form>
                        <span style="font-size:10px;color:var(--text-light);">JPG, PNG, or WEBP — max 3MB</span>

                        <div style="text-align:center;">
                            <h4 style="font-size:15px;font-weight:800;color:var(--text-dark);">
                                <?= htmlspecialchars($full_name) ?>
                            </h4>
                            <p style="font-size:12px;color:var(--text-light);margin-top:4px;">
                                <?= htmlspecialchars($alumni['email'] ?? '') ?>
                            </p>
                            <p style="font-size:11px;color:var(--text-light);margin-top:3px;">
                                Member since <?= !empty($alumni['created_at']) ? date('F Y', strtotime($alumni['created_at'])) : '—' ?>
                            </p>
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:center;">
                            <span class="chip chip-blue"><?= htmlspecialchars($alumni['course_code'] ?? '') ?></span>
                            <span class="chip chip-gray">Batch <?= $alumni['batch_year'] ?? '' ?></span>
                        </div>
                    </div>

                    <!-- Divider -->
                    <div style="border-top:1px solid #f0f2f5;"></div>

                    <!-- Info rows — mirrors dashboard employment/history rows -->
                    <?php $rows = [
                        ['📋', 'Student No.',  $alumni['student_number'] ?? '—'],
                        ['🎓', 'Course',       ($alumni['course_code'] ?? '') . ' — ' . ($alumni['course_name'] ?? '')],
                        ['💼', 'Jobs Logged',  $emp_total . ' record' . ($emp_total != 1 ? 's' : '')],
                        ['📝', 'Surveys Done', $srv_total . ' survey'  . ($srv_total != 1 ? 's' : '')],
                    ]; ?>
                    <?php foreach ($rows as $row): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;
                                padding:11px 20px;border-bottom:1px solid #f6f7fb;font-size:13px;">
                        <span style="color:var(--text-light);display:flex;align-items:center;gap:7px;">
                            <span><?= $row[0] ?></span><?= $row[1] ?>
                        </span>
                        <span style="font-weight:600;color:var(--text-dark);text-align:right;max-width:160px;word-break:break-word;">
                            <?= htmlspecialchars($row[2]) ?>
                        </span>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Quick Links — mirrors Download/Print buttons -->
                <div class="card">
                    <div class="card-head"><h3>Quick Links</h3></div>
                    <div style="padding:16px;display:flex;flex-direction:column;gap:9px;">
                        <a href="employment.php" class="btn-primary btn-full btn-sm">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                                <rect x="2" y="7" width="20" height="14" rx="2"/>
                                <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                            </svg>
                            Manage Employment
                        </a>
                        <a href="my_qr.php" class="btn-secondary btn-full btn-sm">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                                <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                                <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                            </svg>
                            My Login QR Code
                        </a>
                        <a href="survey.php" class="btn-secondary btn-full btn-sm">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                <polyline points="14 2 14 8 20 8"/>
                            </svg>
                            <?= !$survey_this_year ? '⚠ Fill Out Survey' : '✓ View Survey' ?>
                        </a>
                    </div>
                </div>

            </div><!-- end right col -->

        </div><!-- end main-grid -->

    </div><!-- end content -->
<?php ob_start(); ?>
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

function checkStrength(val) {
    let score = 0;
    if (val.length >= 8)          score++;
    if (/[A-Z]/.test(val))        score++;
    if (/[0-9]/.test(val))        score++;
    if (/[^A-Za-z0-9]/.test(val)) score++;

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
    label.textContent          = levels[score].t;
    label.style.color          = levels[score].c;
}
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
