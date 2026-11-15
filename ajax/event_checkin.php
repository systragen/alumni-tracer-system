<?php
// ajax/event_checkin.php
// ONE central scanner for ALL events: the admin scans an alumni's one-time event QR
// (emailed via "Send Invitations"); the token identifies the event automatically.
// Flips that invite's status from 'invited' to 'checked_in'. The token cannot be reused.

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../scanner_link.php';

header('Content-Type: application/json');

// Who is checking people in: a logged-in admin, OR a paired device (phone/tablet) holding a valid
// scanner key that an admin created. A device key can only do this one thing.
// The admin login guard is loaded only for admin sessions, so phone requests (no login) always get JSON back.
$checker_id = null;
if (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'admin') {
    require_once __DIR__ . '/../auth_guard.php';
    $checker_id = (int)$_SESSION['user_id'];
} else {
    $dev_key = $_SERVER['HTTP_X_SCANNER_KEY'] ?? '';
    $link = $dev_key !== '' ? scanner_link_verify($pdo, $dev_key) : null;
    if ($link) { $checker_id = (int)($link['created_by'] ?? 0); }
    else {
        echo json_encode(['success' => false, 'message' => 'Not authorized. This scanner link may have expired.']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

$body  = json_decode(file_get_contents('php://input'), true);
$token = trim($body['token'] ?? '');

if ($token === '') {
    echo json_encode(['success' => false, 'message' => 'Missing QR data.']);
    exit;
}

try {
    // One central scanner: the token alone identifies the invite AND its event.
    $stmt = $pdo->prepare("
        SELECT ea.id AS attendance_id, ea.status, ea.alumni_id, ea.event_id,
               a.first_name, a.last_name, a.status AS alumni_status, c.code AS course,
               e.name AS event_name, e.status AS event_status, e.event_date
        FROM event_attendance ea
        JOIN alumni a  ON a.id = ea.alumni_id
        JOIN courses c ON c.id = a.course_id
        JOIN events e  ON e.id = ea.event_id
        WHERE ea.token = ?
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $invite = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invite) {
        echo json_encode(['success' => false, 'message' => 'This QR code is not a valid event pass.']);
        exit;
    }

    $who = [
        'first_name' => $invite['first_name'],
        'last_name'  => $invite['last_name'],
        'course'     => $invite['course'],
        'event'      => $invite['event_name'],
    ];

    if ($invite['event_status'] === 'cancelled') {
        echo json_encode(['success' => false, 'message' => 'Event "' . $invite['event_name'] . '" has been cancelled.']);
        exit;
    }

    // Pass is valid only on the day of the event.
    $event_day = date('Y-m-d', strtotime($invite['event_date']));
    $today     = date('Y-m-d');
    if ($event_day < $today) {
        echo json_encode(['success' => false, 'message' => '"' . $invite['event_name'] . '" has already ended. This pass is no longer valid.']);
        exit;
    }
    if ($event_day > $today) {
        echo json_encode(['success' => false, 'message' => '"' . $invite['event_name'] . '" is on ' . date('M j, Y', strtotime($event_day)) . '. Check-in opens on the event day.']);
        exit;
    }

    if ($invite['alumni_status'] !== 'active') {
        echo json_encode(['success' => false, 'message' => 'This alumni record is not active.']);
        exit;
    }

    // Atomic one-time use: only the first scan can flip invited -> checked_in.
    $upd = $pdo->prepare("
        UPDATE event_attendance
        SET status = 'checked_in', checked_in_at = NOW(), checked_in_by = ?
        WHERE id = ? AND status = 'invited'
    ");
    $upd->execute([$checker_id ?: null, $invite['attendance_id']]);

    if ($upd->rowCount() === 0) {
        echo json_encode([
            'success'   => false,
            'duplicate' => true,
            'message'   => $invite['first_name'] . ' ' . $invite['last_name'] . ' has already been checked in.',
            'alumni'    => $who,
        ]);
        exit;
    }

    // Audit log
    log_action($pdo, 'event_attendance', (int)$invite['attendance_id'], 'UPDATE', null,
        ['event_id' => (int)$invite['event_id'], 'event_name' => $invite['event_name'], 'alumni_id' => $invite['alumni_id'], 'via' => isset($link) ? 'device scanner link' : 'admin session'],
        $checker_id ? (int)$checker_id : 0);

    echo json_encode(['success' => true, 'alumni' => $who]);

} catch (Exception $e) {
    error_log('Event check-in error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
}
