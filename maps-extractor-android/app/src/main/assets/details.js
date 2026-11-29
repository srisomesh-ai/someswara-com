// Injected into a Google Maps place page. Waits for the place panel and
// sends its details to the app. Called as: __gmxDetails("<token>")
(function () {
  if (window.__gmxDetails) return;
  var sleep = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };

  function label(el) {
    return ((el && (el.getAttribute('aria-label') || el.innerText)) || '').replace(/^[^:]*:\s*/, '').trim();
  }

  function read(root) {
    var q = function (s) { return root.querySelector(s); };
    var d = {};
    var tel = q('[data-item-id^="phone:tel:"]');
    if (tel) d.phone = label(tel) || tel.getAttribute('data-item-id').slice(10);
    var site = q('a[data-item-id="authority"]');
    if (site) d.website = site.href;
    var addr = q('[data-item-id="address"]');
    if (addr) d.address = label(addr);
    var plus = q('[data-item-id="oloc"]');
    if (plus) d.plusCode = label(plus);
    var cat = q('button[jsaction*="category"]');
    if (cat && cat.innerText.trim()) d.category = cat.innerText.trim();
    var stars = q('[role="img"][aria-label*="star" i]');
    var r = stars && /(\d[.,]\d)/.exec(stars.getAttribute('aria-label'));
    if (r) d.rating = r[1].replace(',', '.');
    var rev = Array.prototype.slice.call(root.querySelectorAll('[aria-label]'))
      .map(function (e) { return /^([\d,.\s]+)\s+reviews?$/i.exec(e.getAttribute('aria-label').trim()); })
      .filter(Boolean)[0];
    if (rev) d.reviews = rev[1].replace(/[,.\s]/g, '');
    var h1 = q('h1');
    if (h1 && h1.innerText.trim()) d.name = h1.innerText.trim();
    return d;
  }

  window.__gmxDetails = async function (token) {
    var start = Date.now();
    while (Date.now() - start < 12000) {
      var panel = document.querySelector('div[role="main"][aria-label]');
      if (panel && panel.querySelector('[data-item-id]')) {
        await sleep(600); // phone and website rows render a moment later
        Android.onDetails(token, JSON.stringify(read(panel)));
        return;
      }
      await sleep(250);
    }
    Android.onDetails(token, '');
  };
})();
