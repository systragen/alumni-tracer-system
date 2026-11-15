<?php
// alumni/employment.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('alumni');

$active_page = 'employment';
$alumni_id   = (int)$_SESSION['alumni_id'];
$msg = ''; $msg_type = '';
if (isset($_SESSION['flash_msg'])) {
    $msg = $_SESSION['flash_msg']; $msg_type = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
}

$emp_types = ['full-time'=>'Full-time','part-time'=>'Part-time','self-employed'=>'Self-employed','freelance'=>'Freelance','unemployed'=>'Unemployed'];
$industries = ['IT / Technology','Healthcare','Education','BPO / Call Center','Finance / Banking','Government','Engineering','Retail / Business','OFW / Abroad','Others'];

function emp_flash(string $text, string $type): void {
    $_SESSION['flash_msg'] = $text; $_SESSION['flash_type'] = $type;
    header('Location: employment.php'); exit;
}
function valid_date(?string $d): bool {
    if ($d === null || $d === '') return true;
    $x = DateTime::createFromFormat('Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) emp_flash('Your session expired. Please try again.', 'error');
    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'edit') {
        $id         = (int)($_POST['emp_id'] ?? 0);
        $company    = trim((string)($_POST['company_name'] ?? ''));
        $title      = trim((string)($_POST['job_title'] ?? ''));
        $industry   = trim((string)($_POST['industry'] ?? ''));
        $type       = (string)($_POST['employment_type'] ?? '');
        $is_current = isset($_POST['is_current']) ? 1 : 0;
        $start      = trim((string)($_POST['start_date'] ?? ''));
        $end        = trim((string)($_POST['end_date'] ?? ''));

        $err = '';
        if (!isset($emp_types[$type]))                                   $err = 'Please choose a valid employment type.';
        elseif ($type !== 'unemployed' && ($company === '' || $title === '')) $err = 'Company and job title are required.';
        elseif (mb_strlen($company) > 150 || mb_strlen($title) > 100)    $err = 'Company or job title is too long.';
        elseif ($industry !== '' && !in_array($industry, $industries, true)) $err = 'Please choose a valid industry.';
        elseif (!valid_date($start) || !valid_date($end))                $err = 'Please enter valid dates.';
        elseif (!$is_current && $start !== '' && $end !== '' && $end < $start) $err = 'The end date cannot be before the start date.';
        elseif ($start !== '' && $start > date('Y-m-d'))                 $err = 'The start date cannot be in the future.';
        if ($err) emp_flash($err, 'error');

        $start_v = $start !== '' ? $start : null;
        $end_v   = (!$is_current && $end !== '') ? $end : null;

        if ($action === 'add') {
            if ($is_current) {
                $pdo->prepare("UPDATE employment SET is_current=0 WHERE alumni_id=?")->execute([$alumni_id]);
            }
            $pdo->prepare("
                INSERT INTO employment
                    (alumni_id, company_name, job_title, industry, employment_type, is_current, start_date, end_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$alumni_id, $company, $title, $industry, $type, $is_current, $start_v, $end_v]);
            log_action($pdo, 'employment', (int)$pdo->lastInsertId(), 'INSERT', null, ['company'=>$company,'job_title'=>$title,'type'=>$type,'current'=>$is_current]);
            emp_flash('Employment record added!', 'success');
        } else {
            if ($is_current) {
                $pdo->prepare("UPDATE employment SET is_current=0 WHERE alumni_id=? AND id!=?")->execute([$alumni_id, $id]);
            }
            $u = $pdo->prepare("
                UPDATE employment
                SET company_name=?, job_title=?, industry=?, employment_type=?,
                    is_current=?, start_date=?, end_date=?
                WHERE id=? AND alumni_id=?
            ");
            $u->execute([$company, $title, $industry, $type, $is_current, $start_v, $end_v, $id, $alumni_id]);
            log_action($pdo, 'employment', (int)$id, 'UPDATE', null, ['company'=>$company,'job_title'=>$title,'type'=>$type,'current'=>$is_current]);
            emp_flash('Record updated!', 'success');
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['emp_id'] ?? 0);
        $pdo->prepare("DELETE FROM employment WHERE id=? AND alumni_id=?")->execute([$id, $alumni_id]);
        log_action($pdo, 'employment', (int)$id, 'DELETE', null, null);
        emp_flash('Record deleted.', 'success');
    }
}

// ── Fetch all employment records ──
$stmt = $pdo->prepare("
    SELECT * FROM employment WHERE alumni_id=?
    ORDER BY is_current DESC, start_date DESC
");
$stmt->execute([$alumni_id]);
$emp_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Fetch alumni info ──
$stmt = $pdo->prepare("SELECT a.*, c.code AS course_code FROM alumni a LEFT JOIN courses c ON c.id=a.course_id WHERE a.id=?");
$stmt->execute([$alumni_id]);
$alumni = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$survey_this_year_check = $pdo->prepare("SELECT COUNT(*) FROM surveys WHERE alumni_id=? AND survey_year=?");
$survey_this_year_check->execute([$alumni_id, date('Y')]);
$survey_this_year = $survey_this_year_check->fetchColumn() > 0;

$full_name = $_SESSION['full_name'] ?? 'Alumni';
$initials  = strtoupper(substr($alumni['first_name']??'A',0,1).substr($alumni['last_name']??'A',0,1));


$current_job = null;
$total_jobs  = count($emp_list);
foreach ($emp_list as $e) { if ($e['is_current']) { $current_job = $e; break; } }
?>
<?php
$page_title = "Employment";
ob_start(); ?>
<style>
.main { margin-left: var(--sidebar-w); flex: 1; display: flex; flex-direction: column; min-height: 100vh; }

.btn-white {
    padding: 8px 16px; background: #fff; color: var(--sidebar-bg);
    border-radius: 8px; font-size: 12px; font-weight: 700;
    text-decoration: none; border: none; cursor: pointer;
    display: inline-flex; align-items: center; gap: 5px;
    transition: opacity .15s; font-family: 'Plus Jakarta Sans', sans-serif;
}

.btn-white:hover { opacity: .9; }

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

.sub-amber  { color: var(--amber); font-weight: 600; }

.sub-red    { color: var(--red);   font-weight: 600; }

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

.btn-sm   { padding: 7px 14px; font-size: 12px; }

.btn-icon { padding: 7px 9px; }

.alert {
    padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 500;
    margin-bottom: 18px; display: flex; align-items: center; gap: 8px;
}

.empty-state {
    text-align: center; padding: 56px 20px; color: var(--text-light);
}

.empty-state svg { display: block; margin: 0 auto 14px; opacity: .35; }

.empty-state p   { font-size: 13px; margin-bottom: 16px; }

.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }

.form-group { display: flex; flex-direction: column; margin-bottom: 14px; }

.form-label { font-size: 12px; font-weight: 600; color: var(--text-mid); margin-bottom: 5px; }

.input-field, .select-field {
    padding: 9px 13px; border: 1.5px solid #e4e6ec; border-radius: 9px;
    font-size: 13px; color: var(--text-dark);
    font-family: 'Plus Jakarta Sans', sans-serif;
    transition: border-color .2s, box-shadow .2s; background: #fff; width: 100%;
}

.input-field:focus, .select-field:focus {
    outline: none; border-color: var(--blue);
    box-shadow: 0 0 0 3px rgba(30,27,110,.08);
}

.input-field:disabled { background: #f9fafb; color: var(--text-light); cursor: not-allowed; }

.modal-backdrop {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,.45); z-index: 200;
    align-items: center; justify-content: center;
}

.modal-backdrop.show { display: flex; }

.modal {
    background: var(--white); border-radius: 16px;
    width: 100%; max-width: 560px; max-height: 90vh;
    overflow-y: auto; box-shadow: 0 24px 64px rgba(0,0,0,.25);
    animation: modalIn .2s ease;
}

@keyframes modalIn { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }

.modal-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 20px 22px 16px; border-bottom: 1px solid #f0f2f5;
}

.modal-head h3 { font-size: 15px; font-weight: 800; color: var(--text-dark); }

.modal-close {
    background: #f0f2f5; border: none; border-radius: 8px;
    width: 30px; height: 30px; cursor: pointer;
    font-size: 14px; color: var(--text-mid);
    display: flex; align-items: center; justify-content: center;
    transition: background .15s;
}

.modal-close:hover { background: #e4e6ec; }

.modal-body { padding: 20px 22px; }

.modal-foot {
    display: flex; justify-content: flex-end; gap: 10px;
    padding: 14px 22px 20px; border-top: 1px solid #f0f2f5;
}

@media (max-width: 1100px) {
    .stats-grid { grid-template-columns: repeat(2,1fr); }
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
    .form-row { grid-template-columns: 1fr; }
}

@media (max-width: 480px) {
    .stats-grid { grid-template-columns: 1fr; }
}
</style>
<?php $head_extra = ob_get_clean();
ob_start(); ?>
<button class="btn-white" onclick="openModal('add-modal')" style="background:var(--sidebar-bg);color:#fff;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="13" height="13">
                    <line x1="12" y1="5" x2="12" y2="19"/>
                    <line x1="5" y1="12" x2="19" y2="12"/>
                </svg>
                Add Job
            </button>
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>">
            <?php if ($msg_type === 'success'): ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <polyline points="20 6 9 17 4 12"/>
                </svg>
            <?php else: ?>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                </svg>
            <?php endif; ?>
            <?= htmlspecialchars($msg) ?>
        </div>
        <?php endif; ?>

        <!-- ── WELCOME BANNER ── -->
        <div class="welcome-banner">
            <div class="welcome-avatar"><?= avatarHtml($alumni['profile_photo'] ?? null, $initials) ?></div>
            <div class="welcome-text">
                <h2>Employment Records 💼</h2>
                <p>
                    <?= htmlspecialchars($full_name) ?>
                    · <?= htmlspecialchars($alumni['course_code'] ?? '') ?>
                    · Batch <?= $alumni['batch_year'] ?? '' ?>
                </p>
            </div>
        </div>

        <!-- ── STAT CARDS ── -->
        <div class="stats-grid">

            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                        <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Total Records</div>
                    <div class="stat-value"><?= $total_jobs ?></div>
                    <div class="stat-sub" style="color:var(--text-light);">Jobs logged</div>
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
                    <div class="stat-label">Current Status</div>
                    <div class="stat-value" style="font-size:16px;margin-top:4px;">
                        <?= $current_job ? 'Employed' : 'Not Set' ?>
                    </div>
                    <div class="stat-sub <?= $current_job ? 'sub-green' : 'sub-red' ?>">
                        <?= $current_job ? '● Active' : '● No current job' ?>
                    </div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= $current_job ? 'icon-blue' : 'icon-amber' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="3" width="20" height="14" rx="2"/>
                        <line x1="8" y1="21" x2="16" y2="21"/>
                        <line x1="12" y1="17" x2="12" y2="21"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Industry</div>
                    <div class="stat-value" style="font-size:13px;margin-top:4px;line-height:1.3;">
                        <?= $current_job ? htmlspecialchars($current_job['industry'] ?? '—') : '—' ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">Current field</div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= $current_job ? 'icon-green' : 'icon-amber' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Employment Type</div>
                    <div class="stat-value" style="font-size:13px;margin-top:4px;">
                        <?= $current_job ? ucfirst(str_replace('-',' ', $current_job['employment_type'] ?? '—')) : '—' ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">Current arrangement</div>
                </div>
            </div>

        </div>

        <!-- ── EMPLOYMENT LIST ── -->
        <?php if (empty($emp_list)): ?>
        <div class="card">
            <div class="empty-state">
                <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="2" y="7" width="20" height="14" rx="2"/>
                    <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                </svg>
                <p>No employment records yet. Add your first job!</p>
                <button class="btn-primary" onclick="openModal('add-modal')">+ Add Employment</button>
            </div>
        </div>
        <?php else: ?>

        <div class="card">
            <div class="card-head">
                <h3>All Employment Records</h3>
                <span class="chip chip-blue"><?= $total_jobs ?> record<?= $total_jobs != 1 ? 's' : '' ?></span>
            </div>
            <div style="display:flex;flex-direction:column;">
                <?php foreach ($emp_list as $i => $e): ?>
                <div style="padding:18px 20px;display:flex;align-items:flex-start;gap:16px;
                            <?= $i < count($emp_list)-1 ? 'border-bottom:1px solid #f6f7fb;' : '' ?>
                            transition:background .15s;"
                onmouseover="this.style.background='#fafbfd'" onmouseout="this.style.background=''">

                    <!-- Icon -->
                    <div style="width:46px;height:46px;border-radius:12px;flex-shrink:0;
                                background:<?= $e['is_current'] ? 'var(--green-bg)' : '#f0f2f5' ?>;
                                color:<?= $e['is_current'] ? 'var(--green)' : 'var(--text-light)' ?>;
                                display:flex;align-items:center;justify-content:center;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="22" height="22">
                            <rect x="2" y="7" width="20" height="14" rx="2"/>
                            <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                        </svg>
                    </div>

                    <!-- Info -->
                    <div style="flex:1;min-width:0;">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <h4 style="font-size:15px;font-weight:800;color:var(--text-dark);">
                                <?= htmlspecialchars($e['job_title'] ?? '—') ?>
                            </h4>
                            <?php if ($e['is_current']): ?>
                            <span class="chip chip-green" style="font-size:10px;">● Current</span>
                            <?php else: ?>
                            <span class="chip chip-gray" style="font-size:10px;">Past</span>
                            <?php endif; ?>
                        </div>
                        <p style="font-size:13px;color:var(--text-mid);margin-top:3px;font-weight:600;">
                            <?= htmlspecialchars($e['company_name'] ?? '—') ?>
                        </p>
                        <div style="display:flex;gap:14px;margin-top:8px;flex-wrap:wrap;">
                            <?php if (!empty($e['industry'])): ?>
                            <span style="font-size:12px;color:var(--text-light);display:flex;align-items:center;gap:4px;">
                                🏢 <?= htmlspecialchars($e['industry']) ?>
                            </span>
                            <?php endif; ?>
                            <span style="font-size:12px;color:var(--text-light);display:flex;align-items:center;gap:4px;">
                                📋 <?= ucfirst(str_replace('-',' ', $e['employment_type'])) ?>
                            </span>
                            <span style="font-size:12px;color:var(--text-light);display:flex;align-items:center;gap:4px;">
                                📅 <?= !empty($e['start_date']) ? date('M Y', strtotime($e['start_date'])) : '—' ?>
                                — <?= $e['is_current'] ? 'Present' : (!empty($e['end_date']) ? date('M Y', strtotime($e['end_date'])) : '—') ?>
                            </span>
                        </div>
                    </div>

                    <!-- Actions -->
                    <div style="display:flex;gap:6px;flex-shrink:0;align-items:center;">
                        <button class="btn-primary btn-sm btn-icon"
                                onclick="editJob(<?= htmlspecialchars(json_encode($e)) ?>)"
                                title="Edit"
                                style="padding:7px 10px;">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                                <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
                                <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
                            </svg>
                        </button>
                        <form method="POST" onsubmit="return confirm('Delete this record?');" style="display:inline;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="emp_id" value="<?= $e['id'] ?>">
                            <button type="submit" class="btn-danger btn-sm btn-icon" title="Delete" style="padding:7px 10px;">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                                    <polyline points="3 6 5 6 21 6"/>
                                    <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                                    <path d="M10 11v6M14 11v6"/>
                                </svg>
                            </button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php endif; ?>

    </div><!-- end content -->
<?php ob_start(); ?>
<!-- ══ ADD MODAL ══ -->
<div class="modal-backdrop" id="add-modal">
    <div class="modal">
        <div class="modal-head">
            <h3>Add Employment Record</h3>
            <button class="modal-close" onclick="closeModal('add-modal')">✕</button>
        </div>
        <form method="POST">
            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Company Name</label>
                        <input class="input-field" type="text" name="company_name" placeholder="e.g. Accenture Philippines">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Job Title</label>
                        <input class="input-field" type="text" name="job_title" placeholder="e.g. Software Developer">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Industry</label>
                        <select class="select-field" name="industry">
                            <option value="">Select Industry</option>
                            <?php foreach ($industries as $ind): ?>
                            <option value="<?= $ind ?>"><?= $ind ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Employment Type *</label>
                        <select class="select-field" name="employment_type" required>
                            <?php foreach ($emp_types as $val => $label): ?>
                            <option value="<?= $val ?>"><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Start Date</label>
                        <input class="input-field" type="date" name="start_date">
                    </div>
                    <div class="form-group">
                        <label class="form-label">End Date</label>
                        <input class="input-field" type="date" name="end_date" id="add-end-date">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;font-weight:600;color:var(--text-mid);">
                        <input type="checkbox" name="is_current" id="add-is-current"
                               onchange="toggleEndDate('add-end-date','add-is-current')"
                               style="width:15px;height:15px;accent-color:var(--blue);">
                        This is my current job
                    </label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('add-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Save Record</button>
            </div>
        </form>
    </div>
</div>

<!-- ══ EDIT MODAL ══ -->
<div class="modal-backdrop" id="edit-modal">
    <div class="modal">
        <div class="modal-head">
            <h3>Edit Employment Record</h3>
            <button class="modal-close" onclick="closeModal('edit-modal')">✕</button>
        </div>
        <form method="POST">
            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="emp_id" id="edit-id">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Company Name</label>
                        <input class="input-field" type="text" name="company_name" id="edit-company">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Job Title</label>
                        <input class="input-field" type="text" name="job_title" id="edit-title">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Industry</label>
                        <select class="select-field" name="industry" id="edit-industry">
                            <option value="">Select Industry</option>
                            <?php foreach ($industries as $ind): ?>
                            <option value="<?= $ind ?>"><?= $ind ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Employment Type *</label>
                        <select class="select-field" name="employment_type" id="edit-type">
                            <?php foreach ($emp_types as $val => $label): ?>
                            <option value="<?= $val ?>"><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Start Date</label>
                        <input class="input-field" type="date" name="start_date" id="edit-start">
                    </div>
                    <div class="form-group">
                        <label class="form-label">End Date</label>
                        <input class="input-field" type="date" name="end_date" id="edit-end">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;font-weight:600;color:var(--text-mid);">
                        <input type="checkbox" name="is_current" id="edit-is-current"
                               onchange="toggleEndDate('edit-end','edit-is-current')"
                               style="width:15px;height:15px;accent-color:var(--blue);">
                        This is my current job
                    </label>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('edit-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Update Record</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el =>
    el.addEventListener('click', e => { if (e.target === el) el.classList.remove('show'); })
);

function editJob(data) {
    document.getElementById('edit-id').value       = data.id;
    document.getElementById('edit-company').value  = data.company_name    || '';
    document.getElementById('edit-title').value    = data.job_title       || '';
    document.getElementById('edit-industry').value = data.industry        || '';
    document.getElementById('edit-type').value     = data.employment_type || 'full-time';
    document.getElementById('edit-start').value    = data.start_date      || '';
    document.getElementById('edit-end').value      = data.end_date        || '';
    const isCurrent = parseInt(data.is_current) === 1;
    document.getElementById('edit-is-current').checked = isCurrent;
    document.getElementById('edit-end').disabled = isCurrent;
    openModal('edit-modal');
}

function toggleEndDate(endId, chkId) {
    const chk = document.getElementById(chkId);
    const end = document.getElementById(endId);
    end.disabled = chk.checked;
    if (chk.checked) end.value = '';
}

</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
