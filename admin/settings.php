<?php
// admin/settings.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');

$active_page = 'settings';
$msg = '';
$msg_type = '';

// ── HANDLE ACTIONS ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Add new admin user ──
    if ($action === 'add_user') {
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (!$email || !$password) {
            $msg = 'Please fill in all fields.';
            $msg_type = 'error';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $msg = 'Please enter a valid email address.';
            $msg_type = 'error';
        } elseif (strlen($password) < 8) {
            $msg = 'Password must be at least 8 characters.';
            $msg_type = 'error';
        } else {
            $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $check->execute([$email]);
            if ($check->fetchColumn() > 0) {
                $msg = 'That email is already in use.';
                $msg_type = 'error';
            } else {
                $hashed = password_hash($password, PASSWORD_BCRYPT);
                $pdo->prepare("
                    INSERT INTO users (alumni_id, email, password_hash, role, is_active)
                    VALUES (NULL, ?, ?, 'admin', 1)
                ")->execute([$email, $hashed]);
                $new_id = $pdo->lastInsertId();

                log_action($pdo, 'users', (int)$new_id, 'INSERT', null, ['email' => $email, 'role' => 'admin']);

                $msg = 'Admin account created!';
                $msg_type = 'success';
            }
        }
    }

    // ── Toggle admin account active/inactive ──
    if ($action === 'toggle_user') {
        $id = (int)($_POST['user_id'] ?? 0);
        if ($id === (int)$_SESSION['user_id']) {
            $msg = "You can't deactivate your own account.";
            $msg_type = 'error';
        } else {
            $active_admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
            $target = $pdo->prepare("SELECT is_active FROM users WHERE id = ? AND role = 'admin'");
            $target->execute([$id]);
            $current = $target->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                $msg = 'Admin account not found.';
                $msg_type = 'error';
            } elseif ($current['is_active'] && $active_admins <= 1) {
                $msg = "Can't deactivate the last active admin account.";
                $msg_type = 'error';
            } else {
                $new_status = $current['is_active'] ? 0 : 1;
                $pdo->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$new_status, $id]);
                $msg = $new_status ? 'Admin account reactivated.' : 'Admin account deactivated.';
                $msg_type = 'success';
            }
        }
    }

    // ── Change my own password ──
    if ($action === 'change_password') {
        $current_pw = $_POST['current_password'] ?? '';
        $new_pw     = $_POST['new_password'] ?? '';
        $confirm_pw = $_POST['confirm_password'] ?? '';

        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $hash = $stmt->fetchColumn();

        if (!$current_pw || !$new_pw || !$confirm_pw) {
            $msg = 'Please fill in all password fields.';
            $msg_type = 'error';
        } elseif (!password_verify($current_pw, $hash)) {
            $msg = 'Current password is incorrect.';
            $msg_type = 'error';
        } elseif (strlen($new_pw) < 8) {
            $msg = 'New password must be at least 8 characters.';
            $msg_type = 'error';
        } elseif ($new_pw !== $confirm_pw) {
            $msg = 'New password and confirmation do not match.';
            $msg_type = 'error';
        } else {
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                ->execute([password_hash($new_pw, PASSWORD_BCRYPT), $_SESSION['user_id']]);

            log_action($pdo, 'users', (int)$_SESSION['user_id'], 'UPDATE', null, ['note' => 'password changed by self']);

            $msg = 'Password updated!';
            $msg_type = 'success';
        }
    }
}

// ── Download database backup ──
if (isset($_GET['backup']) && $_GET['backup'] === '1') {
    $filename = 'alumni_tracer_backup_' . date('Y-m-d_His') . '.sql';
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    echo "-- Alumni Tracer System backup\n-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        echo "-- ── Table: {$table} ──\n";
        echo "DROP TABLE IF EXISTS `{$table}`;\n";
        $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
        echo $createRow['Create Table'] . ";\n\n";

        $rows = $pdo->query("SELECT * FROM `{$table}`");
        $rowCount = 0;
        foreach ($rows as $row) {
            $cols = array_map(fn($c) => "`{$c}`", array_keys($row));
            $vals = array_map(function ($v) use ($pdo) {
                return $v === null ? 'NULL' : $pdo->quote($v);
            }, array_values($row));
            echo "INSERT INTO `{$table}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
            $rowCount++;
        }
        if ($rowCount > 0) echo "\n";
    }

    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    exit;
}

// ── FETCH DATA ──────────────────────────────────────────────
$admins = $pdo->query("SELECT * FROM users WHERE role = 'admin' ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);

// System info
$mysql_version = $pdo->query('SELECT VERSION()')->fetchColumn();
$db_size_mb = (float)$pdo->query("
    SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2)
    FROM information_schema.TABLES WHERE table_schema = '" . DB_NAME . "'
")->fetchColumn();

$total_alumni_count = (int)$pdo->query("SELECT COUNT(*) FROM alumni")->fetchColumn();
$total_events_count = (int)$pdo->query("SELECT COUNT(*) FROM events")->fetchColumn();
$total_jobs_count   = (int)$pdo->query("SELECT COUNT(*) FROM job_postings")->fetchColumn();
$total_users_count  = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

function formatBytes(int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return round($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

$uploads_dir = __DIR__ . '/../assets/uploads/profiles/';
$uploads_size = 0;
$uploads_count = 0;
if (is_dir($uploads_dir)) {
    foreach (glob($uploads_dir . '*') as $file) {
        if (is_file($file) && basename($file) !== '.gitkeep' && basename($file) !== '.htaccess') {
            $uploads_size += filesize($file);
            $uploads_count++;
        }
    }
}
?>
<?php
$page_title = "Settings";
$user_role = 'Admin';
ob_start(); ?>
<style>
.settings-section { margin-bottom: 28px; }

.settings-section h3 { font-size: 14px; font-weight: 700; color: var(--text-dark); margin-bottom: 12px; }

.info-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 14px; padding: 20px; }

.info-item { }

.info-label { font-size: 11px; color: var(--text-light); text-transform: uppercase; letter-spacing: .05em; margin-bottom: 4px; }

.info-value { font-size: 18px; font-weight: 800; color: var(--text-dark); }

.settings-form { padding: 20px; max-width: 420px; }

@media (max-width: 640px) { .settings-form { max-width: none; } }
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <!-- ══ SYSTEM INFO ══ -->
        <div class="settings-section">
            <h3>System Info</h3>
            <div class="card">
                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label">PHP Version</div>
                        <div class="info-value"><?= htmlspecialchars(PHP_VERSION) ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">MySQL Version</div>
                        <div class="info-value"><?= htmlspecialchars($mysql_version) ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Database Size</div>
                        <div class="info-value"><?= $db_size_mb ?> MB</div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Uploaded Photos</div>
                        <div class="info-value"><?= $uploads_count ?> <span style="font-size:12px;font-weight:600;color:var(--text-light);">(<?= formatBytes($uploads_size) ?>)</span></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Total Alumni</div>
                        <div class="info-value"><?= number_format($total_alumni_count) ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Total Events</div>
                        <div class="info-value"><?= number_format($total_events_count) ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Job Postings</div>
                        <div class="info-value"><?= number_format($total_jobs_count) ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">User Accounts</div>
                        <div class="info-value"><?= number_format($total_users_count) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ══ DATABASE BACKUP ══ -->
        <div class="settings-section">
            <h3>Database Backup</h3>
            <div class="card">
                <div style="padding:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;">
                    <div>
                        <p style="font-size:13px;color:var(--text-mid);margin-bottom:4px;">Download a full backup of your database — every table, structure and data, as a single .sql file.</p>
                        <p style="font-size:11px;color:var(--text-light);">You can restore it later via phpMyAdmin's Import tool.</p>
                    </div>
                    <a href="?backup=1" class="btn-add">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Download Backup
                    </a>
                </div>
            </div>
        </div>

        <!-- ══ USER ACCOUNTS ══ -->
        <div class="settings-section">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                <h3 style="margin:0;">Admin User Accounts</h3>
                <button class="btn-add" onclick="openModal('add-user-modal')">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Add Admin
                </button>
            </div>
            <div class="card">
                <div class="table-scroll"><table class="data-table">
                    <thead>
                        <tr><th>Email</th><th>Status</th><th>Last Login</th><th>Created</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($admins as $u): ?>
                        <tr>
                            <td>
                                <span class="t-name"><?= htmlspecialchars($u['email']) ?></span>
                                <?php if ((int)$u['id'] === (int)$_SESSION['user_id']): ?>
                                <span class="chip chip-blue" style="margin-left:6px;">You</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="chip <?= $u['is_active'] ? 'chip-green' : 'chip-gray' ?>"><?= $u['is_active'] ? 'Active' : 'Deactivated' ?></span></td>
                            <td class="text-muted"><?= $u['last_login'] ? date('M j, Y g:i A', strtotime($u['last_login'])) : 'Never' ?></td>
                            <td class="text-muted"><?= date('M j, Y', strtotime($u['created_at'])) ?></td>
                            <td>
                                <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                <form method="POST" onsubmit="return confirm('<?= $u['is_active'] ? 'Deactivate' : 'Reactivate' ?> this admin account?');" style="display:inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_user">
                                    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                    <button type="submit" class="<?= $u['is_active'] ? 'btn-danger' : 'btn-secondary' ?> btn-sm">
                                        <?= $u['is_active'] ? 'Deactivate' : 'Reactivate' ?>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        </div>

        <!-- ══ CHANGE PASSWORD ══ -->
        <div class="settings-section">
            <h3>Change My Password</h3>
            <div class="card">
                <form method="POST" class="settings-form">
            <?= csrf_field() ?>
                    <input type="hidden" name="action" value="change_password">
                    <div class="form-group">
                        <label class="form-label">Current Password</label>
                        <input class="input-field" type="password" name="current_password" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">New Password</label>
                        <input class="input-field" type="password" name="new_password" placeholder="Min. 8 characters" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirm New Password</label>
                        <input class="input-field" type="password" name="confirm_password" required>
                    </div>
                    <button type="submit" class="btn-primary">Update Password</button>
                </form>
            </div>
        </div>

    </div>
<?php ob_start(); ?>
<!-- ADD ADMIN MODAL -->
<div class="modal-backdrop" id="add-user-modal">
    <div class="modal">
        <div class="modal-head"><h3>Add Admin Account</h3><button class="modal-close" onclick="closeModal('add-user-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_user">
            <div class="modal-body">
                <div class="form-group"><label class="form-label">Email Address *</label><input class="input-field" type="email" name="email" required></div>
                <div class="form-group"><label class="form-label">Temporary Password *</label><input class="input-field" type="password" name="password" placeholder="Min. 8 characters" required></div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('add-user-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Create Account</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el => {
    el.addEventListener('click', e => { if (e.target === el) el.classList.remove('show'); });
});

</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
