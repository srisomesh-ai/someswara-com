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
  header { background: #0f766e; color: #fff; padding: 12px 18px; }
  header b { font-size: 20px; display: block; }
  header small { opacity: .85; font-size: 13px; }
  .wrap { max-width: 460px; margin: 0 auto; padding: 16px; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 18px; margin-bottom: 14px; }
  h2 { font-size: 18px; margin: 0 0 12px; }
  .drop { display: block; border: 2px dashed #9ca3af; border-radius: 12px; padding: 30px 12px; text-align: center; cursor: pointer; color: #374151; }
  .drop b { display: block; font-size: 17px; margin-bottom: 4px; color: #0f766e; }
  .drop small { color: #6b7280; }
  .file { display: flex; align-items: center; gap: 10px; font-size: 15px; }
  .file .n { flex: 1; word-break: break-all; }
  .file .p { color: #6b7280; white-space: nowrap; }
  .copies { display: flex; align-items: center; justify-content: center; gap: 26px; margin: 6px 0 16px; }
  .copies button { width: 52px; height: 52px; border-radius: 50%; border: 1px solid #d1d5db; background: #fff; font-size: 26px; cursor: pointer; color: #111827; }
  .copies span { font-size: 34px; font-weight: 700; min-width: 50px; text-align: center; }
  .seg { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 14px; }
  .seg button { padding: 12px; border-radius: 10px; border: 1px solid #d1d5db; background: #fff; font-size: 15px; cursor: pointer; color: #111827; }
  .seg button.on { border: 2px solid #0f766e; background: #f0fdfa; color: #0f766e; font-weight: 600; }
  .seg small { display: block; color: #6b7280; font-weight: 400; }
  .line { display: flex; justify-content: space-between; padding: 8px 0; border-top: 1px solid #f3f4f6; font-size: 15px; color: #4b5563; }
  .line.total { font-size: 19px; color: #111827; font-weight: 700; }
  .btn { width: 100%; height: 52px; border: none; border-radius: 12px; background: #0f766e; color: #fff; font-size: 17px; font-weight: 600; cursor: pointer; margin-top: 12px; }
  .btn.ghost { background: #fff; color: #374151; border: 1px solid #d1d5db; }
  .btn.demo { background: #b45309; }
  .err { color: #b91c1c; font-size: 14px; margin-top: 10px; }
  .center { text-align: center; }
  .big { font-size: 44px; font-weight: 800; color: #0f766e; margin: 4px 0; }
  .bar { height: 10px; background: #e5e7eb; border-radius: 6px; overflow: hidden; margin: 14px 0 6px; }
  .bar div { height: 100%; background: #0f766e; width: 0; }
  .muted { color: #6b7280; font-size: 14px; }
  .note { background: #fffbeb; color: #92400e; border-radius: 8px; padding: 8px 10px; font-size: 13px; margin-top: 10px; }
  .icon { font-size: 56px; line-height: 1; }
  .spin { width: 56px; height: 56px; border: 6px solid #ccfbf1; border-top-color: #0f766e; border-radius: 50%; margin: 0 auto; animation: s 1s linear infinite; }
  @keyframes s { to { transform: rotate(360deg); } }
  .hidden { display: none; }
</style>
</head>
<body>
<header><b id="brand">Self Print</b><small id="where"></small></header>
<div class="wrap" id="app"><div class="card center">Loading…</div></div>

<script src="lib/pdf.min.js"></script>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
pdfjsLib.GlobalWorkerOptions.workerSrc = 'lib/pdf.worker.min.js';
const app = document.getElementById('app');
const mcode = (new URLSearchParams(location.search).get('m') || '').toUpperCase();
const storeKey = 'printJob_' + mcode;
let M = null, file = null, pages = 0, copies = 1, color = false, job = null, rz = null, timer = null;
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const plural = (n, a, b) => n + ' ' + (n === 1 ? a : b);

function msg(icon, title, text, retry) {
  app.innerHTML = `<div class="card center"><div class="icon">${icon}</div><h2 style="margin-top:10px">${title}</h2>
    <p class="muted">${text}</p>${retry ? '<button class="btn ghost" onclick="location.reload()">Try again</button>' : ''}</div>`;
}

async function start() {
  if (!mcode) return msg('⚠', 'Scan the QR code on the machine', 'This page opens from the QR sticker on a print machine.');
  try {
    M = await (await fetch('api.php?action=machine&m=' + encodeURIComponent(mcode), { cache: 'no-store' })).json();
  } catch (e) { return msg('!', 'No internet', 'Check your mobile data and try again.', true); }
  if (!M.ok) return msg('⚠', 'Machine not found', 'Scan the QR code on the machine again.');
  document.getElementById('brand').textContent = M.brand;
  document.getElementById('where').textContent = M.name + (M.location ? ' · ' + M.location : '');
  const saved = localStorage.getItem(storeKey);
  if (saved) { job = { id: saved }; return watch(); }
  if (!M.active) return msg('⚠', 'Machine not in service', 'This machine is not taking prints right now.');
  if (!M.online) return msg('⚠', 'Machine is offline', 'This machine is not connected right now. Please try again in a few minutes.', true);
  chooseFile();
}

function chooseFile(error) {
  const exts = M.types.map(t => '.' + t).join(',');
  app.innerHTML = `<div class="card"><h2>1. Choose your file</h2>
    <label class="drop"><b>Tap to choose a file</b><small>PDF, JPG or PNG · up to ${M.max_mb} MB</small>
    <input type="file" id="fi" accept="${exts}" class="hidden"></label>
    <p class="muted" style="margin:12px 0 0">B&amp;W ₹${M.price_bw}/page · Colour ₹${M.price_color}/page</p>
    ${error ? `<div class="err">${esc(error)}</div>` : ''}</div>`;
  document.getElementById('fi').onchange = e => pick(e.target.files[0]);
}

async function pick(f) {
  if (!f) return;
  const ext = f.name.split('.').pop().toLowerCase();
  if (!M.types.includes(ext)) return chooseFile('Only PDF, JPG and PNG files can be printed.');
  if (f.size > M.max_mb * 1048576) return chooseFile('File is larger than ' + M.max_mb + ' MB.');
  file = f;
  app.innerHTML = '<div class="card center"><div class="spin"></div><p class="muted">Reading your file…</p></div>';
  if (ext === 'pdf') {
    try {
      const pdf = await pdfjsLib.getDocument({ data: await f.arrayBuffer() }).promise;
      pages = pdf.numPages;
    } catch (e) {
      return chooseFile('This PDF could not be opened. It may be damaged or password-protected.');
    }
  } else pages = 1;
  if (pages > M.max_pages) return chooseFile('Files up to ' + M.max_pages + ' pages only.');
  options();
}

function options(error) {
  const per = color ? M.price_color : M.price_bw;
  const total = pages * copies * per;
  app.innerHTML = `
    <div class="card"><div class="file"><span>📄</span><span class="n">${esc(file.name)}</span>
      <span class="p">${plural(pages, 'page', 'pages')}</span></div>
      <button class="btn ghost" style="height:40px;margin-top:10px" onclick="chooseFile()">Change file</button></div>
    <div class="card"><h2>2. Copies and colour</h2>
      <div class="copies"><button aria-label="Fewer copies" onclick="setCopies(-1)">−</button><span>${copies}</span>
      <button aria-label="More copies" onclick="setCopies(1)">+</button></div>
      <div class="seg">
        <button class="${color ? '' : 'on'}" onclick="setColor(false)">Black &amp; white<small>₹${M.price_bw} / page</small></button>
        <button class="${color ? 'on' : ''}" onclick="setColor(true)">Colour<small>₹${M.price_color} / page</small></button>
      </div>
      <div class="line"><span>${plural(pages, 'page', 'pages')} × ${plural(copies, 'copy', 'copies')} × ₹${per}</span><span>${pages * copies} prints</span></div>
      <div class="line total"><span>Total</span><span>₹${total}</span></div>
      <button class="btn" onclick="upload()">${M.payment === 'counter' ? 'Submit to shop' : 'Pay ₹' + total + ' and print'}</button>
      ${M.payment === 'counter' ? `<p class="muted center" style="margin:8px 0 0">Pay ₹${total} at the shop counter</p>` : ''}
      ${error ? `<div class="err">${esc(error)}</div>` : ''}
    </div>`;
}

function setCopies(d) { copies = Math.min(M.max_copies, Math.max(1, copies + d)); options(); }
function setColor(c) { color = c; options(); }

function upload() {
  const fd = new FormData();
  fd.append('m', mcode); fd.append('copies', copies); fd.append('color', color ? '1' : '0');
  fd.append('pages', pages); fd.append('file', file);
  const xhr = new XMLHttpRequest();
  xhr.open('POST', 'api.php?action=upload');
  xhr.upload.onprogress = e => {
    if (!e.lengthComputable) return;
    const p = Math.round(e.loaded / e.total * 100);
    app.innerHTML = `<div class="card center"><h2>Uploading…</h2><div class="bar"><div style="width:${p}%"></div></div><p class="muted">${p}%</p></div>`;
  };
  xhr.onload = () => {
    let r; try { r = JSON.parse(xhr.responseText); } catch (e) { return options('Upload failed. Try again.'); }
    if (!r.ok) return options(r.error);
    job = r.job; rz = r.razorpay;
    localStorage.setItem(storeKey, job.id);
    if (job.status === 'paid') return watch();
    payScreen();
    if (rz) openRazorpay();
  };
  xhr.onerror = () => options('Upload failed. Check your internet and try again.');
  xhr.send(fd);
}

function payScreen(error) {
  app.innerHTML = `<div class="card center"><h2>3. Pay to print</h2>
    <p class="muted">${esc(job.name)}<br>${plural(job.pages, 'page', 'pages')} × ${plural(job.copies, 'copy', 'copies')} · ${job.color ? 'Colour' : 'Black &amp; white'}</p>
    <div class="big">₹${job.amount}</div>
    ${rz ? '<button class="btn" onclick="openRazorpay()">Pay with UPI / card</button>'
         : `<button class="btn demo" onclick="demoPay()">Demo pay ₹${job.amount}</button>
            <div class="note">Test mode: Razorpay keys are not set yet, so this button marks the job as paid.</div>`}
    <button class="btn ghost" onclick="cancelJob()">Cancel</button>
    ${error ? `<div class="err">${esc(error)}</div>` : ''}</div>`;
}

function openRazorpay() {
  const r = new Razorpay({
    key: rz.key, order_id: rz.order_id, amount: rz.amount, currency: 'INR',
    name: rz.name, description: rz.description, theme: { color: '#0f766e' },
    handler: async resp => {
      app.innerHTML = '<div class="card center"><div class="spin"></div><p class="muted">Confirming payment…</p></div>';
      const fd = new FormData();
      fd.append('j', job.id);
      for (const k of ['razorpay_order_id', 'razorpay_payment_id', 'razorpay_signature']) fd.append(k, resp[k]);
      const v = await (await fetch('api.php?action=verify', { method: 'POST', body: fd })).json();
      if (!v.ok) return payScreen(v.error);
      watch();
    },
    modal: { ondismiss: () => payScreen() },
  });
  r.on('payment.failed', () => payScreen('Payment failed. You can try again.'));
  r.open();
}

async function demoPay() {
  const fd = new FormData(); fd.append('j', job.id);
  const r = await (await fetch('api.php?action=demo_pay', { method: 'POST', body: fd })).json();
  if (!r.ok) return payScreen(r.error);
  watch();
}

async function cancelJob() {
  const fd = new FormData(); fd.append('j', job.id);
  await fetch('api.php?action=cancel', { method: 'POST', body: fd });
  localStorage.removeItem(storeKey);
  job = null;
  chooseFile();
}

function showStatus(r) {
  const j = r.job;
  const done = () => localStorage.removeItem(storeKey);
  if (j.status === 'created') { job = j; rz = r.razorpay; payScreen(); return false; }
  if (j.status === 'paid') {
    const counter = M.payment === 'counter';
    app.innerHTML = `<div class="card center"><div class="spin"></div><h2 style="margin-top:14px">${counter ? 'Sent to the shop' : 'Payment received'}</h2>
      <p class="muted">${r.ahead > 0 ? plural(r.ahead, 'job', 'jobs') + ' ahead of you. ' : ''}${counter ? 'Waiting to print…' : 'Sending to the machine…'}</p>
      ${counter ? `<p class="muted">${plural(j.pages, 'page', 'pages')} × ${plural(j.copies, 'copy', 'copies')} · ${j.color ? 'Colour' : 'B&amp;W'} · pay ₹${j.amount} at the counter</p>` : ''}
      ${r.online ? '' : '<div class="note">The machine is reconnecting. Your print will start as soon as it is back.</div>'}</div>`;
    return true;
  }
  if (j.status === 'printing') {
    app.innerHTML = `<div class="card center"><div class="spin"></div><h2 style="margin-top:14px">Printing…</h2>
      <p class="muted">${plural(j.pages * j.copies, 'print', 'prints')}. Please wait near the machine.</p></div>`;
    return true;
  }
  done();
  if (j.status === 'done') {
    app.innerHTML = `<div class="card center"><div class="icon" style="color:#15803d">✓</div><h2 style="margin-top:10px">Collect your prints</h2>
      <p class="muted">${M.payment === 'counter' ? 'Please pay ₹' + j.amount + ' at the counter. ' : ''}Thank you! Your file has been deleted.</p>
      <button class="btn ghost" onclick="location.reload()">Print another file</button></div>`;
  } else if (j.status === 'failed') {
    msg('!', 'Printer problem', `Your ₹${j.amount} payment is safe. Please contact the machine owner for a refund or reprint.`);
  } else {
    msg('✓', 'This print job has ended', 'Scan the QR code on the machine to print another file.');
  }
  return false;
}

async function watch() {
  clearTimeout(timer);
  try {
    const r = await (await fetch('api.php?action=status&j=' + encodeURIComponent(job.id), { cache: 'no-store' })).json();
    if (!r.ok) { localStorage.removeItem(storeKey); return location.reload(); }
    if (!showStatus(r)) return;
  } catch (e) {}
  timer = setTimeout(watch, 2000);
}

start();
</script>
</body>
</html>
