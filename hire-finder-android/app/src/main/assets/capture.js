// Runs when the user taps Save in the built-in browser. Reads only the page on screen
// and returns what it finds; the app shows it in a confirm box before saving.
(function () {
  function txt(el) { return el ? (el.innerText || el.textContent || '').trim() : ''; }
  function clean(s) { return (s || '').replace(/\s+/g, ' ').trim(); }
  var url = location.href.split('#')[0];
  var path = location.pathname;
  var kind = /^\/in\//.test(path) ? 'profile' : (/\/posts\/|\/feed\/update\/|\/activity/.test(path) ? 'post' : 'page');
  var sel = clean(String(window.getSelection ? window.getSelection() : ''));
  var title = (document.title || '').replace(/^\(\d+\)\s*/, '');
  var out = { kind: kind, url: url.split('?')[0], name: '', headline: '', location: '', openToWork: false, text: '', phone: '', email: '' };

  var main = document.querySelector('main') || document.body;
  var h1 = Array.prototype.slice.call(document.querySelectorAll('h1')).filter(function (h) {
    var t = txt(h); return t && t.length < 80;
  })[0];

  if (kind === 'profile') {
    out.name = clean(txt(h1)) || clean(title.split(/\s[|\-–]\s/)[0]);
    // The top card: the block around the name.
    var card = h1;
    for (var i = 0; i < 5 && card && card.parentElement; i++) {
      card = card.parentElement;
      if (txt(card).split('\n').length >= 4) break;
    }
    var lines = txt(card).split('\n').map(clean).filter(Boolean);
    var after = lines.slice(Math.max(0, lines.indexOf(out.name)) + 1).filter(function (l) {
      return l !== out.name && !/^(he|she|they)\s*\//i.test(l) && !/^[^A-Za-z0-9]*\s*(1st|2nd|3rd\+?)\b/i.test(l) &&
        !/^(contact info|connect|message|follow|more|open to|·)$/i.test(l) && l.length > 2;
    });
    out.headline = after[0] || '';
    var loc = after.slice(1).filter(function (l) {
      return l.length < 90 && /,|area|india|pradesh|telangana|district|city|region/i.test(l) && !/connections|followers/i.test(l);
    })[0];
    out.location = loc || '';
    var topText = txt(card) + ' ' + Array.prototype.slice.call(document.querySelectorAll('img[alt]')).slice(0, 15).map(function (i) { return i.alt; }).join(' ');
    out.openToWork = /open to work|#?opentowork|open_to_work/i.test(topText);
    var about = Array.prototype.slice.call(document.querySelectorAll('section')).filter(function (s) { return /^about\b/i.test(txt(s)); })[0];
    out.text = about ? clean(txt(about).replace(/^about/i, '')).slice(0, 600) : '';
    if (!out.headline) {
      var md = document.querySelector('meta[name="description"]');
      if (md) out.headline = clean(md.content).split(' · ')[0].slice(0, 160);
    }
  } else {
    // A post: the author is the first profile link with a name, the text is the post body.
    var links = Array.prototype.slice.call(main.querySelectorAll('a[href*="/in/"]'));
    var author = links.filter(function (a) { var t = clean(txt(a)).split(' ')[0]; return t && t.length > 1; })[0];
    if (author) {
      out.name = clean(txt(author).split('\n')[0]).replace(/\s*(•|·).*$/, '');
      out.url = author.href.split('?')[0];
      var authorLines = txt(author.parentElement && author.parentElement.parentElement).split('\n').map(clean).filter(Boolean);
      out.headline = authorLines.filter(function (l) { return l !== out.name && l.length > 3 && !/^(•|·|follow|\d+[hdwmy])/i.test(l); })[0] || '';
      out.headline = out.headline.replace(/\s*[•·]\s*(1st|2nd|3rd\+?)\s*$/i, '');
    }
    var body = Array.prototype.slice.call(main.querySelectorAll('[class*="commentary"], [class*="update-components-text"], [data-test-id*="commentary"], .feed-shared-text'))
      .map(txt).sort(function (a, b) { return b.length - a.length; })[0];
    out.text = clean(body || txt(main)).slice(0, 1200);
    out.openToWork = /open\s*to\s*work|#opentowork|looking for (a )?(job|opportunit)|immediate joiner/i.test(out.text);
    if (!out.name) out.name = clean(title.split(/\s[|\-–]\s/)[0].replace(/ on LinkedIn.*$/i, '').replace(/['’]s Post$/i, ''));
  }

  if (sel) out.text = sel.slice(0, 1200);
  var hay = [out.text, sel, kind === 'profile' ? '' : txt(main).slice(0, 4000)].join(' ');
  var ph = /(?:\+?91[\s-]?)?[6-9]\d{4}[\s-]?\d{5}\b/.exec(hay);
  if (ph) out.phone = ph[0].replace(/\s+/g, ' ').trim();
  var em = /[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/.exec(hay);
  if (em) out.email = em[0];
  return JSON.stringify(out);
})();
