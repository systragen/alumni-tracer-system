<?php
// auth_guard.php
// I-include ito sa simula ng bawat protected page
// Usage: require_once 'auth_guard.php'; guard('admin');
//        require_once '../auth_guard.php'; guard('alumni');

/**
 * Guard function — checks if user is logged in and has the correct role.
 * Redirects to login if not authenticated, or to their own dashboard if wrong role.
 */
require_once __DIR__ . '/security.php';

/** Signed out after this many seconds without using the system. */
const SESSION_IDLE_SECONDS = 7200;   // 2 hours
/** How often (seconds) we re-check that the account is still active. */
const SESSION_RECHECK_SECONDS = 300;

function guard(string ...$allowed_roles): void {
    // Start session kung hindi pa
    if (session_status() === PHP_SESSION_NONE) {
        sec_session_start();
    }
    sec_headers();

    // Hindi naka-login — back to login
    if (empty($_SESSION['user_id'])) {
        $root = get_root_path();
        header('Location: ' . $root . 'login.php');
        exit;
    }

    // Naka-login pero mali ang role — i-redirect sa tamang dashboard
    if (!in_array($_SESSION['role'], $allowed_roles, true)) {
        $root = get_root_path();
        header('Location: ' . $root . get_role_home($_SESSION['role']));
        exit;
    }

    // Must pick a new password first (default password still in use): only the change page and logout are allowed.
    if (!empty($_SESSION['must_change_pw'])
        && !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['change_password.php', 'logout.php'], true)) {
        header('Location: ' . get_root_path() . 'change_password.php');
        exit;
    }

    // Idle timeout: leave a logged-in browser alone for 2 hours and it is signed out.
    $now = time();
    if (!empty($_SESSION['last_seen']) && ($now - (int)$_SESSION['last_seen']) > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_destroy();
        header('Location: ' . get_root_path() . 'login.php?expired=1');
        exit;
    }
    $_SESSION['last_seen'] = $now;

    // If an admin deactivates an account, kick it out within a few minutes instead of waiting for it to log out.
    if (($now - (int)($_SESSION['user_check'] ?? 0)) > SESSION_RECHECK_SECONDS) {
        global $pdo;
        if (isset($pdo) && $pdo instanceof PDO) {
            try {
                $q = $pdo->prepare("SELECT is_active FROM users WHERE id = ? LIMIT 1");
                $q->execute([$_SESSION['user_id']]);
                $active = $q->fetchColumn();
                if ($active !== false && (int)$active !== 1) {
                    $_SESSION = [];
                    session_destroy();
                    header('Location: ' . get_root_path() . 'login.php');
                    exit;
                }
                $_SESSION['user_check'] = $now;
            } catch (Throwable $e) { error_log('guard active check: ' . $e->getMessage()); }
        }
    }

    // CSRF: every normal form post to a protected page must carry the session token.
    // (JSON requests are exempt: browsers cannot send those cross-site without permission.)
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !sec_is_json_request() && !csrf_ok()) {
        http_response_code(403);
        echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<body style="font-family:Arial,sans-serif;max-width:480px;margin:15vh auto;padding:0 16px;color:#1e293b">'
           . '<h2>Request could not be verified</h2>'
           . '<p>Your session may have expired, or the page was open too long. Please go back, reload the page and try again.</p>'
           . '<p><a href="javascript:history.back()">&larr; Go back</a></p></body>';
        exit;
    }

    ensure_studying_columns();
}

/**
 * Adds the "still studying" columns the first time any page loads after an update.
 * Safe to run more than once. (sql/schema.sql has the same ALTERs for manual setup.)
 */
function ensure_studying_columns(): void {
    if (!empty($_SESSION['schema_studying'])) return;
    global $pdo;
    if (!isset($pdo) || !($pdo instanceof PDO)) return;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM alumni LIKE 'is_studying'")->fetch()) {
            $pdo->exec("ALTER TABLE alumni ADD COLUMN is_studying TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!$pdo->query("SHOW COLUMNS FROM surveys LIKE 'is_studying'")->fetch()) {
            $pdo->exec("ALTER TABLE surveys ADD COLUMN is_studying TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!$pdo->query("SHOW COLUMNS FROM surveys LIKE 'unemployed_reason'")->fetch()) {
            $pdo->exec("ALTER TABLE surveys ADD COLUMN unemployed_reason VARCHAR(30) NULL");
        }
        $_SESSION['schema_studying'] = 1;
    } catch (Throwable $e) {
        error_log('ensure_studying_columns: ' . $e->getMessage());
    }
}

/** Short-lived CSRF token for forms (same idea as the admin pages). */
function csrf_token(): string {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES) . '">';
}
function csrf_ok(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf']) && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

/**
 * Returns the home page per role
 */
function get_role_home(string $role): string {
    return match($role) {
        'admin'      => 'admin/dashboard.php',
        'alumni'     => 'alumni/dashboard.php',
        default      => 'login.php',
    };
}

/**
 * Computes how many ../ are needed to reach the root.
 * Works whether the file is at root level or inside a subfolder.
 *
 * Example:
 *   /project/login.php          → ''
 *   /project/admin/dashboard.php → '../'
 *   /project/admin/sub/page.php  → '../../'
 */
function get_root_path(): string {
    // Document root
    $doc_root  = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/');
    // Current script full path
    $script    = str_replace('\\', '/', $_SERVER['SCRIPT_FILENAME']);
    // Current script's directory
    $script_dir = str_replace('\\', '/', dirname($script));

    // Relative path from the document root to the current script directory.
    // Example: /xampp/htdocs/ALUMNI-TRACER-SYSTEM/admin -> ALUMNI-TRACER-SYSTEM/admin
    $relative_dir = ltrim(str_replace($doc_root, '', $script_dir), '/');

    if (empty($relative_dir)) {
        return '';  // Already at root
    }

    // Count how many levels below the project root we are.
    // For /ALUMNI-TRACER-SYSTEM/admin -> depth 1 (need ../)
    // For /ALUMNI-TRACER-SYSTEM/admin/sub -> depth 2 (need ../../)
    $segments = explode('/', $relative_dir);
    $depth = max(0, count($segments) - 1);
    return str_repeat('../', $depth);
}

/**
 * Helper: check if user is logged in (without redirecting)
 */
function is_logged_in(): bool {
    if (session_status() === PHP_SESSION_NONE) session_start();
    return !empty($_SESSION['user_id']);
}

/**
 * Helper: check if user has a specific role
 */
function has_role(string ...$roles): bool {
    if (session_status() === PHP_SESSION_NONE) session_start();
    return !empty($_SESSION['role']) && in_array($_SESSION['role'], $roles, true);
}
