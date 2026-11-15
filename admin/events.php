<?php
// admin/events.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
guard('admin');

$active_page = 'events';
$msg = '';
$msg_type = '';

// Which courses an event is for. No rows for an event = open to every course.
$pdo->exec("
    CREATE TABLE IF NOT EXISTS event_courses (
        event_id  INT UNSIGNED NOT NULL,
        course_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (event_id, course_id),
        FOREIGN KEY (event_id)  REFERENCES events(id)  ON DELETE CASCADE,
        FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
    ) ENGINE=InnoDB
");

// Cancellation: the reason the admin gave, and a per-invite flag so each alumni is emailed once.
try {
    if (!$pdo->query("SHOW COLUMNS FROM events LIKE 'cancel_reason'")->fetch()) {
        $pdo->exec("ALTER TABLE events ADD COLUMN cancel_reason VARCHAR(500) NULL");
    }
    if (!$pdo->query("SHOW COLUMNS FROM event_attendance LIKE 'cancel_notified'")->fetch()) {
        $pdo->exec("ALTER TABLE event_attendance ADD COLUMN cancel_notified TINYINT(1) NOT NULL DEFAULT 0");
    }
} catch (PDOException $e) { error_log('events cancel columns: ' . $e->getMessage()); }

/**
 * Emails the cancellation notice to invited alumni who haven't checked in and haven't been told yet.
 * Sends in small batches so the page never hits PHP's time limit; the admin can press the button again.
 * Returns [sent, failed, remaining].
 */
function send_cancel_notices(PDO $pdo, int $event_id): array {
    require_once __DIR__ . '/includes/mailer.php';
    $ev = $pdo->prepare("SELECT * FROM events WHERE id = ? LIMIT 1");
    $ev->execute([$event_id]);
    $event = $ev->fetch(PDO::FETCH_ASSOC);
    if (!$event || $event['status'] !== 'cancelled') return [0, 0, 0];

    $q = $pdo->prepare("
        SELECT ea.id AS att_id, a.first_name, a.last_name, a.email
        FROM event_attendance ea
        JOIN alumni a ON a.id = ea.alumni_id
        WHERE ea.event_id = ? AND ea.status = 'invited' AND ea.cancel_notified = 0
        ORDER BY ea.id
    ");
    $q->execute([$event_id]);
    $all = $q->fetchAll(PDO::FETCH_ASSOC);

    @set_time_limit(110);
    $deadline = time() + 80;
    $sent = $failed = $done = 0;
    $mark = $pdo->prepare("UPDATE event_attendance SET cancel_notified = 1 WHERE id = ?");
    foreach (array_slice($all, 0, 25) as $row) {
        if (time() > $deadline) break;
        $done++;
        if (function_exists('email_is_reserved') && email_is_reserved((string)$row['email'])) { $mark->execute([$row['att_id']]); continue; }
        $r = sendEventCancelledEmail($row, $event, (string)($event['cancel_reason'] ?? ''));
        if ($r === true) { $sent++; $mark->execute([$row['att_id']]); }
        else { $failed++; error_log('[Events] Cancel notice failed for ' . $row['email'] . ': ' . $r); }
    }
    return [$sent, $failed, max(0, count($all) - $done)];
}

function save_event_courses(PDO $pdo, int $event_id, $posted): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$posted), fn($i) => $i > 0)));
    $pdo->prepare("DELETE FROM event_courses WHERE event_id = ?")->execute([$event_id]);
    // Everything ticked = same as "all courses": store nothing so courses added later are included too.
    $active_total = (int)$pdo->query("SELECT COUNT(*) FROM courses WHERE is_active = 1")->fetchColumn();
    if ($ids && $active_total > 0 && count($ids) >= $active_total) { $ids = []; }
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $ok = $pdo->prepare("SELECT id FROM courses WHERE id IN ($in)");
        $ok->execute($ids);
        $ins = $pdo->prepare("INSERT INTO event_courses (event_id, course_id) VALUES (?, ?)");
        foreach ($ok->fetchAll(PDO::FETCH_COLUMN) as $cid) { $ins->execute([$event_id, (int)$cid]); }
    }
}

// ── HANDLE ACTIONS ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'edit') {
        $name        = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $event_date  = trim($_POST['event_date'] ?? '');
        $location    = trim($_POST['location'] ?? '');
        $status      = in_array($_POST['status'] ?? '', ['upcoming','ongoing','cancelled'], true)
                       ? $_POST['status'] : 'upcoming';

        if (!$name || !$event_date) {
            $msg = 'Event name and date are required.';
            $msg_type = 'error';
        } elseif ($action === 'add') {
            $pdo->prepare("
                INSERT INTO events (name, description, event_date, location, status)
                VALUES (?, ?, ?, ?, ?)
            ")->execute([$name, $description, $event_date, $location, $status]);
            $new_event_id = (int)$pdo->lastInsertId();
            save_event_courses($pdo, $new_event_id, $_POST['course_ids'] ?? []);
            log_action($pdo, 'events', $new_event_id, 'INSERT', null, ['name' => $name, 'event_date' => $event_date, 'status' => $status]);
            $msg = 'Event created successfully! Use \"Send Invitations\" to email alumni their one-time QR pass.';
            $msg_type = 'success';
        } else {
            $id = (int)($_POST['event_id'] ?? 0);
            $was = $pdo->prepare("SELECT status FROM events WHERE id = ?");
            $was->execute([$id]);
            $old_status = (string)$was->fetchColumn();
            $cancelling = ($status === 'cancelled' && $old_status !== 'cancelled');
            $reason = trim((string)($_POST['cancel_reason'] ?? ''));
            if (function_exists('mb_substr')) { $reason = mb_substr($reason, 0, 500); } else { $reason = substr($reason, 0, 500); }

            if ($cancelling && $reason === '') {
                $msg = 'Please write the reason for cancelling. Invited alumni will receive it by email.';
                $msg_type = 'error';
            } else {
                $pdo->prepare("
                    UPDATE events SET name=?, description=?, event_date=?, location=?, status=?
                    WHERE id=?
                ")->execute([$name, $description, $event_date, $location, $status, $id]);
                save_event_courses($pdo, $id, $_POST['course_ids'] ?? []);
                log_action($pdo, 'events', $id, $cancelling ? 'CANCEL' : 'UPDATE', ['status' => $old_status], ['name' => $name, 'event_date' => $event_date, 'status' => $status] + ($cancelling ? ['reason' => $reason] : []));
                $msg = 'Event updated!';
                $msg_type = 'success';

                if ($cancelling) {
                    $pdo->prepare("UPDATE events SET cancel_reason = ? WHERE id = ?")->execute([$reason, $id]);
                    $pdo->prepare("UPDATE event_attendance SET cancel_notified = 0 WHERE event_id = ?")->execute([$id]);
                    [$n_sent, $n_failed, $n_left] = send_cancel_notices($pdo, $id);
                    $msg = "Event cancelled. Cancellation emails sent: {$n_sent}."
                         . ($n_failed ? " {$n_failed} failed to send (check mail configuration)." : '')
                         . ($n_left > 0 ? " {$n_left} more still to notify. Click \"Send cancellation emails\" on the event to continue." : '');
                    $msg_type = $n_failed ? 'error' : 'success';
                } elseif ($old_status === 'cancelled' && $status !== 'cancelled') {
                    // Re-opened: if it is cancelled again later, everyone should be told again.
                    $pdo->prepare("UPDATE events SET cancel_reason = NULL WHERE id = ?")->execute([$id]);
                    $pdo->prepare("UPDATE event_attendance SET cancel_notified = 0 WHERE event_id = ?")->execute([$id]);
                }
            }
        }
    }

    if ($action === 'notify_cancel') {
        [$n_sent, $n_failed, $n_left] = send_cancel_notices($pdo, (int)($_POST['event_id'] ?? 0));
        if ($n_sent === 0 && $n_failed === 0) {
            $msg = 'Everyone has already been told about this cancellation.';
            $msg_type = 'info';
        } else {
            $msg = "Cancellation emails sent: {$n_sent}."
                 . ($n_failed ? " {$n_failed} failed to send (check mail configuration)." : '')
                 . ($n_left > 0 ? " {$n_left} more still to notify. Click again to continue." : '');
            $msg_type = $n_failed ? 'error' : 'success';
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['event_id'] ?? 0);
        $gone = $pdo->prepare("SELECT name, event_date, status FROM events WHERE id=?");
        $gone->execute([$id]);
        $gone = $gone->fetch(PDO::FETCH_ASSOC) ?: null;
        $pdo->prepare("DELETE FROM events WHERE id=?")->execute([$id]);
        log_action($pdo, 'events', $id, 'DELETE', $gone, null);
        $msg = 'Event deleted.';
        $msg_type = 'success';
    }

    if ($action === 'send_invites') {
        $event_id = (int)($_POST['event_id'] ?? 0);
        $ev = $pdo->prepare("SELECT * FROM events WHERE id = ? LIMIT 1");
        $ev->execute([$event_id]);
        $event = $ev->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            $msg = 'Event not found.';
            $msg_type = 'error';
        } else {
            require_once __DIR__ . '/includes/mailer.php';

            // Active alumni not yet invited to this event
            $stmt = $pdo->prepare("
                SELECT a.id, a.first_name, a.last_name, a.email
                FROM alumni a
                WHERE a.status = 'active'
                  AND a.email NOT LIKE '%@imported.invalid'
                  AND a.email NOT REGEXP '[.](test|invalid|example|localhost|local)$'
                  AND a.id NOT IN (SELECT alumni_id FROM event_attendance WHERE event_id = ?)
                  AND (NOT EXISTS (SELECT 1 FROM event_courses ec0 WHERE ec0.event_id = ?)
                       OR a.course_id IN (SELECT ec1.course_id FROM event_courses ec1 WHERE ec1.event_id = ?))
                ORDER BY a.id
            ");
            $stmt->execute([$event_id, $event_id, $event_id]);
            $all_recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Send in small batches so the page never hits PHP's time limit.
            // Click "Send Invitations" again to continue with the rest.
            $BATCH_MAX = 25;
            $deadline  = time() + 80;           // stop safely before the 120 s limit
            @set_time_limit(110);
            $recipients = array_slice($all_recipients, 0, $BATCH_MAX);
            $remaining_after = max(0, count($all_recipients) - count($recipients));

            $sent = 0;
            $failed = 0;
            $processed = 0;
            foreach ($recipients as $alumni) {
                if (time() > $deadline) { break; }
                $processed++;
                $token = bin2hex(random_bytes(32));
                try {
                    $pdo->prepare("
                        INSERT INTO event_attendance (event_id, alumni_id, token, status)
                        VALUES (?, ?, ?, 'invited')
                    ")->execute([$event_id, $alumni['id'], $token]);
                } catch (PDOException $e) {
                    continue; // already invited (race condition) — skip
                }

                $result = sendEventInviteEmail($alumni, $event, $token);
                if ($result === true) {
                    $sent++;
                } else {
                    $failed++;
                    error_log('[Events] Invite failed for ' . $alumni['email'] . ': ' . $result);
                    // Remove the unsent invite so it can be retried later
                    $pdo->prepare("DELETE FROM event_attendance WHERE event_id = ? AND alumni_id = ? AND token = ?")
                        ->execute([$event_id, $alumni['id'], $token]);
                }
            }
            $remaining_after += count($recipients) - $processed;
            if ($sent > 0 || $failed > 0) { log_action($pdo, 'events', (int)$event_id, 'EMAIL', null, ['invitations_sent' => $sent, 'failed' => $failed]); }

            if ($sent === 0 && $failed === 0) {
                $msg = 'Everyone this event is for has already been invited.';
                $msg_type = 'info';
            } else {
                $msg = "Invitations sent: {$sent}." . ($failed ? " {$failed} failed to send (check mail configuration)." : '')
                     . ($remaining_after > 0 ? " {$remaining_after} more still to send. Click Send Invitations again to continue." : '');
                $msg_type = $failed ? 'error' : 'success';
            }
        }
    }
}

// ── AUTO-COMPLETE PAST EVENTS ───────────────────────────────
// Runs on every load instead of requiring the admin to manually flip
// status — only touches events whose date has passed and are still
// upcoming/ongoing. Cancelled events are left alone on purpose.
$pdo->exec("UPDATE events SET status = 'completed' WHERE event_date < CURDATE() AND status IN ('upcoming','ongoing')");

// ── FETCH DATA ──────────────────────────────────────────────
$events = $pdo->query("
    SELECT e.*,
           (SELECT COUNT(*) FROM event_attendance ea WHERE ea.event_id = e.id) AS invited_count,
           (SELECT COUNT(*) FROM event_attendance ea WHERE ea.event_id = e.id AND ea.status = 'checked_in') AS attendance_count,
           (SELECT GROUP_CONCAT(c.code ORDER BY c.code SEPARATOR ', ') FROM event_courses ec JOIN courses c ON c.id = ec.course_id WHERE ec.event_id = e.id) AS course_codes,
           (SELECT COUNT(*) FROM event_attendance ea WHERE ea.event_id = e.id AND ea.status = 'invited' AND ea.cancel_notified = 0) AS cancel_pending,
           (SELECT GROUP_CONCAT(ec.course_id) FROM event_courses ec WHERE ec.event_id = e.id) AS course_ids
    FROM events e
    ORDER BY e.event_date DESC, e.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$course_rows = $pdo->query("SELECT id, code, department FROM courses WHERE is_active = 1 ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
$college_opts = array_values(array_filter($course_rows, fn($c) => ($c['department'] ?? '') !== 'Senior High School'));
$shs_opts     = array_values(array_filter($course_rows, fn($c) => ($c['department'] ?? '') === 'Senior High School'));

// Checkbox picker used by both the Add and Edit forms
function course_picker(string $prefix, array $college, array $shs): void { ?>
    <div class="form-group">
        <label class="form-label">Who is invited?</label>
        <div class="cp-box" id="<?= $prefix ?>-courses">
            <div class="cp-quick">
                <a href="#" onclick="cpSet('<?= $prefix ?>','all');return false;">All courses</a>
                <a href="#" onclick="cpSet('<?= $prefix ?>','college');return false;">College only</a>
                <a href="#" onclick="cpSet('<?= $prefix ?>','shs');return false;">Senior High only</a>
                <a href="#" onclick="cpSet('<?= $prefix ?>','none');return false;">Clear</a>
            </div>
            <?php foreach ([['College','college',$college],['Senior High School','shs',$shs]] as [$label,$grp,$list]): if (!$list) continue; ?>
            <div class="cp-group"><?= $label ?></div>
            <div class="cp-list">
                <?php foreach ($list as $c): ?>
                <label class="cp-item"><input type="checkbox" name="course_ids[]" value="<?= (int)$c['id'] ?>" data-grp="<?= $grp ?>"> <?= htmlspecialchars($c['code']) ?></label>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
            Leave everything unchecked to invite alumni from every course.
        </small>
    </div>
<?php }

$total_events    = count($events);
$upcoming_events = count(array_filter($events, fn($e) => $e['status'] === 'upcoming'));
$total_checkins  = (int)$pdo->query("SELECT COUNT(*) FROM event_attendance WHERE status = 'checked_in'")->fetchColumn();
?>
<?php
$page_title = "Events";
$user_role = 'Admin';
ob_start(); ?>
<style>
.cp-box{border:1.5px solid #e8eaf0;border-radius:12px;padding:10px 12px;max-height:190px;overflow-y:auto;background:#fafbfd}

.cp-quick{display:flex;flex-wrap:wrap;gap:12px;font-size:12px;margin-bottom:6px}

.cp-quick a{color:#1e1b6e;font-weight:600;text-decoration:none}

.cp-quick a:hover{text-decoration:underline}

.cp-group{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#9ca3af;margin:8px 0 4px}

.cp-list{display:flex;flex-wrap:wrap;gap:6px 14px}

.cp-item{font-size:13px;display:inline-flex;align-items:center;gap:5px;cursor:pointer}

.camera-box{position:relative;width:100%;max-width:300px;margin:0 auto;aspect-ratio:1/1;background:#1a1a2e;border-radius:14px;overflow:hidden;display:flex;align-items:center;justify-content:center;}

.camera-box video{width:100%;height:100%;object-fit:cover;display:none;}

.camera-placeholder{display:flex;flex-direction:column;align-items:center;gap:10px;color:rgba(255,255,255,.4);text-align:center;padding:0 24px;font-size:13px;}

.camera-placeholder svg{width:44px;height:44px;opacity:.6;}

.scan-overlay{display:none;position:absolute;inset:14%;border:2px solid #4fc3f7;border-radius:12px;pointer-events:none;}

.scan-status{text-align:center;font-size:13px;color:var(--text-mid);margin:12px 0;}

.scan-status.scanning{color:#2563eb;}

.scan-status.error{color:var(--red);}

.scan-status.success{color:var(--green);}

.spinner{display:inline-block;width:12px;height:12px;border:2px solid rgba(0,0,0,.15);border-top-color:var(--sidebar-bg);border-radius:50%;animation:spin .7s linear infinite;margin-right:6px;}

@keyframes spin{to{transform:rotate(360deg);}}

.checkin-feed{margin-top:12px;max-height:160px;overflow-y:auto;}

.checkin-item{padding:9px 12px;border-radius:10px;background:var(--green-bg);margin-bottom:6px;font-size:13px;}

.checkin-item.dup{background:var(--amber-bg);}

.checkin-item.err{background:var(--red-bg);}
</style>
<?php $head_extra = ob_get_clean();
ob_start(); ?>
<button class="btn-primary" onclick="openScan()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16" style="vertical-align:middle;margin-right:6px;"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><line x1="7" y1="12" x2="17" y2="12"/></svg>
                Scan Attendance
            </button>
            <button class="btn-add" onclick="openModal('add-modal')">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Add Event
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
                        <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Total Events</div>
                    <div class="stat-value"><?= number_format($total_events) ?></div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-amber">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Upcoming</div>
                    <div class="stat-value"><?= number_format($upcoming_events) ?></div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-icon icon-green">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Total Check-ins</div>
                    <div class="stat-value"><?= number_format($total_checkins) ?></div>
                </div>
            </div>
        </div>

        <!-- Events Table -->
        <div class="card">
            <?php if (empty($events)): ?>
            <div class="empty-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                </svg>
                <p>No events yet.</p>
                <button class="btn-add" onclick="openModal('add-modal')">+ Add Event</button>
            </div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead>
                    <tr>
                        <th>Event</th><th>Date</th><th>Location</th><th>Status</th><th>Attendance</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($events as $ev): ?>
                    <tr>
                        <td>
                            <div class="t-name"><?= htmlspecialchars($ev['name']) ?></div>
                            <?php if ($ev['description']): ?>
                            <div class="email-small"><?= htmlspecialchars(mb_strimwidth($ev['description'], 0, 60, '...')) ?></div>
                            <?php endif; ?>
                            <div class="email-small" style="margin-top:3px;">For: <strong><?= $ev['course_codes'] ? htmlspecialchars(mb_strimwidth($ev['course_codes'], 0, 50, '...')) : 'All courses' ?></strong></div>
                        </td>
                        <td><?= date('M j, Y', strtotime($ev['event_date'])) ?></td>
                        <td><?= htmlspecialchars($ev['location'] ?: '—') ?></td>
                        <td>
                            <?php
                            $statusChip = [
                                'upcoming'  => 'chip-blue',
                                'ongoing'   => 'chip-green',
                                'completed' => 'chip-gray',
                                'cancelled' => 'chip-red',
                            ][$ev['status']] ?? 'chip-gray';
                            ?>
                            <span class="chip <?= $statusChip ?>"><?= ucfirst($ev['status']) ?></span>
                            <?php if ($ev['status'] === 'cancelled'): ?>
                                <?php if ((int)($ev['cancel_pending'] ?? 0) > 0): ?>
                                <form method="POST" style="margin-top:6px;" onsubmit="return confirm('Email the cancellation notice to the invited alumni who have not been told yet?');">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="notify_cancel">
                                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                    <button type="submit" class="btn-secondary btn-sm">Send cancellation emails (<?= (int)$ev['cancel_pending'] ?> left)</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td><span class="chip chip-green"><?= (int)$ev['attendance_count'] ?> / <?= (int)$ev['invited_count'] ?> checked in</span></td>
                        <td>
                            <div style="display:flex;gap:6px;">
                                <form method="POST" onsubmit="return confirm('Send this event\'s one-time QR pass to the alumni this event is for who haven\'t been invited yet?');" style="display:inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="send_invites">
                                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                    <button type="submit" class="btn-secondary btn-sm btn-icon" title="Send Invitations">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
                                    </button>
                                </form>
                                <a href="event_attendance.php?event_id=<?= $ev['id'] ?>" class="btn-secondary btn-sm btn-icon" title="View Attendance">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                </a>
                                <button class="btn-primary btn-sm btn-icon" onclick='openEdit(<?= json_encode($ev) ?>)' title="Edit">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                </button>
                                <form method="POST" onsubmit="return confirm('Delete this event? All invitations and attendance records will also be deleted.');" style="display:inline;">
            <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                    <button type="submit" class="btn-danger btn-sm btn-icon" title="Delete">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
                                    </button>
                                </form>
                            </div>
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
        <div class="modal-head"><h3>Add New Event</h3><button class="modal-close" onclick="closeModal('add-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <div class="modal-body">
                <div class="form-group"><label class="form-label">Event Name *</label><input class="input-field" type="text" name="name" required></div>
                <div class="form-group"><label class="form-label">Description</label><input class="input-field" type="text" name="description" placeholder="Optional"></div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Event Date *</label><input class="input-field" type="date" name="event_date" required></div>
                    <div class="form-group"><label class="form-label">Location</label><input class="input-field" type="text" name="location" placeholder="e.g. School Gymnasium"></div>
                </div>
                <?php course_picker('add', $college_opts, $shs_opts); ?>
                <div class="form-group"><label class="form-label">Status</label>
                    <select class="select-field" name="status">
                        <option value="upcoming">Upcoming</option>
                        <option value="ongoing">Ongoing</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                    <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
                        "Completed" is set automatically once the event date has passed.
                    </small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('add-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Save Event</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="modal-backdrop" id="edit-modal">
    <div class="modal">
        <div class="modal-head"><h3>Edit Event</h3><button class="modal-close" onclick="closeModal('edit-modal')">✕</button></div>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="event_id" id="edit-id">
            <div class="modal-body">
                <div class="form-group"><label class="form-label">Event Name *</label><input class="input-field" type="text" name="name" id="edit-name" required></div>
                <div class="form-group"><label class="form-label">Description</label><input class="input-field" type="text" name="description" id="edit-description"></div>
                <div class="form-row">
                    <div class="form-group"><label class="form-label">Event Date *</label><input class="input-field" type="date" name="event_date" id="edit-date" required></div>
                    <div class="form-group"><label class="form-label">Location</label><input class="input-field" type="text" name="location" id="edit-location"></div>
                </div>
                <?php course_picker('edit', $college_opts, $shs_opts); ?>
                <div class="form-group"><label class="form-label">Status</label>
                    <select class="select-field" name="status" id="edit-status">
                        <option value="upcoming">Upcoming</option>
                        <option value="ongoing">Ongoing</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                    <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
                        "Completed" is set automatically once the event date has passed.
                    </small>
                </div>
                <div class="form-group" id="edit-cancel-wrap" style="display:none;">
                    <label class="form-label">Reason for cancelling *</label>
                    <textarea class="input-field" name="cancel_reason" id="edit-cancel-reason" rows="3" maxlength="500" placeholder="For example: The venue is not available on this date."></textarea>
                    <small class="form-help" style="display:block;margin-top:6px;color:var(--text-light);font-size:11px;">
                        Alumni who were invited and haven't checked in will be emailed that the event was cancelled, with this reason. Their QR pass stops working.
                    </small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn-secondary" onclick="closeModal('edit-modal')">Cancel</button>
                <button type="submit" class="btn-primary">Update Event</button>
            </div>
        </form>
    </div>
</div>

<!-- Central scanner: one scanner for ALL events -->
<div class="modal-backdrop" id="scan-modal">
    <div class="modal">
        <div class="modal-head"><h3>Scan Attendance <span style="font-weight:400;font-size:12px;color:var(--text-mid);">· all events</span></h3><button class="modal-close" onclick="closeScan()">✕</button></div>
        <div class="modal-body">
            <div class="camera-box">
                <video id="preview" autoplay playsinline muted></video>
                <div class="camera-placeholder" id="camera-placeholder">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                    <span>Scan the alumni's event pass QR from their invitation email. The event is detected automatically.</span>
                </div>
                <div class="scan-overlay" id="scan-overlay"></div>
            </div>
            <p class="scan-status" id="scan-status">Camera is off</p>
            <button type="button" class="btn-primary" id="camera-btn" style="width:100%;justify-content:center;" onclick="startCamera()">Turn On Camera</button>

            <button type="button" class="btn-secondary" id="dev-btn" style="width:100%;justify-content:center;margin-top:8px;" onclick="toggleDevicePanel()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="16" height="16" style="vertical-align:middle;margin-right:6px;"><rect x="6" y="2" width="12" height="20" rx="2"/><line x1="11" y1="18" x2="13" y2="18"/></svg>
                Use another device to scan
            </button>
            <div id="dev-panel" style="display:none;margin-top:12px;padding:14px;border:1px solid #e3e6ee;border-radius:12px;text-align:center;">
                <div id="dev-host-row" style="display:none;text-align:left;margin-bottom:10px;">
                    <label style="font-size:12px;color:var(--text-mid);">This page is open as "localhost", which a phone can't reach. Type this computer's Wi-Fi address (for example 192.168.1.5):</label>
                    <input type="text" id="dev-host" placeholder="192.168.1.5" style="width:100%;margin-top:4px;padding:8px 10px;border:1px solid #dfe3ea;border-radius:8px;font-size:13px;" oninput="drawDeviceQr()">
                </div>
                <canvas id="dev-qr" width="180" height="180" style="display:none;" style="max-width:100%;"></canvas>
                <p style="font-size:12px;color:var(--text-mid);margin:8px 0 4px;">Scan this with the other device's camera. The scanner opens there, no login needed. The link works for 8 hours.</p>
                <p id="dev-msg" style="font-size:12px;margin:4px 0;"></p>
                <button type="button" class="btn-secondary btn-sm" onclick="revokeDevices()">Switch off all device links</button>
            </div>

            <div class="checkin-feed" id="checkin-feed"></div>
        </div>
    </div>
</div>
<canvas id="qr-canvas" style="display:none;"></canvas>

<script src="../assets/js/jsQR.min.js"></script>
<script src="../assets/js/qrcode.min.js"></script>
<script>
function openModal(id)  { document.getElementById(id).classList.add('show'); }
function closeModal(id) { document.getElementById(id).classList.remove('show'); }

let editOrigStatus = '';
function toggleCancelReason() {
    const need = document.getElementById('edit-status').value === 'cancelled' && editOrigStatus !== 'cancelled';
    document.getElementById('edit-cancel-wrap').style.display = need ? 'block' : 'none';
    document.getElementById('edit-cancel-reason').required = need;
}
document.addEventListener('DOMContentLoaded', () => {
    const st = document.getElementById('edit-status');
    if (st) st.addEventListener('change', toggleCancelReason);
});
function openEdit(data) {
    document.getElementById('edit-id').value          = data.id;
    document.getElementById('edit-name').value        = data.name;
    document.getElementById('edit-description').value = data.description || '';
    document.getElementById('edit-date').value        = data.event_date;
    document.getElementById('edit-location').value    = data.location || '';
    document.getElementById('edit-status').value      = data.status;
    editOrigStatus = data.status;
    document.getElementById('edit-cancel-reason').value = '';
    toggleCancelReason();
    const picked = (data.course_ids || '').split(',').filter(Boolean);
    document.querySelectorAll('#edit-courses input[type=checkbox]').forEach(cb => { cb.checked = picked.includes(cb.value); });
    openModal('edit-modal');
}

function cpSet(prefix, mode) {
    document.querySelectorAll('#' + prefix + '-courses input[type=checkbox]').forEach(cb => {
        cb.checked = mode === 'all' ? true : (mode === 'none' ? false : cb.dataset.grp === mode);
    });
}

document.querySelectorAll('.modal-backdrop').forEach(el => {
    el.addEventListener('click', e => { if (e.target === el) { if (el.id === 'scan-modal') stopCamera(); el.classList.remove('show'); } });
});


// ── Central QR scanner ──
let stream=null, scanInterval=null, isProcessing=false, scanning=false;
const video=document.getElementById('preview'), canvas=document.getElementById('qr-canvas'), ctx=canvas.getContext('2d');
const statusEl=document.getElementById('scan-status'), cameraBtn=document.getElementById('camera-btn');
const overlay=document.getElementById('scan-overlay'), placeholder=document.getElementById('camera-placeholder'), feed=document.getElementById('checkin-feed');
function esc(v){const d=document.createElement('div');d.textContent=v??'';return d.innerHTML;}
function setStatus(h,c){statusEl.innerHTML=h;statusEl.className='scan-status'+(c?' '+c:'');}
function openScan(){openModal('scan-modal');}
function closeScan(){stopCamera();closeModal('scan-modal');location.reload();}
async function startCamera(){
    if(stream){stopCamera();return;}
    try{
        setStatus('Requesting camera permission...','');
        stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:640},height:{ideal:640}}});
        video.srcObject=stream; try{await video.play();}catch(e){}
        video.style.display='block'; placeholder.style.display='none'; overlay.style.display='block';
        cameraBtn.textContent='Turn Off Camera';
        setStatus('Scanning... point the QR code at the camera','scanning');
        scanInterval=setInterval(scanFrame,150);
    }catch(err){
        console.error(err);
        setStatus(err.name==='NotAllowedError'?'Camera access denied. Enable it in your browser settings.':(!window.isSecureContext?'Camera needs HTTPS or localhost.':'Could not access the camera.'),'error');
    }
}
function stopCamera(){
    if(stream){stream.getTracks().forEach(t=>t.stop());stream=null;}
    clearInterval(scanInterval);
    video.style.display='none'; overlay.style.display='none'; placeholder.style.display='flex';
    cameraBtn.textContent='Turn On Camera'; setStatus('Camera is off','');
}
// ── Pair another device (phone / tablet) as a scanner ──
const CSRF=<?= json_encode(csrf_token()) ?>;
let devKey=null;
function toggleDevicePanel(){
    const p=document.getElementById('dev-panel');
    if(p.style.display==='block'){p.style.display='none';return;}
    p.style.display='block';
    setTimeout(()=>p.scrollIntoView({behavior:'smooth',block:'nearest'}),50);
    const local=['localhost','127.0.0.1','::1','[::1]'].includes(location.hostname);
    document.getElementById('dev-host-row').style.display=local?'block':'none';
    if(!devKey)newDeviceLink();else drawDeviceQr();
}
async function newDeviceLink(){
    const msg=document.getElementById('dev-msg');msg.style.color='';msg.textContent='Making a link...';
    try{
        const fd=new FormData();fd.append('action','create');fd.append('csrf',CSRF);
        const d=await (await fetch('../ajax/scanner_link.php',{method:'POST',body:fd})).json();
        if(!d.success){msg.style.color='#dc2626';msg.textContent=d.message||'Could not make a link.';return;}
        devKey=d.key;msg.textContent='';drawDeviceQr();
    }catch(e){msg.style.color='#dc2626';msg.textContent='Server error. Please try again.';}
}
function deviceUrl(){
    if(!devKey)return '';
    const path=location.pathname.replace(/\/admin\/[^\/]*$/,'/');
    let origin=location.origin;
    const h=(document.getElementById('dev-host').value||'').trim().replace(/^https?:\/\//,'').replace(/\/.*$/,'');
    if(['localhost','127.0.0.1','::1','[::1]'].includes(location.hostname)){
        if(!h)return '';
        origin=location.protocol+'//'+h+(h.includes(':')||!location.port?'':':'+location.port);
    }
    return origin+path+'scan_device.php?k='+devKey;
}
function drawDeviceQr(){
    const cv=document.getElementById('dev-qr'),msg=document.getElementById('dev-msg'),url=deviceUrl();
    const g=cv.getContext('2d');g.clearRect(0,0,cv.width,cv.height);
    cv.style.display=url?'inline-block':'none';
    if(!url){msg.style.color='';msg.textContent=devKey?'Type this computer\'s address above to show the QR code.':'';return;}
    if(typeof QRCode==='undefined'||!QRCode.toCanvas){msg.style.color='#dc2626';msg.textContent='QR library not loaded. Open this link on the other device: '+url;return;}
    QRCode.toCanvas(cv,url,{width:180,margin:1,color:{dark:'#1e1b6e',light:'#ffffff'}},function(err){if(err){msg.textContent='Could not draw the QR code.';}else{msg.textContent='';}});
}
async function revokeDevices(){
    if(!confirm('Switch off every device link? Other devices will stop working until you show a new QR.'))return;
    const msg=document.getElementById('dev-msg');
    try{
        const fd=new FormData();fd.append('action','revoke');fd.append('csrf',CSRF);
        const d=await (await fetch('../ajax/scanner_link.php',{method:'POST',body:fd})).json();
        if(d.success){devKey=null;const cv=document.getElementById('dev-qr');cv.getContext('2d').clearRect(0,0,cv.width,cv.height);msg.style.color='#16a34a';msg.textContent='All device links are switched off.';}
        else{msg.style.color='#dc2626';msg.textContent=d.message||'Could not switch them off.';}
    }catch(e){msg.style.color='#dc2626';msg.textContent='Server error. Please try again.';}
}
function scanFrame(){
    if(isProcessing||video.readyState!==video.HAVE_ENOUGH_DATA)return;
    const vw=video.videoWidth, vh=video.videoHeight; if(!vw||!vh)return;
    const scale=Math.min(1,420/Math.max(vw,vh));      // smaller frame = much faster decoding
    const w=Math.round(vw*scale), h=Math.round(vh*scale);
    if(canvas.width!==w||canvas.height!==h){canvas.width=w;canvas.height=h;}
    ctx.drawImage(video,0,0,w,h);
    const img=ctx.getImageData(0,0,w,h);
    const code=jsQR(img.data,w,h,{inversionAttempts:'dontInvert'});
    if(code&&code.data){isProcessing=true;setStatus('<span class="spinner"></span> Checking in...','scanning');checkIn(code.data);}
}
async function checkIn(raw){
    let token=raw; try{const u=new URL(raw);const t=u.searchParams.get('token');if(t)token=t;}catch(e){}
    try{
        const t0=performance.now(), ac=new AbortController(), to=setTimeout(()=>ac.abort(),8000);
        const res=await fetch('../ajax/event_checkin.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({token}),signal:ac.signal});
        clearTimeout(to);
        const d=await res.json();
        console.log('check-in server time: '+Math.round(performance.now()-t0)+' ms');
        if(d.success){addFeed(`<strong>${esc(d.alumni.first_name)} ${esc(d.alumni.last_name)}</strong> (${esc(d.alumni.course)}) checked in to ${esc(d.alumni.event)}.`,'');setStatus('✔ Checked in! Scanning for next...','success');}
        else if(d.duplicate){addFeed(`<strong>${esc(d.alumni?.first_name??'Alumni')} ${esc(d.alumni?.last_name??'')}</strong> already checked in${d.alumni?.event?' ('+esc(d.alumni.event)+')':''}.`,'dup');setStatus(d.message,'error');}
        else{addFeed(esc(d.message),'err');setStatus(d.message,'error');}
    }catch(e){console.error(e);setStatus(e.name==='AbortError'?'Server took too long. Try again.':'Server error. Please try again.','error');}
    setTimeout(()=>{isProcessing=false;if(stream)setStatus('Scanning... point the QR code at the camera','scanning');},800);
}
function addFeed(h,c){const d=document.createElement('div');d.className='checkin-item'+(c?' '+c:'');d.innerHTML=h;feed.prepend(d);}
<?php if (isset($_GET['scan'])): ?>openScan();<?php endif; ?>
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
