<?php
// scanner_link.php
// Lets an admin pair another device (phone / tablet) as an attendance scanner by scanning a QR,
// without logging that device in. The link works only for event check-in, expires on its own,
// and can be switched off at any time. Only a hash of the key is stored.

function scanner_links_ensure(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS scanner_links (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            token_hash CHAR(64) NOT NULL UNIQUE,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            revoked    TINYINT(1) NOT NULL DEFAULT 0,
            KEY idx_expires (expires_at)
        ) ENGINE=InnoDB
    ");
}

/** Makes a new link key that is good for $hours hours. Returns the key (shown once, never stored). */
function scanner_link_create(PDO $pdo, int $adminId, int $hours = 8): string {
    scanner_links_ensure($pdo);
    $hours = max(1, min(24, $hours));
    $key = bin2hex(random_bytes(24));
    $pdo->prepare("INSERT INTO scanner_links (token_hash, created_by, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL $hours HOUR))")
        ->execute([hash('sha256', $key), $adminId ?: null]);
    // tidy up old rows
    $pdo->exec("DELETE FROM scanner_links WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
    return $key;
}

/** Returns the link row (with created_by) if the key is valid, not revoked and not expired. */
function scanner_link_verify(PDO $pdo, string $key): ?array {
    if (!preg_match('/^[a-f0-9]{48}$/', $key)) return null;
    scanner_links_ensure($pdo);
    $st = $pdo->prepare("SELECT id, created_by, expires_at FROM scanner_links WHERE token_hash = ? AND revoked = 0 AND expires_at > NOW() LIMIT 1");
    $st->execute([hash('sha256', $key)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Switches off every device link that is still active. */
function scanner_links_revoke_all(PDO $pdo): int {
    scanner_links_ensure($pdo);
    $st = $pdo->prepare("UPDATE scanner_links SET revoked = 1 WHERE revoked = 0 AND expires_at > NOW()");
    $st->execute();
    return $st->rowCount();
}
