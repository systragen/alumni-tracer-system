<?php
// alumni/includes/sidebar.php  - side menu of the alumni portal (included by header.php).
// Needs: $active_page, $alumni, $initials, $full_name; optional $survey_this_year (set it to false/0 to show the "!" badge when the survey is still due; leave unset for no badge).
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <div class="brand-logo" style="width:42px;height:42px;min-width:42px;overflow:hidden;">
            <img src="../assets/img/logo.png" alt="ACLC College logo" style="width:100%;height:100%;object-fit:cover;display:block;">
        </div>
        <div>
            <span class="brand-title">ALUMNI PORTAL</span>
            <span class="brand-sub">Tracer System</span>
        </div>
        <button class="sidebar-close" onclick="closeSidebar()">✕</button>
    </div>

    <div class="sidebar-profile">
        <div class="profile-avatar"><?= avatarHtml($alumni['profile_photo'] ?? null, $initials) ?></div>
        <div style="min-width:0;">
            <span class="profile-name"><?= htmlspecialchars($full_name) ?></span>
            <span class="profile-course">
                <?= htmlspecialchars($alumni['course_code'] ?? '') ?> · <?= $alumni['batch_year'] ?? '' ?>
            </span>
        </div>
    </div>

    <nav class="sidebar-nav">
        <a href="dashboard.php" class="nav-item<?= $active_page === 'dashboard' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
            </svg>
            Dashboard
        </a>
        <a href="profile.php" class="nav-item<?= $active_page === 'profile' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                <circle cx="12" cy="7" r="4"/>
            </svg>
            My Profile
        </a>
        <a href="employment.php" class="nav-item<?= $active_page === 'employment' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="2" y="7" width="20" height="14" rx="2"/>
                <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
            </svg>
            Employment
        </a>
        <a href="my_qr.php" class="nav-item<?= $active_page === 'my_qr' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/>
                <rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>
            </svg>
            My QR Code
        </a>
        <a href="survey.php" class="nav-item<?= $active_page === 'survey' ? ' active' : '' ?>">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                <polyline points="14 2 14 8 20 8"/>
                <line x1="16" y1="13" x2="8" y2="13"/>
                <line x1="16" y1="17" x2="8" y2="17"/>
            </svg>
            Tracer Survey
            <?php if (!($survey_this_year ?? true)): ?>
                <span class="nav-badge">!</span>
            <?php endif; ?>
        </a>
    </nav>

    <div class="sidebar-footer">
        <a href="../logout.php" class="logout-btn">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                <polyline points="16 17 21 12 16 7"/>
                <line x1="21" y1="12" x2="9" y2="12"/>
            </svg>
            Logout
        </a>
    </div>
</aside>

<div class="sidebar-overlay" id="overlay" onclick="closeSidebar()"></div>
