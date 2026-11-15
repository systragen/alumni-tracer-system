<?php
// admin/includes/header.php
// Shared top of every admin page: <head>, sidebar, top bar (hamburger, title, subtitle, user menu).
//
// Set these BEFORE requiring this file:
//   $page_title     (required)  big title in the top bar, e.g. 'Courses'
//   $active_page    (required)  highlights the sidebar link, e.g. 'courses'
//   $page_subtitle  (optional)  small text under the title; default is today's date (HTML allowed, escape it yourself)
//   $doc_title      (optional)  browser tab title; default is "<page_title> — Admin"
//   $head_extra     (optional)  extra HTML for <head> (page <style>, <script src>)
//   $user_role      (optional)  label under the name, default "Admin"
//   $topbar_extra   (optional)  HTML for page buttons in the top bar (placed before the user menu)
// The page then prints its own <div class="content">…</div> and requires includes/footer.php.
$page_title    = $page_title    ?? '';
$active_page   = $active_page   ?? '';
$_sub_is_date  = !isset($page_subtitle);
$page_subtitle = $page_subtitle ?? date('l, F j, Y');
$doc_title     = $doc_title     ?? ($page_title . ' — Admin');
$head_extra    = $head_extra    ?? '';
$topbar_extra  = $topbar_extra  ?? '';
$user_role      = $user_role      ?? 'Admin';
$_hdr_name     = (string)($_SESSION['full_name'] ?? 'Admin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($doc_title) ?></title>
<link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.reduced.min.css">
<link rel="stylesheet" href="../assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/admin.css') ?>">
<?= $head_extra ?>
</head>
<body>
<?php require __DIR__ . '/sidebar.php'; ?>
<main class="main">
    <header class="topbar">
        <button class="hamburger" type="button" onclick="toggleSidebar()" aria-label="Open menu">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div class="topbar-left">
            <h1><?= htmlspecialchars($page_title) ?></h1>
            <span<?= $_sub_is_date ? ' class="topbar-date"' : '' ?>><?= $page_subtitle ?></span>
        </div>
        <div class="topbar-right">
            <?php if (trim($topbar_extra) !== ''): ?><div class="topbar-actions"><?= $topbar_extra ?></div><?php endif; ?>
            <div class="dropdown user-menu">
                <button class="user-pill" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="User menu">
                    <span class="user-avatar"><?= htmlspecialchars(strtoupper(mb_substr($_hdr_name, 0, 1))) ?></span>
                    <span class="user-text"><span class="u-name"><?= htmlspecialchars($_hdr_name) ?></span><span class="u-role"><?= htmlspecialchars($user_role) ?></span></span>
                    <svg class="user-caret" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="settings.php">Settings</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="../logout.php">Logout</a></li>
                </ul>
            </div>
        </div>
    </header>
