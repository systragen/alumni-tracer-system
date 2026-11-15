<?php
// alumni/dashboard.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('alumni');

$active_page = 'dashboard';
$alumni_id   = $_SESSION['alumni_id'];

// ── Fetch alumni profile ──
try {
    $stmt = $pdo->prepare("
        SELECT a.*, c.code AS course_code, c.name AS course_name
        FROM alumni a
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE a.id = ?
    ");
    $stmt->execute([$alumni_id]);
    $alumni = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (PDOException $e) {
    $alumni = [];
    error_log('Alumni fetch error: ' . $e->getMessage());
}

// Update session course info
if (!empty($alumni)) {
    $_SESSION['course_code'] = $alumni['course_code'] ?? '';
    $_SESSION['batch_year']  = $alumni['batch_year']  ?? '';
}

// ── Current Employment ──
try {
    $stmt = $pdo->prepare("
        SELECT * FROM employment
        WHERE alumni_id = ? AND is_current = 1
        ORDER BY start_date DESC
        LIMIT 1
    ");
    $stmt->execute([$alumni_id]);
    $current_job = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $current_job = null;
}

// ── Employment History count ──
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM employment WHERE alumni_id = ?");
    $stmt->execute([$alumni_id]);
    $emp_count = $stmt->fetchColumn();
} catch (PDOException $e) {
    $emp_count = 0;
}

// ── Survey this year ──
$this_year = date('Y');
try {
    $stmt = $pdo->prepare("SELECT * FROM surveys WHERE alumni_id = ? AND survey_year = ?");
    $stmt->execute([$alumni_id, $this_year]);
    $survey_this_year = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $survey_this_year = null;
}

// ── QR Token ──
try {
    $stmt = $pdo->prepare("
        SELECT * FROM qr_tokens
        WHERE alumni_id = ? AND status = 'active'
        ORDER BY created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$alumni_id]);
    $qr_token = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $qr_token = null;
}

// ── Recent Employment History ──
try {
    $stmt = $pdo->prepare("
        SELECT * FROM employment
        WHERE alumni_id = ?
        ORDER BY is_current DESC, start_date DESC
        LIMIT 5
    ");
    $stmt->execute([$alumni_id]);
    $emp_history = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $emp_history = [];
}

$full_name = $_SESSION['full_name'] ?? 'Alumni';
$initials  = strtoupper(
    substr($alumni['first_name'] ?? 'A', 0, 1) .
    substr($alumni['last_name']  ?? 'A', 0, 1)
);
?>
<?php
$page_title = "Dashboard";
$doc_title = "My Dashboard \u2014 Alumni Portal";
ob_start(); ?>
<script src="../assets/js/qrcode.min.js"></script>
<style>
.main { margin-left: var(--sidebar-w); flex: 1; min-width: 0; display: flex; flex-direction: column; min-height: 100vh; }

.btn-white {
    padding: 8px 16px; background: #fff; color: var(--sidebar-bg);
    border-radius: 8px; font-size: 12px; font-weight: 700;
    text-decoration: none; border: none; cursor: pointer;
    display: inline-flex; align-items: center; gap: 5px;
    transition: opacity .15s;
}

.btn-white:hover { opacity: .9; }

.btn-outline-white:hover { background: rgba(255,255,255,.2); }

.survey-alert {
    background: #fff8e1; border: 1.5px solid #f9a825;
    border-radius: var(--card-radius); padding: 14px 20px;
    display: flex; align-items: center; gap: 14px;
    margin-bottom: 20px;
}

.survey-alert svg { width: 24px; height: 24px; color: #f57f17; flex-shrink: 0; }

.survey-alert-text { flex: 1; }

.survey-alert-text h4 { font-size: 13px; font-weight: 700; color: #e65100; }

.survey-alert-text p  { font-size: 12px; color: #bf360c; margin-top: 2px; }

.btn-amber {
    padding: 8px 18px; background: #f57f17; color: #fff;
    border: none; border-radius: 8px; font-size: 12px; font-weight: 700;
    cursor: pointer; text-decoration: none; white-space: nowrap;
    font-family: 'Plus Jakarta Sans', sans-serif;
    transition: opacity .15s;
}

.btn-amber:hover { opacity: .85; }

.survey-done {
    background: #e8f5e9; border: 1.5px solid #a5d6a7;
    border-radius: var(--card-radius); padding: 12px 20px;
    display: flex; align-items: center; gap: 12px;
    margin-bottom: 20px;
}

.survey-done svg { width: 20px; height: 20px; color: var(--green); }

.survey-done p   { font-size: 13px; font-weight: 600; color: var(--green); }

.stats-grid {
    display: grid; grid-template-columns: repeat(4,1fr);
    gap: 16px; margin-bottom: 22px;
}

.stat-card {
    background: var(--white); border-radius: var(--card-radius);
    padding: 18px 16px; display: flex; align-items: center; gap: 12px;
    box-shadow: var(--shadow); text-decoration: none;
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

.sub-amber  { color: var(--amber); font-weight: 600; }

.sub-red    { color: var(--red);   font-weight: 600; }

.main-grid {
    display: grid; grid-template-columns: 2fr 1fr;
    gap: 18px; margin-bottom: 20px;
}

.card-link { font-size: 12px; font-weight: 600; color: var(--sidebar-bg); text-decoration: none; }

.card-link:hover { text-decoration: underline; }

.emp-status-card {
    display: flex; align-items: flex-start; gap: 14px;
    padding: 18px 20px;
}

.emp-icon {
    width: 48px; height: 48px; border-radius: 12px;
    background: var(--green-bg); color: var(--green);
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}

.emp-icon.unemployed { background: var(--red-bg); color: var(--red); }

.emp-icon svg { width: 24px; height: 24px; }

.emp-info { flex: 1; }

.emp-title {
    font-size: 15px; font-weight: 800; color: var(--text-dark);
    display: flex; align-items: center; gap: 8px;
}

.status-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }

.dot-green { background: #2e7d32; }

.dot-red   { background: #c0392b; }

.emp-company { font-size: 13px; color: var(--text-mid); margin-top: 3px; }

.emp-meta {
    display: flex; gap: 14px; margin-top: 10px; flex-wrap: wrap;
}

.emp-meta-item {
    display: flex; align-items: center; gap: 5px;
    font-size: 12px; color: var(--text-mid);
}

.emp-meta-item svg { width: 13px; height: 13px; color: var(--text-light); }

.data-table { width: 100%; border-collapse: collapse; font-size: 13px; }

.data-table th {
    padding: 10px 20px; text-align: left;
    font-size: 10px; font-weight: 700; text-transform: uppercase;
    letter-spacing: .07em; color: var(--text-light);
    background: #fafbfd; border-bottom: 1px solid #f0f2f5;
}

.data-table td {
    padding: 11px 20px; border-bottom: 1px solid #f6f7fb;
    color: var(--text-mid); vertical-align: middle;
}

.data-table tr:last-child td { border-bottom: none; }

.data-table tr:hover td { background: #fafbfd; }

.t-name { font-weight: 600; color: var(--text-dark); }

.text-muted { color: var(--text-light); }

.qr-wrap {
    display: flex; flex-direction: column;
    align-items: center; padding: 18px 20px; gap: 12px;
}

#qr-canvas {
    border-radius: 10px; padding: 10px;
    background: #fff; border: 2px solid #f0f2f5;
}

.qr-info { text-align: center; }

.qr-info h4 { font-size: 14px; font-weight: 700; color: var(--text-dark); }

.qr-info p  { font-size: 12px; color: var(--text-light); margin-top: 3px; }

.qr-actions { display: flex; gap: 8px; width: 100%; }

.btn-primary:hover { opacity: .85; }

.btn-secondary:hover { background: #e4e6ec; }

.btn-full { width: 100%; }

.btn-sm { padding: 6px 14px; font-size: 12px; }

.empty-state {
    text-align: center; padding: 36px 20px; color: var(--text-light);
}

.empty-state svg { display: block; margin: 0 auto 12px; opacity: .35; }

.empty-state p   { font-size: 13px; margin-bottom: 14px; }

.alert {
    padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 500;
    margin-bottom: 14px; display: flex; align-items: center; gap: 8px;
}

@media (max-width: 1100px) {
    .stats-grid { grid-template-columns: repeat(2,1fr); }
    .main-grid  { grid-template-columns: minmax(0, 1fr); }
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
}

@media (max-width: 480px) {
    .stats-grid { grid-template-columns: 1fr; }
}
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <!-- ── WELCOME BANNER ── -->
        <div class="welcome-banner">
            <div class="welcome-avatar"><?= avatarHtml($alumni['profile_photo'] ?? null, $initials) ?></div>
            <div class="welcome-text">
                <h2>Hello, <?= htmlspecialchars($alumni['first_name'] ?? $full_name) ?>! 👋</h2>
                <p>
                    <?= htmlspecialchars($alumni['course_name'] ?? '') ?>
                    · Batch <?= $alumni['batch_year'] ?? '' ?>
                    · <?= htmlspecialchars($alumni['student_number'] ?? '') ?>
                </p>
            </div>
            <div class="welcome-actions">
                <a href="my_qr.php" class="btn-white">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                        <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                    </svg>
                    My QR Code
                </a>
                <a href="profile.php" class="btn-outline-white">Edit Profile</a>
            </div>
        </div>

        <!-- ── SURVEY ALERT ── -->
        <?php if (!$survey_this_year): ?>
        <div class="survey-alert">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="8" x2="12" y2="12"/>
                <line x1="12" y1="16" x2="12" y2="16.5" stroke-width="2.5"/>
            </svg>
            <div class="survey-alert-text">
                <h4>Hindi ka pa nag-su-submit ng <?= $this_year ?> Tracer Survey!</h4>
                <p>Your answers help our AI employment forecasting. It takes only 3 minutes! 😊</p>
            </div>
            <a href="survey.php" class="btn-amber">Fill Out Now</a>
        </div>
        <?php else: ?>
        <div class="survey-done">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="20 6 9 17 4 12"/>
            </svg>
            <p> You have submitted the <?= $this_year ?> Tracer Survey. Thank you! 🎉</p>
        </div>
        <?php endif; ?>

        <!-- ── STAT CARDS ── -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
                        <path d="M6 12v5c3 3 9 3 12 0v-5"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Batch Year</div>
                    <div class="stat-value"><?= $alumni['batch_year'] ?? '—' ?></div>
                    <div class="stat-sub" style="color:var(--text-light);">
                        <?= htmlspecialchars($alumni['course_code'] ?? '') ?>
                    </div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= $current_job ? 'icon-green' : 'icon-red' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/>
                        <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Employment</div>
                    <div class="stat-value" style="font-size:16px;margin-top:4px;">
                        <?= $current_job ? (!empty($alumni['is_studying']) ? 'Employed · Still studying' : 'Employed') : (!empty($alumni['is_studying']) ? 'Still studying' : 'Not Set') ?>
                    </div>
                    <div class="stat-sub <?= $current_job ? 'sub-green' : 'sub-red' ?>">
                        <?= $current_job ? '● Active' : '● Please update' ?>
                    </div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= $survey_this_year ? 'icon-green' : 'icon-amber' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label"><?= $this_year ?> Survey</div>
                    <div class="stat-value" style="font-size:16px;margin-top:4px;">
                        <?= $survey_this_year ? 'Done' : 'Pending' ?>
                    </div>
                    <div class="stat-sub <?= $survey_this_year ? 'sub-green' : 'sub-amber' ?>">
                        <?= $survey_this_year ? '✓ Submitted' : '⚠ Not yet submitted' ?>
                    </div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                        <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Jobs Recorded</div>
                    <div class="stat-value"><?= $emp_count ?></div>
                    <div class="stat-sub" style="color:var(--text-light);">Employment records</div>
                </div>
            </div>
        </div>

        <!-- ── MAIN GRID ── -->
        <div class="main-grid">

            <!-- Left: Employment -->
            <div style="display:flex;flex-direction:column;gap:18px;">

                <!-- Current Job -->
                <div class="card">
                    <div class="card-head">
                        <h3>Current Employment</h3>
                        <a href="employment.php" class="card-link">
                            <?= $current_job ? 'Update' : '+ Add Job' ?>
                        </a>
                    </div>

                    <?php if ($current_job): ?>
                    <div class="emp-status-card">
                        <div class="emp-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="7" width="20" height="14" rx="2"/>
                                <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                            </svg>
                        </div>
                        <div class="emp-info">
                            <div class="emp-title">
                                <span class="status-dot dot-green"></span>
                                <?= htmlspecialchars($current_job['job_title'] ?? '—') ?>
                            </div>
                            <div class="emp-company">
                                <?= htmlspecialchars($current_job['company_name'] ?? '—') ?>
                            </div>
                            <div class="emp-meta">
                                <?php if (!empty($current_job['industry'])): ?>
                                <div class="emp-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="2" y="3" width="20" height="14" rx="2"/>
                                        <line x1="8" y1="21" x2="16" y2="21"/>
                                        <line x1="12" y1="17" x2="12" y2="21"/>
                                    </svg>
                                    <?= htmlspecialchars($current_job['industry']) ?>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($current_job['start_date'])): ?>
                                <div class="emp-meta-item">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="4" width="18" height="18" rx="2"/>
                                        <line x1="16" y1="2" x2="16" y2="6"/>
                                        <line x1="8" y1="2" x2="8" y2="6"/>
                                        <line x1="3" y1="10" x2="21" y2="10"/>
                                    </svg>
                                    Since <?= date('M Y', strtotime($current_job['start_date'])) ?>
                                </div>
                                <?php endif; ?>
                                <span class="chip chip-green">
                                    <?= ucfirst(str_replace('-',' ', $current_job['employment_type'] ?? '')) ?>
                                </span>
                            </div>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="empty-state">
                        <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                            <rect x="2" y="7" width="20" height="14" rx="2"/>
                            <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                        </svg>
                        <p>No current employment record.</p>
                        <a href="employment.php" class="btn-primary btn-sm">+ Add Employment</a>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Employment History -->
                <div class="card">
                    <div class="card-head">
                        <h3>Employment History</h3>
                        <a href="employment.php" class="card-link">View all</a>
                    </div>
                    <?php if (empty($emp_history)): ?>
                    <div class="empty-state">
                        <p style="font-size:13px;">No employment records yet.</p>
                    </div>
                    <?php else: ?>
                    <div style="overflow-x:auto;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Company</th>
                                <th>Position</th>
                                <th>Period</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($emp_history as $e): ?>
                            <tr>
                                <td class="t-name"><?= htmlspecialchars($e['company_name'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($e['job_title'] ?? '—') ?></td>
                                <td class="text-muted" style="font-size:12px;">
                                    <?= !empty($e['start_date']) ? date('M Y', strtotime($e['start_date'])) : '—' ?>
                                    —
                                    <?= $e['is_current'] ? 'Present' : (!empty($e['end_date']) ? date('M Y', strtotime($e['end_date'])) : '—') ?>
                                </td>
                                <td>
                                    <span class="chip <?= $e['is_current'] ? 'chip-green' : 'chip-gray' ?>">
                                        <?= $e['is_current'] ? 'Current' : 'Past' ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- Right: QR Code -->
            <div class="card">
                <div class="card-head">
                    <h3>My QR Code</h3>
                    <a href="my_qr.php" class="card-link">Manage</a>
                </div>

                <?php if ($qr_token): ?>
                <div class="qr-wrap">
                    <canvas id="qr-canvas"></canvas>
                    <img id="qr-fallback-dashboard" alt="QR code preview" style="display:none; width: 150px; height: 150px; border:2px solid #f0f2f5;border-radius:12px;padding:10px;" />
                    <div id="qr-error-dashboard" style="display:none;font-size:11px;color:#c0392b;margin-top:6px;text-align:center;">
                        QR library failed to render the code. Showing fallback image.
                    </div>
                    <div class="qr-info">
                        <h4><?= htmlspecialchars($full_name) ?></h4>
                        <p><?= htmlspecialchars($alumni['course_code'] ?? '') ?> · Batch <?= $alumni['batch_year'] ?? '' ?></p>
                        <p style="margin-top:4px;font-size:11px;color:var(--text-light);">
                            Scan to verify alumni status
                        </p>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:center;">
                        <span class="chip chip-green">Active</span>
                        <span class="chip chip-blue"><?= ucfirst($qr_token['purpose']) ?></span>
                    </div>

                </div>
                <?php else: ?>
                <div class="empty-state">
                    <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                        <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                    </svg>
                    <p>No active QR token found.</p>
                    <a href="my_qr.php" class="btn-secondary btn-sm">View My QR Code</a>
                </div>
                <?php endif; ?>
            </div>

        </div>

    </div><!-- end content -->
<?php ob_start(); ?>
<script>
<?php if ($qr_token): ?>
// Generate QR code
const qrData = <?= json_encode($qr_token['token']) ?>;
(function() {
    var canvas   = document.getElementById('qr-canvas');
    var fallback = document.getElementById('qr-fallback-dashboard');
    var errorMsg = document.getElementById('qr-error-dashboard');
    if (!canvas) return;

    function showFallback() {
        // No third-party service: the login token never leaves this site.
        canvas.style.display = 'none';
        if (errorMsg) {
            errorMsg.textContent = 'QR could not be drawn. Please reload the page.';
            errorMsg.style.display = 'block';
        }
    }

    if (typeof QRCode === 'undefined' || !QRCode.toCanvas) {
        showFallback();
        return;
    }

    QRCode.toCanvas(
        canvas,
        qrData,
        { width: 190, margin: 2, color: { dark: '#1e1b6e', light: '#ffffff' } },
        err => {
            if (err) {
                console.error('QR error:', err);
                showFallback();
            }
        }
    );
})();
<?php endif; ?>

</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
