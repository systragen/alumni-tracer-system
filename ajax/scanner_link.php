<?php
// ajax/scanner_link.php
// Admin only. action=create -> a new device-scanner key; action=revoke -> switch off all device links.
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_guard.php';
require_once __DIR__ . '/../scanner_link.php';

header('Content-Type: application/json');

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Not authorized.']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_ok()) {
    echo json_encode(['success' => false, 'message' => 'Session expired. Reload the page and try again.']); exit;
}

try {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $key = scanner_link_create($pdo, (int)$_SESSION['user_id'], 8);
        log_action($pdo, 'scanner_links', 0, 'INSERT', null, ['note' => 'device scanner link created', 'hours' => 8]);
        echo json_encode(['success' => true, 'key' => $key, 'hours' => 8]); exit;
    }
    if ($action === 'revoke') {
        $n = scanner_links_revoke_all($pdo);
        log_action($pdo, 'scanner_links', 0, 'UPDATE', null, ['note' => 'device scanner links switched off', 'count' => $n]);
        echo json_encode(['success' => true, 'revoked' => $n]); exit;
    }
    echo json_encode(['success' => false, 'message' => 'Unknown action.']);
} catch (Exception $e) {
    error_log('scanner_link error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
}
