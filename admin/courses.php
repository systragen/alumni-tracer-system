<?php // admin/courses.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');                                   // admins only
require_once __DIR__ . '/includes/course_level.php';
$active_page = 'courses';

// ── CSRF token (one per session) ───────────────────────────
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];

// ── Flash message (shown once after a redirect) ────────────
$msg = $_SESSION['flash_msg'] ?? ''; $msg_type = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = function (string $m, string $t) { $_SESSION['flash_msg'] = $m; $_SESSION['flash_type'] = $t; header('Location: courses.php'); exit; };

    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $flash('Your session expired. Please try again.', 'error');
    }
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add' || $action === 'edit') {
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $dept = trim($_POST['department'] ?? '');
            if (!preg_match('/^[A-Z0-9\-]{2,20}$/', $code))  $flash('Course code must be 2-20 letters, numbers or dashes (e.g. BSIT).', 'error');
            if ($name === '' || mb_strlen($name) > 100)       $flash('Course name is required (max 100 characters).', 'error');
            if (mb_strlen($dept) > 100)                       $flash('Department is too long (max 100 characters).', 'error');
            $dept = $dept === '' ? null : $dept;

            if ($action === 'add') {
                $pdo->prepare("INSERT INTO courses (code,name,department,is_active) VALUES (?,?,?,1)")->execute([$code, $name, $dept]);
                log_action($pdo, 'courses', (int)$pdo->lastInsertId(), 'INSERT', null, ['code' => $code, 'name' => $name, 'department' => $dept]);
                $flash("Course {$code} added.", 'success');
            } else {
                $id = (int)($_POST['course_id'] ?? 0);
                $active = ((int)($_POST['is_active'] ?? 1)) === 1 ? 1 : 0;
                $old = $pdo->prepare("SELECT code,name,department,is_active FROM courses WHERE id=?");
                $old->execute([$id]); $old = $old->fetch(PDO::FETCH_ASSOC);
                if (!$old) $flash('Course not found.', 'error');
                $pdo->prepare("UPDATE courses SET code=?,name=?,department=?,is_active=? WHERE id=?")->execute([$code, $name, $dept, $active, $id]);
                log_action($pdo, 'courses', $id, 'UPDATE', $old, ['code' => $code, 'name' => $name, 'department' => $dept, 'is_active' => $active]);
                $flash("Course {$code} updated.", 'success');
            }
        }

        if ($action === 'delete') {
            $id = (int)($_POST['course_id'] ?? 0);
            $row = $pdo->prepare("SELECT code,name,department,is_active FROM courses WHERE id=?");
            $row->execute([$id]); $row = $row->fetch(PDO::FETCH_ASSOC);
            if (!$row) $flash('Course not found.', 'error');
            $used = $pdo->prepare("SELECT (SELECT COUNT(*) FROM alumni WHERE course_id=?) + (SELECT COUNT(*) FROM forecast_logs WHERE course_id=?)");
            $used->execute([$id, $id]);
            if ((int)$used->fetchColumn() > 0) {
                $flash('This course has alumni or forecast records, so it cannot be deleted. Set it to Inactive instead.', 'error');
            }
            $pdo->prepare("DELETE FROM courses WHERE id=?")->execute([$id]);
            log_action($pdo, 'courses', $id, 'DELETE', $row, null);
            $flash("Course {$row['code']} deleted.", 'success');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            $flash('That course code already exists, or the course is still in use.', 'error');
        }
        error_log('courses.php: ' . $e->getMessage());
        $flash('Something went wrong. Nothing was changed.', 'error');
    }
}

// College / Senior High School tabs (the Department field decides; see includes/course_level.php)
$level = level_normalize($_GET['level'] ?? 'all');
$level_counts = ['college' => 0, 'shs' => 0];
foreach ($pdo->query("SELECT id, code, name, department FROM courses")->fetchAll(PDO::FETCH_ASSOC) as $lc) {
    $level_counts[course_level((string)$lc['code'], (string)$lc['name'], $lc['department'] ?? '') === 'College' ? 'college' : 'shs']++;
}
$level_counts['all'] = $level_counts['college'] + $level_counts['shs'];
$lv_where = level_sql($pdo, $level, 'c.id');
$shs_ids  = level_sql($pdo, 'shs', 'c.id');                         // "c.id IN (...)" or "1=0"
$lv_order = $shs_ids === '1=0' ? '0' : '(' . $shs_ids . ')';       // College first, then Senior High

$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$offset = ($page - 1) * $per_page;

$total_courses = (int)$level_counts[$level];
$total_pages = max(1, (int)ceil($total_courses / $per_page));

if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $per_page;
}

$courses = $pdo->prepare("
    SELECT c.*, COUNT(a.id) AS alumni_count
    FROM courses c LEFT JOIN alumni a ON a.course_id=c.id
    " . ($lv_where !== '' ? "WHERE $lv_where" : '') . "
    GROUP BY c.id ORDER BY $lv_order ASC, c.code
    LIMIT $per_page OFFSET $offset
");
$courses->execute();
$courses = $courses->fetchAll(PDO::FETCH_ASSOC);
?>
<?php
$page_title = "Courses";
$user_role = 'Admin';
ob_start(); ?>
<button class="btn-add" onclick="openModal('add-course-modal')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="14" height="14"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg> Add Course</button>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <?php if ($msg): ?><div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <div class="card">
            <div class="card-head" style="flex-wrap:wrap;gap:10px;">
                <h3>Courses</h3>
                <div class="level-tabs" style="display:inline-flex;background:#e8ebf5;border-radius:10px;padding:3px;gap:3px;">
                    <?php foreach (['all' => 'All', 'college' => 'College', 'shs' => 'Senior High School'] as $lk => $ll): ?>
                    <a href="?level=<?= $lk ?>" class="<?= $level === $lk ? 'on' : '' ?>"><?= $ll ?> <span class="n"><?= (int)$level_counts[$lk] ?></span></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <style>
.level-tabs a{padding:6px 14px;border-radius:8px;font-size:12.5px;font-weight:700;color:#475569;text-decoration:none}

.level-tabs a .n{font-weight:600;opacity:.65;margin-left:3px}

.level-tabs a.on{background:#1e1b6e;color:#fff;box-shadow:0 2px 6px rgba(30,27,110,.25)}
</style>
            <?php if (empty($courses)): ?>
            <div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg><p>No courses yet.</p><button class="btn-add" onclick="openModal('add-course-modal')">+ Add Course</button></div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th>Code</th><th>Course Name</th><th>Department</th><th>Alumni Count</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php foreach ($courses as $c): ?>
                    <tr>
                        <td><span class="chip chip-blue"><?= htmlspecialchars($c['code']) ?></span></td>
                        <td class="t-name"><?= htmlspecialchars($c['name']) ?></td>
                        <td class="text-muted"><?= htmlspecialchars($c['department']??'—') ?></td>
                        <td><strong><?= (int)$c['alumni_count'] ?></strong> alumni</td>
                        <td><span class="chip <?= $c['is_active'] ? 'chip-green' : 'chip-gray' ?>"><?= $c['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                        <td>
                            <div style="display:flex;gap:6px;">
                                <button class="btn-primary btn-sm btn-icon" onclick="editCourse(<?= htmlspecialchars(json_encode($c)) ?>)" title="Edit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg></button>
                                <?php if ((int)$c['alumni_count'] === 0): ?>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete course <?= htmlspecialchars($c['code'], ENT_QUOTES) ?>? This cannot be undone.');">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="course_id" value="<?= (int)$c['id'] ?>">
                                    <button type="submit" class="btn-danger btn-sm btn-icon" title="Delete"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg></button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <span class="page-info"><?= $total_courses ?> records · Page <?= $page ?> of <?= $total_pages ?></span>
                <?php if ($page > 1): ?>
                <a href="?level=<?= $level ?>&page=<?= $page - 1 ?>" class="page-btn">‹</a>
                <?php endif; ?>
                <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                <a href="?level=<?= $level ?>&page=<?= $p ?>" class="page-btn <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                <a href="?level=<?= $level ?>&page=<?= $page + 1 ?>" class="page-btn">›</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php ob_start(); ?>
<!-- Add Course Modal -->
<div class="modal-backdrop" id="add-course-modal">
    <div class="modal">
        <div class="modal-head"><h3>Add Course</h3><button class="modal-close" onclick="closeModal('add-course-modal')">✕</button></div>
        <form method="POST"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Course Code *</label><input class="input-field" type="text" name="code" placeholder="e.g. BSIT" required></div>
                    <div class="form-group"><label class="form-label">Department</label><input class="input-field" type="text" name="department" placeholder="e.g. IT Department"></div>
                </div>
                <div class="form-group"><label class="form-label">Course Name *</label><input class="input-field" type="text" name="name" placeholder="e.g. BS Information Technology" required></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn-secondary" onclick="closeModal('add-course-modal')">Cancel</button><button type="submit" class="btn-primary">Save Course</button></div>
        </form>
    </div>
</div>

<!-- Edit Course Modal -->
<div class="modal-backdrop" id="edit-course-modal">
    <div class="modal">
        <div class="modal-head"><h3>Edit Course</h3><button class="modal-close" onclick="closeModal('edit-course-modal')">✕</button></div>
        <form method="POST"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="edit"><input type="hidden" name="course_id" id="ec-id">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Course Code *</label><input class="input-field" type="text" name="code" id="ec-code" required></div>
                    <div class="form-group"><label class="form-label">Department</label><input class="input-field" type="text" name="department" id="ec-dept"></div>
                </div>
                <div class="form-group"><label class="form-label">Course Name *</label><input class="input-field" type="text" name="name" id="ec-name" required></div>
                <div class="form-group"><label class="form-label">Status</label><select class="select-field" name="is_active" id="ec-status"><option value="1">Active</option><option value="0">Inactive</option></select></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn-secondary" onclick="closeModal('edit-course-modal')">Cancel</button><button type="submit" class="btn-primary">Update Course</button></div>
        </form>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el => el.addEventListener('click', e => { if(e.target===el) el.classList.remove('show'); }));
function editCourse(d) {
    document.getElementById('ec-id').value=d.id; document.getElementById('ec-code').value=d.code;
    document.getElementById('ec-name').value=d.name; document.getElementById('ec-dept').value=d.department||'';
    document.getElementById('ec-status').value=d.is_active; openModal('edit-course-modal');
}
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
