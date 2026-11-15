<?php
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');
$active_page = 'surveys';

$msg = '';
$msg_type = '';

// ── SEND YEARLY SURVEY REMINDERS ────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_reminders') {
    require_once __DIR__ . '/includes/mailer.php';
    $this_year = (int)date('Y');

    $stmt = $pdo->prepare("
        SELECT a.id, a.first_name, a.last_name, a.email
        FROM alumni a
        WHERE a.status = 'active'
          AND a.id NOT IN (SELECT alumni_id FROM surveys WHERE survey_year = ?)
    ");
    $stmt->execute([$this_year]);
    $recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sent = 0;
    $failed = 0;
    foreach ($recipients as $alumni) {
        $result = sendSurveyReminderEmail($alumni, $this_year);
        if ($result === true) {
            $sent++;
        } else {
            $failed++;
            error_log('[Surveys] Reminder failed for ' . $alumni['email'] . ': ' . $result);
        }
    }

    if ($sent > 0 || $failed > 0) { log_action($pdo, 'surveys', 0, 'EMAIL', null, ['reminders_sent' => $sent, 'failed' => $failed, 'year' => $this_year]); }
    if ($sent === 0 && $failed === 0) {
        $msg = "Everyone has already submitted their {$this_year} survey — no reminders needed.";
        $msg_type = 'info';
    } else {
        $msg = "Survey reminders sent: {$sent}." . ($failed ? " {$failed} failed to send (check mail configuration)." : '');
        $msg_type = $failed ? 'error' : 'success';
    }
}

$search = trim($_GET['search'] ?? '');
$filter_year = (int)($_GET['year'] ?? 0);
$filter_level = in_array($_GET['level'] ?? '', ['college','shs'], true) ? $_GET['level'] : '';
$lvl_sql = $filter_level === 'shs' ? "a.course_id IN (SELECT id FROM courses WHERE department = 'Senior High School')"
         : ($filter_level === 'college' ? "a.course_id NOT IN (SELECT id FROM courses WHERE COALESCE(department,'') = 'Senior High School')" : '1=1');
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$offset = ($page - 1) * $per_page;

$params = []; $where = ['1=1'];
if ($search) { $where[] = "(a.first_name LIKE ? OR a.last_name LIKE ?)"; $params = ["%$search%","%$search%"]; }
if ($filter_year) { $where[] = 's.survey_year = ?'; $params[] = $filter_year; }
if ($filter_level) { $where[] = $lvl_sql; }
$where_sql = implode(' AND ', $where);

$total_stmt = $pdo->prepare("SELECT COUNT(*) FROM surveys s JOIN alumni a ON a.id = s.alumni_id WHERE $where_sql");
$total_stmt->execute($params);
$total = (int)$total_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));

if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $per_page;
}

$surveys = $pdo->prepare("
    SELECT s.*, a.first_name, a.last_name, a.student_number, a.profile_photo, c.code AS course_code
    FROM surveys s
    JOIN alumni a ON a.id = s.alumni_id
    JOIN courses c ON c.id = a.course_id
    WHERE $where_sql
    ORDER BY s.submitted_at DESC
    LIMIT $per_page OFFSET $offset
");
$surveys->execute($params);
$survey_list = $surveys->fetchAll(PDO::FETCH_ASSOC);

$years = $pdo->query("SELECT DISTINCT survey_year FROM surveys ORDER BY survey_year DESC")->fetchAll(PDO::FETCH_COLUMN);
$total_surveys   = $pdo->query("SELECT COUNT(*) FROM surveys s JOIN alumni a ON a.id=s.alumni_id WHERE $lvl_sql")->fetchColumn();
$this_year_count = $pdo->query("SELECT COUNT(*) FROM surveys s JOIN alumni a ON a.id=s.alumni_id WHERE s.survey_year=".(int)date('Y')." AND $lvl_sql")->fetchColumn();
$total_alumni    = $pdo->query("SELECT COUNT(*) FROM alumni a WHERE a.status='active' AND $lvl_sql")->fetchColumn();
$pending_count   = max(0, $total_alumni - $this_year_count);
?>
<?php
$page_title = "Tracer Surveys";
$user_role = 'Staff';
ob_start(); ?>
<form method="POST" onsubmit="return confirm('Send a survey reminder email to every active alumni who hasn\'t submitted this year\'s survey?');" style="display:inline;">
            <?= csrf_field() ?>
                <input type="hidden" name="action" value="send_reminders">
                <button type="submit" class="btn-add">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
                    Send Reminders
                </button>
            </form>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>
        <div class="stats-grid stats-grid-3">
            <div class="stat-card"><div class="stat-icon icon-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div><div><div class="stat-label">Total Surveys</div><div class="stat-value"><?= $total_surveys ?></div></div></div>
            <div class="stat-card"><div class="stat-icon icon-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg></div><div><div class="stat-label"><?= date('Y') ?> Submitted</div><div class="stat-value"><?= $this_year_count ?></div></div></div>
            <div class="stat-card"><div class="stat-icon icon-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12" y2="16.5"/></svg></div><div><div class="stat-label">Pending</div><div class="stat-value"><?= $pending_count ?></div><div class="stat-sub">Haven't submitted</div></div></div>
        </div>
        <div class="card">
            <div class="filter-bar">
                <form method="GET" style="display:contents;">
                    <div class="search-wrap"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><input class="search-input" type="text" name="search" placeholder="Search alumni..." value="<?= htmlspecialchars($search) ?>"></div>
                    <select class="select-field" name="level" style="width:auto;min-width:130px;"><option value="">All Levels</option><option value="college" <?= $filter_level==='college'?'selected':'' ?>>College</option><option value="shs" <?= $filter_level==='shs'?'selected':'' ?>>Senior High (SHS)</option></select>
                    <select class="select-field" name="year" style="width:auto;min-width:110px;"><option value="">All Years</option><?php foreach ($years as $y): ?><option value="<?= $y ?>" <?= $filter_year==$y?'selected':'' ?>><?= $y ?></option><?php endforeach; ?></select>
                    <button type="submit" class="btn-primary btn-sm">Filter</button>
                    <?php if ($search||$filter_year||$filter_level): ?><a href="surveys.php" class="btn-secondary btn-sm">Clear</a><?php endif; ?>
                </form>
            </div>
            <?php if (empty($survey_list)): ?>
            <div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg><p>Walang survey records.</p></div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th>Alumni</th><th>Course</th><th>Year</th><th>Employed?</th><th>Job Relevance</th><th>Salary Range</th><th>Location</th><th>Submitted</th></tr></thead>
                <tbody>
                    <?php foreach ($survey_list as $s): ?>
                    <tr>
                        <td><div style="display:flex;align-items:center;gap:8px;"><div class="t-avatar"><?= avatarHtml($s['profile_photo'] ?? null, strtoupper(substr($s['first_name'],0,1))) ?></div><div><div class="t-name"><?= htmlspecialchars($s['first_name'].' '.$s['last_name']) ?></div><div style="font-size:11px;color:var(--text-light);"><?= htmlspecialchars($s['student_number']) ?></div></div></div></td>
                        <td><span class="chip chip-blue"><?= htmlspecialchars($s['course_code']) ?></span></td>
                        <td><?= $s['survey_year'] ?></td>
                        <td><span class="chip <?= $s['is_employed'] ? 'chip-green' : (!empty($s['is_studying']) ? 'chip-blue' : 'chip-red') ?>"><?= $s['is_employed'] ? (!empty($s['is_studying']) ? 'Yes · Studying' : 'Yes') : (!empty($s['is_studying']) ? 'Studying' : 'No') ?></span></td>
                        <td><span class="chip chip-gray" style="font-size:10px;"><?= $s['job_relevance'] ? ucwords(str_replace('_',' ',$s['job_relevance'])) : '—' ?></span></td>
                        <td style="font-size:12px;"><?= $s['salary_range'] ? str_replace('_','–', str_replace('k','K',$s['salary_range'])) : '—' ?></td>
                        <td><span class="chip <?= $s['is_local'] ? 'chip-blue' : 'chip-amber' ?>"><?= $s['is_local'] ? '🇵🇭 Local' : '✈ Abroad' ?></span></td>
                        <td class="text-muted" style="font-size:12px;"><?= date('M j, Y', strtotime($s['submitted_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <span class="page-info"><?= $total ?> records · Page <?= $page ?> of <?= $total_pages ?></span>
                <?php if ($page > 1): ?>
                <a href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>&year=<?= $filter_year ?>&level=<?= urlencode($filter_level) ?>" class="page-btn">‹</a>
                <?php endif; ?>
                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                <a href="?page=<?= $p ?>&search=<?= urlencode($search) ?>&year=<?= $filter_year ?>&level=<?= urlencode($filter_level) ?>" class="page-btn <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                <a href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>&year=<?= $filter_year ?>&level=<?= urlencode($filter_level) ?>" class="page-btn">›</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php
require 'includes/footer.php';
