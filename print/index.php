<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Self Print — Kiosk</title>
<style>
  * { box-sizing: border-box; }
  html, body { margin: 0; height: 100%; }
  body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f3f4f6; color: #111827;
         display: flex; flex-direction: column; }
  header { background: #0f766e; color: #fff; padding: 14px 24px; display: flex; align-items: center; justify-content: space-between; }
  header h1 { margin: 0; font-size: 26px; font-weight: 600; }
  header .prices { font-size: 18px; }
  header .prices b { background: rgba(255,255,255,.18); padding: 4px 10px; border-radius: 6px; margin-left: 6px; }
  main { flex: 1; display: flex; align-items: center; justify-content: center; padding: 20px; }
  .card { background: #fff; border-radius: 16px; padding: 28px; border: 1px solid #e5e7eb; text-align: center; }
  .qrs { display: flex; gap: 28px; flex-wrap: wrap; justify-content: center; }
  .qr { width: 300px; }
  .qr .code { width: 220px; height: 220px; margin: 12px auto; }
  .qr .code svg { width: 100%; height: 100%; }
  .qr h2 { margin: 0; font-size: 22px; }
  .qr p { margin: 4px 0 0; color: #6b7280; font-size: 16px; }
  .num { display: inline-flex; width: 34px; height: 34px; border-radius: 50%; background: #0f766e; color: #fff;
         align-items: center; justify-content: center; font-weight: 700; margin-bottom: 6px; }
  .hint { text-align: center; color: #374151; font-size: 18px; margin-top: 18px; }
  .pay { width: min(640px, 100%); }
  .pay .file { font-size: 18px; color: #374151; word-break: break-all; }
  .pay .calc { font-size: 20px; color: #6b7280; margin: 8px 0 18px; }
  .big { font-size: 64px; font-weight: 800; color: #0f766e; margin: 6px 0; }
  .row { display: flex; justify-content: space-around; font-size: 22px; margin: 14px 0; }
  .row b { display: block; font-size: 30px; }
  .insert { font-size: 24px; font-weight: 600; margin-top: 10px; }
  .coins { margin-top: 18px; padding-top: 16px; border-top: 1px dashed #d1d5db; }
  .coins small { display: block; color: #b45309; margin-bottom: 8px; font-size: 14px; }
  .coins button { font-size: 18px; padding: 10px 16px; margin: 4px; border-radius: 10px; border: 1px solid #d1d5db; background: #fffbeb; cursor: pointer; }
  .status h2 { font-size: 40px; margin: 10px 0; }
  .status p { font-size: 20px; color: #4b5563; margin: 0; }
  .icon { font-size: 80px; line-height: 1; }
  .spin { width: 80px; height: 80px; border: 8px solid #ccfbf1; border-top-color: #0f766e; border-radius: 50%;
          margin: 0 auto; animation: s 1s linear infinite; }
  @keyframes s { to { transform: rotate(360deg); } }
  footer { text-align: center; color: #9ca3af; font-size: 13px; padding: 8px; }
  .test { background: #fef3c7; color: #92400e; padding: 2px 8px; border-radius: 6px; }
</style>
</head>
<body>
<header>
  <h1 id="title">Self Print</h1>
  <div class="prices">B&amp;W <b id="pbw">₹2/page</b> &nbsp; Colour <b id="pcol">₹10/page</b></div>
</header>
<main id="main"><div class="card">Starting…</div></main>
<footer id="foot"></footer>

<script src="lib/qrcode.js"></script>
<script>
const main = document.getElementById('main');
let last = '';
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const wifiEsc = s => String(s).replace(/([\\;,:"])/g, '\\$1');

function qrSvg(text) {
  const q = qrcode(0, 'M');
  q.addData(text);
  q.make();
  return q.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
}

function uploadUrl(session) {
  const base = location.href.replace(/[?#].*$/, '').replace(/index\.php$/, '').replace(/\/?$/, '/');
  return base + 'upload.php?s=' + session;
}

function render(st) {
  const key = JSON.stringify([st.session, st.job && [st.job.status, st.job.paid, st.job.expires_in]]);
  if (key === last) return;
  last = key;
  document.getElementById('title').textContent = st.name;
  document.getElementById('pbw').textContent = '₹' + st.price_bw + '/page';
  document.getElementById('pcol').textContent = '₹' + st.price_color + '/page';
  document.getElementById('foot').innerHTML = st.mode === 'simulate'
    ? '<span class="test">Test mode — printing and coins are simulated</span>' : '';

  const j = st.job;
  if (!j) {
    const wifi = 'WIFI:T:WPA;S:' + wifiEsc(st.wifi.ssid) + ';P:' + wifiEsc(st.wifi.pass) + ';;';
    main.innerHTML = `
      <div>
        <div class="qrs">
          <div class="card qr"><span class="num">1</span><h2>Join Wi-Fi</h2>
            <div class="code">${qrSvg(wifi)}</div>
            <p>${esc(st.wifi.ssid)} · password ${esc(st.wifi.pass)}</p></div>
          <div class="card qr"><span class="num">2</span><h2>Scan to upload</h2>
            <div class="code">${qrSvg(uploadUrl(st.session))}</div>
            <p>Code ${esc(st.session)}</p></div>
          <div class="card qr"><span class="num">3</span><h2>Pay here</h2>
            <div class="code" style="display:flex;align-items:center;justify-content:center;font-size:110px">₹</div>
            <p>Insert coins or notes. Prints start automatically.</p></div>
        </div>
        <div class="hint">PDF, JPG or PNG · choose copies and colour on your phone</div>
      </div>`;
    return;
  }

  if (j.status === 'waiting_payment') {
    const bal = Math.max(0, j.amount - j.paid);
    const timer = j.expires_in != null ? `<p style="color:#9ca3af;margin-top:10px">Cancels in ${Math.ceil(j.expires_in / 60)} min if not paid</p>` : '';
    const coins = st.mode === 'simulate'
      ? `<div class="coins"><small>Test: tap to insert money</small>${[1,2,5,10,20,50,100].map(v => `<button onclick="coin(${v})">₹${v}</button>`).join('')}</div>` : '';
    main.innerHTML = `
      <div class="card pay">
        <div class="file">${esc(j.name)}</div>
        <div class="calc">${j.pages} page${j.pages > 1 ? 's' : ''} × ${j.copies} cop${j.copies > 1 ? 'ies' : 'y'} · ${j.color ? 'Colour' : 'Black &amp; white'}</div>
        <div>Please pay</div>
        <div class="big">₹${bal}</div>
        <div class="row"><div>Total<b>₹${j.amount}</b></div><div>Paid<b style="color:#15803d">₹${j.paid}</b></div></div>
        <div class="insert">Insert coins or notes now</div>
        ${timer}${coins}
      </div>`;
    return;
  }

  if (j.status === 'printing') {
    main.innerHTML = `<div class="card status"><div class="spin"></div><h2>Printing…</h2>
      <p>${j.pages * j.copies} page${j.pages * j.copies > 1 ? 's' : ''} · please wait</p></div>`;
    return;
  }
  if (j.status === 'done') {
    const extra = j.paid - j.amount;
    main.innerHTML = `<div class="card status"><div class="icon" style="color:#15803d">✓</div><h2>Collect your prints</h2>
      <p>Thank you! Your file has been deleted.</p>${extra > 0 ? `<p style="margin-top:8px">Extra paid: ₹${extra} (no change)</p>` : ''}</div>`;
    return;
  }
  if (j.status === 'error') {
    main.innerHTML = `<div class="card status"><div class="icon" style="color:#b91c1c">!</div><h2>${esc(j.message || 'Printer problem')}</h2>
      <p>Paid ₹${j.paid}</p></div>`;
  }
}

async function poll() {
  try {
    const r = await fetch('api.php?action=state', { cache: 'no-store' });
    render(await r.json());
  } catch (e) {}
  setTimeout(poll, 1000);
}

async function coin(v) {
  const fd = new FormData(); fd.append('amount', v);
  await fetch('api.php?action=coin', { method: 'POST', body: fd });
  last = '';
}

poll();
</script>
</body>
</html>
