<?php
// alumni/survey.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../admin/includes/remark_themes.php';
guard('alumni');

$active_page = 'survey';
$alumni_id   = (int)$_SESSION['alumni_id'];
$this_year   = (int)date('Y');
$msg = ''; $msg_type = '';
if (isset($_SESSION['flash_msg'])) {
    $msg = $_SESSION['flash_msg']; $msg_type = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
}

// ── Check if already submitted this year ──
$chk = $pdo->prepare("SELECT * FROM surveys WHERE alumni_id=? AND survey_year=?");
$chk->execute([$alumni_id, $this_year]);
$existing = $chk->fetch(PDO::FETCH_ASSOC);

$relevance_opts = ['highly_relevant','relevant','somewhat','not_relevant'];
$salary_opts    = ['below_15k','15k_25k','25k_50k','50k_100k','above_100k'];
$reason_opts    = ['looking_for_work','waiting_for_board','personal_reasons','health_reasons','no_job_available','other'];
$salary_labels  = ['below_15k'=>'Below ₱15,000','15k_25k'=>'₱15,000 – ₱25,000','25k_50k'=>'₱25,000 – ₱50,000','50k_100k'=>'₱50,000 – ₱100,000','above_100k'=>'Above ₱100,000'];

function survey_status(array $s): string {
    if (!empty($s['is_employed']) && !empty($s['is_studying'])) return 'Employed · Studying';
    if (!empty($s['is_employed'])) return 'Employed';
    if (!empty($s['is_studying'])) return 'Still studying';
    return 'Unemployed';
}

// ── Handle submission ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $msg = 'Your session expired. Please reload the page and try again.'; $msg_type = 'error';
    } elseif ($existing) {
        $msg = 'You have already submitted the ' . $this_year . ' survey.'; $msg_type = 'error';
    } else {
        $status = $_POST['status'] ?? '';
        if (!in_array($status, ['employed', 'studying', 'unemployed'], true)) {
            $msg = 'Please answer question 1.'; $msg_type = 'error';
        } else {
            // Still studying but also has a job (e.g. part-time): recorded as both studying and employed.
            $is_studying  = $status === 'studying' ? 1 : 0;
            $is_employed  = ($status === 'employed' || ($is_studying && !empty($_POST['also_working']))) ? 1 : 0;
            $relevance    = ($is_employed && in_array($_POST['job_relevance'] ?? '', $relevance_opts, true)) ? $_POST['job_relevance'] : null;
            $salary       = ($is_employed && in_array($_POST['salary_range'] ?? '', $salary_opts, true)) ? $_POST['salary_range'] : null;
            $reason       = ($status === 'unemployed' && in_array($_POST['unemployed_reason'] ?? '', $reason_opts, true)) ? $_POST['unemployed_reason'] : null;
            $is_local     = (($_POST['is_local'] ?? '1') === '0') ? 0 : 1;
            $remarks      = mb_substr(trim((string)($_POST['remarks'] ?? '')), 0, 500);

            try {
                $pdo->beginTransaction();
                $pdo->prepare("
                    INSERT INTO surveys
                        (alumni_id, survey_year, is_employed, is_studying, unemployed_reason, job_relevance, salary_range, is_local, remarks)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$alumni_id, $this_year, $is_employed, $is_studying, $reason, $relevance, $salary, $is_local, $remarks]);
                $new_survey_id = (int)$pdo->lastInsertId();

                // Current state used by the admin reports (students are not counted as unemployed)
                $pdo->prepare("UPDATE alumni SET is_studying = ? WHERE id = ?")->execute([$is_studying, $alumni_id]);

                log_action($pdo, 'surveys', (int)$pdo->lastInsertId(), 'INSERT', null, ['survey_year' => $this_year, 'status' => $status]);
                $pdo->commit();

                // Tag the written remark with themes right away (never blocks or fails the survey).
                if ($remarks !== '') { remark_tag_survey($pdo, $new_survey_id, $remarks); }

                // Employed in the survey but no job record yet? Ask for the details so the reports count it.
                $has_job = $pdo->prepare("SELECT COUNT(*) FROM employment WHERE alumni_id=? AND is_current=1 AND employment_type!='unemployed'");
                $has_job->execute([$alumni_id]);
                if ($is_employed && (int)$has_job->fetchColumn() === 0) {
                    $_SESSION['flash_msg']  = 'Survey submitted. Please add your current job here so your employment is counted in the reports.';
                    $_SESSION['flash_type'] = 'success';
                    header('Location: employment.php');
                } else {
                    $_SESSION['flash_msg']  = '✓ Survey submitted! Thank you for your answers. 🎉';
                    $_SESSION['flash_type'] = 'success';
                    header('Location: survey.php');
                }
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log($e->getMessage());
                $msg = ($e->getCode() === '23000')
                    ? 'You have already submitted the ' . $this_year . ' survey.'
                    : 'Something went wrong. Please try again.';
                $msg_type = 'error';
            }
        }
    }
}

// ── Past surveys ──
$past = $pdo->prepare("SELECT * FROM surveys WHERE alumni_id=? ORDER BY survey_year DESC");
$past->execute([$alumni_id]);
$past_surveys = $past->fetchAll(PDO::FETCH_ASSOC);

// ── Alumni info ──
$stmt = $pdo->prepare("SELECT a.*, c.code AS course_code, c.name AS course_name FROM alumni a LEFT JOIN courses c ON c.id=a.course_id WHERE a.id=?");
$stmt->execute([$alumni_id]);
$alumni = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$full_name = $_SESSION['full_name'] ?? 'Alumni';
$initials  = strtoupper(substr($alumni['first_name']??'A',0,1).substr($alumni['last_name']??'A',0,1));
$total_surveys = count($past_surveys);
?>
<?php
$page_title = "Tracer Survey";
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
    box-shadow: var(--shadow); transition: transform .2s, box-shadow .2s;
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
    gap: 18px; align-items: start;
}

.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }

.form-group { display: flex; flex-direction: column; margin-bottom: 18px; }

.form-label { font-size: 12px; font-weight: 600; color: var(--text-mid); margin-bottom: 6px; }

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

.textarea-field {
    padding: 10px 13px; border: 1.5px solid #e4e6ec; border-radius: 9px;
    font-size: 13px; color: var(--text-dark);
    font-family: 'Plus Jakarta Sans', sans-serif;
    transition: border-color .2s, box-shadow .2s; background: #fff;
    width: 100%; resize: vertical; min-height: 100px;
}

.textarea-field:focus {
    outline: none; border-color: var(--blue);
    box-shadow: 0 0 0 3px rgba(30,27,110,.08);
}

.radio-option {
    display: flex; align-items: center; gap: 8px; cursor: pointer;
    padding: 10px 16px; border: 1.5px solid #e8eaf0; border-radius: 9px;
    font-size: 13px; font-weight: 500; color: var(--text-mid);
    transition: all .15s; flex: 1;
}

.radio-option:hover { border-color: var(--blue); background: var(--blue-bg); color: var(--blue); }

.radio-option input[type="radio"] { accent-color: var(--blue); width: 15px; height: 15px; }

.btn-primary:hover { opacity: .85; }

.btn-secondary:hover { background: #e4e6ec; }

.btn-sm { padding: 7px 14px; font-size: 12px; }

.alert {
    padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 500;
    margin-bottom: 18px; display: flex; align-items: center; gap: 8px;
}

.empty-state { text-align: center; padding: 36px 20px; color: var(--text-light); }

.empty-state p { font-size: 13px; }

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
                <h2><?= $this_year ?> Tracer Survey 📝</h2>
                <p>
                    <?= htmlspecialchars($full_name) ?>
                    · <?= htmlspecialchars($alumni['course_code'] ?? '') ?>
                    · Batch <?= $alumni['batch_year'] ?? '' ?>
                </p>
            </div>
            <div class="welcome-actions">
            </div>
        </div>

        <!-- ── STAT CARDS ── -->
        <div class="stats-grid">

            <div class="stat-card">
                <div class="stat-icon <?= $existing ? 'icon-green' : 'icon-amber' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label"><?= $this_year ?> Survey</div>
                    <div class="stat-value" style="font-size:16px;margin-top:3px;">
                        <?= $existing ? 'Submitted' : 'Pending' ?>
                    </div>
                    <div class="stat-sub <?= $existing ? 'sub-green' : 'sub-amber' ?>">
                        <?= $existing ? '✓ Done' : '⚠ Not yet submitted' ?>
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
                    <div class="stat-label">Total Surveys</div>
                    <div class="stat-value"><?= $total_surveys ?></div>
                    <div class="stat-sub" style="color:var(--text-light);">Submitted all-time</div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon <?= $existing && ($existing['is_employed'] || !empty($existing['is_studying'])) ? 'icon-green' : 'icon-red' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/>
                        <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Employment (Latest)</div>
                    <div class="stat-value" style="font-size:16px;margin-top:3px;">
                        <?= $existing ? survey_status($existing) : '—' ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">From latest survey</div>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <polyline points="12 6 12 12 16 14"/>
                    </svg>
                </div>
                <div>
                    <div class="stat-label">Next Survey</div>
                    <div class="stat-value" style="font-size:16px;margin-top:3px;">
                        <?= $existing ? $this_year + 1 : $this_year ?>
                    </div>
                    <div class="stat-sub" style="color:var(--text-light);">
                        <?= $existing ? 'Available next year' : 'Available now' ?>
                    </div>
                </div>
            </div>

        </div>

        <!-- ── MAIN GRID ── -->
        <div class="main-grid">

            <!-- LEFT: Survey Form or Submitted View -->
            <div>
                <?php if ($existing): ?>
                <!-- ── ALREADY SUBMITTED ── -->
                <div class="card">
                    <div class="card-head">
                        <h3><?= $this_year ?> Survey Response</h3>
                        <span class="chip chip-green">✓ Submitted</span>
                    </div>
                    <div style="padding:32px 24px;text-align:center;border-bottom:1px solid #f0f2f5;">
                        <div style="width:72px;height:72px;border-radius:50%;
                                    background:var(--green-bg);color:var(--green);
                                    display:flex;align-items:center;justify-content:center;
                                    margin:0 auto 16px;
                                    box-shadow:0 4px 16px rgba(46,125,50,.15);">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="32" height="32">
                                <polyline points="20 6 9 17 4 12"/>
                            </svg>
                        </div>
                        <h3 style="font-size:18px;font-weight:800;color:var(--text-dark);">
                            The <?= $this_year ?> Survey is submitted!
                        </h3>
                        <p style="font-size:13px;color:var(--text-light);margin-top:6px;">
                            Thank you for your answers. Your data helps our AI employment forecasting.
                        </p>
                    </div>

                    <!-- Submitted answers as info rows — same style as profile/dashboard -->
                    <?php
                    $salary_display = $existing['salary_range'] ? ($salary_labels[$existing['salary_range']] ?? '—') : '—';
                    $rows = [
                        ['💼', 'Employment Status', ($existing['is_employed'] && !empty($existing['is_studying'])) ? '✓ Employed · 🎓 Still studying' : ($existing['is_employed'] ? '✓ Employed' : (!empty($existing['is_studying']) ? '🎓 Still studying' : '✗ Not Employed'))],
                        ['🎓', 'Job Relevance',     $existing['job_relevance'] ? ucwords(str_replace('_',' ',$existing['job_relevance'])) : '—'],
                        ['💰', 'Salary Range',      $salary_display],
                        ['📍', 'Location',          $existing['is_local'] ? '🇵🇭 Philippines (Local)' : '✈ Abroad (OFW)'],
                        ['📅', 'Date Submitted',    date('F j, Y', strtotime($existing['submitted_at']))],
                    ];
                    ?>
                    <?php foreach ($rows as $row): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;
                                padding:12px 24px;border-bottom:1px solid #f6f7fb;font-size:13px;">
                        <span style="color:var(--text-light);display:flex;align-items:center;gap:7px;">
                            <span><?= $row[0] ?></span><?= $row[1] ?>
                        </span>
                        <span style="font-weight:600;color:var(--text-dark);">
                            <?= htmlspecialchars($row[2]) ?>
                        </span>
                    </div>
                    <?php endforeach; ?>

                    <?php if (!empty($existing['remarks'])): ?>
                    <div style="padding:14px 24px;background:#f9fafb;">
                        <p style="font-size:11px;color:var(--text-light);font-weight:600;margin-bottom:5px;">REMARKS</p>
                        <p style="font-size:13px;color:var(--text-mid);"><?= htmlspecialchars($existing['remarks']) ?></p>
                    </div>
                    <?php endif; ?>

                    <div style="padding:16px 24px;display:flex;justify-content:space-between;align-items:center;">
                        <p style="font-size:12px;color:var(--text-light);">
                            Next survey available in <?= $this_year + 1 ?>.
                        </p>
                    </div>
                </div>

                <?php else: ?>
                <!-- ── SURVEY FORM ── -->
                <div class="card">
                    <div class="card-head">
                        <h3><?= $this_year ?> Tracer Survey</h3>
                        <span class="chip chip-amber">Required yearly</span>
                    </div>
                    <form method="POST" style="padding:22px 24px;">
                        <?= csrf_field() ?>

                        <!-- Q1: Employment Status -->
                        <div class="form-group">
                            <label class="form-label" style="font-size:13px;color:var(--text-dark);font-weight:700;margin-bottom:10px;">
                                1. What is your current status? *
                            </label>
                            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                                <label class="radio-option" id="opt-employed">
                                    <input type="radio" name="status" value="employed" required onchange="setStatus('employed')">
                                    ✓ Employed
                                </label>
                                <label class="radio-option" id="opt-studying">
                                    <input type="radio" name="status" value="studying" required onchange="setStatus('studying')">
                                    🎓 Still studying
                                </label>
                                <label class="radio-option" id="opt-unemployed">
                                    <input type="radio" name="status" value="unemployed" required onchange="setStatus('unemployed')">
                                    ✗ Not employed
                                </label>
                            </div>
                        </div>

                        <!-- Q2 & Q3: Show when EMPLOYED -->
                        <div id="employed-section" style="display:none;
                             background:var(--green-bg);border-radius:10px;
                             padding:16px;margin-bottom:18px;
                             border-left:3px solid var(--green);">
                            <p style="font-size:12px;font-weight:700;color:var(--green);margin-bottom:12px;">
                                📋 Employed — Please answer the following:
                            </p>
                            <div class="form-row">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label class="form-label">2. Is your job relevant to your course?</label>
                                    <select class="select-field" name="job_relevance">
                                        <option value="">Select...</option>
                                        <option value="highly_relevant">Highly Relevant</option>
                                        <option value="relevant">Relevant</option>
                                        <option value="somewhat">Somewhat Relevant</option>
                                        <option value="not_relevant">Not Relevant</option>
                                    </select>
                                </div>
                                <div class="form-group" style="margin-bottom:0;">
                                    <label class="form-label">3. What is your monthly salary range?</label>
                                    <select class="select-field" name="salary_range">
                                        <option value="">Select...</option>
                                        <option value="below_15k">Below ₱15,000</option>
                                        <option value="15k_25k">₱15,000 – ₱25,000</option>
                                        <option value="25k_50k">₱25,000 – ₱50,000</option>
                                        <option value="50k_100k">₱50,000 – ₱100,000</option>
                                        <option value="above_100k">Above ₱100,000</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- Q2 (alt): Show when NOT EMPLOYED -->
                        <div id="unemployed-section" style="display:none;
                             background:var(--red-bg);border-radius:10px;
                             padding:16px;margin-bottom:18px;
                             border-left:3px solid var(--red);">
                            <p style="font-size:12px;font-weight:700;color:var(--red);margin-bottom:12px;">
                                🔍 Not Employed — Please answer the following:
                            </p>
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label">2. What is the main reason you are not employed?</label>
                                <select class="select-field" name="unemployed_reason">
                                    <option value="">Select reason...</option>
                                    <option value="looking_for_work">Actively looking for work</option>
                                    <option value="waiting_for_board">Waiting for board/licensure exam results</option>
                                    <option value="personal_reasons">Personal/family reasons</option>
                                    <option value="health_reasons">Health reasons</option>
                                    <option value="no_job_available">No suitable job available in area</option>
                                    <option value="other">Other reasons</option>
                                </select>
                            </div>
                        </div>

                        <div id="studying-section" style="display:none;
                             background:var(--blue-bg);border-radius:10px;
                             padding:14px 16px;margin-bottom:18px;
                             border-left:3px solid var(--blue);">
                            <p style="font-size:12px;font-weight:700;color:var(--blue);margin:0;">
                                🎓 Students are not counted as unemployed in our reports. Thank you for continuing your studies!
                            </p>
                            <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--text-dark);margin-top:12px;cursor:pointer;">
                                <input type="checkbox" name="also_working" id="also_working" value="1" onchange="setStatus('studying')" style="width:16px;height:16px;accent-color:var(--blue);">
                                💼 I also have a job (part-time or full-time)
                            </label>
                        </div>

                        <!-- Q4: Location (always shown after Q1 answered) -->
                        <div class="form-group" id="location-section" style="display:none;">
                            <label class="form-label" style="font-size:13px;color:var(--text-dark);font-weight:700;margin-bottom:10px;">
                                <span class="qnum" data-n="loc">4</span>. Where are you currently based?
                            </label>
                            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                                <label class="radio-option">
                                    <input type="radio" name="is_local" value="1" checked>
                                    🇵🇭 Philippines (Local)
                                </label>
                                <label class="radio-option">
                                    <input type="radio" name="is_local" value="0">
                                    ✈ Abroad (OFW)
                                </label>
                            </div>
                        </div>

                        <!-- Q5: Remarks -->
                        <div class="form-group">
                            <label class="form-label" style="font-size:13px;color:var(--text-dark);font-weight:700;">
                                <span class="qnum" data-n="rem">5</span>. Any additional comments or feedback? <span style="font-weight:400;color:var(--text-light);">(optional)</span>
                            </label>
                            <textarea class="textarea-field" name="remarks"
                                      placeholder="Your feedback helps us improve our programs..."></textarea>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;
                                    padding-top:14px;border-top:1px solid #f0f2f5;">
                            <p style="font-size:12px;color:var(--text-light);">
                                * Required. Responses are confidential.
                            </p>
                            <button type="submit" class="btn-primary">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="14" height="14">
                                    <polyline points="20 6 9 17 4 12"/>
                                </svg>
                                Submit Survey
                            </button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>
            </div>

            <!-- RIGHT: Survey History (mirrors QR card / profile summary) -->
            <div style="display:flex;flex-direction:column;gap:18px;">

                <div class="card">
                    <div class="card-head">
                        <h3>Survey History</h3>
                        <span class="chip chip-blue"><?= $total_surveys ?> total</span>
                    </div>

                    <?php if (empty($past_surveys)): ?>
                    <div class="empty-state">
                        <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin:0 auto 10px;display:block;opacity:.3;">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                            <polyline points="14 2 14 8 20 8"/>
                        </svg>
                        <p>No past surveys yet.</p>
                    </div>
                    <?php else: ?>
                    <?php foreach ($past_surveys as $s): ?>
                    <div style="padding:13px 20px;border-bottom:1px solid #f6f7fb;
                                display:flex;align-items:center;justify-content:space-between;gap:10px;">
                        <div>
                            <div style="font-size:13px;font-weight:700;color:var(--text-dark);">
                                <?= $s['survey_year'] ?> Survey
                            </div>
                            <div style="font-size:11px;color:var(--text-light);margin-top:2px;">
                                <?= date('M j, Y', strtotime($s['submitted_at'])) ?>
                            </div>
                            <?php if ($s['job_relevance']): ?>
                            <span class="chip chip-blue" style="font-size:10px;margin-top:5px;display:inline-block;">
                                <?= ucwords(str_replace('_',' ',$s['job_relevance'])) ?>
                            </span>
                            <?php endif; ?>
                        </div>
                        <span class="chip <?= $s['is_employed'] ? 'chip-green' : (!empty($s['is_studying']) ? 'chip-blue' : 'chip-red') ?>" style="flex-shrink:0;">
                            <?= survey_status($s) ?>
                        </span>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Info card -->
                <div class="card">
                    <div class="card-head"><h3>About This Survey</h3></div>
                    <div style="padding:16px 20px;display:flex;flex-direction:column;gap:10px;">
                        <?php $info = [
                            ['📋', 'Submitted once per year'],
                            ['🔒', 'All responses are confidential'],
                            ['📊', 'Used for AI employment forecasting'],
                            ['🎓', 'Helps improve academic programs'],
                            ['⏱', 'Takes less than 3 minutes'],
                        ]; ?>
                        <?php foreach ($info as $item): ?>
                        <div style="display:flex;align-items:center;gap:10px;font-size:13px;color:var(--text-mid);">
                            <span style="font-size:15px;"><?= $item[0] ?></span>
                            <?= $item[1] ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div><!-- end right col -->

        </div><!-- end main-grid -->

    </div><!-- end content -->
<?php ob_start(); ?>
<script>
function setStatus(status) {
    // Keep the question numbers in order: employed answers 2-3, not employed answers 2, students skip to the shared questions.
    const working = status === 'studying' && document.getElementById('also_working').checked;
    const base = (status === 'employed' || working) ? 4 : (status === 'unemployed' ? 3 : 2);
    document.querySelectorAll('.qnum').forEach(el => { el.textContent = el.dataset.n === 'loc' ? base : base + 1; });
    const sections = {
        employed:   document.getElementById('employed-section'),
        studying:   document.getElementById('studying-section'),
        unemployed: document.getElementById('unemployed-section'),
    };
    const colors = { employed: ['var(--green)','var(--green-bg)'], studying: ['var(--blue)','var(--blue-bg)'], unemployed: ['var(--red)','var(--red-bg)'] };
    Object.keys(sections).forEach(k => {
        const on  = k === status;
        const opt = document.getElementById('opt-' + k);
        sections[k].style.display = (on || (k === 'employed' && working)) ? 'block' : 'none';
        opt.style.borderColor = on ? colors[k][0] : '#e8eaf0';
        opt.style.background  = on ? colors[k][1] : '';
        opt.style.color       = on ? colors[k][0] : '';
    });
    document.getElementById('location-section').style.display = 'block';
}
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
