// Gives app.js the same `App` bridge it has on Android, using Chrome extension APIs.
(async () => {
  const KEY = 'hf';
  const got = await chrome.storage.local.get(KEY);
  let raw = got[KEY] || '{"people":[],"settings":{}}';
  const isTab = new URLSearchParams(location.search).has('tab');
  if (isTab) document.documentElement.classList.add('tab');

  const toastEl = document.createElement('div');
  toastEl.className = 'ext-toast';
  toastEl.hidden = true;
  document.body.appendChild(toastEl);
  let timer;
  const toast = (m) => {
    toastEl.textContent = m;
    toastEl.hidden = false;
    clearTimeout(timer);
    timer = setTimeout(() => (toastEl.hidden = true), 2600);
  };
  const download = (name, blob) => {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 5000);
    toast('Downloaded ' + name);
  };
  const b64Blob = (b64, type) => new Blob([Uint8Array.from(atob(b64), (c) => c.charCodeAt(0))], { type });
  const copy = (text, msg) => navigator.clipboard.writeText(text).then(() => toast(msg || 'Copied'), () => toast('Copy failed'));
  async function postSheet(url, people) {
    try {
      const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'text/plain;charset=utf-8' }, body: JSON.stringify({ people }) });
      return r.ok;
    } catch (e) {
      return false;
    }
  }

  window.App = {
    load: () => raw,
    store: (json) => { raw = json; chrome.storage.local.set({ [KEY]: json }); },
    takeShared: () => '',
    open: (url) => chrome.tabs.create({ url }),
    browse: (url) => chrome.tabs.create({ url }),
    shareText: (text) => copy(text, 'Copied. Paste it where you want to post.'),
    copy,
    toast,
    saveFile: (name, mime, content) => download(name, new Blob([content], { type: mime })),
    shareFile: (name, mime, content) => download(name, new Blob([content], { type: mime })),
    saveBase64: (name, mime, b64) => download(name, b64Blob(b64, mime)),
    shareBase64: (name, mime, b64) => download(name, b64Blob(b64, mime)),
    syncAll: async (url, json) => {
      const people = JSON.parse(json);
      toast((await postSheet(url, people)) ? `Sent ${people.length} to the team sheet` : 'Team sheet not reached. Check the link.');
    },
  };
  // Each save also goes to the team sheet when one is set.
  window.onPersonSaved = async (p) => {
    let s = {};
    try { s = JSON.parse(raw).settings || {}; } catch (e) { s = {}; }
    if (s.sheetUrl && !(await postSheet(s.sheetUrl, [p]))) toast('Saved here, but the team sheet was not reached');
  };

  await new Promise((resolve) => {
    const s = document.createElement('script');
    s.src = 'app.js';
    s.onload = resolve;
    document.body.appendChild(s);
  });

  const full = document.getElementById('full');
  if (full) full.onclick = () => chrome.tabs.create({ url: chrome.runtime.getURL('popup.html?tab=1') });

  // Opened on a LinkedIn tab: read the person on screen and show the save form.
  if (!isTab) {
    const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
    if (tab && /^https:\/\/([a-z]+\.)?linkedin\.com\//.test(tab.url || '')) {
      try {
        const [res] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, files: ['capture.js'] });
        const c = JSON.parse(res.result);
        if (c.kind !== 'page' && c.name) window.openCaptured(c);
      } catch (e) {
        toast('Could not read this page. Reload it and try again.');
      }
    }
  }
})();
