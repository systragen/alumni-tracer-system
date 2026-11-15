<?php
// logout.php
require_once 'security.php';
sec_session_start();
if (!empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/config.php';
    if (isset($pdo)) { log_action($pdo, 'users', (int)$_SESSION['user_id'], 'LOGOUT', null, ['role' => $_SESSION['role'] ?? '']); }
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $c = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $c['path'], $c['domain'], $c['secure'], $c['httponly']);
}
session_destroy();
header('Location: login.php');
exit;
