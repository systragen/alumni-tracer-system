<?php
// scan_device.php
// Attendance scanner for a phone / tablet that was paired by scanning the QR in Events > Scan Attendance.
// No login needed: access comes from the one-use-per-pairing key in the link, which expires and can be switched off.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/scanner_link.php';

$key   = (string)($_GET['k'] ?? '');
$link  = scanner_link_verify($pdo, $key);
$valid = (bool)$link;
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$today_events = [];
if ($valid) {
    $today_events = $pdo->query("SELECT name FROM events WHERE event_date = CURDATE() AND status <> 'cancelled' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title>Scan Attendance</title>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f4f8;color:#1c1c2e}
.wrap{max-width:460px;margin:0 auto;padding:16px}
h1{font-size:20px;margin:6px 0 2px}
.sub{font-size:13px;color:#6b7280;margin-bottom:14px}
.card{background:#fff;border-radius:16px;padding:16px;box-shadow:0 1px 4px rgba(0,0,0,.06);margin-bottom:12px}
.camera-box{position:relative;width:100%;aspect-ratio:1/1;background:#1a1a2e;border-radius:14px;overflow:hidden;display:flex;align-items:center;justify-content:center}
.camera-box video{width:100%;height:100%;object-fit:cover;display:none}
.ph{color:rgba(255,255,255,.55);text-align:center;padding:0 24px;font-size:13px}
.ov{display:none;position:absolute;inset:14%;border:2px solid #4fc3f7;border-radius:12px;pointer-events:none}
.status{text-align:center;font-size:14px;margin:12px 0;color:#6b7280;min-height:20px}
.status.scanning{color:#2563eb}.status.error{color:#dc2626}.status.success{color:#16a34a}
button,.btn{display:block;width:100%;padding:13px;border:0;border-radius:12px;background:#1e1b6e;color:#fff;font-size:15px;font-weight:600;text-align:center;cursor:pointer}
.btn2{background:#e8e9f3;color:#1e1b6e;margin-top:8px}
.item{padding:10px 12px;border-radius:10px;background:#e6f6ea;margin-bottom:8px;font-size:13px}
.item.dup{background:#fdf3dc}.item.err{background:#fde8e8}
.msg{text-align:center;padding:40px 16px}
.msg h2{margin:0 0 8px}
</style>
</head>
<body>
<div class="wrap">
<?php if (!$valid): ?>
    <div class="card msg">
        <h2>This scanner link is not active</h2>
        <p style="color:#6b7280;font-size:14px;">It may have expired or been switched off. On the computer, open Events &rarr; Scan Attendance and show a new QR code.</p>
    </div>
<?php else: ?>
    <h1>Scan Attendance</h1>
    <div class="sub">
        <?php if ($today_events): ?>Today: <?= htmlspecialchars(implode(', ', $today_events)) ?><?php else: ?>No events today. Passes only work on the event day.<?php endif; ?>
    </div>
    <div class="card">
        <div class="camera-box">
            <video id="preview" autoplay playsinline muted></video>
            <div class="ph" id="ph">Tap the button, then point the camera at the alumni's event pass QR.</div>
            <div class="ov" id="ov"></div>
        </div>
        <div class="status" id="status">Camera is off</div>
        <button type="button" id="cam-btn" onclick="startCamera()">Turn On Camera</button>
        <label class="btn btn2" id="photo-btn">Take a photo of the QR instead
            <input type="file" id="photo" accept="image/*" capture="environment" style="display:none">
        </label>
    </div>
    <div id="feed"></div>
<?php endif; ?>
</div>
<canvas id="cv" style="display:none"></canvas>
<?php if ($valid): ?>
<script src="assets/js/jsQR.min.js"></script>
<script>
const KEY=<?= json_encode($key) ?>;
let stream=null,timer=null,busy=false;
const video=document.getElementById('preview'),cv=document.getElementById('cv'),cx=cv.getContext('2d',{willReadFrequently:true});
const st=document.getElementById('status'),btn=document.getElementById('cam-btn'),ov=document.getElementById('ov'),ph=document.getElementById('ph'),feed=document.getElementById('feed');
function esc(v){const d=document.createElement('div');d.textContent=v??'';return d.innerHTML;}
function setStatus(h,c){st.innerHTML=h;st.className='status'+(c?' '+c:'');}
async function startCamera(){
  if(stream){stopCamera();return;}
  if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia||!window.isSecureContext){
    setStatus('The live camera needs a secure (https) address. Use "Take a photo of the QR instead".','error');return;}
  try{
    setStatus('Requesting camera permission...','');
    stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:640},height:{ideal:640}}});
    video.srcObject=stream;try{await video.play();}catch(e){}
    video.style.display='block';ph.style.display='none';ov.style.display='block';btn.textContent='Turn Off Camera';
    setStatus('Scanning... point the QR code at the camera','scanning');
    timer=setInterval(scanFrame,150);
  }catch(err){setStatus(err.name==='NotAllowedError'?'Camera access denied. Allow it in your browser settings.':'Could not open the camera. Try "Take a photo of the QR instead".','error');}
}
function stopCamera(){
  if(stream){stream.getTracks().forEach(t=>t.stop());stream=null;}
  clearInterval(timer);video.style.display='none';ov.style.display='none';ph.style.display='block';btn.textContent='Turn On Camera';setStatus('Camera is off','');
}
function scanFrame(){
  if(busy||video.readyState!==video.HAVE_ENOUGH_DATA)return;
  const vw=video.videoWidth,vh=video.videoHeight;if(!vw||!vh)return;
  const s=Math.min(1,420/Math.max(vw,vh)),w=Math.round(vw*s),h=Math.round(vh*s);
  if(cv.width!==w||cv.height!==h){cv.width=w;cv.height=h;}
  cx.drawImage(video,0,0,w,h);
  const c=jsQR(cx.getImageData(0,0,w,h).data,w,h,{inversionAttempts:'dontInvert'});
  if(c&&c.data){busy=true;setStatus('Checking in...','scanning');checkIn(c.data);}
}
document.getElementById('photo').addEventListener('change',e=>{
  const f=e.target.files[0];if(!f)return;
  const img=new Image();img.onload=()=>{
    const s=Math.min(1,1000/Math.max(img.width,img.height)),w=Math.round(img.width*s),h=Math.round(img.height*s);
    cv.width=w;cv.height=h;cx.drawImage(img,0,0,w,h);
    const c=jsQR(cx.getImageData(0,0,w,h).data,w,h,{inversionAttempts:'attemptBoth'});
    URL.revokeObjectURL(img.src);e.target.value='';
    if(c&&c.data){setStatus('Checking in...','scanning');checkIn(c.data);}else setStatus('No QR code found in that photo. Try again, closer and in good light.','error');
  };img.src=URL.createObjectURL(f);
});
async function checkIn(raw){
  let token=raw;try{const u=new URL(raw);const t=u.searchParams.get('token');if(t)token=t;}catch(e){}
  try{
    const ac=new AbortController(),to=setTimeout(()=>ac.abort(),8000);
    const res=await fetch('ajax/event_checkin.php',{method:'POST',headers:{'Content-Type':'application/json','X-Scanner-Key':KEY},body:JSON.stringify({token}),signal:ac.signal});
    clearTimeout(to);
    let d;
    try{d=await res.json();}catch(_){throw new Error('HTTP '+res.status);}
    if(d.success){add(`<strong>${esc(d.alumni.first_name)} ${esc(d.alumni.last_name)}</strong> (${esc(d.alumni.course)}) checked in to ${esc(d.alumni.event)}.`,'');setStatus('Checked in! Scan the next one.','success');}
    else if(d.duplicate){add(`<strong>${esc(d.alumni?.first_name??'Alumni')} ${esc(d.alumni?.last_name??'')}</strong> already checked in.`,'dup');setStatus(esc(d.message),'error');}
    else{add(esc(d.message),'err');setStatus(esc(d.message),'error');}
  }catch(e){
    console.error(e);
    const m=e.name==='AbortError'?'Server took too long. Try again.'
      :(e.message&&e.message.startsWith('HTTP')?'The server replied with an error ('+e.message+'). Tell the admin to check the server.'
      :'Could not reach the server. Check that this phone is on the same Wi-Fi as the computer.');
    setStatus(m,'error');
  }
  setTimeout(()=>{busy=false;if(stream)setStatus('Scanning... point the QR code at the camera','scanning');},800);
}
function add(h,c){const d=document.createElement('div');d.className='item'+(c?' '+c:'');d.innerHTML=h;feed.prepend(d);}
</script>
<?php endif; ?>
</body>
</html>
