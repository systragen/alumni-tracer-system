<?php
// admin/employment.php
session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');

$active_page = 'employment';
$msg = ''; $msg_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $pdo->prepare("
            INSERT INTO employment (alumni_id,company_name,job_title,industry,employment_type,is_current,start_date,end_date)
            VALUES (?,?,?,?,?,?,?,?)
        ")->execute([
            (int)$_POST['alumni_id'],
            trim($_POST['company_name']),
            trim($_POST['job_title']),
            trim($_POST['industry']),
            $_POST['employment_type'],
            isset($_POST['is_current']) ? 1 : 0,
            $_POST['start_date'] ?: null,
            $_POST['end_date']   ?: null,
        ]);
        // Pag is_current, i-clear ang ibang current jobs
        if (isset($_POST['is_current'])) {
            $pdo->prepare("UPDATE employment SET is_current=0 WHERE alumni_id=? AND id!=?")
                ->execute([(int)$_POST['alumni_id'], $pdo->lastInsertId()]);
        }
        log_action($pdo, 'employment', (int)$pdo->lastInsertId(), 'INSERT', null, ['alumni_id' => (int)$_POST['alumni_id'], 'company' => trim($_POST['company_name']), 'job_title' => trim($_POST['job_title']), 'type' => $_POST['employment_type']]);
        $msg = 'Employment record added!'; $msg_type = 'success';
    }
    if ($action === 'delete') {
        $msg = 'Deleting employment records is disabled.';
        $msg_type = 'error';
    }
}

$search = trim($_GET['search'] ?? '');
$filter_type = $_GET['type'] ?? '';
$filter_level = in_array($_GET['level'] ?? '', ['college','shs'], true) ? $_GET['level'] : '';
$lvl_sql = $filter_level === 'shs' ? "a.course_id IN (SELECT id FROM courses WHERE department = 'Senior High School')"
         : ($filter_level === 'college' ? "a.course_id NOT IN (SELECT id FROM courses WHERE COALESCE(department,'') = 'Senior High School')" : '1=1');
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$offset = ($page - 1) * $per_page;

$params = []; $where = ['1=1'];
if ($search) {
    $where[] = "(a.first_name LIKE ? OR a.last_name LIKE ? OR e.company_name LIKE ? OR e.job_title LIKE ?)";
    $params = array_merge($params, ["%$search%","%$search%","%$search%","%$search%"]);
}
if ($filter_type) { $where[] = 'e.employment_type = ?'; $params[] = $filter_type; }
if ($filter_level) { $where[] = $lvl_sql; }
$where_sql = implode(' AND ', $where);

$total_stmt = $pdo->prepare("SELECT COUNT(*) FROM employment e JOIN alumni a ON a.id = e.alumni_id WHERE $where_sql");
$total_stmt->execute($params);
$total = (int)$total_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));

if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $per_page;
}

$records = $pdo->prepare("
    SELECT e.*, a.first_name, a.last_name, a.profile_photo, c.code AS course_code
    FROM employment e
    JOIN alumni a ON a.id = e.alumni_id
    JOIN courses c ON c.id = a.course_id
    WHERE $where_sql
    ORDER BY e.is_current DESC, e.start_date DESC
    LIMIT $per_page OFFSET $offset
 ");
$records->execute($params);
$emp_list = $records->fetchAll(PDO::FETCH_ASSOC);

$alumni_list = $pdo->query("
    SELECT a.id, CONCAT(a.first_name, ' ', a.last_name) AS full_name,
           a.student_number, a.batch_year, c.code AS course_code,
           c.department
    FROM alumni a
    JOIN courses c ON c.id = a.course_id
    ORDER BY CASE WHEN COALESCE(c.department, '') = 'Senior High School' THEN 1 ELSE 0 END,
             c.code, a.batch_year DESC, a.first_name, a.last_name
")->fetchAll(PDO::FETCH_ASSOC);
$alumni_choices = array_map(static function (array $alumni): array {
    return [
        'id'             => (int)$alumni['id'],
        'level'          => ($alumni['department'] ?? '') === 'Senior High School' ? 'shs' : 'college',
        'course'         => (string)$alumni['course_code'],
        'batch'          => (string)$alumni['batch_year'],
        'name'           => (string)$alumni['full_name'],
        'student_number' => (string)$alumni['student_number'],
    ];
}, $alumni_list);
$employed_count = $pdo->query("SELECT COUNT(*) FROM employment e JOIN alumni a ON a.id=e.alumni_id WHERE e.is_current=1 AND e.employment_type!='unemployed' AND $lvl_sql")->fetchColumn();
$total_records  = $pdo->query("SELECT COUNT(*) FROM employment e JOIN alumni a ON a.id=e.alumni_id WHERE $lvl_sql")->fetchColumn();
$alumni_total   = (int)$pdo->query("SELECT COUNT(*) FROM alumni a WHERE $lvl_sql")->fetchColumn();
?>
<?php
$page_title = "Employment";
$user_role = 'Admin';
ob_start(); ?>
<button class="btn-add" onclick="openModal('add-emp-modal')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="14" height="14"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg> Add Record</button>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <?php if ($msg): ?><div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <div class="stats-grid stats-grid-3">
            <div class="stat-card"><div class="stat-icon-wrap icon-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg></div><div class="stat-text"><div class="stat-label">Currently Employed</div><div class="stat-value"><?= $employed_count ?></div></div></div>
            <div class="stat-card"><div class="stat-icon-wrap icon-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></div><div class="stat-text"><div class="stat-label">Total Records</div><div class="stat-value"><?= $total_records ?></div></div></div>
            <div class="stat-card"><div class="stat-icon-wrap icon-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg></div><div class="stat-text"><div class="stat-label">Employment Rate</div><div class="stat-value"><?= $alumni_total > 0 ? round($employed_count / $alumni_total * 100, 1) : 0 ?>%</div></div></div>
        </div>
        <div class="card">
            <div class="filter-bar">
                <form method="GET" style="display:contents;">
                    <div class="search-wrap"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><input class="search-input" type="text" name="search" placeholder="Search alumni, company, position..." value="<?= htmlspecialchars($search) ?>"></div>
                    <select class="select-field" name="level" style="width:auto;min-width:130px;">
                        <option value="">All Levels</option>
                        <option value="college" <?= $filter_level==='college'?'selected':'' ?>>College</option>
                        <option value="shs" <?= $filter_level==='shs'?'selected':'' ?>>Senior High (SHS)</option>
                    </select>
                    <select class="select-field" name="type" style="width:auto;min-width:140px;">
                        <option value="">All Types</option>
                        <?php foreach (['full-time','part-time','self-employed','freelance','unemployed'] as $t): ?>
                        <option value="<?= $t ?>" <?= $filter_type===$t?'selected':'' ?>><?= ucfirst($t) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn-primary btn-sm">Filter</button>
                    <?php if ($search||$filter_type||$filter_level): ?><a href="employment.php" class="btn-secondary btn-sm">Clear</a><?php endif; ?>
                </form>
            </div>
            <?php if (empty($emp_list)): ?>
            <div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg><p>Walang employment records.</p></div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th>Alumni</th><th>Company</th><th>Position</th><th>Industry</th><th>Type</th><th>Period</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($emp_list as $e): ?>
                    <tr>
                        <td><div style="display:flex;align-items:center;gap:8px;"><div class="t-avatar"><?= avatarHtml($e['profile_photo'] ?? null, strtoupper(substr($e['first_name'],0,1))) ?></div><div><div class="t-name"><?= htmlspecialchars($e['first_name'].' '.$e['last_name']) ?></div><span class="chip chip-blue" style="font-size:10px;"><?= htmlspecialchars($e['course_code']) ?></span></div></div></td>
                        <td class="t-name"><?= htmlspecialchars($e['company_name'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($e['job_title'] ?? '—') ?></td>
                        <td><span class="chip chip-gray"><?= htmlspecialchars($e['industry'] ?? '—') ?></span></td>
                        <td><?= ucfirst($e['employment_type']) ?></td>
                        <td class="text-muted" style="font-size:12px;"><?= $e['start_date'] ? date('M Y',strtotime($e['start_date'])) : '—' ?> — <?= $e['is_current'] ? 'Present' : ($e['end_date'] ? date('M Y',strtotime($e['end_date'])) : '—') ?></td>
                        <td><span class="chip <?= $e['is_current'] ? 'chip-green' : 'chip-gray' ?>"><?= $e['is_current'] ? 'Current' : 'Past' ?></span></td>
                        <td></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <span class="page-info"><?= $total ?> records · Page <?= $page ?> of <?= $total_pages ?></span>
                <?php if ($page > 1): ?>
                <a href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($filter_type) ?>&level=<?= urlencode($filter_level) ?>" class="page-btn">‹</a>
                <?php endif; ?>
                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                <a href="?page=<?= $p ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($filter_type) ?>&level=<?= urlencode($filter_level) ?>" class="page-btn <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                <a href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>&type=<?= urlencode($filter_type) ?>&level=<?= urlencode($filter_level) ?>" class="page-btn">›</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php ob_start(); ?>
<!-- Add Employment Modal -->
<div class="modal-backdrop" id="add-emp-modal">
    <div class="modal">
        <div class="modal-head"><h3>Add Employment Record</h3><button class="modal-close" onclick="closeModal('add-emp-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="alumni-level">1. Alumni Level *</label>
                    <select class="select-field" id="alumni-level" required>
                        <option value="">Select College or Senior High</option>
                        <option value="college">College</option>
                        <option value="shs">Senior High</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="alumni-course">2. Course *</label>
                    <select class="select-field" id="alumni-course" disabled>
                        <option value="">Select a level first</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="alumni-batch">3. Batch Year *</label>
                    <select class="select-field" id="alumni-batch" disabled>
                        <option value="">Select a course first</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="alumni-search">4. Search Alumni</label>
                    <input class="input-field" type="search" id="alumni-search"
                           placeholder="Search by name or student number" autocomplete="off" disabled>
                </div>
                <div class="form-group">
                    <label class="form-label" for="alumni-select">Alumni *</label>
                    <select class="select-field" name="alumni_id" id="alumni-select" required disabled>
                        <option value="">Select a batch first</option>
                    </select>
                </div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Company Name</label><input class="input-field" type="text" name="company_name"></div>
                    <div class="form-group"><label class="form-label">Job Title</label><input class="input-field" type="text" name="job_title"></div>
                </div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Industry</label><input class="input-field" type="text" name="industry" placeholder="IT, Healthcare, BPO..."></div>
                    <div class="form-group"><label class="form-label">Employment Type *</label><select class="select-field" name="employment_type" required><option value="full-time">Full-time</option><option value="part-time">Part-time</option><option value="self-employed">Self-employed</option><option value="freelance">Freelance</option><option value="unemployed">Unemployed</option></select></div>
                </div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Start Date</label><input class="input-field" type="date" name="start_date"></div>
                    <div class="form-group"><label class="form-label">End Date</label><input class="input-field" type="date" name="end_date"></div>
                </div>
                <div class="form-group"><label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="is_current"> <span class="form-label" style="margin:0;">Current Job</span></label></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn-secondary" onclick="closeModal('add-emp-modal')">Cancel</button><button type="submit" class="btn-primary">Save Record</button></div>
        </form>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el => el.addEventListener('click', e => { if(e.target===el) el.classList.remove('show'); }));

var alumniChoices = <?= json_encode($alumni_choices, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
(function() {
    var levelSelect = document.getElementById('alumni-level');
    var courseSelect = document.getElementById('alumni-course');
    var batchSelect = document.getElementById('alumni-batch');
    var searchInput = document.getElementById('alumni-search');
    var alumniSelect = document.getElementById('alumni-select');
    if (!levelSelect || !courseSelect || !batchSelect || !searchInput || !alumniSelect) return;

    Array.from(levelSelect.options).forEach(function(option) {
        if (option.value) {
            option.disabled = !alumniChoices.some(function(alumni) { return alumni.level === option.value; });
        }
    });

    function resetSelect(select, placeholder) {
        select.options.length = 0;
        var option = document.createElement('option');
        option.value = '';
        option.textContent = placeholder;
        select.add(option);
        select.value = '';
        select.disabled = true;
    }

    function fillSelect(select, placeholder, choices) {
        resetSelect(select, placeholder);
        choices.forEach(function(choice) {
            var option = document.createElement('option');
            option.value = choice.value;
            option.textContent = choice.label;
            select.add(option);
        });
        select.disabled = choices.length === 0;
    }

    function updateAlumniOptions() {
        var query = searchInput.value.trim().toLocaleLowerCase();
        var matches = alumniChoices.filter(function(alumni) {
            var matchesGroup = alumni.level === levelSelect.value
                && alumni.course === courseSelect.value
                && alumni.batch === batchSelect.value;
            var searchable = (alumni.name + ' ' + alumni.student_number).toLocaleLowerCase();
            return matchesGroup && searchable.includes(query);
        });

        var placeholder = matches.length
            ? 'Select Alumni'
            : (query ? 'No alumni match that search' : 'No alumni found for this batch');
        resetSelect(alumniSelect, placeholder);
        matches.forEach(function(alumni) {
            var option = document.createElement('option');
            option.value = alumni.id;
            option.textContent = alumni.name + ' (' + alumni.student_number + ')';
            alumniSelect.add(option);
        });
        alumniSelect.disabled = matches.length === 0;
    }

    levelSelect.addEventListener('change', function() {
        resetSelect(courseSelect, 'Select a level first');
        resetSelect(batchSelect, 'Select a course first');
        resetSelect(alumniSelect, 'Select a batch first');
        searchInput.value = '';
        searchInput.disabled = true;

        var courses = Array.from(new Set(alumniChoices
            .filter(function(alumni) { return alumni.level === levelSelect.value; })
            .map(function(alumni) { return alumni.course; })))
            .sort(function(a, b) { return a.localeCompare(b); });
        fillSelect(courseSelect, courses.length ? 'Select Course' : 'No courses available', courses.map(function(course) {
            return { value: course, label: course };
        }));
    });

    courseSelect.addEventListener('change', function() {
        resetSelect(batchSelect, 'Select a course first');
        resetSelect(alumniSelect, 'Select a batch first');
        searchInput.value = '';
        searchInput.disabled = true;

        var batches = Array.from(new Set(alumniChoices
            .filter(function(alumni) {
                return alumni.level === levelSelect.value && alumni.course === courseSelect.value;
            })
            .map(function(alumni) { return alumni.batch; })))
            .sort(function(a, b) { return Number(b) - Number(a); });
        fillSelect(batchSelect, batches.length ? 'Select Batch Year' : 'No batches available', batches.map(function(batch) {
            return { value: batch, label: batch };
        }));
    });

    batchSelect.addEventListener('change', function() {
        searchInput.value = '';
        searchInput.disabled = !batchSelect.value;
        updateAlumniOptions();
    });

    searchInput.addEventListener('input', updateAlumniOptions);
})();
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
