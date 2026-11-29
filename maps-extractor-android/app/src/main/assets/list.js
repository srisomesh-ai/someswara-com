// Injected into the Google Maps search page. Scrolls the results list and
// sends every card to the app through the `Android` bridge.
// Called as: __gmxList({max: 100})
(function () {
  if (window.__gmxList) return;

  var sleep = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };
  var PHONE_RE = /^\+?[\d\s\-().]{7,20}$/;
  function isPhone(s) { return PHONE_RE.test(s) && (s.match(/\d/g) || []).length >= 7; }

  function placeId(href) {
    var m = /!1s(0x[0-9a-f]+:0x[0-9a-f]+)/i.exec(href || '');
    if (m) return m[1];
    var c = /[?&]cid=(\d+)/.exec(href || '');
    return c ? 'cid:' + c[1] : (href || '').split('?')[0];
  }
  function coords(href) {
    var m = /!3d(-?[\d.]+)!4d(-?[\d.]+)/.exec(href || '') || /@(-?[\d.]+),(-?[\d.]+)/.exec(href || '');
    return m ? { lat: m[1], lng: m[2] } : { lat: '', lng: '' };
  }
  function currentQuery() {
    var box = document.querySelector('input#searchboxinput, input[name="q"]');
    if (box && box.value) return box.value.trim();
    var m = /\/maps\/search\/([^/@?]+)/.exec(location.pathname);
    return m ? decodeURIComponent(m[1].replace(/\+/g, ' ')) : '';
  }

  function parseCard(a, query) {
    var card = a.closest('.Nv2PK') || a.parentElement;
    var name = (a.getAttribute('aria-label') || '').trim();
    var href = a.href;
    var c = coords(href);
    var p = {
      id: placeId(href), name: name, phone: '', website: '', address: '', category: '',
      rating: '', reviews: '', plusCode: '', lat: c.lat, lng: c.lng,
      url: href.split('?')[0], query: query, detailed: false, scrapedAt: Date.now()
    };
    if (!card) return p;
    var site = card.querySelector('a[data-value="Website"], a[aria-label^="Visit"][href^="http"]');
    if (site) p.website = site.href;

    var lines = card.innerText.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
    var info = [];
    lines.forEach(function (line) {
      if (line === name) return;
      var r = /^(\d[.,]\d)\s*\(([\d,.\sKk]+)\)/.exec(line);
      if (r && !p.rating) { p.rating = r[1].replace(',', '.'); p.reviews = r[2].replace(/[,.\s]/g, ''); return; }
      if (/^\d[.,]\d$/.test(line) && !p.rating) { p.rating = line.replace(',', '.'); return; }
      if (line.indexOf('·') !== -1) info.push(line.split('·').map(function (s) { return s.trim(); }).filter(Boolean));
      else if (isPhone(line) && !p.phone) p.phone = line;
    });
    info.forEach(function (parts) {
      var ph = parts.filter(isPhone)[0];
      if (ph && !p.phone) p.phone = ph;
    });
    var first = info.filter(function (parts) { return !parts.some(isPhone); })[0];
    if (first) {
      p.category = first[0] || '';
      var rest = first.slice(1).filter(function (s) { return !/^[₹$€£¥]/.test(s); });
      if (rest.length) p.address = rest[rest.length - 1];
    }
    return p;
  }

  window.__gmxStop = false;
  window.__gmxList = async function (opts) {
    var max = Math.max(1, Number(opts && opts.max) || 100);
    var query = currentQuery();
    var seen = {};
    var sent = 0, idle = 0;
    var reason = 'end';
    if (!document.querySelector('div[role="feed"]')) {
      Android.onListDone(0, 'nolist', location.href);
      return;
    }
    while (true) {
      if (window.__gmxStop) { reason = 'stopped'; break; }
      var feed = document.querySelector('div[role="feed"]');
      if (!feed) { reason = 'lost'; break; }
      var anchors = Array.prototype.slice.call(feed.querySelectorAll('a.hfpxzc[href*="/maps/place/"]'));
      var batch = [];
      anchors.forEach(function (a) {
        if (sent + batch.length >= max) return;
        var id = placeId(a.href);
        if (seen[id]) return;
        seen[id] = 1;
        var p = parseCard(a, query);
        if (p.name) batch.push(p);
      });
      if (batch.length) {
        sent += batch.length;
        Android.onCards(JSON.stringify(batch));
        idle = 0;
      }
      if (sent >= max) { reason = 'max'; break; }
      var ended = /end of the list|end of list/i.test(feed.innerText.slice(-400)) || !!feed.querySelector('.HlvSq');
      if (ended && !batch.length) { reason = 'end'; break; }
      feed.scrollTop = feed.scrollHeight;
      await sleep(1300 + Math.random() * 600);
      if (!batch.length && ++idle >= 7) { reason = 'end'; break; }
    }
    Android.onListDone(sent, reason, location.href);
  };
})();
