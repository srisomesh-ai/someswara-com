<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0f766e">
<title>Self Print</title>
<style>
  * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f3f4f6; color: #111827; }
  header { background: #0f766e; color: #fff; padding: 14px 18px; font-size: 20px; font-weight: 600; }
  .wrap { max-width: 460px; margin: 0 auto; padding: 16px; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 18px; margin-bottom: 14px; }
  h2 { font-size: 18px; margin: 0 0 12px; }
  .drop { display: block; border: 2px dashed #9ca3af; border-radius: 12px; padding: 30px 12px; text-align: center; cursor: pointer; color: #374151; }
  .drop b { display: block; font-size: 17px; margin-bottom: 4px; color: #0f766e; }
  .drop small { color: #6b7280; }
  .file { display: flex; align-items: center; gap: 10px; margin-top: 12px; font-size: 15px; }
  .file .n { flex: 1; word-break: break-all; }
  .file .p { color: #6b7280; white-space: nowrap; }
  .copies { display: flex; align-items: center; justify-content: center; gap: 26px; margin: 6px 0 16px; }
  .copies button { width: 52px; height: 52px; border-radius: 50%; border: 1px solid #d1d5db; background: #fff; font-size: 26px; cursor: pointer; }
  .copies span { font-size: 34px; font-weight: 700; min-width: 50px; text-align: center; }
  .seg { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 14px; }
  .seg button { padding: 12px; border-radius: 10px; border: 1px solid #d1d5db; background: #fff; font-size: 15px; cursor: pointer; }
  .seg button.on { border: 2px solid #0f766e; background: #f0fdfa; color: #0f766e; font-weight: 600; }
  .seg small { display: block; color: #6b7280; font-weight: 400; }
  .line { display: flex; justify-content: space-between; padding: 8px 0; border-top: 1px solid #f3f4f6; font-size: 15px; color: #4b5563; }
  .line.total { font-size: 19px; color: #111827; font-weight: 700; }
  .btn { width: 100%; height: 52px; border: none; border-radius: 12px; background: #0f766e; color: #fff; font-size: 17px; font-weight: 600; cursor: pointer; margin-top: 12px; }
  .btn.ghost { background: #fff; color: #374151; border: 1px solid #d1d5db; }
  .err { color: #b91c1c; font-size: 14px; margin-top: 10px; }
  .center { text-align: center; }
  .big { font-size: 48px; font-weight: 800; color: #0f766e; margin: 4px 0; }
  .bar { height: 10px; background: #e5e7eb; border-radius: 6px; overflow: hidden; margin: 14px 0 6px; }
  .bar div { height: 100%; background: #15803d; width: 0; transition: width .3s; }
  .muted { color: #6b7280; font-size: 14px; }
  .icon { font-size: 56px; line-height: 1; }
  .spin { width: 56px; height: 56px; border: 6px solid #ccfbf1; border-top-color: #0f766e; border-radius: 50%; margin: 0 auto; animation: s 1s linear infinite; }
  @keyframes s { to { transform: rotate(360deg); } }
  .hidden { display: none; }
</style>
</head>
<body>
<header>Self Print</header>
<div class="wrap" id="app"><div class="card center">Loading…</div></div>

<script src="lib/pdf.min.js"></script>
<script>
pdfjsLib.GlobalWorkerOptions.workerSrc = 'lib/pdf.worker.min.js';
const app = document.getElementById('app');
const params = new URLSearchParams(location.search);
let session = (params.get('s') || '').toUpperCase();
let cfg = null, file = null, pages = 0, copies = 1, color = false, jobId = sessionStorage.getItem('printJob') || '';
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

function msg(icon, title, text, retry) {
  app.innerHTML = `<div class="card center"><div class="icon">${icon}</div><h2 style="margin-top:10px">${title}</h2>
    <p class="muted">${text}</p>${retry ? '<button class="btn ghost" onclick="location.reload()">Try again</button>' : ''}</div>`;
}

async function start() {
  try {
    cfg = await (await fetch('api.php?action=config', { cache: 'no-store' })).json();
    if (jobId) return watch();
    const st = await (await fetch('api.php?action=status&s=' + encodeURIComponent(session), { cache: 'no-store' })).json();
    if (!st.ok) return msg('⟳', 'This QR code has expired', 'Scan the new QR code on the machine screen.');
    if (st.busy) return msg('⏳', 'Machine is busy', 'Someone is printing right now. Try again in a minute.', true);
    if (!session) session = st.session;
    chooseFile();
  } catch (e) {
    msg('!', 'Could not reach the machine', 'Check that your phone is connected to the machine Wi-Fi.', true);
  }
}

function chooseFile(error) {
  const exts = cfg.types.map(t => '.' + t).join(',');
  app.innerHTML = `<div class="card"><h2>1. Choose your file</h2>
    <label class="drop"><b>Tap to choose a file</b><small>PDF, JPG or PNG · up to ${cfg.max_mb} MB</small>
    <input type="file" id="fi" accept="${exts}" class="hidden"></label>
    ${error ? `<div class="err">${esc(error)}</div>` : ''}</div>`;
  document.getElementById('fi').onchange = e => pick(e.target.files[0]);
}

async function pick(f) {
  if (!f) return;
  const ext = f.name.split('.').pop().toLowerCase();
  if (!cfg.types.includes(ext)) return chooseFile('Only PDF, JPG and PNG files can be printed.');
  if (f.size > cfg.max_mb * 1048576) return chooseFile('File is larger than ' + cfg.max_mb + ' MB.');
  file = f;
  app.innerHTML = '<div class="card center"><div class="spin"></div><p class="muted">Reading your file…</p></div>';
  if (ext === 'pdf') {
    try {
      const pdf = await pdfjsLib.getDocument({ data: await f.arrayBuffer() }).promise;
      pages = pdf.numPages;
    } catch (e) {
      return chooseFile('This PDF could not be opened. It may be damaged or password-protected.');
    }
  } else {
    pages = 1;
  }
  if (pages > cfg.max_pages) return chooseFile('Files up to ' + cfg.max_pages + ' pages only.');
  options();
}

function options(error) {
  const per = color ? cfg.price_color : cfg.price_bw;
  const total = pages * copies * per;
  app.innerHTML = `
    <div class="card"><div class="file" style="margin:0"><span>📄</span><span class="n">${esc(file.name)}</span>
      <span class="p">${pages} page${pages > 1 ? 's' : ''}</span></div>
      <button class="btn ghost" style="height:40px;margin-top:10px" onclick="chooseFile()">Change file</button></div>
    <div class="card"><h2>2. Copies</h2>
      <div class="copies"><button aria-label="Fewer copies" onclick="setCopies(-1)">−</button><span>${copies}</span>
      <button aria-label="More copies" onclick="setCopies(1)">+</button></div>
      <div class="seg">
        <button class="${color ? '' : 'on'}" onclick="setColor(false)">Black &amp; white<small>₹${cfg.price_bw} / page</small></button>
        <button class="${color ? 'on' : ''}" onclick="setColor(true)">Colour<small>₹${cfg.price_color} / page</small></button>
      </div>
      <div class="line"><span>${pages} page${pages > 1 ? 's' : ''} × ${copies} cop${copies > 1 ? 'ies' : 'y'} × ₹${per}</span><span>${pages * copies} pages</span></div>
      <div class="line total"><span>Total</span><span>₹${total}</span></div>
      <button class="btn" id="go" onclick="confirmPrint()">Confirm · pay ₹${total} at machine</button>
      ${error ? `<div class="err">${esc(error)}</div>` : ''}
    </div>`;
}

function setCopies(d) { copies = Math.min(cfg.max_copies, Math.max(1, copies + d)); options(); }
function setColor(c) { color = c; options(); }

function confirmPrint() {
  const fd = new FormData();
  fd.append('s', session); fd.append('copies', copies); fd.append('color', color ? '1' : '0');
  fd.append('pages', pages); fd.append('file', file);
  const xhr = new XMLHttpRequest();
  xhr.open('POST', 'api.php?action=upload');
  xhr.upload.onprogress = e => {
    if (e.lengthComputable) app.innerHTML = `<div class="card center"><h2>Sending to machine…</h2>
      <div class="bar"><div style="width:${Math.round(e.loaded / e.total * 100)}%;background:#0f766e"></div></div>
      <p class="muted">${Math.round(e.loaded / e.total * 100)}%</p></div>`;
  };
  xhr.onload = () => {
    let r; try { r = JSON.parse(xhr.responseText); } catch (e) { return options('Upload failed. Try again.'); }
    if (!r.ok) {
      if (r.error === 'expired') return msg('⟳', 'This QR code has expired', 'Scan the new QR code on the machine screen.');
      if (r.error === 'busy') return msg('⏳', 'Machine is busy', 'Someone is printing right now. Try again in a minute.', true);
      return options(r.error);
    }
    jobId = r.job.id;
    sessionStorage.setItem('printJob', jobId);
    showJob(r.job);
    watch();
  };
  xhr.onerror = () => options('Upload failed. Check the Wi-Fi connection and try again.');
  xhr.send(fd);
}

function showJob(j) {
  if (j.status === 'waiting_payment') {
    const bal = Math.max(0, j.amount - j.paid);
    const pct = Math.min(100, Math.round(j.paid / j.amount * 100));
    app.innerHTML = `<div class="card center"><h2>3. Pay at the machine</h2>
      <p class="muted">${j.pages} page${j.pages > 1 ? 's' : ''} × ${j.copies} · ${j.color ? 'Colour' : 'Black &amp; white'}</p>
      <div class="big">₹${bal}</div><p class="muted">Insert coins or notes into the machine</p>
      <div class="bar"><div style="width:${pct}%"></div></div>
      <p class="muted">Paid ₹${j.paid} of ₹${j.amount}</p>
      ${j.paid === 0 ? '<button class="btn ghost" onclick="cancelJob()">Cancel</button>' : ''}</div>`;
  } else if (j.status === 'printing') {
    app.innerHTML = `<div class="card center"><div class="spin"></div><h2 style="margin-top:14px">Printing…</h2>
      <p class="muted">${j.pages * j.copies} pages. Please wait near the machine.</p></div>`;
  } else if (j.status === 'done') {
    sessionStorage.removeItem('printJob');
    const extra = j.paid - j.amount;
    app.innerHTML = `<div class="card center"><div class="icon" style="color:#15803d">✓</div><h2 style="margin-top:10px">Collect your prints</h2>
      <p class="muted">Your file has been deleted from the machine.</p>${extra > 0 ? `<p class="muted">Extra paid: ₹${extra}</p>` : ''}
      <button class="btn ghost" onclick="sessionStorage.removeItem('printJob');location.href='upload.php'">Print another file</button></div>`;
  } else if (j.status === 'error') {
    app.innerHTML = `<div class="card center"><div class="icon" style="color:#b91c1c">!</div><h2 style="margin-top:10px">${esc(j.message || 'Printer problem')}</h2>
      <p class="muted">Paid ₹${j.paid}. Please contact the owner.</p></div>`;
  } else {
    sessionStorage.removeItem('printJob');
    msg('✓', 'This print job is finished', 'Scan the QR code on the machine to print another file.');
  }
  return j.status;
}

async function watch() {
  try {
    const r = await (await fetch('api.php?action=status&j=' + encodeURIComponent(jobId), { cache: 'no-store' })).json();
    const s = showJob(r.job);
    if (s === 'done' || s === 'finished' || s === 'error') return;
  } catch (e) {}
  setTimeout(watch, 1500);
}

async function cancelJob() {
  const fd = new FormData(); fd.append('j', jobId);
  const r = await (await fetch('api.php?action=cancel', { method: 'POST', body: fd })).json();
  if (!r.ok) return alert(r.error);
  sessionStorage.removeItem('printJob');
  msg('✕', 'Cancelled', 'Scan the QR code on the machine to start again.');
}

start();
</script>
</body>
</html>
