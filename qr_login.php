<?php
// qr_login.php
// Alumni mag-s-scan ng QR code nila para mag-login
// Ginagamit natin yung camera ng device (phone/laptop)
// tapos i-verify sa backend yung token

require_once 'security.php';
sec_session_start();
require_once 'config.php';

// ── Handle direct QR URL scan (phone camera opens the link) ──
// If user opens: /qr_login.php?token=...
if (!empty($_GET['token'])) {
    $token = trim((string)$_GET['token']);

    // Rate limit: 10 bad QR tokens per IP in 15 minutes
    $qr_key  = sec_rl_key(sec_client_ip());
    $qr_wait = sec_rl_wait($pdo, 'qr_login', $qr_key, 10, 900);
    if ($qr_wait > 0) {
        header('Location: login.php?qr_error=toomany');
        exit;
    }

    sec_qr_revoke_idle($pdo);   // codes unused for 14 days are revoked before we look this one up
    $stmt = $pdo->prepare("
        SELECT
            qt.id AS token_id,
            qt.alumni_id,
            qt.status AS token_status,
            qt.expires_at,
            qt.purpose,
            a.first_name,
            a.middle_name,
            a.last_name,
            a.email,
            a.status AS alumni_status,
            a.batch_year,
            c.code AS course,
            u.id AS user_id,
            u.role,
            u.is_active AS user_active
        FROM qr_tokens qt
        JOIN alumni a  ON a.id = qt.alumni_id
        JOIN courses c ON c.id = a.course_id
        LEFT JOIN users u ON u.alumni_id = qt.alumni_id
        WHERE qt.token = ?
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        sec_rl_hit($pdo, 'qr_login', $qr_key);
        header('Location: login.php?qr_error=invalid');
        exit;
    }

    $tokenStatus = $row['token_status'] ?? null;
    if (in_array($tokenStatus, ['revoked', 'expired'], true)) {
        header('Location: login.php?qr_error=invalid');
        exit;
    }

    // Expiration check if stored in DB
    if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
        header('Location: login.php?qr_error=invalid');
        exit;
    }

    if (($row['alumni_status'] ?? null) !== 'active' || empty($row['user_id']) || (int)($row['user_active'] ?? 0) !== 1) {
        header('Location: login.php?qr_error=inactive');
        exit;
    }

    // Use limit: each QR code can sign in only QR_LOGIN_MAX_USES times. Signing in with the password resets it.
    if (!sec_qr_consume($pdo, (int)$row['token_id'])) {
        log_action($pdo, 'qr_tokens', (int)$row['token_id'], 'LOGIN_DENIED', null, ['reason' => 'QR use limit reached'], isset($row['user_id']) ? (int)$row['user_id'] : null);
        header('Location: login.php?qr_error=limit');
        exit;
    }

    // Set session
    sec_login_session();
    $_SESSION['user_id']   = $row['user_id'];
    $_SESSION['role']      = $row['role'];
    $_SESSION['email']     = $row['email'];
    $_SESSION['alumni_id'] = $row['alumni_id'];
    $_SESSION['full_name'] = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
    $_SESSION['qr_login']  = true;

    $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
        ->execute([$row['user_id']]);
    log_action($pdo, 'users', (int)$row['user_id'], 'LOGIN', null, ['role' => $row['role'], 'method' => 'qr'], (int)$row['user_id']);

    header('Location: alumni/dashboard.php');
    exit;
}


if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Login — Alumni Tracer System</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #0a0d24 0%, #111a3a 45%, #0c1024 100%);
            position: relative;
            overflow-x: hidden;
            overflow-y: auto;
        }

        /* ── Background photo ── */
        .bg-photo {
            position: fixed;
            inset: 0;
            background-image:
                linear-gradient(135deg, rgba(10, 13, 36, 0.72), rgba(17, 26, 58, 0.72)),
                url('assets/img/bg.jpg');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            background-attachment: scroll;
            background-color: #1e1b6e;
            filter: brightness(.85) saturate(0.9);
            z-index: 0;
        }

        /* ── Glass Card Container ── */
        .glass-wrap {
            position: relative;
            z-index: 10;
            width: 100%;
            max-width: 480px;
            padding: 16px;
            height: auto;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .glass-card {
            background: rgba(255, 255, 255, 0.18);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1.5px solid rgba(255,255,255,0.3);
            border-radius: 24px;
            padding: 32px 36px;
            box-shadow: 0 8px 40px rgba(0,0,0,0.25);
            height: auto;
            width: 100%;
        }

        /* ── Logo ── */
        .logo-wrap {
            text-align: center;
            margin-bottom: 6px;
        }
        
        .logo-circle-fallback {
            width: 80px; height: 80px;
            border-radius: 50%;
    background: #fff;
    display: flex; align-items: center; justify-content: center;
    margin: 0 auto 14px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.2);
    overflow: hidden;
    border: 3px solid rgba(255,255,255,0.4);
}
.logo-circle-fallback img {
    width: 100%; height: 100%;
    object-fit: cover;
}

        /* ── Heading ── */
        .card-title {
            font-size: 22px; font-weight: 800;
            color: #fff;
            text-align: center;
            margin-bottom: 16px;
        }

        .card-subtitle {
            font-size: 14px;
            color: rgba(255,255,255,0.7);
            text-align: center;
            margin-bottom: 20px;
        }

        /* ── QR Scanner specific styles ── */
        .scanner-wrapper {
            position: relative;
            width: 100%;
            max-width: 320px;
            max-height: 220px;
            margin: 0 auto 20px;
            border-radius: 16px;
            overflow: hidden;
            background: #000;
        }

        #preview {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        /* Yung animated scanning line */
        .scan-overlay {
            position: absolute;
            inset: 0;
            pointer-events: none;
        }

        /* Corner brackets para sa scanner UI feel */
        .scan-corner {
            position: absolute;
            width: 40px; height: 40px;
            border-color: #fff;
            border-style: solid;
            border-width: 0;
        }
        .scan-corner.tl { top: 16px;  left: 16px;  border-top-width: 3px; border-left-width: 3px;  border-radius: 4px 0 0 0; }
        .scan-corner.tr { top: 16px;  right: 16px; border-top-width: 3px; border-right-width: 3px; border-radius: 0 4px 0 0; }
        .scan-corner.bl { bottom: 16px; left: 16px;  border-bottom-width: 3px; border-left-width: 3px;  border-radius: 0 0 0 4px; }
        .scan-corner.br { bottom: 16px; right: 16px; border-bottom-width: 3px; border-right-width: 3px; border-radius: 0 0 4px 0; }

        /* Yung laser line na gumagalaw pababa-pataas */
        .scan-line {
            position: absolute;
            left: 16px; right: 16px;
            height: 2px;
            background: linear-gradient(90deg, transparent, #00bcd4, transparent);
            animation: scanline 2s ease-in-out infinite;
            border-radius: 1px;
        }
        @keyframes scanline {
            0%   { top: 16px; opacity: 1; }
            50%  { top: calc(100% - 16px); opacity: 1; }
            100% { top: 16px; opacity: 1; }
        }

        /* States ng scanner */
        .scanner-status {
            text-align: center;
            font-size: 14px;
            color: rgba(255,255,255,0.5);
            margin-bottom: 14px;
            min-height: 20px;
        }

        .scanner-status.scanning { color: #00bcd4; font-weight: 600; }
        .scanner-status.success  { color: #4ade80; font-weight: 600; }
        .scanner-status.error    { color: #f87171; font-weight: 600; }

        /* Loading spinner kapag nag-verify na */
        .spinner {
            display: inline-block;
            width: 16px; height: 16px;
            border: 2px solid rgba(255,255,255,0.2);
            border-top-color: #00bcd4;
            border-radius: 50%;
            animation: spin .7s linear infinite;
            vertical-align: middle;
            margin-right: 6px;
        }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* Camera off state */
        .camera-placeholder {
            width: 100%; height: 100%;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            gap: 12px; color: rgba(255,255,255,0.4);
            background: #1f2937;
        }
        .camera-placeholder svg { width: 48px; height: 48px; opacity: .6; }
        .camera-placeholder p   { font-size: 13px; text-align: center; padding: 0 16px; }

        /* Upload fallback */
        .upload-fallback {
            text-align: center;
            margin-top: 8px;
            margin-bottom: 8px;
        }
        .upload-fallback label {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 13px; color: rgba(0, 188, 212, 0.9);
            cursor: pointer; font-weight: 600;
            justify-content: center;
        }
        .upload-fallback label:hover { text-decoration: underline; }
        #qr-upload { display: none; }

        .divider-text {
            text-align: center;
            color: rgba(255,255,255,0.4);
            font-size: 12px;
            margin: 4px 0;
        }

        /* Result card — shown when QR is detected */
        .result-card {
            display: none;
            background: rgba(74, 222, 128, 0.12);
            border: 1.5px solid rgba(74, 222, 128, 0.3);
            border-radius: 12px;
            padding: 16px;
            text-align: center;
            margin-bottom: 18px;
        }
        .result-card.error-card {
            background: rgba(248, 113, 113, 0.12);
            border-color: rgba(248, 113, 113, 0.3);
        }
        .result-card .alumni-name {
            font-size: 18px; font-weight: 700;
            color: #fff; margin: 8px 0 4px;
        }
        .result-card .alumni-course {
            font-size: 13px; color: rgba(255,255,255,0.6);
        }
        .result-card .alumni-avatar {
            width: 56px; height: 56px;
            background: linear-gradient(135deg, #1e1b6e, #c0392b);
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto; color: #fff;
            font-size: 22px; font-weight: 700;
        }

        /* ── Button Styles ── */
        .btn-login {
            width: 100%;
            padding: 14px;
            background: linear-gradient(90deg, #00bcd4, #1565c0);
            color: #fff;
            border: none; border-radius: 999px;
            font-size: 15px; font-weight: 700;
            font-family: 'Plus Jakarta Sans', sans-serif;
            cursor: pointer;
            margin-bottom: 16px;
            transition: opacity .2s, transform .1s;
            letter-spacing: .3px;
        }
        .btn-login:hover  { opacity: .92; }
        .btn-login:active { transform: scale(.98); }
        .btn-full { width: 100%; }

        /* ── Back Login Button ── */
        .btn-back-login {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            width: 100%;
            padding: 11px 20px;
            margin-top: 10px;
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-radius: 999px;
            color: #ffffff;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: background .15s;
        }
        .btn-back-login:hover { background: rgba(255, 255, 255, 0.15); }

        /* ── Footer ── */
        .card-footer {
            text-align: center;
            font-size: 13px;
            color: rgba(255,255,255,0.6);
        }
        .card-footer a {
            color: rgba(0, 188, 212, 0.9);
            font-weight: 700;
            text-decoration: none;
        }
        .card-footer a:hover { text-decoration: underline; }

        @media (max-width: 480px) {
            .glass-wrap {
                min-height: auto;
                padding: 20px 12px 24px;
            }

            .glass-card {
                padding: 24px 20px 20px;
                border-radius: 18px;
                max-height: none;
            }

            .logo-circle-fallback {
                width: 64px;
                height: 64px;
                margin-bottom: 10px;
            }

            .card-title {
                margin-bottom: 12px;
                font-size: 20px;
            }

            .card-subtitle {
                margin-bottom: 14px;
            }

            .scanner-wrapper {
                max-width: 100%;
                max-height: 180px;
                margin-bottom: 14px;
            }

            .result-card {
                margin-bottom: 14px;
            }

            .btn-login,
            .btn-back-login {
                margin-bottom: 12px;
            }

            .upload-fallback {
                margin-top: 4px;
                margin-bottom: 4px;
            }
        }

        @media (max-width: 390px) {
            .glass-card {
                padding: 18px 16px 16px;
            }

            .card-title {
                font-size: 18px;
                margin-bottom: 10px;
            }

            .card-subtitle {
                font-size: 13px;
            }

            .btn-login {
                padding: 12px;
                font-size: 14px;
            }
        }

        @media (max-height: 680px) and (max-width: 480px) {
            .glass-wrap {
                padding-top: 12px;
                padding-bottom: 14px;
            }

            .glass-card {
                padding-top: 20px;
            }

            .card-subtitle,
            .scanner-wrapper,
            .result-card,
            .btn-login,
            .btn-back-login {
                margin-bottom: 10px;
            }
        }
    </style>
</head>
<body>

<div class="bg-photo"></div>

<div class="glass-wrap">
    <div class="glass-card">

        <!-- Logo -->
        <div class="logo-wrap">
            <div class="logo-circle-fallback">
                <img src="assets/img/logo.png" alt="ACC College Tacloban City">
            </div>
        </div>

        <h2 class="card-title">QR Code Login</h2>
        <p class="card-subtitle">Scan your alumni QR code to log in</p>

        <!-- Result card — hidden muna, lalabas kapag na-scan -->
        <div class="result-card" id="result-card">
            <div class="alumni-avatar" id="result-avatar">J</div>
            <div class="alumni-name" id="result-name">Loading...</div>
            <div class="alumni-course" id="result-course"></div>
        </div>

        <!-- Scanner -->
        <div class="scanner-wrapper" id="scanner-wrapper">
            <!-- Default state before camera is turned on -->
            <div class="camera-placeholder" id="camera-placeholder">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none"
                     stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8
                             a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                    <circle cx="12" cy="13" r="4"/>
                </svg>
                <p>Click the button below to turn on the camera</p>
            </div>

            <!-- Video feed — hidden initially -->
            <video id="preview" autoplay muted playsinline
                   style="display:none;"></video>

            <!-- Canvas for QR processing — invisible -->
            <canvas id="qr-canvas" style="display:none;"></canvas>

            <!-- Scanner overlay — shown when camera is on -->
            <div class="scan-overlay" id="scan-overlay" style="display:none;">
                <div class="scan-corner tl"></div>
                <div class="scan-corner tr"></div>
                <div class="scan-corner bl"></div>
                <div class="scan-corner br"></div>
                <div class="scan-line"></div>
            </div>
        </div>

        <!-- Status text -->
        <p class="scanner-status" id="scanner-status">
            Camera is off
        </p>

        <!-- Start/Stop Camera button -->
        <button class="btn-login" id="camera-btn" onclick="startCamera()">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                 viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 style="vertical-align:middle; margin-right:6px;">
                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8
                         a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                <circle cx="12" cy="13" r="4"/>
            </svg>
            Turn On Camera
        </button>

        <!-- Upload fallback — for cases without camera or if user prefers to upload -->
        <div class="upload-fallback">
            <div class="divider-text">or</div>
            <label for="qr-upload">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14"
                     viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="17 8 12 3 7 8"/>
                    <line x1="12" y1="3" x2="12" y2="15"/>
                </svg>
                Upload QR Code image
            </label>
            <input type="file" id="qr-upload" accept="image/*" onchange="uploadQR(this)">
        </div>

        <a href="login.php" class="btn-back-login">← Back to regular login</a>

    </div>
</div>

<!--
    jsQR library — open source QR code reader
    Free and no server calls — everything happens in the browser
-->
<script src="assets/js/jsQR.min.js"></script>

<script>
// State variables
let stream        = null;   // MediaStream from camera
let scanInterval  = null;   // setInterval handle for scanning loop
let isProcessing  = false;  // prevent double-submit

const video       = document.getElementById('preview');
const canvas      = document.getElementById('qr-canvas');
const ctx         = canvas.getContext('2d');
const statusEl    = document.getElementById('scanner-status');
const cameraBtn   = document.getElementById('camera-btn');
const overlay     = document.getElementById('scan-overlay');
const placeholder = document.getElementById('camera-placeholder');
const resultCard  = document.getElementById('result-card');

// ── Camera Functions ──

async function startCamera() {
    // If camera is already on, turn it off (toggle behavior)
    if (stream) {
        stopCamera();
        return;
    }

    try {
        setStatus('Requesting camera permission...', '');

        // Prefer back camera on mobile devices (environment)
        stream = await navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: { ideal: 'environment' },
                width:  { ideal: 640 },
                height: { ideal: 640 },
            }
        });

        video.srcObject = stream;
        video.style.display = 'block';
        placeholder.style.display = 'none';
        overlay.style.display = 'block';
        resultCard.style.display = 'none';

        cameraBtn.innerHTML = `
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                 viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 style="vertical-align:middle;margin-right:6px;">
                <line x1="18" y1="6" x2="6" y2="18"/>
                <line x1="6" y1="6" x2="18" y2="18"/>
            </svg>
            Turn Off Camera
        `;

        setStatus('Scanning... point the QR code at the camera', 'scanning');

        // Start the scanning loop — we check every 300ms
        scanInterval = setInterval(scanFrame, 300);

    } catch (err) {
        console.error('Camera error:', err);
        if (err.name === 'NotAllowedError') {
            setStatus('Camera access denied. Please enable in browser settings.', 'error');
        } else {
            setStatus('Could not access the camera. Try the upload option below.', 'error');
        }
    }
}

function stopCamera() {
    if (stream) {
        stream.getTracks().forEach(t => t.stop());
        stream = null;
    }
    clearInterval(scanInterval);
    video.style.display = 'none';
    overlay.style.display = 'none';
    placeholder.style.display = 'flex';

    cameraBtn.innerHTML = `
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"
             viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
             style="vertical-align:middle;margin-right:6px;">
            <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
            <circle cx="12" cy="13" r="4"/>
        </svg>
        Turn On Camera
    `;
    setStatus('Camera is off', '');
}

// ── QR Scanning Loop ──

function scanFrame() {
    // Don't process if busy or video not ready
    if (isProcessing || video.readyState !== video.HAVE_ENOUGH_DATA) return;

    // Draw current video frame to canvas for jsQR processing
    canvas.width  = video.videoWidth;
    canvas.height = video.videoHeight;
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

    const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);

    // jsQR — detect QR code in image data
    const code = jsQR(imageData.data, imageData.width, imageData.height, {
        inversionAttempts: 'dontInvert',
    });

    if (code) {
        // QR detected!
        isProcessing = true;
        clearInterval(scanInterval);
        setStatus('<span class="spinner"></span> Verifying...', 'scanning');
        verifyToken(code.data);
    }
}

// ── Upload Fallback ──

function uploadQR(input) {
    const file = input.files[0];
    if (!file) return;

    const reader = new FileReader();
    reader.onload = (e) => {
        const img = new Image();
        img.onload = () => {
            canvas.width  = img.width;
            canvas.height = img.height;
            ctx.drawImage(img, 0, 0);

            const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
            const code = jsQR(imageData.data, imageData.width, imageData.height);

            if (code) {
                setStatus('<span class="spinner"></span> Verifying...', 'scanning');
                verifyToken(code.data);
            } else {
                setStatus('Could not detect QR code. Please ensure the image is clear.', 'error');
            }
        };
        img.src = e.target.result;
    };
    reader.readAsDataURL(file);
}

// Token Verification — AJAX call to backend

async function verifyToken(rawData) {
    // Extract just the token if QR contains a full URL
    let token = rawData;
    try {
        const url = new URL(rawData);
        const extracted = url.searchParams.get('token');
        if (extracted) token = extracted;
    } catch (e) {
        // Not a URL, use rawData directly as token
    }

    try {
        const res = await fetch('ajax/verify_qr.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token }),
        });

        const data = await res.json();

        if (data.success) {
            showSuccess(data.alumni);
            setTimeout(() => {
                window.location.href = data.redirect;
            }, 2000);
        } else {
            setStatus(data.message || 'Invalid or expired QR code.', 'error');
            showError(data.message || 'QR code not recognized.');
            setTimeout(() => {
                isProcessing = false;
                resultCard.style.display = 'none';
                if (stream) {
                    setStatus('Scanning... point the QR code at the camera', 'scanning');
                    scanInterval = setInterval(scanFrame, 300);
                }
            }, 3000);
        }
    } catch (err) {
        console.error('Verify error:', err);
        setStatus('Network error. Try again.', 'error');
        isProcessing = false;
        if (stream) scanInterval = setInterval(scanFrame, 300);
    }
}


// ── UI Helpers ──

function showSuccess(alumni) {
    const initials = (alumni.first_name[0] + alumni.last_name[0]).toUpperCase();
    document.getElementById('result-avatar').textContent = initials;
    document.getElementById('result-name').textContent   =
        alumni.first_name + ' ' + alumni.last_name;
    document.getElementById('result-course').textContent =
        alumni.course + ' — Batch ' + alumni.batch_year;

    resultCard.classList.remove('error-card');
    resultCard.style.display = 'block';
    setStatus('✓ QR Code verified! Redirecting...', 'success');

    stopCamera();
}

function showError(msg) {
    document.getElementById('result-avatar').textContent = '!';
    document.getElementById('result-avatar').style.background = '#dc2626';
    document.getElementById('result-name').textContent   = 'Invalid QR Code';
    document.getElementById('result-course').textContent = msg;

    resultCard.classList.add('error-card');
    resultCard.style.display = 'block';
}

function setStatus(msg, type) {
    statusEl.innerHTML  = msg;
    statusEl.className  = 'scanner-status' + (type ? ' ' + type : '');
}

// Stop camera when user leaves the page
window.addEventListener('beforeunload', stopCamera);
</script>

</body>
</html>