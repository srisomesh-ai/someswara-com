// HamaraService admin: list sign-ups, change status and notes, match providers, download CSV.
(function () {
  const $ = (s) => document.querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let data = { customers: [], providers: [] };
  let tab = 'customers';

  async function api(action, body) {
    const opt = body ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HS': '1' }, body: JSON.stringify(body) } : {};
    const r = await fetch('api.php?action=' + action, opt);
    const j = await r.json().catch(() => ({ error: 'The server did not answer properly.' }));
    if (!r.ok || j.error) { const e = new Error(j.error || 'Error'); e.code = r.status; throw e; }
    return j;
  }

  // ---------- login ----------
  let setupMode = false;
  async function start() {
    const s = await api('state').catch(() => ({ setup: true, logged_in: false }));
    if (s.logged_in) return open();
    setupMode = !s.setup;
    $('#login').hidden = false;
    $('#loginTitle').textContent = setupMode ? 'Choose an admin password' : 'Log in';
    $('#loginHint').textContent = setupMode ? 'First time here: pick a password of at least 8 characters. Only people with it can see sign-ups.' : '';
    $('#loginBtn').textContent = setupMode ? 'Save password' : 'Log in';
    $('#pw').focus();
  }
  async function doLogin() {
    $('#loginErr').hidden = true;
    try { await api(setupMode ? 'setup' : 'login', { password: $('#pw').value }); $('#pw').value = ''; open(); }
    catch (e) { $('#loginErr').textContent = e.message; $('#loginErr').hidden = false; }
  }
  $('#loginBtn').onclick = doLogin;
  $('#pw').onkeydown = (e) => { if (e.key === 'Enter') doLogin(); };
  $('#logout').onclick = async () => { await api('logout', {}).catch(() => {}); location.reload(); };

  async function open() {
    $('#login').hidden = true; $('#app').hidden = false; $('#logout').hidden = false;
    HS.services.forEach(([s]) => $('#fService').insertAdjacentHTML('beforeend', `<option>${esc(s)}</option>`));
    HS.areas.forEach((a) => $('#fArea').insertAdjacentHTML('beforeend', `<option>${esc(a)}</option>`));
    await load();
  }
  async function load() {
    try { data = await api('list'); }
    catch (e) { if (e.code === 401) return location.reload(); alert(e.message); }
    $('#mail').value = data.notify_email || '';
    $('#nC').textContent = '(' + data.customers.length + ')';
    $('#nP').textContent = '(' + data.providers.length + ')';
    fillStatus(); render();
  }
  function fillStatus() {
    const sel = $('#fStatus'), keep = sel.value;
    sel.innerHTML = '<option value="">All statuses</option>' + statuses().map((s) => `<option>${esc(s)}</option>`).join('');
    sel.value = statuses().includes(keep) ? keep : '';
  }
  const statuses = () => (tab === 'customers' ? HS.customerStatus : HS.providerStatus);

  // ---------- list ----------
  function rows() {
    const q = $('#q').value.trim().toLowerCase(), sv = $('#fService').value, ar = $('#fArea').value, st = $('#fStatus').value;
    return data[tab].filter((r) => {
      if (st && r.status !== st) return false;
      if (sv && !(tab === 'customers' ? r.service === sv : (r.services || []).includes(sv))) return false;
      if (ar && !(tab === 'customers' ? r.area === ar : (r.areas || []).includes(ar))) return false;
      if (q && !JSON.stringify(r).toLowerCase().includes(q)) return false;
      return true;
    });
  }
  const wa = (n, text) => `https://wa.me/91${n}` + (text ? '?text=' + encodeURIComponent(text) : '');

  function matches(c) {
    return data.providers.filter((p) => (p.services || []).includes(c.service) && (p.areas || []).includes(c.area) && ['Verified', 'Active'].includes(p.status));
  }

  function render() {
    const list = rows();
    $('#count').textContent = `${list.length} shown`;
    if (!list.length) { $('#list').innerHTML = `<div class="empty">No sign-ups yet. Share <b>${tab === 'customers' ? 'book.html' : 'join.html'}</b> to get started.</div>`; return; }
    $('#list').innerHTML = list.map((r) => {
      const opts = statuses().map((s) => `<option${s === r.status ? ' selected' : ''}>${esc(s)}</option>`).join('');
      let what, extra = '';
      if (tab === 'customers') {
        what = `<b>${esc(r.service)}</b> · ${esc(r.area)}${r.when ? ' · ' + esc(r.when) : ''}${r.slot ? ' · ' + esc(r.slot) : ''}` +
          (r.address ? `<div class="meta">${esc(r.address)}</div>` : '') + (r.details ? `<div>${esc(r.details)}</div>` : '');
        const m = matches(r);
        extra = `<div class="match">${m.length ? 'Matching providers: ' + m.slice(0, 5).map((p) => `<a href="tel:+91${esc(p.mobile)}">${esc(p.name)} (${esc(p.mobile)})</a>`).join(', ') : 'No verified provider for this service and area yet.'}` +
          (r.provider ? ` · Assigned: <b>${esc(r.provider)}</b>` : '') + '</div>';
      } else {
        what = (r.services || []).map((s) => `<span class="tag">${esc(s)}</span>`).join('') +
          `<div class="meta">Areas: ${esc((r.areas || []).join(', '))}</div>` +
          `<div class="meta">${[r.experience, r.availability, r.work_type, r.business, r.team_size && 'team of ' + r.team_size, r.gender,
            r.vehicle && 'bike: ' + r.vehicle, r.tools && 'tools: ' + r.tools, (r.languages || []).join('/'), r.charges && 'charges: ' + r.charges,
            r.registration && 'reg. no: ' + r.registration].filter(Boolean).map(esc).join(' · ')}</div>` +
          (r.about ? `<div>${esc(r.about)}</div>` : '');
      }
      const hello = tab === 'customers'
        ? `Hi ${r.name}, this is ${HS.brand}. We got your request for ${r.service} (ID ${r.id}).`
        : `Hi ${r.name}, this is ${HS.brand}. Thanks for signing up as a service provider (ID ${r.id}). When can we call you to verify your details?`;
      return `<div class="item" data-id="${esc(r.id)}">
        <div class="h"><div><div class="nm">${esc(r.name)}</div>
          <div class="meta">${esc(r.id)} · ${esc(r.at)}${r.source ? ' · from ' + esc(r.source) : ''}${r.ref ? ' · ref ' + esc(r.ref) : ''}${r.offers === 'Yes' ? ' · ✓ offers OK' : ''}</div></div>
          <select class="st">${opts}</select></div>
        <div class="what">${what}</div>${extra}
        <div class="acts">
          <a class="sbtn" href="tel:+91${esc(r.mobile)}">📞 ${esc(r.mobile)}</a>
          <a class="sbtn wa" target="_blank" rel="noopener" href="${esc(wa(r.whatsapp || r.mobile, hello))}">WhatsApp</a>
          ${tab === 'customers' ? '<button class="sbtn assign">Assign provider</button>' : ''}
          <button class="sbtn red del">Delete</button>
        </div>
        <textarea class="notes" placeholder="Notes (saved when you leave the box)">${esc(r.notes)}</textarea>
      </div>`;
    }).join('');
  }

  function find(id) { return data[tab].find((r) => r.id === id); }
  async function save(id, patch) {
    try { await api('update', Object.assign({ type: tab === 'customers' ? 'customer' : 'provider', id }, patch)); Object.assign(find(id), patch); }
    catch (e) { alert(e.message); }
  }

  $('#list').addEventListener('change', (e) => {
    const it = e.target.closest('.item'); if (!it) return;
    if (e.target.classList.contains('st')) save(it.dataset.id, { status: e.target.value });
  });
  $('#list').addEventListener('focusout', (e) => {
    const it = e.target.closest('.item');
    if (it && e.target.classList.contains('notes') && e.target.value !== (find(it.dataset.id).notes || '')) save(it.dataset.id, { notes: e.target.value });
  });
  $('#list').addEventListener('click', async (e) => {
    const it = e.target.closest('.item'); if (!it) return;
    const r = find(it.dataset.id);
    if (e.target.classList.contains('del')) {
      if (!confirm(`Delete ${r.name}'s sign-up? This cannot be undone.`)) return;
      try { await api('remove', { type: tab === 'customers' ? 'customer' : 'provider', id: r.id }); data[tab] = data[tab].filter((x) => x !== r); render(); }
      catch (ex) { alert(ex.message); }
    }
    if (e.target.classList.contains('assign')) {
      const m = matches(r);
      const hint = m.length ? 'Matching: ' + m.map((p) => `${p.name} ${p.mobile}`).join(', ') + '\n\n' : '';
      const who = prompt(hint + 'Provider name (and number) for this job:', r.provider || (m[0] ? `${m[0].name} ${m[0].mobile}` : ''));
      if (who == null) return;
      await save(r.id, { provider: who.trim(), status: r.status === 'New' || r.status === 'Contacted' ? 'Booked' : r.status });
      render();
    }
  });

  document.querySelectorAll('.tabs button').forEach((b) => b.onclick = () => {
    document.querySelectorAll('.tabs button').forEach((x) => x.classList.toggle('on', x === b));
    tab = b.dataset.tab; fillStatus(); render();
  });
  ['#q', '#fService', '#fArea', '#fStatus'].forEach((s) => $(s).addEventListener('input', render));
  $('#reload').onclick = load;

  // ---------- CSV (opens in Excel) ----------
  $('#csv').onclick = () => {
    const list = rows();
    const cols = tab === 'customers'
      ? ['id', 'at', 'status', 'name', 'mobile', 'whatsapp', 'service', 'area', 'when', 'slot', 'address', 'details', 'provider', 'notes', 'offers', 'source', 'ref']
      : ['id', 'at', 'status', 'name', 'mobile', 'whatsapp', 'gender', 'services', 'areas', 'experience', 'availability', 'work_type', 'business', 'team_size',
        'vehicle', 'tools', 'registration', 'charges', 'languages', 'about', 'heard', 'notes', 'offers', 'source', 'ref'];
    const cell = (v) => { v = Array.isArray(v) ? v.join(', ') : String(v == null ? '' : v); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
    const csv = '﻿' + [cols.join(',')].concat(list.map((r) => cols.map((c) => cell(r[c])).join(','))).join('\r\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    a.download = `hamaraservice-${tab}-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
  };

  $('#saveSet').onclick = async () => {
    try { await api('settings', { notify_email: $('#mail').value.trim(), password: $('#newpw').value }); $('#newpw').value = ''; alert('Saved.'); }
    catch (e) { alert(e.message); }
  };

  start();
})();
