<?php
// alumni/my_qr.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('alumni');

$active_page = 'my_qr';
$alumni_id   = $_SESSION['alumni_id'];
$msg = ''; $msg_type = '';

// ── Fetch alumni info ──
$stmt = $pdo->prepare("SELECT a.*, c.code AS course_code FROM alumni a LEFT JOIN courses c ON c.id=a.course_id WHERE a.id=?");
$stmt->execute([$alumni_id]);
$alumni = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Fetch all personal login tokens ──
$stmt = $pdo->prepare("SELECT * FROM qr_tokens WHERE alumni_id=? ORDER BY created_at DESC");
$stmt->execute([$alumni_id]);
$tokens = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Active token for display
$active_token = null;
foreach ($tokens as $t) {
    if ($t['status'] === 'active') { $active_token = $t; break; }
}

// ── Fetch event passes (one-time-use QR per event invitation) ──
try {
    $stmt = $pdo->prepare("
        SELECT ea.token, ea.status, ea.invited_at, ea.checked_in_at,
               e.name, e.description, e.event_date, e.location, e.status AS event_status
        FROM event_attendance ea
        JOIN events e ON e.id = ea.event_id
        WHERE ea.alumni_id = ?
        ORDER BY e.event_date DESC
    ");
    $stmt->execute([$alumni_id]);
    $my_events = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $my_events = [];
}

$full_name = $_SESSION['full_name'] ?? 'Alumni';
$initials  = strtoupper(substr($alumni['first_name']??'A',0,1).substr($alumni['last_name']??'A',0,1));
?>
<?php
$page_title = "My QR Code";
ob_start(); ?>
<style>
.main { margin-left: var(--sidebar-w); flex: 1; display: flex; flex-direction: column; min-height: 100vh; }

.btn-white {
    padding: 8px 16px; background: #fff; color: var(--sidebar-bg);
    border-radius: 8px; font-size: 12px; font-weight: 700;
    text-decoration: none; border: none; cursor: pointer;
    display: inline-flex; align-items: center; gap: 5px;
    transition: opacity .15s;
}

.btn-white:hover { opacity: .9; }

.btn-outline-white:hover { background: rgba(255,255,255,.2); }

.card-link { font-size: 12px; font-weight: 600; color: var(--sidebar-bg); text-decoration: none; }

.card-link:hover { text-decoration: underline; }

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

.btn-primary:hover { opacity: .85; }

.btn-secondary:hover { background: #e4e6ec; }

.btn-danger {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 9px 18px; background: var(--red-bg); color: var(--red);
    border: none; border-radius: 8px; font-size: 13px; font-weight: 600;
    font-family: 'Plus Jakarta Sans', sans-serif;
    cursor: pointer; text-decoration: none; transition: background .15s;
}

.btn-danger:hover { background: #f5c6c6; }

.btn-full { width: 100%; }

.btn-sm { padding: 6px 14px; font-size: 12px; }

.qr-wrap {
    display: flex; flex-direction: column;
    align-items: center; padding: 18px 20px; gap: 12px;
}

#main-qr {
    border-radius: 10px; padding: 10px;
    background: #fff; border: 2px solid #f0f2f5;
}

.qr-info { text-align: center; }

.qr-info h4 { font-size: 14px; font-weight: 700; color: var(--text-dark); }

.qr-info p  { font-size: 12px; color: var(--text-light); margin-top: 3px; }

.qr-actions { display: flex; gap: 8px; width: 100%; justify-content: center; }

.qr-actions button:disabled { opacity: .55; cursor: not-allowed; }

.empty-state {
    text-align: center; padding: 36px 20px; color: var(--text-light);
}

.empty-state svg { display: block; margin: 0 auto 12px; opacity: .35; }

.empty-state p   { font-size: 13px; margin-bottom: 14px; }

.alert {
    padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 500;
    margin-bottom: 14px; display: flex; align-items: center; gap: 8px;
}

.alert-info    { background: var(--blue-bg);  border: 1px solid #a7c7f7; color: #0d47a1; }

.modal-backdrop {
    display: none; position: fixed; inset: 0; background: rgba(0,0,0,.45);
    z-index: 200; justify-content: center; align-items: center;
}

.modal-backdrop.show { display: flex; }

.modal {
    background: var(--white); border-radius: var(--card-radius);
    box-shadow: 0 10px 40px rgba(0,0,0,.2);
    max-width: 500px; width: 90%;
}

.modal-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 20px 24px; border-bottom: 1px solid #f0f2f5;
}

.modal-head h3 { font-size: 15px; font-weight: 700; color: var(--text-dark); }

.modal-close {
    background: none; border: none; cursor: pointer;
    color: var(--text-light); font-size: 18px; transition: color .15s;
}

.modal-close:hover { color: var(--text-dark); }

.modal-body {
    padding: 20px 24px;
}

.modal-foot {
    padding: 16px 24px; border-top: 1px solid #f0f2f5;
    display: flex; gap: 10px; justify-content: flex-end;
}

.form-group {
    margin-bottom: 16px;
}

.form-label {
    display: block; font-size: 13px; font-weight: 600;
    color: var(--text-dark); margin-bottom: 6px;
}

.input-field, .select-field {
    width: 100%; padding: 9px 12px; font-size: 13px;
    border: 1px solid #e0e4ec; border-radius: 8px;
    background: #fff; color: var(--text-dark);
    font-family: 'Plus Jakarta Sans', sans-serif;
    transition: border-color .15s;
}

.input-field:focus, .select-field:focus {
    outline: none; border-color: var(--sidebar-bg);
    box-shadow: 0 0 0 3px rgba(30,27,110,.1);
}

@media (max-width: 1100px) {
    .main-grid { grid-template-columns: 1fr; }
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
}

@media (max-width: 480px) {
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
                <h2>Your QR Codes 🔐</h2>
                <p>Your personal login QR and any event passes, all in one place</p>
            </div>
        </div>

        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>">
            <?php if ($msg_type === 'success'): ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="20 6 9 17 4 12"/>
                </svg>
            <?php else: ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
            <?php endif; ?>
            <?= htmlspecialchars($msg) ?>
        </div>
        <?php endif; ?>

        <!-- ── MAIN GRID ── -->
        <div class="grid-2">

            <!-- Active QR Display -->
            <div class="card">
                <div class="card-head">
                    <h3>Active QR Code</h3>
                </div>
                <?php if ($active_token): ?>
                <div class="qr-wrap">
                    <canvas id="main-qr" style="border:2px solid #f0f2f5;border-radius:12px;padding:10px;"></canvas>
                    <img id="qr-fallback-main" alt="QR code preview" style="display:none; width: 200px; height: 200px; border:2px solid #f0f2f5;border-radius:12px;padding:10px;" />
                    <div id="qr-error-main" style="display:none;font-size:11px;color:#c0392b;margin-top:6px;text-align:center;">
                        QR library failed to render the code. Showing fallback image.
                    </div>
                    <div class="qr-info">
                        <h4><?= htmlspecialchars($full_name) ?></h4>
                        <p>
                            <?= htmlspecialchars($alumni['course_code'] ?? '') ?> · Batch <?= $alumni['batch_year'] ?? '' ?>
                        </p>
                        <p style="margin-top:4px;font-size:11px;color:var(--text-light);">
                            Scan to verify alumni status
                        </p>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:center;">
                        <span class="chip chip-green">Active</span>
                        <span class="chip chip-blue"><?= ucfirst($active_token['purpose']) ?></span>
                    </div>
                    <div class="qr-actions">
                        <button type="button" class="btn-primary btn-sm" id="download-main-qr" disabled>Download QR Code</button>
                    </div>
                </div>
                <?php else: ?>
                <div class="empty-state">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                        <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                    </svg>
                    <p>No active QR code on file.</p>
                    <p style="font-size:11px;color:var(--text-light);">Your QR code is created automatically by the system. If you don't see one, please contact the alumni office.</p>
                </div>
                <?php endif; ?>
            </div>

            <!-- All Tokens List -->
            <div class="card">
                <div class="card-head">
                    <h3>All QR Tokens</h3>
                    <span style="font-size:12px;color:var(--text-light);"><?= count($tokens) ?> total</span>
                </div>
                <?php if (empty($tokens)): ?>
                <div class="empty-state">
                    <p>No QR tokens yet.</p>
                </div>
                <?php else: ?>
                <div class="table-scroll"><table class="data-table">
                    <thead>
                        <tr>
                            <th>Purpose</th>
                            <th>Status</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tokens as $t): ?>
                        <tr>
                            <td><span class="chip chip-blue"><?= ucfirst($t['purpose']) ?></span></td>
                            <td>
                                <span class="chip <?= match($t['status']){
                                    'active'=>'chip-green',
                                    'used'=>'chip-gray',
                                    'revoked'=>'chip-red',
                                    'expired'=>'chip-amber',
                                    default=>'chip-gray'
                                } ?>">
                                    <?= ucfirst($t['status']) ?>
                                </span>
                            </td>
                            <td class="text-muted" style="font-size:12px;"><?= date('M j, Y', strtotime($t['created_at'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>

        </div>

        <!-- ── EVENT PASSES ── -->
        <div style="margin-top:20px;">
            <h3 style="font-size:14px;font-weight:700;color:var(--text-dark);margin-bottom:12px;">Event Passes</h3>

            <?php if (empty($my_events)): ?>
            <div class="card">
                <div class="empty-state">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                        <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                    <p>You haven't been invited to any events yet.</p>
                    <p style="font-size:12px;color:var(--text-light);">When your school invites you to an event, your one-time QR pass will show up here — and in your email.</p>
                </div>
            </div>
            <?php else: ?>
            <div class="grid-auto">
                <?php foreach ($my_events as $i => $ev):
                    $event_ended = strtotime($ev['event_date']) < strtotime('today');
                ?>
                <div class="card">
                    <div class="card-head" style="align-items:flex-start;">
                        <h3><?= htmlspecialchars($ev['name']) ?></h3>
                        <?php if ($ev['status'] === 'checked_in'): ?>
                        <span class="chip chip-green">Checked In</span>
                        <?php elseif ($ev['event_status'] === 'cancelled'): ?>
                        <span class="chip chip-red">Cancelled</span>
                        <?php elseif ($event_ended): ?>
                        <span class="chip chip-gray">Ended</span>
                        <?php else: ?>
                        <span class="chip chip-amber">Not Checked In Yet</span>
                        <?php endif; ?>
                    </div>
                    <div style="padding:18px 22px;">
                        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:16px;font-size:12px;color:var(--text-mid);">
                            <div>📅 <?= date('M j, Y', strtotime($ev['event_date'])) ?></div>
                            <?php if ($ev['location']): ?>
                            <div>📍 <?= htmlspecialchars($ev['location']) ?></div>
                            <?php endif; ?>
                        </div>

                        <?php if ($ev['status'] === 'checked_in'): ?>
                        <!-- One-time use — once scanned, the QR is gone for good. Nothing left to show but the confirmation. -->
                        <div style="display:flex;align-items:center;gap:8px;background:var(--green-bg,#e8f5e9);color:var(--green,#2e7d32);padding:12px 14px;border-radius:10px;font-size:13px;font-weight:600;">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>
                            </svg>
                            Checked in on <?= date('M j, g:i A', strtotime($ev['checked_in_at'])) ?>
                        </div>
                        <?php elseif ($ev['event_status'] === 'cancelled'): ?>
                        <div style="text-align:center;padding:14px 0;color:var(--text-light);font-size:13px;">
                            This event has been cancelled.
                        </div>
                        <?php elseif ($event_ended): ?>
                        <!-- Event date has passed and this pass was never used — it's expired, not shown as scannable. -->
                        <div style="text-align:center;padding:14px 0;color:var(--text-light);font-size:13px;">
                            This event has ended. This QR pass is no longer valid.
                        </div>
                        <?php else: ?>
                        <div class="qr-wrap" style="padding-top:0;">
                            <canvas id="ev-qr-canvas-<?= $i ?>" style="border:2px solid #f0f2f5;border-radius:12px;padding:8px;"></canvas>
                            <img id="ev-qr-fallback-<?= $i ?>" alt="Event QR pass" style="display:none;width:160px;height:160px;border:2px solid #f0f2f5;border-radius:12px;padding:8px;">
                            <p style="margin-top:8px;font-size:11px;color:var(--text-light);text-align:center;">
                                Show this QR code at the entrance for check-in.<br>Valid for one scan only — it will stop working once used.
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

    </div><!-- end content -->
<?php ob_start(); ?>
<script src="../assets/js/qrcode.min.js"></script>
<script>
<?php if ($active_token): ?>
// Generate QR code
const qrData = <?= json_encode($active_token['token']) ?>;
(function() {
    var canvas   = document.getElementById('main-qr');
    var fallback = document.getElementById('qr-fallback-main');
    var errorMsg = document.getElementById('qr-error-main');
    var downloadButton = document.getElementById('download-main-qr');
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
                return;
            }
            if (downloadButton) downloadButton.disabled = false;
        }
    );

    if (downloadButton) {
        downloadButton.addEventListener('click', function() {
            if (!canvas.width || !canvas.height) return;
            var link = document.createElement('a');
            link.download = 'alumni-qr-code.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
        });
    }
})();

<?php endif; ?>

<?php
$ev_qr_index = 0;
foreach ($my_events as $ev):
    $ev_ended = strtotime($ev['event_date']) < strtotime('today');
    if ($ev['status'] === 'checked_in' || $ev['event_status'] === 'cancelled' || $ev_ended) { $ev_qr_index++; continue; }
?>
(function() {
    var canvas   = document.getElementById('ev-qr-canvas-<?= $ev_qr_index ?>');
    var fallback = document.getElementById('ev-qr-fallback-<?= $ev_qr_index ?>');
    if (!canvas) return;

    var qrData = <?= json_encode($ev['token']) ?>;

    function showFallback() {
        canvas.style.display = 'none';
        if (fallback) {
            fallback.removeAttribute('src');
            fallback.outerHTML = '<p style="font-size:12px;color:#c0392b;">QR could not be drawn. Please reload the page.</p>';
        }
    }

    if (typeof QRCode === 'undefined' || !QRCode.toCanvas) { showFallback(); return; }

    QRCode.toCanvas(canvas, qrData, { width: 160, margin: 2, color: { dark: '#1e1b6e', light: '#ffffff' } }, function(err) {
        if (err) { console.error('Event QR error:', err); showFallback(); }
    });
})();
<?php
    $ev_qr_index++;
endforeach;
?>

function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el =>
    el.addEventListener('click', e => { if (e.target === el) el.classList.remove('show'); })
);


</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
