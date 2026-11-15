<?php
// admin/event_attendance.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');

$active_page = 'events';

$event_id = (int)($_GET['event_id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM events WHERE id = ? LIMIT 1");
$stmt->execute([$event_id]);
$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    header('Location: events.php');
    exit;
}

$attendance = $pdo->prepare("
    SELECT ea.status, ea.invited_at, ea.checked_in_at,
           a.first_name, a.last_name, a.student_number, a.batch_year, a.profile_photo, c.code AS course_code
    FROM event_attendance ea
    JOIN alumni a  ON a.id = ea.alumni_id
    JOIN courses c ON c.id = a.course_id
    WHERE ea.event_id = ?
    ORDER BY ea.status ASC, ea.checked_in_at DESC, ea.invited_at DESC
");
$attendance->execute([$event_id]);
$attendance = $attendance->fetchAll(PDO::FETCH_ASSOC);

$checked_in_count = count(array_filter($attendance, fn($r) => $r['status'] === 'checked_in'));
$invited_count    = count($attendance);
?>
<?php
$page_title = "Attendance";
$page_subtitle = htmlspecialchars($event['name']) . ' · ' . date('M j, Y', strtotime($event['event_date']));
$user_role = 'Admin';
$doc_title = "Attendance — ".htmlspecialchars($event['name'])."";
ob_start(); ?>
<a href="events.php?scan=1" class="btn-add">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                Scan More
            </a>
            <a href="events.php" class="btn-secondary btn-sm">← Back to Events</a>
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <div class="card">
            <div class="card-head">
                <h3><?= $checked_in_count ?> Checked In · <?= $invited_count ?> Invited</h3>
            </div>
            <?php if (empty($attendance)): ?>
            <div class="empty-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
                </svg>
                <p>No one has been invited to this event yet.</p>
                <a href="events.php" class="btn-add">← Back to Events to Send Invitations</a>
            </div>
            <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th><th>Alumni</th><th>Student No.</th><th>Course</th><th>Batch</th><th>Status</th><th>Checked In</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($attendance as $i => $row): ?>
                    <tr>
                        <td class="text-muted"><?= $i + 1 ?></td>
                        <td>
                            <div class="flex-ai-c gap-8">
                                <div class="t-avatar"><?= avatarHtml($row['profile_photo'] ?? null, strtoupper(substr($row['first_name'], 0, 1))) ?></div>
                                <div class="t-name"><?= htmlspecialchars($row['first_name'] . ' ' . $row['last_name']) ?></div>
                            </div>
                        </td>
                        <td><code><?= htmlspecialchars($row['student_number']) ?></code></td>
                        <td><span class="chip chip-blue"><?= htmlspecialchars($row['course_code']) ?></span></td>
                        <td><?= $row['batch_year'] ?></td>
                        <td>
                        <?php
                        $row_ended = strtotime($event['event_date']) < strtotime('today');
                        $row_chip = $row['status'] === 'checked_in' ? 'chip-green' : ($row_ended ? 'chip-gray' : 'chip-amber');
                        $row_label = $row['status'] === 'checked_in' ? 'Checked In' : ($row_ended ? 'Expired' : 'Invited');
                        ?>
                        <span class="chip <?= $row_chip ?>"><?= $row_label ?></span>
                        </td>
                        <td class="text-muted"><?= $row['checked_in_at'] ? date('M j, g:i A', strtotime($row['checked_in_at'])) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>
<?php
require 'includes/footer.php';
