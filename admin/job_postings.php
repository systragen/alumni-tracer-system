<?php
// admin/job_postings.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');

$active_page = 'job_postings';
$msg = '';
$msg_type = '';

// ── HANDLE ACTIONS ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        require_once __DIR__ . '/includes/mailer.php';

        $title       = trim($_POST['title'] ?? '');
        $company     = trim($_POST['company'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $location    = trim($_POST['location'] ?? '');
        $emp_type    = in_array($_POST['employment_type'] ?? '', ['full-time','part-time','contract','freelance'])
                       ? $_POST['employment_type'] : 'full-time';
        $course_id   = (int)($_POST['course_id'] ?? 0) ?: null; // 0 = All Courses -> NULL

        if (!$title || !$company) {
            $msg = 'Job title and company are required.';
            $msg_type = 'error';
        } else {
            $pdo->prepare("
                INSERT INTO job_postings (title, company, description, location, employment_type, course_id, posted_by)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([$title, $company, $description, $location, $emp_type, $course_id, $_SESSION['user_id']]);
            $job_id = (int)$pdo->lastInsertId();
            log_action($pdo, 'job_postings', $job_id, 'INSERT', null, ['title' => $title, 'company' => $company]);

            // Find unemployed active alumni, filtered by course if one was chosen.
            // "Unemployed" = no employment row with is_current=1 and a real employment_type.
            $params = [];
            $courseFilter = '';
            if ($course_id) {
                $courseFilter = 'AND a.course_id = ?';
                $params[] = $course_id;
            }
            $sql = "
                SELECT a.id, a.first_name, a.last_name, a.email, a.course_id
                FROM alumni a
                WHERE a.status = 'active'
                  AND a.is_studying = 0
                  AND a.email NOT REGEXP '[.](test|invalid|example|localhost|local)$'
                  {$courseFilter}
                  AND a.id NOT IN (
                      SELECT e.alumni_id FROM employment e
                      WHERE e.is_current = 1 AND e.employment_type != 'unemployed'
                  )
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $job = [
                'title'           => $title,
                'company'         => $company,
                'description'     => $description,
                'location'        => $location,
                'employment_type' => $emp_type,
            ];

            $sent = 0;
            $failed = 0;
            foreach ($recipients as $alumni) {
                $result = sendJobPostingEmail($alumni, $job);
                if ($result === true) {
                    $sent++;
                } else {
                    $failed++;
                    error_log('[JobPostings] Send failed for ' . $alumni['email'] . ': ' . $result);
                }
            }

            $pdo->prepare("UPDATE job_postings SET sent_count = ? WHERE id = ?")->execute([$sent, $job_id]);

            if ($sent === 0 && $failed === 0) {
                $msg = 'Job posting saved. No matching unemployed alumni were found to notify.';
                $msg_type = 'info';
            } else {
                $msg = "Job posting saved and emailed to {$sent} unemployed alumni." . ($failed ? " {$failed} failed to send." : '');
                $msg_type = $failed ? 'error' : 'success';
            }
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['job_id'] ?? 0);
        $gone = $pdo->prepare("SELECT title, company FROM job_postings WHERE id=?");
        $gone->execute([$id]);
        $gone = $gone->fetch(PDO::FETCH_ASSOC) ?: null;
        $pdo->prepare("DELETE FROM job_postings WHERE id=?")->execute([$id]);
        log_action($pdo, 'job_postings', $id, 'DELETE', $gone, null);
        $msg = 'Job posting deleted.';
        $msg_type = 'success';
    }
}

// ── FETCH DATA ──────────────────────────────────────────────
$jobs = $pdo->query("
    SELECT jp.*, c.code AS course_code
    FROM job_postings jp
    LEFT JOIN courses c ON c.id = jp.course_id
    ORDER BY jp.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$courses = $pdo->query("SELECT id, code, name FROM courses ORDER BY code")->fetchAll() ?: [];

$total_jobs    = count($jobs);
$total_emailed = array_sum(array_column($jobs, 'sent_count'));
$unemployed_count = (int)$pdo->query("
    SELECT COUNT(*) FROM alumni a
    WHERE a.status = 'active'
      AND a.is_studying = 0
      AND a.id NOT IN (
          SELECT e.alumni_id FROM employment e
          WHERE e.is_current = 1 AND e.employment_type != 'unemployed'
      )
")->fetchColumn();
?>
<?php
$page_title = "Job Postings";
$user_role = 'Admin';
ob_start(); ?>
<button class="btn-add" onclick="openModal('add-modal')">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Post a Job
            </button>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <!-- Stats -->
        <div class="stats-grid stats-grid-3">
            <div class="stat-card">
                <div class="stat-icon icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Total Postings</div>
                    <div class="stat-value"><?= number_format($total_jobs) ?></div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-amber">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Unemployed Alumni</div>
                    <div class="stat-value"><?= number_format($unemployed_count) ?></div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-green">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7z"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Total Emails Sent</div>
                    <div class="stat-value"><?= number_format($total_emailed) ?></div>
                </div>
            </div>
        </div>

        <!-- Jobs Table -->
        <div class="card">
            <?php if (empty($jobs)): ?>
            <div class="empty-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                </svg>
                <p>No job postings yet.</p>
                <button class="btn-add" onclick="openModal('add-modal')">+ Post a Job</button>
            </div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead>
                    <tr>
                        <th>Job</th><th>Course</th><th>Location</th><th>Type</th><th>Emailed To</th><th>Posted</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($jobs as $job): ?>
                    <tr>
                        <td>
                            <div class="t-name"><?= htmlspecialchars($job['title']) ?></div>
                            <div class="email-small"><?= htmlspecialchars($job['company']) ?></div>
                        </td>
                        <td><span class="chip chip-blue"><?= $job['course_code'] ? htmlspecialchars($job['course_code']) : 'All Courses' ?></span></td>
                        <td><?= htmlspecialchars($job['location'] ?: '—') ?></td>
                        <td><span class="chip chip-gray"><?= ucwords(str_replace('-', ' ', $job['employment_type'])) ?></span></td>
                        <td><span class="chip chip-green"><?= (int)$job['sent_count'] ?> alumni</span></td>
                        <td class="text-muted"><?= date('M j, Y', strtotime($job['created_at'])) ?></td>
                        <td>
                            <form method="POST" onsubmit="return confirm('Delete this job posting? This does not un-send the emails already sent.');" style="display:inline;">
            <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="job_id" value="<?= $job['id'] ?>">
                                <button type="submit" class="btn-danger btn-sm btn-icon" title="Delete">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
<?php ob_start(); ?>
<!-- ADD MODAL -->
<div class="modal-backdrop" id="add-modal">
    <div class="modal">
        <div class="modal-head"><h3>Post a New Job</h3><button class="modal-close" onclick="closeModal('add-modal')">✕</button></div>
        <form method="POST" onsubmit="return confirm('This will immediately email unemployed alumni matching your course filter. Continue?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Job Title *</label><input class="input-field" type="text" name="title" required></div>
                    <div class="form-group"><label class="form-label">Company *</label><input class="input-field" type="text" name="company" required></div>
                </div>
                <div class="form-group"><label class="form-label">Description</label>
                    <textarea class="input-field" name="description" rows="4" placeholder="Job details, requirements, how to apply..."></textarea>
                </div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Location</label><input class="input-field" type="text" name="location" placeholder="e.g. Tacloban City"></div>
                    <div class="form-group"><label class="form-label">Employment Type</label>
                        <select class="select-field" name="employment_type">
                            <option value="full-time">Full-time</option>
                            <option value="part-time">Part-time</option>
                            <option value="contract">Contract</option>
                            <option value="freelance">Freelance</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Notify Unemployed Alumni From *</label>
                    <select class="select-field" name="course_id" required>
                        <option value="0">All Courses</option>
                        <?php foreach ($courses as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['code'] . ' — ' . $c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
                        Only alumni currently marked unemployed will receive this email.
                    </small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('add-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Post & Notify Alumni</button>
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
