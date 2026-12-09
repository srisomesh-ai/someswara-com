<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Printer simulator</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #1f2937; color: #f9fafb; }
  .wrap { max-width: 560px; margin: 0 auto; padding: 20px; }
  .box { background: #111827; border: 1px solid #374151; border-radius: 16px; padding: 20px; margin-bottom: 14px; }
  h1 { font-size: 20px; margin: 0 0 4px; } .muted { color: #9ca3af; font-size: 14px; }
  .state { font-size: 26px; font-weight: 700; margin: 10px 0; }
  .paper { background: #fff; color: #111; border-radius: 6px; padding: 14px; margin-top: 12px; font-size: 14px; }
  .bar { height: 10px; background: #374151; border-radius: 6px; overflow: hidden; margin-top: 12px; }
  .bar div { height: 100%; background: #10b981; width: 0; transition: width .4s; }
  .log { font-family: ui-monospace, monospace; font-size: 12px; color: #d1d5db; max-height: 260px; overflow-y: auto; white-space: pre-wrap; }
  label { font-size: 14px; color: #d1d5db; }
  .dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: #10b981; margin-right: 6px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="box">
    <h1>Printer simulator</h1>
    <div class="muted" id="who"></div>
    <div class="state" id="state"><span class="dot"></span>Waiting for jobs</div>
    <div id="job"></div>
    <p><label><input type="checkbox" id="fail"> Make the next job fail (test refund case)</label></p>
    <p class="muted">Keep this page open. It acts like the Raspberry Pi in the machine: it keeps the machine online and "prints" paid jobs.</p>
  </div>
  <div class="box"><div class="muted" style="margin-bottom:6px">Log</div><div class="log" id="log"></div></div>
</div>
<script>
const p = new URLSearchParams(location.search);
const M = p.get('m'), T = p.get('token');
const $ = id => document.getElementById(id);
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
$('who').textContent = 'Machine ' + M;
function log(t) { $('log').textContent = new Date().toLocaleTimeString() + '  ' + t + '\n' + $('log').textContent; }

async function call(action, data = {}) {
  const fd = new FormData();
  fd.append('m', M); fd.append('token', T);
  for (const k in data) fd.append(k, data[k]);
  const r = await fetch('agent.php?action=' + action, { method: 'POST', body: fd });
  return r.json();
}

async function printJob(j) {
  const prints = j.pages * j.copies;
  $('state').textContent = 'Printing…';
  $('job').innerHTML = `<div class="paper"><b>${esc(j.name)}</b><br>${j.pages} page(s) × ${j.copies} · ${j.color ? 'Colour' : 'B&amp;W'} · ₹${j.amount}</div><div class="bar"><div id="pb"></div></div>`;
  log('Job received: ' + j.name + ' (' + prints + ' prints)');
  const f = await fetch('agent.php?action=file&j=' + j.id + '&m=' + M + '&token=' + T);
  if (!f.ok) { log('File download failed'); await call('failed', { j: j.id, message: 'download failed' }); return; }
  const size = (await f.blob()).size;
  log('File downloaded (' + Math.round(size / 1024) + ' KB)');
  const ms = Math.min(1500 + prints * 700, 12000);
  const t0 = Date.now();
  await new Promise(res => {
    const iv = setInterval(() => {
      const pct = Math.min(100, (Date.now() - t0) / ms * 100);
      $('pb').style.width = pct + '%';
      if (pct >= 100) { clearInterval(iv); res(); }
    }, 200);
  });
  if ($('fail').checked) {
    $('fail').checked = false;
    await call('failed', { j: j.id, message: 'Paper jam (simulated)' });
    log('Reported FAILED (simulated paper jam)');
  } else {
    await call('done', { j: j.id });
    log('Printed and reported done');
  }
  $('state').innerHTML = '<span class="dot"></span>Waiting for jobs';
  $('job').innerHTML = '';
}

async function loop() {
  try {
    const r = await call('poll', { printer: 'Simulator ready' });
    if (!r.ok) { $('state').textContent = 'Not authorised — open this from the admin page'; return; }
    if (r.job) await printJob(r.job);
  } catch (e) { log('Connection problem, retrying…'); }
  setTimeout(loop, 3000);
}
loop();
</script>
</body>
</html>
