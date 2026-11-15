<?php
// ajax/verify_qr.php
// Tinatanggap ng file na ito yung scanned QR token,
// vine-verify sa database, tapos nag-se-set ng session
// kung valid. JSON ang response — para sa AJAX call.

require_once '../security.php';
sec_session_start();
require_once '../config.php';

header('Content-Type: application/json');

// Tanggapin lang ang POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

// Kunin yung JSON body
$body  = json_decode(file_get_contents('php://input'), true);
$token = trim($body['token'] ?? '');

if (empty($token)) {
    echo json_encode(['success' => false, 'message' => 'Walang token.']);
    exit;
}

// Rate limit: 10 bad QR tokens per IP in 15 minutes
$qr_key  = sec_rl_key(sec_client_ip());
$qr_wait = sec_rl_wait($pdo, 'qr_login', $qr_key, 10, 900);
if ($qr_wait > 0) {
    echo json_encode(['success' => false, 'message' => 'Too many attempts. Please try again in ' . sec_wait_text($qr_wait) . '.']);
    exit;
}

try {
    sec_qr_revoke_idle($pdo);   // codes unused for 14 days are revoked before we look this one up
    // I-lookup ang token — dapat active at hindi pa expired
    $stmt = $pdo->prepare("
        SELECT
            qt.id           AS token_id,
            qt.alumni_id,
            qt.status       AS token_status,
            qt.expires_at,
            qt.purpose,
            a.first_name,
            a.middle_name,
            a.last_name,
            a.email,
            a.status        AS alumni_status,
            a.batch_year,
            c.code          AS course,
            u.id            AS user_id,
            u.role,
            u.is_active     AS user_active
        FROM qr_tokens qt
        JOIN alumni a  ON a.id  = qt.alumni_id
        JOIN courses c ON c.id  = a.course_id
        LEFT JOIN users u ON u.alumni_id = qt.alumni_id
        WHERE qt.token = ?
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // Token hindi found
    if (!$row) {
        sec_rl_hit($pdo, 'qr_login', $qr_key);
        echo json_encode(['success' => false, 'message' => 'QR code not recognized.']);
        exit;
    }

    // Token revoked or already expired
    if (in_array($row['token_status'], ['revoked', 'expired'], true)) {
        echo json_encode(['success' => false, 'message' => 'QR code has been ' . $row['token_status'] . '.']);
        exit;
    }

    // If the token was already used, allow it only when it's a reusable login/verification token.
    if ($row['token_status'] === 'used' && in_array($row['purpose'], ['event_checkin', 'survey'], true)) {
        echo json_encode(['success' => false, 'message' => 'QR code has already been used.']);
        exit;
    }

    // Check if expired
    if ($row['expires_at'] && strtotime($row['expires_at']) < time()) {
        // Update status for clarity
        $pdo->prepare("UPDATE qr_tokens SET status = 'expired' WHERE id = ?")
            ->execute([$row['token_id']]);
        echo json_encode(['success' => false, 'message' => 'QR code has already expired.']);
        exit;
    }

    // Alumni account deactivated
    if ($row['alumni_status'] !== 'active') {
        echo json_encode(['success' => false, 'message' => 'Alumni account is not active.']);
        exit;
    }

    // If there is no login account row for this alumni (u.id is NULL)
    if ($row['user_id'] === null) {
        echo json_encode(['success' => false, 'message' => 'No login account found. Contact admin.']);
        exit;
    }

    // User account deactivated
    if ((int)$row['user_active'] === 0) {
        echo json_encode(['success' => false, 'message' => 'Your account has been deactivated.']);
        exit;
    }

    // Use limit (same rule as the QR link): after QR_LOGIN_MAX_USES sign-ins the alumnus must use the password once.
    if (!sec_qr_consume($pdo, (int)$row['token_id'])) {
        log_action($pdo, 'qr_tokens', (int)$row['token_id'], 'LOGIN_DENIED', null, ['reason' => 'QR use limit reached'], (int)$row['user_id']);
        echo json_encode(['success' => false, 'message' => 'This QR code has reached its sign-in limit. Please log in with your email and password to refresh it.']);
        exit;
    }

    // ── Lahat okay! I-set ang session ──
    $_SESSION['user_id']   = $row['user_id'];
    $_SESSION['role']      = $row['role'];
    $_SESSION['email']     = $row['email'];
    $_SESSION['alumni_id'] = $row['alumni_id'];
    $_SESSION['full_name'] = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
    $_SESSION['qr_login']  = true;  // flag — para alam namin na QR ang ginamit

    // I-update ang last_login
    $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
        ->execute([$row['user_id']]);

    // Mark token as used only for single-use passes.
    // event_checkin and survey tokens may only be used once.
    if (in_array($row['purpose'], ['event_checkin', 'survey'], true)) {
        $pdo->prepare("UPDATE qr_tokens SET status = 'used', used_at = NOW() WHERE id = ?")
            ->execute([$row['token_id']]);
    }

    // I-log sa audit_logs
    log_action($pdo, 'users', (int)$row['user_id'], 'UPDATE', null,
        ['action' => 'qr_login', 'token_purpose' => $row['purpose']], (int)$row['user_id']);

    // Determine redirect URL base sa role
    $redirectMap = [
        'admin'      => 'admin/dashboard.php',
        'alumni'     => 'alumni/dashboard.php',
    ];
    $redirect = $redirectMap[$row['role']] ?? 'dashboard.php';

    // I-send ang success response + alumni info para sa UI
    echo json_encode([
        'success'  => true,
        'redirect' => $redirect,
        'alumni'   => [
            'first_name' => $row['first_name'],
            'last_name'  => $row['last_name'],
            'course'     => $row['course'],
            'batch_year' => $row['batch_year'],
        ],
    ]);

} catch (Exception $e) {
    error_log('QR verify error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
}