<?php
// security.php
// Shared security helpers: safe session start, security headers, and a small
// database-backed rate limiter (used by login, QR login and registration).
//
// Nothing here needs setup. The rate_limits table is created automatically.

/** The visitor's IP address. Only REMOTE_ADDR is trusted; forwarded headers can be faked. */
function sec_client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/** Headers that every page should send. Safe to call more than once. */
function sec_headers(): void
{
    if (headers_sent()) return;
    header('X-Frame-Options: SAMEORIGIN');            // stops other sites framing our pages (clickjacking)
    header('X-Content-Type-Options: nosniff');        // browsers must respect the declared file type
    header('Referrer-Policy: same-origin');           // do not leak page URLs to other sites
}

/**
 * Start the session with safer cookie settings:
 *  - HttpOnly: JavaScript cannot read the session cookie
 *  - SameSite=Lax: other websites cannot make the browser send it on a form post (blocks most CSRF)
 *  - strict mode: the server refuses session ids it did not create
 *  - Secure: only when the site is opened over https
 */
function sec_session_start(): void
{
    sec_headers();
    if (session_status() !== PHP_SESSION_NONE) return;

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['SERVER_PORT'] ?? '') === '443');

    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** Call right after a successful login so an old/stolen session id cannot be reused. */
function sec_login_session(): void
{
    if (session_status() === PHP_SESSION_NONE) sec_session_start();
    session_regenerate_id(true);
    $_SESSION['last_seen']  = time();
    $_SESSION['user_check'] = time();
}

/** True when the request body is JSON. Browsers cannot send that cross-site without a CORS check. */
function sec_is_json_request(): bool
{
    return stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0;
}

// ───────────────────────── Rate limiter ─────────────────────────

function sec_rl_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, rkey TEXT NOT NULL, created_at INTEGER NOT NULL)");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            bucket VARCHAR(30) NOT NULL,
            rkey CHAR(64) NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            KEY idx_lookup (bucket, rkey, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $done = true;
}

/** Hash a key so emails/IPs are not stored in plain text. */
function sec_rl_key(string ...$parts): string
{
    return hash('sha256', strtolower(implode('|', $parts)));
}

/**
 * Seconds the caller must still wait, or 0 if they may go ahead.
 * Blocked once there have been $max recorded hits within the last $window seconds.
 * If the database fails the limiter lets the request through (a broken limiter must not lock everyone out).
 */
function sec_rl_wait(PDO $pdo, string $bucket, string $key, int $max, int $window): int
{
    try {
        sec_rl_ensure($pdo);
        $now = time();
        $q = $pdo->prepare("SELECT created_at FROM rate_limits
                            WHERE bucket = ? AND rkey = ? AND created_at > ?
                            ORDER BY created_at DESC LIMIT " . (int)$max);
        $q->execute([$bucket, $key, $now - $window]);
        $rows = $q->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) < $max) return 0;
        $oldest_counted = (int)end($rows);
        return max(1, $oldest_counted + $window - $now);
    } catch (Throwable $e) {
        error_log('rate limiter: ' . $e->getMessage());
        return 0;
    }
}

/** Record one hit (a failed attempt) against a key. */
function sec_rl_hit(PDO $pdo, string $bucket, string $key): void
{
    try {
        sec_rl_ensure($pdo);
        $pdo->prepare("INSERT INTO rate_limits (bucket, rkey, created_at) VALUES (?, ?, ?)")
            ->execute([$bucket, $key, time()]);
        if (random_int(1, 50) === 1) {   // now and then, drop entries older than a day
            $pdo->prepare("DELETE FROM rate_limits WHERE created_at < ?")->execute([time() - 86400]);
        }
    } catch (Throwable $e) {
        error_log('rate limiter: ' . $e->getMessage());
    }
}

/** Forget a key's hits (used after a successful login). */
function sec_rl_clear(PDO $pdo, string $bucket, string $key): void
{
    try {
        sec_rl_ensure($pdo);
        $pdo->prepare("DELETE FROM rate_limits WHERE bucket = ? AND rkey = ?")->execute([$bucket, $key]);
    } catch (Throwable $e) {
        error_log('rate limiter: ' . $e->getMessage());
    }
}

/** "5 minutes", "1 minute", "40 seconds" */
function sec_wait_text(int $seconds): string
{
    if ($seconds >= 60) {
        $m = (int)ceil($seconds / 60);
        return $m . ' minute' . ($m === 1 ? '' : 's');
    }
    return $seconds . ' second' . ($seconds === 1 ? '' : 's');
}

// ───────────────────── Forced password change ─────────────────────

/** Adds users.must_change_password the first time it is needed. Safe to call many times. */
function sec_ensure_pw_column(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') { $done = true; return; }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'must_change_password'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
        }
        $done = true;
    } catch (Throwable $e) { error_log('must_change_password column: ' . $e->getMessage()); }
}


/**

 * log_action(): the ONE place that writes to audit_logs (Admin > Audit Logs). Every page calls this; nobody writes INSERT INTO audit_logs by hand.
 * Writes one line to the audit log. Never breaks the page if logging fails.
 * Do not pass passwords, QR tokens or other secrets in $old / $new.
 * $action is INSERT / UPDATE / DELETE or a label such as LOGIN, LOGIN_FAILED, LOGOUT, IMPORT, CANCEL, EMAIL.
 */
function log_action(PDO $pdo, string $table, int $record_id, string $action, ?array $old = null, ?array $new = null, ?int $user_id = null): void
{
    static $ready = false;
    if (!$ready) {
        $ready = true;
        try {
            // The first version of the table only allowed INSERT/UPDATE/DELETE. Open it up once so login events etc. can be recorded.
            $col = $pdo->query("SHOW COLUMNS FROM audit_logs LIKE 'action'")->fetch(PDO::FETCH_ASSOC);
            $type = is_array($col) ? (string)($col['Type'] ?? ($col[1] ?? '')) : '';
            if (stripos($type, 'enum') === 0) {
                $pdo->exec("ALTER TABLE audit_logs MODIFY action VARCHAR(30) NOT NULL");
            }
        } catch (Throwable $e) { error_log('log_action setup: ' . $e->getMessage()); }
    }
    try {
        if ($user_id === null && !empty($_SESSION['user_id'])) { $user_id = (int)$_SESSION['user_id']; }
        if ($user_id === 0) { $user_id = null; }   // 0 = done by the system itself (shows as "System" in Audit Logs)
        $pdo->prepare("INSERT INTO audit_logs (user_id, table_name, record_id, action, old_value, new_value, ip_address) VALUES (?,?,?,?,?,?,?)")
            ->execute([
                $user_id, $table, max(0, $record_id), substr($action, 0, 30),
                $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
                $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
                sec_client_ip(),
            ]);
    } catch (Throwable $e) {
        error_log('log_action: ' . $e->getMessage());
    }
}


/** How many times one QR code may be used to sign in before the alumnus must sign in with a password. */
const QR_LOGIN_MAX_USES = 3;

/** A QR code that has not been used to sign in for this many days is revoked automatically. */
const QR_IDLE_DAYS = 14;

/** Adds the QR use counter and "last used" columns to qr_tokens the first time they are needed (safe to call many times). */
function sec_qr_ensure_use_count(PDO $pdo): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM qr_tokens LIKE 'use_count'")->fetch()) {
            $pdo->exec("ALTER TABLE qr_tokens ADD use_count INT NOT NULL DEFAULT 0");
        }
        if (!$pdo->query("SHOW COLUMNS FROM qr_tokens LIKE 'last_used_at'")->fetch()) {
            $pdo->exec("ALTER TABLE qr_tokens ADD last_used_at DATETIME NULL");
            // Grace period: codes that already exist start their 14 days from now, so nobody is revoked the moment this is installed.
            $pdo->exec("UPDATE qr_tokens SET last_used_at = NOW() WHERE status = 'active'");
        }
    } catch (Throwable $e) { error_log('sec_qr_ensure_use_count: ' . $e->getMessage()); }
}

/**
 * Revokes the alumni's general QR codes that have not been used to sign in for QR_IDLE_DAYS days.
 * The alumnus can still sign in with email + password. Each revoke is written to the audit log (done by "System").
 */
function sec_qr_revoke_idle(PDO $pdo): int
{
    sec_qr_ensure_use_count($pdo);
    $n = 0;
    try {
        $cut = date('Y-m-d H:i:s', time() - QR_IDLE_DAYS * 86400);
        $st = $pdo->prepare("SELECT id, alumni_id FROM qr_tokens WHERE status = 'active' AND purpose = 'general' AND COALESCE(last_used_at, created_at) < ?");
        $st->execute([$cut]);
        $upd = $pdo->prepare("UPDATE qr_tokens SET status = 'revoked' WHERE id = ? AND status = 'active'");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $upd->execute([$t['id']]);
            if ($upd->rowCount() > 0) {
                $n++;
                log_action($pdo, 'qr_tokens', (int)$t['id'], 'UPDATE', ['status' => 'active'], ['status' => 'revoked', 'reason' => 'not used for ' . QR_IDLE_DAYS . ' days', 'alumni_id' => (int)$t['alumni_id']], 0);
            }
        }
    } catch (Throwable $e) { error_log('sec_qr_revoke_idle: ' . $e->getMessage()); }
    return $n;
}

/** Counts one QR sign-in and stamps "last used". Returns false when the code has reached QR_LOGIN_MAX_USES. */
function sec_qr_consume(PDO $pdo, int $token_id): bool
{
    sec_qr_ensure_use_count($pdo);
    $u = $pdo->prepare("UPDATE qr_tokens SET use_count = use_count + 1, last_used_at = ? WHERE id = ? AND use_count < ?");
    $u->execute([date('Y-m-d H:i:s'), $token_id, QR_LOGIN_MAX_USES]);
    return $u->rowCount() > 0;
}
