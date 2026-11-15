<?php
// index.php — the gateway (landing) page of the Alumni Tracer System.
// Visitors choose where to go: log in, sign up, or log in with a QR code.
// People who are already signed in are sent straight to their dashboard.
require_once __DIR__ . '/security.php';
sec_session_start();
if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    header('Location: ' . ($_SESSION['role'] === 'admin' ? 'admin/dashboard.php' : 'alumni/dashboard.php'));
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Alumni Tracer System — ACLC College of Tacloban</title>
<meta name="description" content="The alumni portal of ACLC College of Tacloban: update your records, answer the tracer survey, join events and find job postings.">
<link rel="icon" href="assets/img/logo.png">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root {
    --navy: #0a0d24;
    --ink: #ffffff;
    --soft: rgba(255,255,255,.78);
    --glass: rgba(255,255,255,.12);
    --glass-line: rgba(255,255,255,.28);
    --cyan: #00bcd4;
    --blue: #1565c0;
    --red: #e04b3c;
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body {
    font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
    color: var(--ink);
    min-height: 100vh;
    background: var(--navy);
    display: flex; flex-direction: column;
    position: relative;
}
.bg {
    position: fixed; inset: 0; z-index: 0;
    background:
        linear-gradient(160deg, rgba(10,13,36,.80) 0%, rgba(17,26,58,.70) 55%, rgba(10,13,36,.88) 100%),
        url('assets/img/bg.jpg') center / cover no-repeat;
    background-color: #1e1b6e;
}
.page { position: relative; z-index: 1; flex: 1; display: flex; flex-direction: column; width: 100%; max-width: 1120px; margin: 0 auto; padding: 0 24px; }

/* top bar */
.top { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 22px 0; }
.brand { display: flex; align-items: center; gap: 12px; text-decoration: none; color: inherit; }
.brand img { width: 46px; height: 46px; border-radius: 50%; background: #fff; border: 2px solid rgba(255,255,255,.6); object-fit: cover; }
.brand b { display: block; font-size: 15px; font-weight: 800; letter-spacing: .2px; }
.brand span { display: block; font-size: 12px; color: var(--soft); margin-top: 1px; }
.top a.staff { white-space: nowrap; font-size: 13px; font-weight: 600; color: var(--ink); text-decoration: none; padding: 9px 16px; border: 1.5px solid var(--glass-line); border-radius: 999px; background: var(--glass); backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); transition: background .2s; }
.top a.staff:hover { background: rgba(255,255,255,.22); }

/* hero */
.hero { flex: 1; display: flex; flex-direction: column; justify-content: center; padding: 28px 0 8px; }
.hero h1 { max-width: 700px; }
.gates, .does { max-width: 900px; }
.eyebrow { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: #9fe8f2; margin-bottom: 18px; }
.eyebrow::before { content: ''; width: 26px; height: 2px; background: var(--red); border-radius: 2px; }
h1 { font-size: clamp(34px, 5.4vw, 58px); line-height: 1.06; font-weight: 800; letter-spacing: -1.2px; }
h1 em { font-style: normal; background: linear-gradient(90deg, #7fe3f0, #7fb1ff); -webkit-background-clip: text; background-clip: text; color: transparent; }
.lead { margin-top: 20px; font-size: clamp(15px, 1.7vw, 18px); line-height: 1.65; color: var(--soft); max-width: 560px; }

/* gateway cards */
.gates { display: grid; grid-template-columns: 1.25fr 1fr 1fr; gap: 16px; margin: 38px 0 34px; }
.gate { display: flex; flex-direction: column; justify-content: space-between; gap: 22px; min-height: 168px; padding: 22px; border-radius: 22px; text-decoration: none; color: var(--ink);
    background: var(--glass); border: 1.5px solid var(--glass-line); backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
    box-shadow: 0 8px 36px rgba(0,0,0,.28); transition: transform .18s ease, background .18s ease, border-color .18s ease; }
.gate:hover, .gate:focus-visible { transform: translateY(-4px); background: rgba(255,255,255,.2); border-color: rgba(255,255,255,.5); outline: none; }
.gate .ic { width: 44px; height: 44px; border-radius: 14px; display: grid; place-items: center; background: rgba(255,255,255,.16); }
.gate .ic svg { width: 22px; height: 22px; stroke: #fff; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.gate h2 { font-size: 18px; font-weight: 800; letter-spacing: -.2px; }
.gate p { font-size: 13px; line-height: 1.5; color: var(--soft); margin-top: 4px; }
.gate .go { font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; }
.gate .go::after { content: '→'; transition: transform .18s; }
.gate:hover .go::after { transform: translateX(4px); }
.gate.primary { background: linear-gradient(135deg, var(--cyan), var(--blue)); border-color: rgba(255,255,255,.45); }
.gate.primary:hover { background: linear-gradient(135deg, #12cde4, #1b72d6); }
.gate.primary p { color: rgba(255,255,255,.9); }
.gate.primary .ic { background: rgba(255,255,255,.22); }

/* what you can do */
.does { display: flex; flex-wrap: wrap; gap: 10px 28px; padding: 22px 0 6px; border-top: 1px solid var(--glass-line); font-size: 13px; color: var(--soft); }
.does span { display: inline-flex; align-items: center; gap: 8px; font-weight: 500; }
.does span::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--cyan); }

footer { position: relative; z-index: 1; text-align: center; font-size: 12px; color: rgba(255,255,255,.6); padding: 22px 24px 26px; }
footer a { color: #9fe8f2; text-decoration: none; font-weight: 600; }
footer a:hover { text-decoration: underline; }

@media (max-width: 860px) { .gates { grid-template-columns: 1fr 1fr; } .gate.primary { grid-column: 1 / -1; min-height: 140px; } }
@media (max-width: 560px) {
    .page { padding: 0 16px; }
    .top { padding: 16px 0; }
    .brand span { display: none; }
    .gates { grid-template-columns: 1fr; gap: 12px; margin: 28px 0; }
    .gate, .gate.primary { min-height: 0; flex-direction: row; align-items: center; gap: 14px; padding: 16px 18px; }
    .gate .go { display: none; }
    .gate .ic { flex: none; }
    .gate .text { flex: 1; }
    .gate .arrow { display: block; }
}
.gate .arrow { display: none; font-weight: 700; }
@media (max-width: 560px) { .gate .arrow { display: block; } }
@media (prefers-reduced-motion: reduce) { * { transition: none !important; scroll-behavior: auto !important; } }
</style>
</head>
<body>
<div class="bg" aria-hidden="true"></div>

<div class="page">
    <header class="top">
        <a class="brand" href="index.php" aria-label="Alumni Tracer System home">
            <img src="assets/img/logo.png" alt="ACLC College of Tacloban logo">
            <div><b>ACLC College of Tacloban</b><span>Alumni Tracer System</span></div>
        </a>
    
    </header>

    <main class="hero">
        <div class="eyebrow">Alumni Portal</div>
        <h1>Once an ACLC student,<br><em>always part of the family.</em></h1>
        <p class="lead">Keep your details up to date, tell us where your career has taken you, and stay in touch with school events and job openings, all in one place.</p>

        <nav class="gates" aria-label="Choose how to continue">
            <a class="gate primary" href="login.php">
                <div class="ic"><svg viewBox="0 0 24 24"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/></svg></div>
                <div class="text"><h2>Log in</h2><p>Open your alumni account with your email and password.</p></div>
                <span class="go">Continue</span><span class="arrow">→</span>
            </a>
            <a class="gate" href="qr_login.php">
                <div class="ic"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h3M20 17v4"/></svg></div>
                <div class="text"><h2>Scan QR code</h2><p>Use the QR code from your welcome email to sign in fast.</p></div>
                <span class="go">Scan</span><span class="arrow">→</span>
            </a>
            <a class="gate" href="register.php">
                <div class="ic"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2"/><path d="M19 14v6M16 17h6"/></svg></div>
                <div class="text"><h2>Create account</h2><p>New here? Sign up and wait for the alumni office to approve it.</p></div>
                <span class="go">Sign up</span><span class="arrow">→</span>
            </a>
        </nav>

        <div class="does" aria-label="What you can do in the portal">
            <span>Answer the tracer survey</span>
            <span>Update your employment</span>
            <span>Join school events</span>
            <span>Browse job postings</span>
            <span>Keep your personal QR code</span>
        </div>
    </main>
</div>

<footer>
    &copy; <?= date('Y') ?> ACLC College of Tacloban &middot; Alumni Tracer System &middot; <a href="forgot_password.php">Forgot your password?</a>
</footer>
</body>
</html>
