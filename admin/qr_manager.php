<?php
// admin/qr_manager.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');
require_once __DIR__ . '/../security.php';
sec_qr_revoke_idle($pdo);   // keep the list accurate: codes unused for 14 days show as revoked

$active_page = 'qr_manager';
$msg         = '';
$msg_type    = '';

if (isset($_SESSION['flash_msg'])) {
    $msg      = $_SESSION['flash_msg'];
    $msg_type = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
}

// ── POST actions ──────────────────────────────────────────────────────────────
// Note: there is no "generate" action here on purpose. Personal QR codes are
// created automatically when an alumni record is added (and emailed to them),
// and event passes are created automatically via "Send Invitations" on the
// Events page. This page is for viewing/managing those, not creating new ones.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'revoke') {
        $token_id = (int) ($_POST['token_id'] ?? 0);
        if ($token_id > 0) {
            $pdo->prepare("UPDATE qr_tokens SET status = 'revoked' WHERE id = ?")
                ->execute([$token_id]);
            log_action($pdo, 'qr_tokens', $token_id, 'UPDATE', ['status' => 'active'], ['status' => 'revoked']);
            $_SESSION['flash_msg']  = 'Token revoked.';
            $_SESSION['flash_type'] = 'success';
            header('Location: qr_manager.php');
            exit;
        }
    }
}

// ── Personal QR tokens: filter + pagination ─────────────────────────────────
$filter_alumni = (int) ($_GET['alumni_id'] ?? 0);
$search        = trim((string)($_GET['q'] ?? ''));
$search        = mb_substr($search, 0, 60);
$filter_batch  = (int) ($_GET['batch'] ?? 0);
$filter_course = (int) ($_GET['course'] ?? 0);
$filter_level  = in_array($_GET['level'] ?? '', ['college','shs'], true) ? $_GET['level'] : '';
$lvl_sql = $filter_level === 'shs' ? "a.course_id IN (SELECT id FROM courses WHERE department = 'Senior High School')"
         : ($filter_level === 'college' ? "a.course_id NOT IN (SELECT id FROM courses WHERE COALESCE(department,'') = 'Senior High School')" : '1=1');
$page          = max(1, (int)($_GET['page'] ?? 1));
$per_page      = 10;
$offset        = ($page - 1) * $per_page;
$params        = [];
$where         = [];

if ($filter_alumni > 0) {
    $where[]  = 'qt.alumni_id = ?';
    $params[] = $filter_alumni;
}
if ($filter_level) { $where[] = $lvl_sql; }
if ($filter_batch > 0)  { $where[] = 'a.batch_year = ?'; $params[] = $filter_batch; }
if ($filter_course > 0) { $where[] = 'a.course_id = ?';  $params[] = $filter_course; }
if ($search !== '') {
    // Type-to-search by name, student number or email (no giant dropdown)
    $like     = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $where[]  = "(a.first_name LIKE ? OR a.last_name LIKE ? OR CONCAT(a.first_name, ' ', a.last_name) LIKE ? OR a.student_number LIKE ? OR a.email LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}
$where_sql = $where ? implode(' AND ', $where) : '1=1';

$total_stmt = $pdo->prepare("SELECT COUNT(*) FROM qr_tokens qt JOIN alumni a ON a.id = qt.alumni_id WHERE $where_sql");
$total_stmt->execute($params);
$total = (int) $total_stmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $per_page;
}

try {
    $stmt = $pdo->prepare("
        SELECT qt.*,
               a.first_name, a.last_name, a.student_number, a.batch_year, a.profile_photo,
               COALESCE(c.code, 'N/A') AS course_code
        FROM qr_tokens qt
        JOIN alumni  a ON a.id = qt.alumni_id
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE $where_sql
        ORDER BY qt.created_at DESC
        LIMIT $per_page OFFSET $offset
    ");
    $stmt->execute($params);
    $token_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $token_list = [];
}

$active_tokens = array_filter($token_list, fn($t) => $t['status'] === 'active');
$result_alumni_ids = array_unique(array_column($token_list, 'alumni_id'));
$show_preview      = ($filter_alumni > 0 || $search !== '') && count($result_alumni_ids) === 1 && !empty($active_tokens);
$qs_extra          = ($filter_alumni ? '&alumni_id=' . $filter_alumni : '') . ($filter_level ? '&level=' . $filter_level : '') . ($filter_batch ? '&batch=' . $filter_batch : '') . ($filter_course ? '&course=' . $filter_course : '') . ($search !== '' ? '&q=' . urlencode($search) : '');

// ── Event passes: filter by event + pagination ──────────────────────────────
$filter_event = (int) ($_GET['event_id'] ?? 0);
$ev_page      = max(1, (int)($_GET['ev_page'] ?? 1));
$ev_per_page  = 10;
$ev_offset    = ($ev_page - 1) * $ev_per_page;
$ev_where     = [];
$ev_params    = [];

if ($filter_event > 0) {
    $ev_where[]  = 'ea.event_id = ?';
    $ev_params[] = $filter_event;
}
$ev_where_sql = $ev_where ? implode(' AND ', $ev_where) : '1=1';

$ev_total_stmt = $pdo->prepare("SELECT COUNT(*) FROM event_attendance ea WHERE $ev_where_sql");
$ev_total_stmt->execute($ev_params);
$ev_total = (int) $ev_total_stmt->fetchColumn();
$ev_total_pages = max(1, (int)ceil($ev_total / $ev_per_page));
if ($ev_page > $ev_total_pages) {
    $ev_page = $ev_total_pages;
    $ev_offset = ($ev_page - 1) * $ev_per_page;
}

try {
    $stmt = $pdo->prepare("
        SELECT ea.*, a.first_name, a.last_name, a.student_number, a.profile_photo,
               COALESCE(c.code, 'N/A') AS course_code, e.name AS event_name, e.event_date
        FROM event_attendance ea
        JOIN alumni  a ON a.id = ea.alumni_id
        JOIN events  e ON e.id = ea.event_id
        LEFT JOIN courses c ON c.id = a.course_id
        WHERE $ev_where_sql
        ORDER BY ea.invited_at DESC
        LIMIT $ev_per_page OFFSET $ev_offset
    ");
    $stmt->execute($ev_params);
    $event_pass_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $event_pass_list = [];
}

$batch_options  = $pdo->query("SELECT DISTINCT batch_year FROM alumni ORDER BY batch_year DESC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
$course_options = $pdo->query("SELECT id, code FROM courses ORDER BY code")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$events_list = $pdo->query("SELECT id, name FROM events ORDER BY event_date DESC")->fetchAll(PDO::FETCH_ASSOC);

// ── Stats ─────────────────────────────────────────────────────────────────────
$active_count  = (int) $pdo->query("SELECT COUNT(*) FROM qr_tokens qt JOIN alumni a ON a.id = qt.alumni_id WHERE qt.status = 'active' AND $lvl_sql")->fetchColumn();
$used_count    = (int) $pdo->query("SELECT COUNT(*) FROM qr_tokens qt JOIN alumni a ON a.id = qt.alumni_id WHERE qt.status = 'used' AND $lvl_sql")->fetchColumn();
$revoked_count = (int) $pdo->query("SELECT COUNT(*) FROM qr_tokens qt JOIN alumni a ON a.id = qt.alumni_id WHERE qt.status = 'revoked' AND $lvl_sql")->fetchColumn();

$ev_invited_count    = (int) $pdo->query("SELECT COUNT(*) FROM event_attendance WHERE status = 'invited'")->fetchColumn();
$ev_checked_in_count = (int) $pdo->query("SELECT COUNT(*) FROM event_attendance WHERE status = 'checked_in'")->fetchColumn();

// ── User initials ─────────────────────────────────────────────────────────────
$_full     = $_SESSION['full_name'] ?? 'Administrator';
$_parts    = explode(' ', trim($_full));
$_initials = strtoupper(substr($_parts[0], 0, 1) . (isset($_parts[1]) ? substr($_parts[1], 0, 1) : ''));
?>
<?php
$page_title = "QR Manager";
$user_role = 'Admin';
$doc_title = "QR Manager — Alumni Tracer";
ob_start(); ?>
<script src="../assets/js/qrcode.min.js"></script>
<style>
.modal { background: #fff; border-radius: 14px; width: 100%; max-width: 340px; box-shadow: 0 8px 40px rgba(0,0,0,.18); overflow: hidden; animation: modal-in .18s ease; }

@keyframes modal-in { from { opacity: 0; transform: translateY(-12px); } to { opacity: 1; transform: translateY(0); } }

.modal-head { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px; border-bottom: 1px solid #f0f2f5; }

.modal-head h3 { font-size: 15px; font-weight: 700; margin: 0; }

.modal-close { background: none; border: none; font-size: 18px; cursor: pointer; color: #9ca3af; line-height: 1; padding: 2px 6px; border-radius: 6px; transition: background .15s; }

.modal-close:hover { background: #f0f2f5; color: #333; }

.modal-body { padding: 22px; display: flex; flex-direction: column; align-items: center; gap: 10px; }

.modal-foot { display: flex; justify-content: center; gap: 10px; padding: 16px 22px; border-top: 1px solid #f0f2f5; background: #fafbfd; }

.select-field { width: 100%; padding: 9px 12px; border: 1.5px solid #e2e5ee; border-radius: 8px; font-size: 13px; font-family: inherit; color: #1a1a2e; background: #fff; outline: none; }

.btn-primary { padding: 9px 20px; background: #1e1b6e; color: #fff; border: none; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; transition: opacity .15s; }

.btn-primary:hover { opacity: .85; }

.btn-secondary { padding: 9px 20px; background: #f0f2f5; color: #1a1a2e; border: 1.5px solid #e2e5ee; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; transition: background .15s; display: inline-flex; align-items: center; }

.btn-secondary:hover { background: #e4e7ef; }

.btn-danger { padding: 6px 14px; background: #fdecea; color: #c0392b; border: 1.5px solid #f5c6c3; border-radius: 7px; font-size: 12px; font-weight: 600; cursor: pointer; transition: background .15s; }

.btn-danger:hover { background: #f9d5d2; }

.btn-sm { padding: 6px 14px; font-size: 12px; }

.alert { padding: 12px 18px; border-radius: 10px; font-size: 13px; font-weight: 500; margin-bottom: 20px; }

.alert-success { background: #e8f5e9; color: #2e7d32; border: 1px solid #c8e6c9; }

.alert-error   { background: #fdecea; color: #c0392b; border: 1px solid #f5c6c3; }

.chip        { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; }

.chip-green  { background: #e8f5e9; color: #2e7d32; }

.chip-blue   { background: #e8f0fe; color: #3d5afe; }

.chip-red    { background: #fdecea; color: #c0392b; }

.chip-amber  { background: #fff8e1; color: #f57f17; }

.chip-gray   { background: #f0f2f5; color: #555e7a; }

.section-gap { margin-bottom: 24px; }

@media (max-width: 520px) { .modal { max-width: 100%; } }
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <?php if ($msg): ?>
        <div class="alert alert-<?= htmlspecialchars($msg_type) ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <!-- ══ PERSONAL LOGIN QR ══ -->
        <div class="section-gap">
            <h3 style="font-size:14px;font-weight:700;color:var(--text-dark);margin-bottom:12px;">Personal Login QR</h3>

            <div class="stats-grid stats-grid-3" style="margin-bottom: 18px;">
                <div class="stat-card">
                    <div class="stat-icon icon-green">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="3" width="5" height="5" rx="1"/><rect x="16" y="3" width="5" height="5" rx="1"/>
                            <rect x="3" y="16" width="5" height="5" rx="1"/><path d="M16 16h5v5h-5z"/>
                        </svg>
                    </div>
                    <div class="stat-text">
                        <div class="stat-label">Active</div>
                        <div class="stat-value"><?= number_format($active_count) ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-blue">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                    </div>
                    <div class="stat-text">
                        <div class="stat-label">Used</div>
                        <div class="stat-value"><?= number_format($used_count) ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-red">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                    </div>
                    <div class="stat-text">
                        <div class="stat-label">Revoked</div>
                        <div class="stat-value"><?= number_format($revoked_count) ?></div>
                    </div>
                </div>
            </div>

            <?php if ($show_preview): ?>
            <div class="card" style="margin-bottom: 18px;">
                <div class="card-head">
                    <h3>QR Code Preview — <?= htmlspecialchars($token_list[0]['first_name'] . ' ' . $token_list[0]['last_name']) ?></h3>
                </div>
                <div style="padding: 20px; display: flex; gap: 20px; align-items: flex-start; flex-wrap: wrap;">
                    <?php foreach ($active_tokens as $t): ?>
                    <div style="text-align: center;">
                        <canvas id="qr-<?= (int) $t['id'] ?>" style="border: 2px solid #f0f2f5; border-radius: 10px; padding: 8px; display: block;"></canvas>
                        <img id="qr-fallback-<?= (int) $t['id'] ?>" alt="QR code preview" style="display:none; width: 150px; height: 150px; border: 2px solid #f0f2f5; border-radius: 10px; padding: 8px;" />
                        <div style="font-size: 11px; color: var(--text-light); margin-top: 6px;"><?= htmlspecialchars(ucfirst($t['purpose'])) ?></div>
                        <button onclick="downloadQR(<?= (int) $t['id'] ?>, '<?= htmlspecialchars($t['purpose']) ?>')" class="btn-secondary btn-sm" style="margin-top: 8px;">Download</button>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="card">
                <div class="filter-bar" style="padding: 14px 22px; border-bottom: 1px solid #f0f2f5; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <form method="GET" style="display: contents;">
                        <input class="input-field" type="search" name="q" value="<?= htmlspecialchars($search) ?>" maxlength="60"
                               placeholder="Search by name, student number or email" style="min-width:280px; flex:1; max-width:420px;">
                        <select class="select-field" name="level" style="width:auto; min-width:120px;">
                            <option value="">All Levels</option>
                            <option value="college" <?= $filter_level === 'college' ? 'selected' : '' ?>>College</option>
                            <option value="shs" <?= $filter_level === 'shs' ? 'selected' : '' ?>>Senior High (SHS)</option>
                        </select>
                        <select class="select-field" name="batch" style="width:auto; min-width:120px;">
                            <option value="">All Batches</option>
                            <?php foreach ($batch_options as $b): ?>
                            <option value="<?= (int) $b ?>" <?= $filter_batch === (int) $b ? 'selected' : '' ?>><?= (int) $b ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select class="select-field" name="course" style="width:auto; min-width:120px;">
                            <option value="">All Courses</option>
                            <?php foreach ($course_options as $co): ?>
                            <option value="<?= (int) $co['id'] ?>" <?= $filter_course === (int) $co['id'] ? 'selected' : '' ?>><?= htmlspecialchars($co['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn-primary btn-sm">Filter</button>
                        <?php if ($filter_alumni || $filter_level || $filter_batch || $filter_course || $search !== ''): ?>
                        <a href="qr_manager.php" class="btn-secondary btn-sm">Clear</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="table-scroll"><table class="data-table">
                    <thead>
                        <tr><th>Alumni</th><th>Token</th><th>Purpose</th><th>Status</th><th>Created</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($token_list)): ?>
                        <tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-light);">No QR tokens found.</td></tr>
                        <?php else: foreach ($token_list as $t):
                            $status_chip = match($t['status']) {
                                'active'  => 'chip-green', 'used' => 'chip-blue',
                                'revoked' => 'chip-red',   'expired' => 'chip-amber',
                                default   => 'chip-gray',
                            };
                        ?>
                        <tr>
                            <td>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <div class="t-avatar"><?= avatarHtml($t['profile_photo'] ?? null, strtoupper(substr($t['first_name'], 0, 1))) ?></div>
                                    <div>
                                        <div style="font-weight: 600; font-size: 13px;"><?= htmlspecialchars($t['first_name'] . ' ' . $t['last_name']) ?></div>
                                        <span class="chip chip-blue" style="font-size: 10px;"><?= htmlspecialchars($t['course_code']) ?></span>
                                        <span class="text-muted" style="font-size: 10px; margin-left: 4px;"><?= htmlspecialchars($t['student_number']) ?> · Batch <?= (int) ($t['batch_year'] ?? 0) ?></span>
                                    </div>
                                </div>
                            </td>
                            <td><code><?= htmlspecialchars(substr($t['token'], 0, 16)) ?>…</code></td>
                            <td><span class="chip chip-blue"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $t['purpose']))) ?></span></td>
                            <td><span class="chip <?= $status_chip ?>"><?= htmlspecialchars(ucfirst($t['status'])) ?></span></td>
                            <td class="text-muted" style="font-size: 12px;"><?= date('M j, Y', strtotime($t['created_at'])) ?></td>
                            <td>
                                <?php if ($t['status'] === 'active'): ?>
                                <form method="POST" onsubmit="return confirm('Revoke this token? This cannot be undone.');" style="display: inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="revoke">
                                    <input type="hidden" name="token_id" value="<?= (int) $t['id'] ?>">
                                    <button type="submit" class="btn-danger btn-sm">Revoke</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table></div>

                <?php if ($total_pages > 1): ?>
                <div class="pagination">
                    <span class="page-info"><?= $total ?> records · Page <?= $page ?> of <?= $total_pages ?></span>
                    <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?><?= $qs_extra ?>" class="page-btn">‹</a><?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                    <a href="?page=<?= $p ?><?= $qs_extra ?>" class="page-btn <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $total_pages): ?><a href="?page=<?= $page + 1 ?><?= $qs_extra ?>" class="page-btn">›</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ══ EVENT PASSES ══ -->
        <div>
            <h3 style="font-size:14px;font-weight:700;color:var(--text-dark);margin-bottom:12px;">Event Passes</h3>

            <div class="stats-grid stats-grid-2" style="margin-bottom: 18px;">
                <div class="stat-card">
                    <div class="stat-icon icon-amber">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
                    </div>
                    <div class="stat-text">
                        <div class="stat-label">Invited (not checked in)</div>
                        <div class="stat-value"><?= number_format($ev_invited_count) ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-green">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg>
                    </div>
                    <div class="stat-text">
                        <div class="stat-label">Checked In</div>
                        <div class="stat-value"><?= number_format($ev_checked_in_count) ?></div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="filter-bar" style="padding: 14px 22px; border-bottom: 1px solid #f0f2f5; display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <form method="GET" style="display: contents;">
                        <select class="select-field" name="event_id" style="min-width: 220px;">
                            <option value="">All Events</option>
                            <?php foreach ($events_list as $e): ?>
                            <option value="<?= (int) $e['id'] ?>" <?= $filter_event === (int) $e['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($e['name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn-primary btn-sm">Filter</button>
                        <?php if ($filter_event): ?>
                        <a href="qr_manager.php" class="btn-secondary btn-sm">Clear</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="table-scroll"><table class="data-table">
                    <thead>
                        <tr><th>Alumni</th><th>Event</th><th>Status</th><th>Sent</th><th>Checked In</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($event_pass_list)): ?>
                        <tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-light);">No event passes found. Send invitations from the Events page.</td></tr>
                        <?php else: foreach ($event_pass_list as $p): ?>
                        <tr>
                            <td>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <div class="t-avatar"><?= avatarHtml($p['profile_photo'] ?? null, strtoupper(substr($p['first_name'], 0, 1))) ?></div>
                                    <div>
                                        <div style="font-weight: 600; font-size: 13px;"><?= htmlspecialchars($p['first_name'] . ' ' . $p['last_name']) ?></div>
                                        <span class="chip chip-blue" style="font-size: 10px;"><?= htmlspecialchars($p['course_code']) ?></span>
                                        <span class="text-muted" style="font-size: 10px; margin-left: 4px;"><?= htmlspecialchars($p['student_number']) ?></span>
                                    </div>
                                </div>
                            </td>
                            <td><?= htmlspecialchars($p['event_name']) ?></td>
                            <?php
                            $p_ended = strtotime($p['event_date']) < strtotime('today');
                            $p_chip = $p['status'] === 'checked_in' ? 'chip-green' : ($p_ended ? 'chip-gray' : 'chip-amber');
                            $p_label = $p['status'] === 'checked_in' ? 'Checked In' : ($p_ended ? 'Expired' : 'Invited');
                            ?>
                            <td><span class="chip <?= $p_chip ?>"><?= $p_label ?></span></td>
                            <td class="text-muted" style="font-size: 12px;"><?= date('M j, Y', strtotime($p['invited_at'])) ?></td>
                            <td class="text-muted" style="font-size: 12px;"><?= $p['checked_in_at'] ? date('M j, g:i A', strtotime($p['checked_in_at'])) : '—' ?></td>
                            <td>
                                <?php if ($p['status'] !== 'checked_in' && !$p_ended): ?>
                                <button class="btn-secondary btn-sm" onclick="viewEventQR('<?= htmlspecialchars(addslashes($p['token'])) ?>', '<?= htmlspecialchars(addslashes($p['first_name'] . ' ' . $p['last_name'])) ?>')">View QR</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table></div>

                <?php if ($ev_total_pages > 1): ?>
                <div class="pagination">
                    <span class="page-info"><?= $ev_total ?> records · Page <?= $ev_page ?> of <?= $ev_total_pages ?></span>
                    <?php if ($ev_page > 1): ?><a href="?ev_page=<?= $ev_page - 1 ?>&event_id=<?= $filter_event ?>" class="page-btn">‹</a><?php endif; ?>
                    <?php for ($p = max(1, $ev_page - 2); $p <= min($ev_total_pages, $ev_page + 2); $p++): ?>
                    <a href="?ev_page=<?= $p ?>&event_id=<?= $filter_event ?>" class="page-btn <?= $p === $ev_page ? 'active' : '' ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($ev_page < $ev_total_pages): ?><a href="?ev_page=<?= $ev_page + 1 ?>&event_id=<?= $filter_event ?>" class="page-btn">›</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- end content -->
<?php ob_start(); ?>
<!-- ══ VIEW EVENT QR MODAL ══ -->
<div class="modal-backdrop" id="view-qr-modal">
    <div class="modal">
        <div class="modal-head">
            <h3 id="view-qr-name">Event Pass</h3>
            <button class="modal-close" onclick="closeModal('view-qr-modal')">✕</button>
        </div>
        <div class="modal-body">
            <canvas id="qr-event-canvas" style="border: 2px solid #f0f2f5; border-radius: 10px; padding: 8px;"></canvas>
            <img id="qr-event-fallback" alt="QR code" style="display:none; width: 200px; height: 200px; border: 2px solid #f0f2f5; border-radius: 10px; padding: 8px;" />
            <p style="font-size:11px;color:var(--text-light);text-align:center;margin:0;">One-time use — becomes invalid after check-in.</p>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn-secondary" onclick="closeModal('view-qr-modal')">Close</button>
        </div>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }
document.querySelectorAll('.modal-backdrop').forEach(el => {
    el.addEventListener('click', e => { if (e.target === el) el.classList.remove('show'); });
});


function renderQR(canvasId, fallbackId, token, size) {
    var canvas   = document.getElementById(canvasId);
    var fallback = document.getElementById(fallbackId);
    if (!canvas) return;

    // Never send a token to an outside site. If the local QR library is missing, show a message instead.
    function showFallback() {
        canvas.style.display = 'none';
        if (fallback) fallback.style.display = 'none';
        if (!canvas.parentNode.querySelector('.qr-error')) {
            var m = document.createElement('div');
            m.className = 'qr-error';
            m.style.cssText = 'font-size:12px;color:#b91c1c;';
            m.textContent = 'QR could not be drawn. Reload the page.';
            canvas.parentNode.appendChild(m);
        }
    }

    if (typeof QRCode === 'undefined' || !QRCode.toCanvas) { showFallback(); return; }

    QRCode.toCanvas(canvas, token, { width: size, margin: 1, color: { dark: '#1e1b6e', light: '#ffffff' } }, function(err) {
        if (err) { console.error('QR render error:', err); showFallback(); }
    });
}

function viewEventQR(token, name) {
    document.getElementById('view-qr-name').textContent = name + ' — Event Pass';
    document.getElementById('qr-event-fallback').style.display = 'none';
    document.getElementById('qr-event-canvas').style.display = 'block';
    renderQR('qr-event-canvas', 'qr-event-fallback', token, 200);
    openModal('view-qr-modal');
}

// ── Personal QR previews (active tokens for filtered alumni) ──
<?php foreach ($active_tokens as $t): ?>
renderQR('qr-<?= (int) $t['id'] ?>', 'qr-fallback-<?= (int) $t['id'] ?>', <?= json_encode($t['token']) ?>, 130);
<?php endforeach; ?>

function downloadQR(id, purpose) {
    var canvas = document.getElementById('qr-' + id);
    var link   = document.createElement('a');
    link.download = 'alumni-qr-' + purpose + '-' + id + '.png';

    if (canvas && canvas.style.display !== 'none') {
        link.href = canvas.toDataURL('image/png');
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        return;
    }
    var img = document.getElementById('qr-fallback-' + id);
    if (!img || !img.src) { alert('QR code not available for download. Please try again.'); return; }
    if (img.complete && img.naturalHeight !== 0) {
        try {
            var tmp = document.createElement('canvas');
            tmp.width  = img.naturalWidth || 150;
            tmp.height = img.naturalHeight || 150;
            tmp.getContext('2d').drawImage(img, 0, 0, tmp.width, tmp.height);
            link.href = tmp.toDataURL('image/png');
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        } catch (err) {
            alert('Unable to download the QR image due to browser security restrictions. Please right-click the QR image and save it manually.');
        }
    } else {
        alert('QR code image is still loading. Please wait a moment and try again.');
    }
}
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
