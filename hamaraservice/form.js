// HamaraService: shared code for book.html (customers) and join.html (providers).
(function () {
  const form = document.querySelector('form[data-type]');
  const type = form.dataset.type;
  const $ = (s, el) => (el || document).querySelector(s);
  const $$ = (s, el) => [...(el || document).querySelectorAll(s)];
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // Fill the lists from lists.js
  $$('[data-fill]').forEach((box) => {
    const list = box.dataset.fill === 'services' ? HS.services : HS.areas.map((a) => [a, '']);
    if (box.tagName === 'SELECT') {
      box.insertAdjacentHTML('beforeend', list.map(([en, te]) => `<option value="${esc(en)}">${esc(en)}${te ? ' · ' + esc(te) : ''}</option>`).join(''));
    } else {
      const name = box.dataset.name;
      box.innerHTML = list.map(([en, te]) =>
        `<label class="chip"><input type="checkbox" name="${name}" value="${esc(en)}"><span>${esc(en)}${te ? `<small>${esc(te)}</small>` : ''}</span></label>`).join('');
    }
  });

  // Referral and source come from the link, e.g. join.html?ref=P261214-AB12&src=poster
  const qs = new URLSearchParams(location.search);
  if (form.ref && qs.get('ref')) form.ref.value = qs.get('ref').slice(0, 40);
  if (form.source) form.source.value = (qs.get('src') || qs.get('utm_source') || '').slice(0, 40);
  if (form.service && qs.get('service')) form.service.value = qs.get('service');

  // Show or hide parts of the form that depend on an answer
  function sync() {
    const sameWa = form.same_wa ? form.same_wa.checked : true;
    if (form.whatsapp) form.whatsapp.closest('.dep').hidden = sameWa;
    const area = form.area && form.area.tagName === 'SELECT' ? form.area.value : '';
    if ($('#areaOtherBox')) $('#areaOtherBox').hidden = area !== 'Other';
    if (type === 'provider') {
      const chosen = $$('input[name=services]:checked').map((i) => i.value);
      $('#medBox').hidden = !chosen.some((s) => HS.medical.includes(s));
      const wt = (form.querySelector('input[name=work_type]:checked') || {}).value || '';
      $('#teamBox').hidden = wt === '' || wt === 'Individual';
    }
  }
  form.addEventListener('change', sync);
  sync();

  function data() {
    const d = { type };
    for (const el of form.elements) {
      if (!el.name || el.type === 'submit') continue;
      if (el.type === 'checkbox' && $$(`input[name="${el.name}"]`, form).length > 1) {
        if (el.checked) (d[el.name] = d[el.name] || []).push(el.value);
      } else if (el.type === 'checkbox') d[el.name] = el.checked;
      else if (el.type === 'radio') { if (el.checked) d[el.name] = el.value; }
      else d[el.name] = el.value.trim();
    }
    if (d.same_wa !== false) d.whatsapp = d.mobile;
    if (d.area === 'Other' && d.area_other) d.area = d.area_other;
    return d;
  }

  function check(d) {
    if (!d.name || d.name.length < 2) return ['name', 'Please write your name. · మీ పేరు రాయండి.'];
    if (!/^[6-9]\d{9}$/.test(String(d.mobile).replace(/\D/g, '').slice(-10))) return ['mobile', 'Please give a 10-digit mobile number. · 10 అంకెల మొబైల్ నంబర్ ఇవ్వండి.'];
    if (type === 'customer') {
      if (!d.service) return ['service', 'Please choose the service you need. · మీకు కావాల్సిన సేవ ఎంచుకోండి.'];
      if (!d.area) return ['area', 'Please choose your area. · మీ ఏరియా ఎంచుకోండి.'];
    } else {
      if (!(d.services || []).length) return ['services', 'Choose at least one work you do. · కనీసం ఒక పని ఎంచుకోండి.'];
      if (!(d.areas || []).length) return ['areas', 'Choose at least one area. · కనీసం ఒక ఏరియా ఎంచుకోండి.'];
      if (!d.experience) return ['experience', 'Please choose your experience. · మీ అనుభవం ఎంచుకోండి.'];
    }
    if (!d.consent) return ['consent', 'Please tick the box so we can contact you. · మేము మిమ్మల్ని సంప్రదించడానికి బాక్స్ టిక్ చేయండి.'];
    return null;
  }

  const err = $('#err');
  form.addEventListener('input', () => { err.hidden = true; });
  function showErr(msg, field) {
    err.textContent = msg; err.hidden = false;
    const el = field && (form.elements[field] instanceof RadioNodeList ? form.elements[field][0] : form.elements[field]);
    (el && el.closest('.card') || err).scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    err.hidden = true;
    const d = data();
    const bad = check(d);
    if (bad) return showErr(bad[1], bad[0]);
    const btn = $('button[type=submit]', form);
    btn.disabled = true; btn.textContent = 'Sending…';
    try {
      const r = await fetch('api.php?action=submit', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HS': '1' }, body: JSON.stringify(d) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok || !j.ok) throw new Error(j.error || 'Could not send. Please check your internet and try again.');
      done(j.id, d);
    } catch (ex) {
      showErr(ex.message + ' You can also send it on WhatsApp below.');
      $('#waFallback').hidden = false;
      $('#waFallback').href = waLink(summary('', d));
    } finally {
      btn.disabled = false; btn.textContent = btn.dataset.label;
    }
  });

  function summary(id, d) {
    if (type === 'customer') {
      return `Hi ${HS.brand}, I need ${d.service} in ${d.area}${d.when ? ' (' + d.when + ')' : ''}. My name is ${d.name}.` + (id ? ` Request ID: ${id}` : '') + (d.details ? `\n${d.details}` : '');
    }
    return `Hi ${HS.brand}, I want to join as a service provider. I'm ${d.name}, I do ${(d.services || []).join(', ')} in ${(d.areas || []).slice(0, 4).join(', ')}.` + (id ? ` Sign-up ID: ${id}` : '');
  }
  function waLink(text) { return `https://wa.me/${HS.whatsapp}?text=${encodeURIComponent(text)}`; }

  function done(id, d) {
    form.hidden = true;
    const box = $('#done');
    box.hidden = false;
    $('#doneId').textContent = id;
    $('#doneWa').href = waLink(summary(id, d));
    const page = type === 'customer' ? 'book.html' : 'join.html';
    const link = new URL(page + '?ref=' + encodeURIComponent(id), location.href).href;
    const shareText = type === 'customer'
      ? `I booked home services on ${HS.brand}. Book yours here: ${link}`
      : `${HS.brand} is looking for skilled workers in ${HS.city} – nurses, beauticians, electricians, painters and more. Join here: ${link}`;
    $('#doneShare').href = 'https://wa.me/?text=' + encodeURIComponent(shareText);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
})();
