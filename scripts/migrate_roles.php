<?php
// scripts/migrate_roles.php
// Run this once (CLI or browser) to convert existing 'employer' and 'department' users to 'alumni'.

require_once __DIR__ . '/../config.php';

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role IN ('employer','department')");
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();

    if ($count === 0) {
        echo "No users to migrate.\n";
        exit(0);
    }

    $pdo->beginTransaction();
    $pdo->prepare("UPDATE users SET role = 'alumni' WHERE role IN ('employer','department')")->execute();
    $pdo->commit();

    echo "Migrated {$count} user(s) to role 'alumni'.\n";
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
