'use strict';
// Bharat GPS Tracker: live call server.
// Keeps one open connection per call so the agent can hear, think and speak without the
// stop-and-wait of the web-hosting version: the caller's audio streams to Sarvam speech-to-text
// while they talk, the answer streams back from the chat model, and each sentence is spoken as
// soon as it is written. The caller can interrupt at any time.
//
// It holds no settings of its own. For each call the dashboard gives the browser a one-time
// token; this server exchanges it with the dashboard (IVR_API) for the Sarvam key, voice,
// language, greeting and the agent's instructions, and sends the transcript back the same way.

const http = require('http');
const fs = require('fs');
const path = require('path');
const { WebSocketServer, WebSocket } = require('ws');

// Goes up by one whenever this file changes. The dashboard compares it with LIVE_VERSION in lib.php and tells the
// owner when the copy running on the VPS is older than the website, so a forgotten installer run is noticed.
const VERSION = 55;
const PORT = +(process.env.PORT || 8790);
const IVR_API = process.env.IVR_API || 'https://someswara.com/ivr/api.php';
const S_HTTP = process.env.SARVAM_HTTP || 'https://api.sarvam.ai';
const S_WS = process.env.SARVAM_WS || 'wss://api.sarvam.ai';
const ORIGINS = (process.env.ALLOW_ORIGINS || 'https://someswara.com,https://www.someswara.com').split(',');
const MAX_CALLS = 5;
const MAX_CALL_MS = 20 * 60 * 1000;
const MAX_UTTERANCE_BYTES = 16000 * 2 * 30;   // 30 seconds of 16 kHz 16-bit audio

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const log = (...a) => console.log(new Date().toISOString(), ...a);

// ---------- dashboard ----------
async function ivr(action, fields, ms) {
  const r = await fetch(IVR_API + '?action=' + action + '&sv=' + VERSION, { method: 'POST', body: new URLSearchParams(fields), signal: AbortSignal.timeout(ms || 8000) });
  const d = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(d.error || 'Dashboard answered ' + r.status);
  return d;
}

// ---------- Sarvam ----------
// Text shown in the transcript is not always safe to read aloud; this makes a clean copy for the voice.
function speechText(t) {
  t = t.replace(/[\u{1F000}-\u{1FAFF}\u{2600}-\u{27BF}\u{FE0F}\u{200D}]/gu, '');
  for (const [a, b] of [['₹', 'rupees '], ['Rs.', 'rupees '], ['Rs ', 'rupees '], ['%', ' percent'], ['&', ' and '], ['@', ' at ']]) t = t.split(a).join(b);
  t = t.replace(/["“”‘’()\[\]{}<>|~^=]/g, ' ').replace(/…|\.\.\.|\.\./g, '.');
  t = t.replace(/\s+[-–—]+\s+/g, ', ').replace(/[–—]/g, ', ').replace(/[\/\\]/g, ' ').replace(/[;:]/g, ',');
  t = t.replace(/\s+([,.?!])/g, '$1').replace(/([,.?!])[,.?!]+/g, '$1');
  t = t.replace(/\s+/g, ' ').replace(/^[ ,]+|[ ,]+$/g, '');
  if (t && !/[.?!]$/.test(t)) t += '.';
  return t;
}

const badVoices = new Set();   // fast voices Sarvam refused, by voice and language
async function tts(cfg, text, signal, lang) {
  let voice = (cfg.voices && cfg.voices[lang]) || cfg.voice;      // each language has its own voice
  const code = (cfg.codes && cfg.codes[lang]) || cfg.lang_code;
  if (cfg.voice_safe && badVoices.has(voice + '|' + code)) voice = cfg.voice_safe;
  const body = {
    text: speechText(text).slice(0, 2400), language_code: code,
    model: voice.includes('_') ? 'bulbul:v4-flash' : 'bulbul:v3',
    speaker: voice, speech_sample_rate: cfg.pcm_rate || 24000, pace: 1.3,
  };
  if (!cfg.pcm_rate) body.output_audio_codec = 'mp3';   // browser gets MP3; a phone line gets the default WAV
  const post = () => fetch(S_HTTP + '/text-to-speech', {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'api-subscription-key': cfg.key },
    body: JSON.stringify(body), signal: AbortSignal.any([signal, AbortSignal.timeout(15000)]),
  });
  let r = await post();
  if (r.status === 400 || r.status === 422) {   // compressed audio refused: fall back to WAV
    delete body.output_audio_codec;
    const r2 = await post();
    if (r2.ok) r = r2;
  }
  // A fast voice that Sarvam refuses (a wrong name, or not for this language) is not tried again on this server:
  // the call carries on in the safe voice instead of going silent.
  if (!r.ok && (r.status === 400 || r.status === 422) && cfg.voice_safe && voice !== cfg.voice_safe) {
    log('voice', voice, 'refused for', code, '(' + r.status + '), using', cfg.voice_safe);
    badVoices.add(voice + '|' + code);
    body.speaker = cfg.voice_safe; body.model = 'bulbul:v3';
    if (!cfg.pcm_rate) body.output_audio_codec = 'mp3';
    r = await post();
    if (r.status === 400 || r.status === 422) { delete body.output_audio_codec; const r3 = await post(); if (r3.ok) r = r3; }
  }
  if (!r.ok) throw new Error('Speaking failed (' + r.status + ')');
  const audio = ((await r.json()).audios || [])[0];
  if (!audio) throw new Error('Speaking failed: no audio came back');
  return audio;
}

function wav(pcm, rate) {
  const h = Buffer.alloc(44);
  h.write('RIFF', 0); h.writeUInt32LE(36 + pcm.length, 4); h.write('WAVEfmt ', 8);
  h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(rate, 24); h.writeUInt32LE(rate * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34);
  h.write('data', 36); h.writeUInt32LE(pcm.length, 40);
  return Buffer.concat([h, pcm]);
}

// Whole-utterance speech-to-text, used when the streaming connection is not available.
async function sttRest(cfg, pcm, rate) {
  const fd = new FormData();
  fd.append('model', 'saaras:v3'); fd.append('mode', 'codemix');
  fd.append('file', new Blob([wav(pcm, rate)], { type: 'audio/wav' }), 'caller.wav');
  const r = await fetch(S_HTTP + '/speech-to-text', { method: 'POST', headers: { 'api-subscription-key': cfg.key }, body: fd, signal: AbortSignal.timeout(15000) });
  if (!r.ok) throw new Error('Listening failed (' + r.status + ')');
  const d = await r.json();
  return { text: String(d.transcript || '').trim(), lang: String(d.language_code || '') };
}

// Which of her languages did the caller just speak? Telugu and Hindi are recognised by their script.
// English needs a few words, so a stray "hello" or "okay" does not flip a Telugu or Hindi call.
function detectLang(text, sttCode, current) {
  const te = (text.match(/[\u0C00-\u0C7F]/g) || []).length, hi = (text.match(/[\u0900-\u097F]/g) || []).length;
  if (te || hi) return te >= hi ? 'te' : 'hi';
  const heard = { 'te-IN': 'te', 'hi-IN': 'hi', 'en-IN': 'en' }[sttCode];
  const words = (text.match(/[A-Za-z]{2,}/g) || []).length;
  if (heard === 'en' || !heard) return words >= 4 ? 'en' : current;
  return heard;
}

// A call that follows the caller into any language (cfg.plain, the Hamara Service profile): which one are they speaking?
// The writing tells most languages apart at once. Hindi and Marathi share one script, so what the speech service
// heard decides between them. Words in English letters count as English only in a full sentence.
const SCRIPTS = { te: /[\u0C00-\u0C7F]+/g, hi: /[\u0900-\u097F]+/g, ml: /[\u0D00-\u0D7F]+/g, ta: /[\u0B80-\u0BFF]+/g, kn: /[\u0C80-\u0CFF]+/g,
  bn: /[\u0980-\u09FF]+/g, gu: /[\u0A80-\u0AFF]+/g, pa: /[\u0A00-\u0A7F]+/g, od: /[\u0B00-\u0B7F]+/g };
function detectAny(text, sttCode, current, codes) {
  const heard = Object.keys(codes).find((l) => codes[l] === sttCode) || '';
  let best = '', n = 0;
  for (const l of Object.keys(SCRIPTS)) {
    if (!codes[l]) continue;
    const c = (text.match(SCRIPTS[l]) || []).join('').length;
    if (c > n) { n = c; best = l; }
  }
  if (best) {
    const words = (text.match(SCRIPTS[best]) || []).length;
    if (best === 'hi' && codes.mr && (heard === 'mr' || (current === 'mr' && heard !== 'hi'))) best = 'mr';
    return { lang: best, words };
  }
  const words = (text.match(/[A-Za-z]{2,}/g) || []).length;
  return { lang: words && codes.en ? 'en' : current, words };
}
// Should she change language now? The caller's language is settled by their first clear sentence. After that she
// stays in it: a short "ok" is often heard in the wrong language, and every change of language also changes her
// voice. Only a full sentence in another language (five words), or two turns in a row of three words, moves her.
function followLang(S, text) {
  const d = detectAny(text, S.sttLang, S.lang, S.cfg.codes || {});
  if (d.lang === S.lang) { S.langWant = ''; if (d.words >= 4) S.langSet = true; return; }
  const need = S.langSet ? 5 : 2, again = S.langSet ? 3 : 1;
  if (d.words >= need || (S.langWant === d.lang && d.words >= again)) {
    log('call', S.cfg.call_id, 'language', S.lang, '->', d.lang); S.lang = d.lang; S.langWant = ''; S.langSet = true;
  } else S.langWant = d.words >= again ? d.lang : '';
}

const chatHeaders = (cfg) => ({ 'Content-Type': 'application/json', Authorization: 'Bearer ' + cfg.key, 'api-subscription-key': cfg.key });

// The answer as it is being written, piece by piece.
async function* chatStream(cfg, messages, signal) {
  const r = await fetch(S_HTTP + '/v1/chat/completions', {
    method: 'POST', headers: chatHeaders(cfg), signal: AbortSignal.any([signal, AbortSignal.timeout(20000)]),
    body: JSON.stringify({ model: 'sarvam-105b-conversations', messages, temperature: 0.4, max_tokens: 2000, stream: true }),
  });
  if (!r.ok) throw new Error('Thinking failed (' + r.status + ')');
  const dec = new TextDecoder();
  let buf = '';
  for await (const chunk of r.body) {
    buf += dec.decode(chunk, { stream: true });
    let i;
    while ((i = buf.indexOf('\n')) >= 0) {
      const line = buf.slice(0, i).trim();
      buf = buf.slice(i + 1);
      if (!line.startsWith('data:')) continue;
      const data = line.slice(5).trim();
      if (data === '[DONE]') return;
      try { const c = JSON.parse(data).choices?.[0]?.delta?.content; if (c) yield c; } catch (e) { /* skip a broken piece */ }
    }
  }
}

// Backup: the main model, whole answer at once.
async function chatOnce(cfg, messages, signal) {
  const r = await fetch(S_HTTP + '/v1/chat/completions', {
    method: 'POST', headers: chatHeaders(cfg), signal: AbortSignal.any([signal, AbortSignal.timeout(20000)]),
    body: JSON.stringify({ model: 'sarvam-105b', messages, temperature: 0.4, max_tokens: 2000, reasoning_effort: 'low' }),
  });
  if (!r.ok) throw new Error('Thinking failed (' + r.status + ')');
  return String((await r.json()).choices?.[0]?.message?.content || '');
}

// What she may say aloud: her private thinking, a "remember this rule" tag and a "check this vehicle" tag are taken out.
// Whatever brackets, colon or hidden characters the model types, a tag must never be heard or shown.
const plain = (raw) => raw.normalize('NFKC').replace(/[​-‍⁠﻿\\]/g, '').replace(/<think>[\s\S]*?(<\/think>|$)/g, '');
const cleanReply = (raw) => plain(raw).replace(/[\[【〔〚⟦]{2}[\s\S]*?([\]】〕〛⟧]{2}|$)/g, '')
  .replace(/[\[【〔〚⟦(]\s*(RULE|VEHICLE|PLACE|PHONE|BOOK)\b[\s\S]*?([\]】〕〛⟧)]|$)/gi, '').replace(/\S*\b(VEHICLE|RULE|PLACE|PHONE)\s*[:=]\s*[A-Za-z0-9 .,+-]*[^\s\w.?!,]*/g, '').replace(/[*#`_]/g, '');
// The place inside her "is this place in our service area" tag.
function placeTag(raw) {
  const m = plain(raw).match(/\bPLACE\s*[:=]\s*([^\]\n】〕〛⟧)]{2,80})/);
  return m ? m[1].replace(/\s+/g, ' ').trim() : '';
}
// The mobile number inside her "verify this caller" tag: the last ten digits.
function phoneTag(raw) {
  const m = plain(raw).match(/\bPHONE\s*[:=]\s*([0-9 +.-]{10,20})/);
  const d = m ? m[1].replace(/\D/g, '') : '';
  return d.length >= 10 ? d.slice(-10) : '';
}
// The details inside her "make the booking" tag: name | location | product | when.
function bookTag(raw) {
  const m = plain(raw).match(/\bBOOK\s*[:=]\s*([^\]\n】〕〛⟧]{2,240})/);
  if (!m) return null;
  const p = m[1].split('|').map((x) => x.replace(/\s+/g, ' ').trim());
  return { name: p[0] || '', location: p[1] || '', product: p[2] || '', when: p[3] || '' };
}
// The vehicle number inside her "check this vehicle" tag. VEHICLE in capitals followed by a colon is only ever the tag.
function vehicleTag(raw) {
  const m = plain(raw).match(/\bVEHICLE\s*[:=]\s*([A-Za-z0-9 .-]{1,30})/);
  return m ? m[1].replace(/[^A-Za-z0-9]/g, '').toUpperCase() : '';
}
// A whole number plate: AP39BP0042, TS09EK1111, or the newer 22BH1234AA. Four digits alone are not enough to find a vehicle.
const fullPlate = (n) => /^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}$/.test(n) || /^\d{2}BH\d{4}[A-Z]{1,2}$/.test(n);

// ---------- sir or madam ----------
// How high the caller's voice is, measured on short slices of what they said. A phone line removes the
// lowest tones, so the repeat pattern of the sound wave is used instead; that survives the line.
function voicePitch(pcm, rate) {
  const step = rate >= 16000 ? 2 : 1, sr = rate / step, n = Math.min(pcm.length >> 1, rate * 2) / step | 0;   // the first two seconds are enough
  const x = new Float32Array(n);
  for (let i = 0; i < n; i++) x[i] = pcm.readInt16LE(i * step * 2) / 32768;
  const W = Math.round(sr * 0.04), H = Math.round(sr * 0.03), lo = Math.floor(sr / 300), hi = Math.ceil(sr / 75);
  const out = [], r = new Float32Array(hi + 2);
  for (let s = 0; s + W + hi < n; s += H) {
    let e = 0;
    for (let i = 0; i < W; i++) e += x[s + i] * x[s + i];
    if (e / W < 0.0004) continue;                         // too quiet to be speech
    let best = 0;
    for (let lag = lo; lag <= hi + 1; lag++) {
      let a = 0, b = 0;
      for (let i = 0; i < W; i++) { const y = x[s + i + lag] || 0; a += x[s + i] * y; b += y * y; }
      r[lag] = a / Math.sqrt(e * b + 1e-9);
      if (lag <= hi && r[lag] > best) best = r[lag];
    }
    if (best < 0.6) continue;                             // not a clear voiced sound
    for (let lag = lo + 1; lag <= hi; lag++) {
      if (r[lag] >= 0.9 * best && r[lag] >= r[lag - 1] && r[lag] >= r[lag + 1]) { out.push(sr / lag); break; }
    }
  }
  return out;
}

// Decide only when the voice is clearly low or clearly high; in between she stays with the neutral word.
function hearGender(S, pcm) {
  try {
    S.pitch.push(...voicePitch(pcm, S.rate));
    if (S.pitch.length > 600) S.pitch = S.pitch.slice(-600);
    if (S.pitch.length < 40) return;
    const sorted = [...S.pitch].sort((a, b) => a - b), mid = sorted[sorted.length >> 1], low = sorted[sorted.length >> 2];
    const was = S.gender;
    // Many men speak as high as 160 to 170 on a call. Madam only when the voice is clearly high all through;
    // calling a man madam is worse than the neutral word.
    S.gender = mid < 168 ? 'm' : (mid > 200 && low > 178) ? 'f' : '';
    if (S.gender !== was) log('call', S.cfg.call_id, 'caller voice about', Math.round(mid), 'Hz:', S.gender === 'm' ? 'sir' : S.gender === 'f' ? 'madam' : 'not sure');
  } catch (e) { /* never let this stop a call */ }
}

// ---------- quick acknowledgement ----------
// The moment the caller stops, she says a tiny "ok sir" while the real answer is still being prepared,
// so there is no dead silence. These few clips are made once and kept ready.
const ACKS = {
  te: { m: ['ఓకే సర్', 'సరే సర్', 'అలాగే సర్'], f: ['ఓకే మేడమ్', 'సరే మేడమ్', 'అలాగే మేడమ్'], '': ['ఓకే', 'సరే', 'అలాగే'] },
  hi: { m: ['ओके सर', 'जी सर', 'ठीक है सर'], f: ['ओके मैडम', 'जी मैडम', 'ठीक है मैडम'], '': ['ओके जी', 'जी', 'ठीक है जी'] },
  en: { m: ['Okay sir', 'Sure sir', 'Alright sir'], f: ['Okay madam', 'Sure madam', 'Alright madam'], '': ['Okay', 'Sure', 'Alright'] },
};
const ACK_ON = false;
const clips = new Map();
const clipKey = (cfg, lang, text) => [(cfg.voices && cfg.voices[lang]) || cfg.voice, cfg.pcm_rate || 'mp3', text].join('|');

// Made one after another, the ones needed first at the front. Asking for all of them at once was being
// refused by the voice service, so the quick "ok" was often missing in the first minute of a call.
let warming = Promise.resolve();
function warmAcks(S, lang) {
  if (!ACKS[lang] || !S.cfg.prompts) return;
  if (clips.size > 300) clips.clear();
  const order = [S.gender, '', 'm', 'f'].filter((g, i, all) => all.indexOf(g) === i);
  for (const g of order) for (const text of ACKS[lang][g]) {
    const k = clipKey(S.cfg, lang, text);
    if (clips.has(k)) continue;
    clips.set(k, null);                                   // being made
    const cfg = S.cfg;
    warming = warming.then(() => tts(cfg, text, AbortSignal.timeout(15000), lang)).then((a) => { clips.set(k, a); }).catch(() => { clips.delete(k); });
  }
}

// A reply that opens with the same kind of reaction she has just spoken ("ok sir. సరే అండి, ...") sounds like a repeat.
const SAME_START = /^\s*((ఓకే|ఒకే|సరే|అలాగే|హా|ok|okay|sure|alright|ओके|जी|ठीक है|अच्छा)(\s+(అండి|సర్|మేడమ్|మేడం|sir|madam|सर|मैडम|जी))?|అండి|సర్|మేడమ్|మేడం|sir|madam)\s*[,.!।]\s*/i;

// Plays one if it is ready and returns the words; never waits for one.
function sayAck(S) {
  const list = ACKS[S.lang] && ACKS[S.lang][S.gender];
  if (!list || !S.cfg.prompts) return '';
  const text = list[S.ackN++ % list.length], clip = clips.get(clipKey(S.cfg, S.lang, text));
  if (!clip) { warmAcks(S, S.lang); return ''; }   // only reached when ACK_ON
  send(S, { type: 'audio', audio: clip });
  return text;
}

// ---------- call recordings ----------
// Every answered phone call is kept as one sound file with both voices, for the owner to listen to from the
// dashboard. Files stay in the rec folder beside this program for 30 days. The caller's audio arrives in real
// time, so it is the clock; her audio is placed at the moment it was sent to the phone line.
const REC_DIR = path.join(__dirname, 'rec'), REC_DAYS = 30;
const recBytes = (S, ms) => Math.floor(ms * S.rate / 1000) * 2;
function recStart(S) {
  S.rec = { t0: Date.now(), caller: [], callerEnd: 0, agent: [], agentEnd: 0, max: recBytes(S, MAX_CALL_MS + 60000) };
}
function recCaller(S, pcm) {
  const R = S.rec; if (!R || R.callerEnd >= R.max) return;
  const now = recBytes(S, Date.now() - R.t0) - pcm.length;
  if (now - R.callerEnd > S.rate * 2 * 0.3) R.callerEnd = now;          // the line was silent for a while: leave the gap
  R.caller.push({ at: R.callerEnd, pcm }); R.callerEnd += pcm.length;
}
function recAgent(S, pcm) {
  const R = S.rec; if (!R || R.agentEnd >= R.max) return;
  const at = Math.max(recBytes(S, Date.now() - R.t0), R.agentEnd);     // clips queue up one after another on the line
  R.agent.push({ at, pcm }); R.agentEnd = at + pcm.length;
}
function recCut(S) {                                                    // the caller interrupted: the rest of her audio was dropped
  const R = S.rec; if (!R) return;
  const now = recBytes(S, Date.now() - R.t0);
  R.agent = R.agent.filter((c) => c.at < now).map((c) => (c.at + c.pcm.length > now ? { at: c.at, pcm: c.pcm.subarray(0, now - c.at) } : c));
  R.agentEnd = Math.min(R.agentEnd, now);
}
// Mix both voices into one WAV file. Returns its length in seconds, or 0 when nothing worth keeping was said.
async function recSave(S) {
  const R = S.rec; S.rec = null;
  if (!R || !R.caller.length) return 0;
  const total = Math.min(Math.max(R.callerEnd, R.agentEnd), R.max), n = total >> 1;
  if (n < S.rate * 3) return 0;
  const mix = new Int16Array(n);
  for (const track of [R.caller, R.agent]) for (const c of track) {
    const start = c.at >> 1, len = Math.min(c.pcm.length >> 1, n - start);
    for (let i = 0; i < len; i++) { const v = mix[start + i] + c.pcm.readInt16LE(i * 2); mix[start + i] = v > 32767 ? 32767 : v < -32768 ? -32768 : v; }
  }
  const head = Buffer.alloc(44), data = Buffer.from(mix.buffer, mix.byteOffset, n * 2);
  head.write('RIFF', 0); head.writeUInt32LE(36 + data.length, 4); head.write('WAVEfmt ', 8); head.writeUInt32LE(16, 16); head.writeUInt16LE(1, 20); head.writeUInt16LE(1, 22);
  head.writeUInt32LE(S.rate, 24); head.writeUInt32LE(S.rate * 2, 28); head.writeUInt16LE(2, 32); head.writeUInt16LE(16, 34); head.write('data', 36); head.writeUInt32LE(data.length, 40);
  await fs.promises.mkdir(REC_DIR, { recursive: true });
  await fs.promises.writeFile(path.join(REC_DIR, S.cfg.call_id + '.wav'), Buffer.concat([head, data]));
  return Math.round(n / S.rate);
}
async function recClean() {
  try {
    const old = Date.now() - REC_DAYS * 86400000;
    for (const f of await fs.promises.readdir(REC_DIR)) {
      const file = path.join(REC_DIR, f);
      if (/\.wav$/.test(f) && (await fs.promises.stat(file)).mtimeMs < old) await fs.promises.unlink(file);
    }
  } catch (e) { /* no recordings yet */ }
}
recClean(); setInterval(recClean, 6 * 3600000).unref();

// The dashboard hands the browser a short-lived pass for one recording; this server checks it with the dashboard.
const recPass = new Map();
async function recServe(req, res, url) {
  const id = (url.pathname.match(/^\/rec\/([a-f0-9]{16})\.wav$/) || [])[1], t = url.searchParams.get('t') || '';
  const no = (code) => { res.writeHead(code, { 'Content-Type': 'text/plain' }); res.end(); };
  if (!id || !/^[a-f0-9]{48}$/.test(t) || (req.method !== 'GET' && req.method !== 'HEAD')) return no(404);
  const known = recPass.get(t);
  if (!known || known.exp < Date.now() || known.id !== id) {
    try { await ivr('rec_check', { t, id }); } catch (e) { return no(403); }
    if (recPass.size > 500) recPass.clear();
    recPass.set(t, { id, exp: Date.now() + 30 * 60000 });
  }
  const file = path.join(REC_DIR, id + '.wav');
  let size; try { size = (await fs.promises.stat(file)).size; } catch (e) { return no(404); }
  const h = { 'Content-Type': 'audio/wav', 'Accept-Ranges': 'bytes', 'Cache-Control': 'private, max-age=600' };
  const m = /^bytes=(\d*)-(\d*)$/.exec(req.headers.range || '');
  let from = 0, to = size - 1, code = 200;
  if (m && (m[1] || m[2])) {
    if (m[1]) { from = +m[1]; if (m[2]) to = Math.min(+m[2], size - 1); } else from = Math.max(0, size - +m[2]);
    if (from > to || from >= size) { res.writeHead(416, { 'Content-Range': 'bytes */' + size }); return res.end(); }
    code = 206; h['Content-Range'] = 'bytes ' + from + '-' + to + '/' + size;
  }
  h['Content-Length'] = to - from + 1;
  res.writeHead(code, h);
  if (req.method === 'HEAD') return res.end();
  fs.createReadStream(file, { start: from, end: to }).on('error', () => res.destroy()).pipe(res);
}

// Why an existing customer is calling, from their own words: 'trouble' (GPS not working), 'renew' (validity, renewal),
// or '' when it is not clear. She is then given only that part of what the GPS server shows.
const TROUBLE_WORDS = /ఎక్కడ\s?ఉం|where is|location|లొకేషన్|online|ఆన్\s?లైన్|status|స్టేటస్|offline|ఆఫ్\s?లైన్|not working|పని\s?చేయ|work అవ్వ|రావడం లేదు|రావట్లేదు|చూపించ(డం|ట్లే)|complaint|కంప్లైంట్|problem|ప్రాబ్లం|काम नहीं|बंद है|ऑफलाइन|शिकायत|दिख नहीं/i;
const RENEW_WORDS = /renew|రెన్యూ|రిన్యూ|రెన్యువల్|expir|validity|వాలిడిటీ|licen[sc]e|లైసెన్స్|recharge|రీఛార్జ్|రీచార్జ్|नवीनीकरण|रिन्यू|रिचार्ज|वैलिडिटी/i;
// The vehicle itself is missing or stolen. This comes before everything else.
const MISSING_WORDS = /miss(ing)?\s?(అయ|అయి|ayy|ayi)|మిస్\s?(అయ|అయి)|missing|stolen|theft|దొంగ|చోరీ|పోయింది|ఎత్తుకెళ్ల|चोरी|गुम|गायब|खो गय/i;
function whyCalling(S) {
  const said = S.turns.filter((t) => t.who === 'caller').map((t) => t.text).join(' ');
  if (MISSING_WORDS.test(said)) return 'missing';
  const t = TROUBLE_WORDS.test(said), r = RENEW_WORDS.test(said);
  return t && !r ? 'trouble' : r && !t ? 'renew' : '';
}

// ---------- only the instructions this call needs ----------
// The dashboard marks two parts of her instructions: what is only for new customers (selling steps, the product
// list) and what is only for existing ones (complaints, renewals, the vehicle check). Once the caller's words show
// clearly which they are, the other part is left out, which makes every reply cheaper. When it is not clear, or the
// caller touches both, she gets everything.
const OLD_WORDS = /miss(ing)?\s?(అయ|అయి)|మిస్\s?(అయ|అయి)|missing|stolen|theft|దొంగ|చోరీ|चोरी|गुम|गायब|renew|రెన్యూ|రిన్యూ|రెన్యువల్|expir|validity|వాలిడిటీ|licen[sc]e|లైసెన్స్|recharge|రీఛార్జ్|రీచార్జ్|offline|ఆఫ్\s?లైన్|not working|పని\s?చేయ|work అవ్వ|రావడం లేదు|రావట్లేదు|complaint|కంప్లైంట్|already|ఆల్రెడీ|नवीनीकरण|रिन्यू|रिचार्ज|काम नहीं|बंद है|ऑफलाइन|शिकायत/i;
const NEW_WORDS = /కొత్త|\bnew\b|price|ధర|\brate\b|రేట్|రేటు|ఎంత|\bcost\b|\bbuy\b|కొనా|కొనుక్కో|purchase|कीमत|दाम|नया|नई|खरीद|कितन/i;
function noteKind(S, text) {
  if (S.kind === 'all') return;
  const o = OLD_WORDS.test(text), n = NEW_WORDS.test(text);
  if (o && n) S.kind = 'all';
  else if (o) S.kind = S.kind === 'new' ? 'all' : 'old';
  else if (n) S.kind = S.kind === 'old' ? 'all' : 'new';
}
function promptFor(S, lang) {
  const full = (S.cfg.prompts && S.cfg.prompts[lang]) || S.cfg.prompt || '';
  const key = lang + '|' + S.kind;
  if (S.promptCache[key] === undefined) {
    let p = full;
    if (S.kind === 'new') p = p.replace(/<<OLD>>[\s\S]*?<<\/OLD>>\n?/g, '');
    if (S.kind === 'old') p = p.replace(/<<NEW>>[\s\S]*?<<\/NEW>>\n?/g, '');
    S.promptCache[key] = p.replace(/<<\/?(NEW|OLD)>>\n?/g, '').replace(/\n{3,}/g, '\n\n');
  }
  return S.promptCache[key];
}

// "Anything else? Any other doubts?" at the end of every reply irritates callers and cuts in before they have finished.
// Her instructions forbid it, but she still adds it, so it is taken out here: it may be said once in a call, and
// only after the conversation has gone on for a while.
const ASK_MORE = /(ఇంకేమైనా|ఇంకేమన్నా|ఇంకేదైనా|ఇంకా\s*ఏమైనా|ఇంకా\s*ఏదైనా|మరేమైనా|మరేదైనా|వేరే\s*ఏమైనా|anything else|any other (help|doubt|question))[^.?!।]*[?？]\s*$/i;
function trimAskMore(S, text) {
  if (S.cfg.plain) return text;   // this profile is told when to ask it, once, to close the call
  const parts = text.split(/(?<=[.?!।])\s+/);
  const out = [];
  for (const part of parts) {
    if (!ASK_MORE.test(part)) { out.push(part); continue; }
    if (!S.askedMore && S.turns.length >= 10) { S.askedMore = true; out.push(part); }   // once, late in the call
  }
  return out.join(' ').trim();
}

// ---------- one call ----------
function send(S, msg) {
  if (S.out) return S.out(msg);              // a phone call has its own way of sending (see phoneOut)
  if (S.ws.readyState === WebSocket.OPEN) S.ws.send(JSON.stringify(msg));
}

async function syncCall(S, ended, recSecs) {
  try { await ivr('live_sync', { token: S.token, turns: JSON.stringify(S.turns), ended: ended ? '1' : '0', rec_secs: String(recSecs || 0) }); }
  catch (e) { log('sync failed:', e.message); }
}

// Streaming speech-to-text: audio goes up while the caller talks, so the words are ready when they stop.
function openStt(S) {
  if (S.closed || (S.stt && S.stt.readyState <= WebSocket.OPEN)) return;
  const q = new URLSearchParams({ 'language-code': S.cfg.prompts ? 'unknown' : S.cfg.lang_code, model: 'saaras:v3', mode: 'codemix', sample_rate: String(S.rate), input_audio_codec: 'pcm_s16le', flush_signal: 'true' });
  const stt = new WebSocket(S_WS + '/speech-to-text/ws?' + q, { headers: { 'api-subscription-key': S.cfg.key } });
  S.stt = stt;
  stt.on('message', (raw) => {
    let m; try { m = JSON.parse(raw.toString()); } catch (e) { return; }
    if (m.type === 'data') {
      const t = String(m.data?.transcript || '').trim();
      if (t) S.parts.push(t);
      if (t && m.data?.language_code) S.sttLang = m.data.language_code;
      if (S.flushed) S.afterFlush = true;
    } else if (m.type === 'error') log('stt error:', JSON.stringify(m.data));
  });
  stt.on('error', (e) => log('stt socket:', e.message));
}

function speechStart(S) {
  S.gen++;                                   // anything she was about to say is cancelled
  if (S.abort) S.abort.abort();
  S.pcm = []; S.pcmBytes = 0; S.parts = []; S.flushed = false; S.afterFlush = false; S.sttLang = '';
  S.sttLive = !!S.stt && S.stt.readyState === WebSocket.OPEN;   // only trust streaming if it hears the whole utterance
  if (!S.sttLive) openStt(S);
  S.capturing = true;
}

function audioIn(S, buf) {
  if (!S.capturing || S.pcmBytes + buf.length > MAX_UTTERANCE_BYTES) return;
  S.pcm.push(buf); S.pcmBytes += buf.length;
  if (S.sttLive && S.stt.readyState === WebSocket.OPEN) {
    S.stt.send(JSON.stringify({ audio: { data: buf.toString('base64'), sample_rate: String(S.rate), encoding: 'audio/wav' } }));
  }
}

async function speechEnd(S) {
  if (!S.capturing) return;
  S.capturing = false;
  const g = S.gen, t0 = Date.now(), pcm = Buffer.concat(S.pcm);
  S.pcm = []; S.pcmBytes = 0;
  let text = '';
  if (S.sttLive && S.stt.readyState === WebSocket.OPEN) {
    S.flushed = true;
    S.stt.send(JSON.stringify({ type: 'flush' }));
    // Wait for the words after the flush; if some already arrived, a short wait is enough.
    while (!S.afterFlush && Date.now() - t0 < 1200 && !(S.parts.length && Date.now() - t0 > 350)) await sleep(25);
    text = S.parts.join(' ').trim();
  }
  if (!text && pcm.length >= S.rate / 2) {
    try { const r = await sttRest(S.cfg, pcm, S.rate); text = r.text; S.sttLang = r.lang; }
    catch (e) { if (g === S.gen) send(S, { type: 'error', message: e.message }); return; }
  }
  if (g !== S.gen) { if (text) S.carry = (S.carry + ' ' + text).trim(); return; }   // they started talking again: keep the words for the next turn
  text = (S.carry + ' ' + text).trim(); S.carry = '';
  if (!text) { send(S, { type: 'nothing' }); return; }
  const hearMs = Date.now() - t0;
  await S.replying;                          // let a cancelled reply finish recording what it said
  if (g !== S.gen) { S.carry = text; return; }
  if (S.cfg.prompts && S.cfg.plain) {
    followLang(S, text);
  } else if (S.cfg.prompts) {
    // Follow the caller's language, but do not jump on one short or misheard word, because each language has
    // its own voice: change on a clear sentence (four words or more), or when two turns in a row are in it.
    const want = detectLang(text, S.sttLang, S.lang);
    if (want === S.lang) S.langWant = '';
    else {
      const re = { te: /[\u0C00-\u0C7F]+/g, hi: /[\u0900-\u097F]+/g, en: /[A-Za-z]{2,}/g }[want];
      if ((text.match(re) || []).length >= 4 || S.langWant === want) { S.lang = want; S.langWant = ''; }
      else S.langWant = want;
    }
  }
  S.turns.push({ who: 'caller', text });
  send(S, { type: 'heard', text });
  const ack = ACK_ON ? sayAck(S) : '';       // the quick "ok sir" clip; the owner asked for it to be removed (14 Nov 2026)
  hearGender(S, pcm);
  noteKind(S, text);
  // A fixed-script step if her words match one; otherwise the model answers.
  S.replying = scriptTurn(S, text, hearMs).catch((e) => { log('script crashed:', e.message); S.flow = null; S.flowDone = true; return false; })
    .then((done) => (done ? null : reply(S, hearMs, ack))).catch((e) => log('reply crashed:', e.message));
}

// సర్, మేడమ్, sir, madam as a word of address (not inside another word such as ఆఫీసర్ or సర్వీస్), with the comma or space before it.
const SIR_CORE = "(?<![\\u0C00-\\u0C7FA-Za-z])(?:సర్|సార్|మేడమ్|మేడం|sir|madam)(?![\\u0C00-\\u0C7FA-Za-z])";
const SIR_WORD = new RegExp(SIR_CORE, 'i');
const SIR_ALL = new RegExp('[\\s,]*' + SIR_CORE, 'gi');
const BOOK_CLOSE = /team[^.?!]{0,40}(call|కాల్)|booking|బుకింగ్|note\s*చేసుకు|నోట్\s*చేసుకు|confirm\s*చేస్త/i;
const BOOK_ID_SAID = /booking\s*(id|i\.?d\.?|ఐడి|ఐడీ|number|నంబర్|నెంబర్)|బుకింగ్\s*(ఐడి|ఐడీ|నంబర్|నెంబర్)/i;
const BOOK_DIGIT = /\d|\b(zero|one|two|three|four|five|six|seven|eight|nine)\b|సున్నా|ఒకటి|రెండు|మూడు|నాలుగు|ఐదు|ఆరు|ఏడు|ఎనిమిది|తొమ్మిది/i;
// She asked "is AP39BP0042 your number?" about a close match. The caller's answer is read here, not by her: left to her,
// she kept asking the same question again and again even after a clear yes.
const YES_WORDS = /అవును|ఔను|అవున|(^|\s)హా+(?=\s|$|[.,!?])|\byes\b|\byeah\b|\bya\b|correct|కరెక్ట్|అదే|అంతే|\bright\b|\bok\b|\bokay\b|ఓకే|సరే|हाँ|हां|सही/i;
const NO_WORDS = /కాదు|లేదు|వేరే|\bno\b|not\b|wrong|తప్పు|नहीं|गलत/i;
async function nearAnswer(S) {
  const last = [...S.turns].reverse().find((t) => t.who === 'caller');
  const said = last ? last.text : '', flat = said.toUpperCase().replace(/[^A-Z0-9]/g, '');
  const saysPlate = flat.includes(S.nearPlate) || flat.includes(S.nearPlate.replace(/^([A-Z]{2}\d{1,2}[A-Z]{0,3})0+/, '$1'));
  const yes = saysPlate || (YES_WORDS.test(said) && !NO_WORDS.test(said));
  S.nearAsks++;
  if (!yes && !NO_WORDS.test(said) && S.nearAsks < 2) return;          // unclear ("hello"): she may ask once more
  S.vehicleNear = false;
  if (!yes && NO_WORDS.test(said)) {                                     // not their number
    S.vehicle = 'The caller says ' + S.nearPlate + ' is not their vehicle number. Ask them to say the full vehicle number once more, slowly, and check that number.';
    S.vehicleFact = ''; S.vehicleTold = false; S.nearPlate = '';
    return;
  }
  const number = S.nearPlate; S.nearPlate = '';
  let found;
  try { found = await ivr('live_vehicle', { token: S.token, number, why: whyCalling(S) }, 22000); log('call', S.cfg.call_id, 'vehicle check', number, found.status, '(close match confirmed)'); }
  catch (e) { log('vehicle check failed:', e.message); found = { text: 'The server could not be checked just now. Do not say the vehicle is missing. Say you could not check at the moment and that the team will call them.' }; }
  S.vehicle = 'The caller confirmed the number ' + number + ' and it has been checked. Do not ask about the number again. ' + (found.text || '');
  S.vehicleFact = found.fact || ''; S.vehicleTold = false;
}

// ---------- fixed-script calls ----------
// The owner asked for this (16 Nov 2026): when a caller's words match a known request, she says fixed lines and
// follows fixed steps, with no thinking by the model. Anything else is still answered by the model.
// Two requests are scripted: "my GPS is not working" and "I want to renew". Steps: vehicle number, say it back to
// confirm, check the servers, match the registered mobile number, then the answer for that request.
const SCRIPT_ON = true;
const TROUBLE_ON = false;   // paused by the owner on 16 Nov 2026: complaints are only noted, the team calls back
const START_TROUBLE = /not working|పని\s?చేయ(డం|ట)|work\s?అవ్వ|work\s?కావ|offline|ఆఫ్\s?లైన్|రావడం లేదు|రావట్లేదు|చూపించ(డం|ట్లే)|కనిపించ(డం|ట్లే)|complaint|కంప్లైంట్/i;
const START_RENEW = /renew|రెన్యూ|రిన్యూ|రెన్యువల్|recharge|రీఛార్జ్|రీచార్జ్|validity|వాలిడిటీ|licen[sc]e|లైసెన్స్|expir|subscri|సబ్‌?స్క్రి/i;
const TE_MONTHS = ['జనవరి', 'ఫిబ్రవరి', 'మార్చి', 'ఏప్రిల్', 'మే', 'జూన్', 'జూలై', 'ఆగస్టు', 'సెప్టెంబర్', 'అక్టోబర్', 'నవంబర్', 'డిసెంబర్'];
const DIGITS = { zero: 0, oh: 0, one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9,
  'సున్నా': 0, 'జీరో': 0, 'ఒకటి': 1, 'వన్': 1, 'రెండు': 2, 'టూ': 2, 'మూడు': 3, 'త్రీ': 3, 'నాలుగు': 4, 'ఫోర్': 4, 'ఐదు': 5, 'అయిదు': 5, 'ఫైవ్': 5,
  'ఆరు': 6, 'సిక్స్': 6, 'ఏడు': 7, 'సెవెన్': 7, 'సెవన్': 7, 'ఎనిమిది': 8, 'ఎయిట్': 8, 'తొమ్మిది': 9, 'నైన్': 9 };
const digitWords = (t) => t.replace(/[A-Za-zఀ-౿]+/g, (w) => (Object.prototype.hasOwnProperty.call(DIGITS, w.toLowerCase()) ? ' ' + DIGITS[w.toLowerCase()] + ' ' : w));
const spellPlate = (p) => (p.match(/[A-Z]+|\d+/g) || []).map((x) => (/\d/.test(x) ? x.split('').map((d) => Object.keys(DIGITS)[+d === 0 ? 0 : +d + 1]).join(' ') : x.split('').join(' '))).join(', ');
// A whole vehicle number inside what the caller said, or ''.
function plateIn(text) {
  const flat = digitWords(text).toUpperCase().replace(/[^A-Z0-9]/g, '');
  const m = flat.match(/[A-Z]{2}\d{2}[A-Z]{1,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2}|[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}/);
  return m ? m[0] : '';
}
// The last four digits of the vehicle number in what the caller said, or ''. A full number works too: its last four are used.
function last4In(text) {
  const runs = digitWords(text).replace(/[^0-9]+/g, ' ').trim().split(' ').filter(Boolean);
  const all = runs.join('');
  if (all.length < 4 || all.length >= 10) return '';           // too few, or it is a mobile number
  return all.slice(-4);
}
// A ten-digit mobile number inside what the caller said, or ''.
function mobileIn(text) {
  const d = digitWords(text).replace(/\D/g, '');
  const m = d.match(/(?:91|0)?([6-9]\d{9})$/) || d.match(/([6-9]\d{9})/);
  return m ? m[1] : '';
}
// When the plain reading fails (letters and numbers spoken as Telugu words), the model is asked only to write the number down.
async function askModel(S, task, said) {
  try {
    const out = await chatOnce(S.cfg, [{ role: 'system', content: task + ' Write only that, nothing else. If it is not there, write NONE.' }, { role: 'user', content: said }], AbortSignal.timeout(9000));
    return plain(out).toUpperCase().replace(/[^A-Z0-9]/g, '');
  } catch (e) { log('call', S.cfg.call_id, 'script: the model could not read a number:', e.message); return ''; }
}
const readPlate = async (S, said) => plateIn(said) || plateIn(await askModel(S, 'From the caller\'s words, write the Indian vehicle registration number they said, in capital English letters and digits with no spaces, like AP39BP0042. Letters may be spoken in Telugu (ఏపీ is AP, టీఎస్ is TS, బీపీ is BP) and digits as words in any language, singly or in pairs (ముప్పై తొమ్మిది is 39). Join the pieces in the order said.', said));
const readLast4 = async (S, said) => last4In(said) || last4In(await askModel(S, 'From the caller\'s words, write the last four digits of the vehicle number they said, as four digits. Digits may be spoken as words in Telugu or English, singly or in pairs (యాభై ఏడు ఇరవై ఏడు is 5727).', said));
const readMobile = async (S, said) => mobileIn(said) || mobileIn(await askModel(S, 'From the caller\'s words, write the ten-digit mobile number they said, as digits with no spaces. Digits may be spoken as words in Telugu or English, singly or in pairs.', said));

// One fixed line, spoken and recorded exactly like a reply of hers. Lines that never change keep their sound.
async function sayLine(S, text, hearMs, keep, hang) {
  const g = S.gen, t0 = Date.now(), ctrl = new AbortController(); S.abort = ctrl;
  let sirLeft = SIR_WORD.test(([...S.turns].reverse().find((t) => t.who === 'agent') || { text: '' }).text) ? 0 : 1;
  text = text.replace(SIR_ALL, (m) => (sirLeft-- > 0 ? m : '')).replace(/\s+([.,!?])/g, '$1').replace(/\s{2,}/g, ' ').trim();
  const k = clipKey(S.cfg, S.lang, 'line:' + text);
  let a = clips.get(k);
  if (!a) {
    try { a = await tts(S.cfg, text, ctrl.signal, S.lang); } catch (e) { if (g === S.gen) send(S, { type: 'error', message: e.message }); return false; }
    if (keep) clips.set(k, a);
  }
  if (g !== S.gen || S.closed) return false;                 // the caller started talking again
  send(S, { type: 'audio', audio: a, ms: hearMs ? { hear: hearMs, think: 0, speak: Date.now() - t0 } : undefined });
  S.turns.push({ who: 'agent', text });
  S.waitMs = /number|నంబర్|నెంబర్/i.test(text) ? 1200 : 350;
  await syncCall(S, false);
  send(S, { type: 'reply_done', text, turn: S.turns.length - 1 });
  if (hang && S.out) setTimeout(() => { try { S.ws.close(); } catch (e) { /* already closed */ } }, Math.max(0, (S.playUntil || 0) - Date.now()) + (S.cfg.plain ? 500 : 1200));   // a phone call: end it after the goodbye
  return true;
}

const LINE = {
  askPlate: 'Sure సర్, తప్పకుండా help చేస్తాను. మీ full vehicle number చెప్తారా?',
  plateNone: 'ఆ number మా records లో కనిపించలేదు. Full vehicle number మరోసారి నెమ్మదిగా చెప్తారా?',
  notFound: 'ఆ number తో vehicle మా records లో కనిపించలేదు. మా team check చేసి మీకు call చేస్తారు.',
  plateAgain: 'Sorry, number సరిగ్గా అర్థం కాలేదు. State letters తో full vehicle number ఒకసారి నెమ్మదిగా చెప్తారా?',
  checking: 'ఒక్క నిమిషం, check చేస్తున్నాను.',
  askMobile: 'Verify చేయడానికి, ఈ vehicle కి register చేసిన mobile number చెప్తారా?',
  mobileAgain: 'Mobile number సరిగ్గా అర్థం కాలేదు. పది అంకెల mobile number ఒకసారి నెమ్మదిగా చెప్తారా?',
  noMatch: 'ఆ number match కాలేదు. GPS install చేసినప్పుడు ఇచ్చిన mobile number ఒకసారి చెప్తారా?',
  noVerify: 'Details verify చేయలేకపోయాను. Security కోసం vehicle details ఈ call లో చెప్పలేను. మా team check చేసి మీకు call చేస్తారు.',
  down: 'ఇప్పుడు server check చేయడం కుదరలేదు. మా team మీకు call చేస్తారు.',
  notInRecords: 'ఈ vehicle number మా records లో లేదు, అంటే GPS ఇంతకుముందే expire అయ్యి server నుండి remove అయింది. అదే GPS ని re-install చేసి add చేయడానికి ఒక వెయ్యి ఏడు వందల రూపాయలు అవుతుంది. ఆ GPS పని చేయకపోతే, కొత్త GPS మూడు వేల ఐదు వందల రూపాయలు. ఏది కావాలో చెప్తారా?',
  online: 'మీ vehicle GPS ఇప్పుడు online లో ఉంది సర్. App లో login అయ్యి మీ vehicle track చేసుకోవచ్చు. Bharat GPS కి call చేసినందుకు thank you.',
  afterService: 'సరే. ఒకసారి vehicle start చేసి కొంచెం దూరం నడిపి చూడండి. మీ complaint note చేసుకున్నాను, మా team మీకు call చేసి confirm చేస్తారు. Thank you.',
  complaintAsk: 'Sorry for the trouble సర్. మీ full vehicle number చెప్తారా?',
  complaintNoted: 'మీ complaint note చేసుకున్నాను. మా team మీకు call చేస్తారు. Thank you.',
  bookWait: 'ఒక్క నిమిషం, booking create చేస్తున్నాను.',
  bookNoId: 'మీ booking note చేసుకున్నాను. Booking ID మా team call చేసి చెప్తారు.',
  noExpiry: 'ఈ vehicle expiry details నా దగ్గర లేవు. మా team check చేసి మీకు call చేస్తారు.',
};
const istDate = (ts) => new Date(ts * 1000 + 5.5 * 3600 * 1000);   // read with getUTC* below
function answerLine(kind, d) {
  if (kind === 'trouble') {
    const expired = d.days !== null && d.days < 0 ? ' మీ subscription కూడా expire అయింది, renewal చేస్తే GPS మళ్ళీ పని చేస్తుంది.' : '';
    if (d.online) return { text: LINE.online, keep: true, hang: true };
    if (d.off_hours === null) return { text: 'మీ GPS ఇప్పుడు offline లో ఉంది.' + expired + ' Vehicle ని service కి ఇచ్చారా, లేదా battery remove చేశారా?', next: 'service' };
    if (d.off_hours < 48) return { text: 'మీ GPS దాదాపు ' + Math.max(1, d.off_hours) + ' గంటల నుండి offline లో ఉంది.' + expired + ' కొంచెం సేపు wait చేయండి, automatic గా online కి వస్తుంది. రాకపోతే మళ్ళీ call చేయండి. Thank you.' };
    const t = istDate(d.last_ts);
    return { text: 'మీ GPS ' + Math.floor(d.off_hours / 24) + ' రోజుల నుండి, అంటే ' + TE_MONTHS[t.getUTCMonth()] + ' ' + t.getUTCDate() + ' నుండి offline లో ఉంది.' + expired + ' Vehicle ని service కి ఇచ్చారా, లేదా battery remove చేశారా?', next: 'service' };
  }
  if (d.days === null) return { text: LINE.noExpiry, keep: true };
  const ymd = String(d.expiry).match(/(\d{4})-(\d{2})-(\d{2})/) || [0, 2000, 1, 1], date = TE_MONTHS[+ymd[2] - 1] + ' ' + +ymd[3] + ', ' + ymd[1];
  const pay = ' మా team payment link ని WhatsApp లో పంపిస్తారు. Payment చేసిన వెంటనే renewal అవుతుంది. Thank you.';
  if (d.days < 0) return { text: 'మీ vehicle validity ' + date + ' న expire అయింది.' + pay };
  if (d.days < 30) return { text: 'మీ vehicle validity ' + date + ' వరకు ఉంది, ' + (d.days === 0 ? 'ఈ రోజే expire అవుతుంది.' : d.days === 1 ? 'రేపే expire అవుతుంది.' : 'ఇంకా ' + d.days + ' రోజులే ఉన్నాయి.') + pay };
  return { text: 'మీ vehicle validity ' + date + ' వరకు ఉంది, ఇంకా ' + d.days + ' రోజులు ఉన్నాయి. ఇప్పుడు renewal అవసరం లేదు. Expiry కి దగ్గరలో మళ్ళీ call చేయండి. Thank you.' };
}

// ---------- outgoing renewal reminder ----------
// She has phoned a customer and asked "shall I renew?". Their answer is read here, and she says a fixed line.
const OUT_LINE = {
  yes: 'Thank you సర్. ఒక సంవత్సరం renewal ఒక వెయ్యి రెండు వందల రూపాయలు. మా team payment link ని WhatsApp లో పంపిస్తారు. Payment చేసిన వెంటనే renewal అవుతుంది.',
  later: 'సరే సర్. Expire అయ్యే ముందు renew చేసుకోండి. Thank you.',
  wrong: 'Sorry సర్, wrong number కి call వచ్చింది. Thank you.',
  again: 'మీ vehicle GPS renewal చేయమంటారా?',
  price: 'ఒక సంవత్సరం renewal ఒక వెయ్యి రెండు వందల రూపాయలు. Renewal చేయమంటారా?',
};
const OUT_WRONG = /wrong\s*number|రాంగ్\s*నంబర్|నాది\s*కాదు|నా\s*(vehicle|బండి|వెహికల్)\s*కాదు|not my/i;
const OUT_LATER = /తర్వాత|తరువాత|later|రేపు|ఇప్పుడు\s*వద్దు|busy|బిజీ|వద్దు|అవసరం\s*లేదు|అక్కర్లేదు/i;
const OUT_YES = /చేయండి|చెయ్యండి|చేసేయండి|కావాలి|renew|రెన్యూ/i;
async function outTurn(S, text, hearMs) {
  S.flowDone = true;                                                              // none of the incoming-call scripts apply
  const done = (result, line) => {
    S.outDone = true;
    ivr('out_result', { token: S.token, result }).catch((e) => log('outgoing result not saved:', e.message));
    log('call', S.cfg.call_id, 'outgoing: the customer answered', result);
    return sayLine(S, line, hearMs, true, true);                                  // then she ends the call
  };
  if (OUT_WRONG.test(text)) return done('wrong', OUT_LINE.wrong);
  if (OUT_LATER.test(text) || (NO_WORDS.test(text) && !OUT_YES.test(text))) return done('later', OUT_LINE.later);
  if (OUT_YES.test(text) || YES_WORDS.test(text)) return done('yes', S.cfg.outbound.yes || OUT_LINE.yes);   // a TaskManager call: the pay link goes out at once
  if (/ఎంత|price|amount|cost|rate|ధర|రేటు/i.test(text) && !S.outPrice) { S.outPrice = true; return sayLine(S, S.cfg.outbound.price || OUT_LINE.price, hearMs, true); }   // asked the price first
  S.outAsks = (S.outAsks || 0) + 1;
  if (S.outAsks === 1) return sayLine(S, S.cfg.greeting, hearMs);                 // they said hello over her opening words: say them again
  if (S.outAsks === 2) return sayLine(S, OUT_LINE.again, hearMs, true);
  S.outDone = true;                                                               // still unclear: she answers in her own words from here
  ivr('out_result', { token: S.token, result: 'unclear' }).catch(() => {});
  return false;
}

// One caller turn in a scripted call. true = a fixed line was spoken; false = let the model answer this turn.
// End a phone call for certain, even if the goodbye could not be spoken or the caller talks over it.
function hangSoon(S, ms) {
  if (!S.out || S.hangTimer) return;
  S.hangTimer = setTimeout(() => { try { S.ws.close(); } catch (e) { /* already closed */ } }, ms);
}

// The caller is closing the call: a short "ok, thank you" or "bye" in any of the languages, with no question in it.
const BYE_WORDS = /thank|thanks|\bbye\b|థాంక్|థ్యాంక్|ధన్యవాద|धन्यवाद|शुक्रिया|थैंक|थँक|നന്ദി|താങ്ക്|நன்றி|தேங்க்|ಧನ್ಯವಾದ|ಥ್ಯಾಂಕ್|ধন্যবাদ|থ্যাঙ্ক|આભાર|થેન્ક|ਧੰਨਵਾਦ|ਥੈਂਕ|ଧନ୍ୟବାଦ|ଥ୍ୟାଙ୍କ/i;
// The caller tells her to end the call ("call cut cheyyi", "phone rakho", "cut the call"): that always ends it.
const CUT_WORDS = /\b(call|phone)\s*(ని|ను|को|ko)?\s*(cut|కట్|कट|काट)|\bcut\s+(the\s+)?(call|phone)|hang\s*up|కట్\s*(చెయ్|చేయ|చేసె|చేసే)|(call|phone|కాల్|ఫోన్)[^.?!]{0,12}(కట్ట|పెట్టేయ)|ఫోన్\s*పెట్ట|फोन\s*(रख|काट)|कॉल\s*(काट|कट)|काट\s*(दो|दे)|കട്ട്\s*ചെയ്|கட்\s*பண்ண|ಕಟ್\s*ಮಾಡ/i;
function closing(S, text) {
  if (CUT_WORDS.test(text)) return true;
  if (!S.turns.some((t) => t.who === 'caller' && t.text !== text)) return false;      // not as the very first thing they say
  return BYE_WORDS.test(text) && !/[?？]/.test(text) && text.trim().split(/\s+/).length <= 6;
}

async function scriptTurn(S, text, hearMs) {
  if (S.cfg.plain && S.byeSaid) return true;   // the goodbye is said and the call is ending: nothing more to answer
  // A profile with a goodbye line (Hamara Service): say it once and end the call at once.
  if (S.cfg.plain && S.cfg.bye && S.cfg.allowed !== false && closing(S, text)) { log('call', S.cfg.call_id, 'caller closed the call'); S.byeSaid = true; hangSoon(S, 6000); return sayLine(S, S.cfg.bye, hearMs, true, true); }
  if (!SCRIPT_ON || S.cfg.trainer || S.cfg.allowed === false || S.cfg.plain) return false;   // plain: a profile with no fixed scripts
  if (S.cfg.outbound) return S.outDone ? false : outTurn(S, text, hearMs);
  const g = S.gen, stale = () => g !== S.gen || S.closed;
  const leave = () => { S.flow = null; S.flowDone = true; return false; };       // hand the rest of the call to the model
  if (!S.flow) {
    if (S.flowDone || S.kind === 'new' || S.kind === 'all' || MISSING_WORDS.test(text)) return false;
    const t = START_TROUBLE.test(text), r = START_RENEW.test(text);
    if (t === r) return false;                                                   // neither, or both: not a clear match
    S.flow = { kind: t ? 'trouble' : 'renew', step: 'plate', said: [], tries: 0, misses: 0, parts: 0, plate: '' };
    log('call', S.cfg.call_id, 'script:', S.flow.kind);
    S.flow.step = 'plate';
    const p = plateIn(text);
    // Troubleshooting on the call is paused: a complaint is only noted, with the vehicle number, and the team calls back.
    if (S.flow.kind === 'trouble' && !TROUBLE_ON) {
      if (p) { leave(); return sayLine(S, LINE.complaintNoted, hearMs, true); }
      S.flow.step = 'complaint';
      return sayLine(S, LINE.complaintAsk, hearMs, true);
    }
    if (!p) return sayLine(S, LINE.askPlate, hearMs, true);
    return scriptLookup(S, p, hearMs);
  }
  const F = S.flow;
  if (MISSING_WORDS.test(text)) return leave();                                  // it became an emergency: the model handles that
  if (F.result) { const r = F.result; F.result = null; return scriptResult(S, r, hearMs); }   // a result she could not say because the caller spoke over it

  if (F.step === 'complaint') {                                                   // only taking the vehicle number for the complaint
    F.said.push(text);
    const flat = digitWords(F.said.slice(-3).join(' ')).toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (!plateIn(F.said.slice(-3).join(' ')) && /^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{0,3}$/.test(flat) && ++F.parts <= 2) return sayLine(S, 'చెప్పండి.', hearMs, true);   // still saying it
    leave();
    return sayLine(S, LINE.complaintNoted, hearMs, true);
  }

  if (F.step === 'plate') {                                                       // the full vehicle number, said in one go or in pieces
    F.said.push(text);
    const p = await readPlate(S, F.said.slice(-3).join(' '));
    if (stale()) return true;
    if (!p) {
      // Only the first part so far ("AP 39 WE"): they are still saying it, so just let them go on.
      if (/^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{0,3}$/.test(digitWords(F.said.slice(-3).join(' ')).toUpperCase().replace(/[^A-Z0-9]/g, '')) && ++F.parts <= 2) return sayLine(S, 'చెప్పండి.', hearMs, true);
      if (++F.tries >= 3) return leave();
      return sayLine(S, LINE.plateAgain, hearMs, true);
    }
    F.said = []; F.tries = 0;
    return scriptLookup(S, p, hearMs);
  }

  if (F.step === 'confirm') {                                                     // "is AP39BP0042 your number?" about a close match
    const other = plateIn(text);
    if (other && other !== F.plate) return scriptLookup(S, other, hearMs);
    if (other === F.plate || (YES_WORDS.test(text) && !NO_WORDS.test(text))) return scriptLookup(S, F.plate, hearMs);
    if (NO_WORDS.test(text) || ++F.tries >= 2) { F.step = 'plate'; F.tries = 0; F.said = []; return sayLine(S, LINE.plateAgain, hearMs, true); }
    return sayLine(S, 'మీ vehicle number ' + spellPlate(F.plate) + ' ఆ?', hearMs);
  }

  if (F.step === 'mobile') {
    F.said.push(text);
    const m = await readMobile(S, F.said.slice(-2).join(' '));
    if (stale()) return true;
    if (!m) { if (++F.tries >= 3) { leave(); return sayLine(S, LINE.noVerify, hearMs, true); } return sayLine(S, LINE.mobileAgain, hearMs, true); }
    F.said = [];
    let found;
    try { found = await ivr('live_verify', { token: S.token, phone: m, why: F.kind }, 22000); log('call', S.cfg.call_id, 'script: caller check', found.status); }
    catch (e) { log('script: caller check failed:', e.message); found = { data: { state: 'down' } }; }
    if (stale()) { F.result = found; return true; }
    return scriptResult(S, found, hearMs);
  }

  if (F.step === 'service') { leave(); return sayLine(S, LINE.afterService, hearMs, true); }
  return leave();
}

// Check this full vehicle number on the servers, then say what follows.
async function scriptLookup(S, plate, hearMs) {
  const F = S.flow, g = S.gen;
  F.plate = plate; F.step = 'plate';
  if (!(await sayLine(S, LINE.checking, hearMs, true))) return true;
  let found;
  try { found = await ivr('live_vehicle', { token: S.token, number: plate, why: F.kind, script: 1 }, 22000); log('call', S.cfg.call_id, 'script: vehicle check', plate, found.status); }
  catch (e) { log('script: vehicle check failed:', e.message); found = { data: { state: 'down' } }; }
  if (g !== S.gen || S.closed) { F.result = found; return true; }
  return scriptResult(S, found, 0);
}

// What to say for a result that came back from the website.
async function scriptResult(S, found, hearMs) {
  const F = S.flow, d = found.data || { state: 'nomatch', final: true };
  const end = () => { S.flow = null; S.flowDone = true; };
  if (d.state === 'ok') {
    S.vehicle = ''; S.vehicleFact = found.fact || ''; S.vehicleTold = true;       // background for anything the caller asks next
    const a = answerLine(F.kind, d);
    if (a.next) F.step = a.next; else end();
    return sayLine(S, a.text, hearMs, a.keep, a.hang);
  }
  if (d.state === 'noted') { end(); return sayLine(S, LINE.complaintNoted, hearMs, true); }
  if (d.state === 'verify') { F.step = 'mobile'; F.tries = 0; F.said = []; return sayLine(S, LINE.askMobile, hearMs, true); }
  if (d.state === 'none') {                                                       // not on any server: most often the number was misheard
    if (++F.misses < 2) { F.step = 'plate'; F.tries = 0; F.said = []; return sayLine(S, LINE.plateNone, hearMs, true); }
    end();
    return sayLine(S, F.kind === 'renew' ? LINE.notInRecords : LINE.notFound, hearMs, true);
  }
  if (d.state === 'near') { F.plate = d.plate; F.step = 'confirm'; F.tries = 0; return sayLine(S, 'ఆ number మా records లో కనిపించలేదు. మీ vehicle number ' + spellPlate(d.plate) + ' ఆ?', hearMs); }
  if (d.state === 'none') { end(); S.vehicleFact = found.fact || ''; return sayLine(S, LINE.notInRecords, hearMs, true); }
  if (d.state === 'nomatch' && !d.final) { F.step = 'mobile'; return sayLine(S, LINE.noMatch, hearMs, true); }
  end();
  if (d.state === 'nomatch') { S.vehicle = found.text || ''; S.vehicleTold = false; return sayLine(S, LINE.noVerify, hearMs, true); }
  return sayLine(S, LINE.down, hearMs, true);
}


async function reply(S, hearMs, ack, afterCheck, noRepeat) {
  const g = S.gen, t1 = Date.now(), lang = S.lang;
  const ctrl = new AbortController(); S.abort = ctrl;
  if (S.vehicleNear && S.nearPlate && !afterCheck && !noRepeat) { await nearAnswer(S); if (g !== S.gen) return; }
  // Her instructions stay word for word the same through the call, and the things that change from reply to reply
  // go at the very end. Sarvam charges less for text it has already read, so this keeps the cost of each reply down.
  const notes = [];
  // Only which word fits, never an order to say it: said in every reply, it made her say sir in every sentence.
  if (S.gender) notes.push("The caller's voice sounds like a " + (S.gender === 'm' ? 'man, so the word for him is sir' : 'woman, so the word for her is madam') + ', unless their words show otherwise. Use it only as often as your instructions say.');
  else notes.push('It is not known yet whether the caller is a man or a woman, so the word for them is sir for now. Use it only as often as your instructions say.');
  if (ack) notes.push('You have just said "' + ack + '" aloud to show you heard them. Do not begin this reply with another reaction word or with sir or madam again; go straight to the answer.');
  // A check result is news once. After she has told the caller, it stays only as background, otherwise she keeps
  // repeating it or asking the same question again on every later reply.
  const freshResult = S.vehicle && !S.vehicleTold;
  if (S.vehicle && S.vehicleNear) notes.push(S.vehicle);
  else if (freshResult) notes.push('Result of the vehicle check you asked for, from our GPS servers just now: ' + S.vehicle + ' Do not write the VEHICLE tag for this same number again.');
  else if (S.vehicleFact) notes.push('Background, already told to the caller, do not say it again: ' + S.vehicleFact + ' Now answer only what the caller has just said and move to the next step.');
  const freshBook = false;
  if (S.book) notes.push(S.book + ' Do not write the BOOK tag again, and never say a booking ID in your own words.');
  const freshPlace = S.place && !S.placeTold;
  if (freshPlace) notes.push('Result of the place check you asked for, from the map just now: ' + S.place + ' Do not write the PLACE tag for this same place again.');
  else if (S.placeFact) notes.push('Background, already known, do not say it again: ' + S.placeFact);
  const messages = [{ role: 'system', content: promptFor(S, lang) }, { role: 'user', content: '(The call has just connected.)' },
    ...S.turns.map((t) => ({ role: t.who === 'agent' ? 'assistant' : 'user', content: t.text }))];
  if (afterCheck) messages.push({ role: 'user', content: '(The check has finished. Tell the caller the result now.)' });
  // What she said last time, to catch her starting the very same sentence again.
  const squash = (t) => t.toLowerCase().replace(/[\s,.!?।'"-]/g, '');
  const prev = squash(([...S.turns].reverse().find((t) => t.who === 'agent') || { text: '' }).text);
  let repeated = false;
  if (noRepeat) notes.push('You were about to say exactly what you said in your previous reply. Do not. Read what the caller has just said, and what they said in the turns before it, and take the next step. If their words now make a full vehicle number, check it.');
  if (notes.length) {
    const last = messages[messages.length - 1], note = '(Notes for you from the system, not said by the caller. ' + notes.join(' ') + ')';
    if (last.role === 'user') last.content += '\n\n' + note; else messages.push({ role: 'user', content: note });
  }
  let raw = '', done = 0, queued = 0, first = true, tThink = 0, problem = null, onlyAck = false;
  const said = [];
  let chain = Promise.resolve();

  // Start turning a sentence into speech straight away, but deliver the sentences in order.
  let held = '';
  // Sir or madam: at most once in a reply, and not in two replies running. Her instructions say this, but she does not
  // keep to it, so the extra ones are taken out here before she speaks.
  let sirLeft = SIR_WORD.test(([...S.turns].reverse().find((t) => t.who === 'agent') || { text: '' }).text) ? 0 : 1;
  const speak = (sentence, keep) => {
    const trimmed = sentence.replace(SIR_ALL, (m) => (sirLeft-- > 0 ? m : '')).replace(/^[\s,]+/, '').replace(/\s+([.,!?])/g, '$1').replace(/\s{2,}/g, ' ').trim();
    if (trimmed.replace(/[\s,.!?।]/g, '').length >= 2) sentence = trimmed;
    // A booking ID may only be the one our task system gave. Any other number she puts next to "booking ID" is replaced.
    if (!S.cfg.plain && BOOK_ID_SAID.test(sentence) && (BOOK_DIGIT.test(sentence) || !S.book)) sentence = S.bookSay ? 'మీ booking ID ' + S.bookSay + '.' : (S.book ? LINE.bookNoId : LINE.bookWait);
    if (!queued && !keep) {
      if (ack) {                             // only when the quick "ok sir" clip was played: do not say it twice
        const whole = sentence;
        for (let i = 0; i < 2; i++) sentence = sentence.replace(SAME_START, '');
        sentence = sentence.trim();
        if (sentence.replace(/[\s,.!?।]/g, '').length < 2) { onlyAck = true; held = whole; return; }   // kept in case it is all she says
        sentence = sentence[0].toUpperCase() + sentence.slice(1);
      }
      const cur = squash(sentence);
      if (!noRepeat && cur.length >= 12 && prev.startsWith(cur)) { repeated = true; return; }          // the same opening as her last reply
    }
    queued++;
    if (!tThink) tThink = Date.now();
    const tS = Date.now();
    const audio = tts(S.cfg, sentence, ctrl.signal, lang).catch((e) => { problem = problem || e; return null; });
    chain = chain.then(async () => {
      const a = await audio;
      if (!a || g !== S.gen) return;
      said.push(sentence);
      send(S, { type: 'audio', audio: a, ms: first ? { hear: hearMs, think: tThink - t1, speak: Date.now() - tS } : undefined });
      first = false;
    });
  };
  let skipped = '';
  const emit = (final) => {
    let rest = cleanReply(raw).slice(done);
    // Her voice starts as soon as the first whole sentence is ready. Everything after it is spoken as ONE piece,
    // because every join between pieces is heard as a small gap in the wrong place.
    for (;;) {
      if (queued) break;
      const m = rest.match(/^([\s\S]{12,}?[.?!।])\s+/);
      if (!m) break;
      done += m[0].length; rest = rest.slice(m[0].length);
      const s = m[1].replace(/\s+/g, ' ').trim(), t = trimAskMore(S, s);
      if (t) speak(t); else if (s) skipped = s;
    }
    if (final) {
      done += rest.length;
      const s = rest.replace(/\s+/g, ' ').trim(), t = trimAskMore(S, s);
      if (t) speak(t);
      else if (!queued && (s || skipped)) speak(s || skipped);   // it was all she had to say: better said than silence
    }
  };

  try {
    for await (const piece of chatStream(S.cfg, messages, ctrl.signal)) { if (g !== S.gen || repeated) break; raw += piece; emit(false); }
    if (g === S.gen && !repeated) emit(true);
  } catch (e) { problem = problem || e; }
  if (!queued && onlyAck && held && !repeated && g === S.gen) { onlyAck = false; speak(held, true); }   // a bare "సరే సర్" was the whole reply
  if (repeated && g === S.gen) {             // one more try, told not to repeat herself
    ctrl.abort();
    log('call', S.cfg.call_id, 'stopped a repeated reply');
    return reply(S, hearMs, ack, afterCheck, true);
  }
  if (!queued && !onlyAck && g === S.gen) {  // nothing came from the quick model: ask the main one
    try { raw = await chatOnce(S.cfg, messages, ctrl.signal); done = 0; emit(true); problem = queued ? null : problem; }
    catch (e) { problem = problem || e; }
  }
  // The owner taught her something on this call and said yes: save it as a rule.
  const rule = (raw.replace(/<think>[\s\S]*?(<\/think>|$)/g, '').match(/\[\[RULE:\s*([\s\S]*?)\]\]/) || [])[1];
  if (rule && rule.trim() && S.cfg.trainer) {
    ivr('live_rule', { token: S.token, rule: rule.trim() }).then(() => log('call', S.cfg.call_id, 'learned a rule')).catch((e) => log('rule not saved:', e.message));
  }
  await chain;

  const text = said.join(' ');
  if (text) {
    S.turns.push({ who: 'agent', text });
    if (freshResult) S.vehicleTold = true;
    if (freshPlace) S.placeTold = true;
    if (freshBook) S.bookTold = true;
    // A vehicle number is said slowly, with gaps. After she asks for one, wait longer before deciding the caller has finished.
    S.waitMs = /number|నంబర్|నెంబర్|नंबर/i.test(text) ? 1200 : 350;
    await syncCall(S, false);
    send(S, { type: 'reply_done', text, turn: S.turns.length - 1 });
    // She closed the call herself with the goodbye line (the caller had nothing more to ask): end it.
    if (S.cfg.plain && S.cfg.bye && S.out && text.toLowerCase().includes(S.cfg.bye.toLowerCase().replace(/[.!]+$/, ''))) {
      log('call', S.cfg.call_id, 'she closed the call'); S.byeSaid = true; hangSoon(S, 6000);
      setTimeout(() => { try { S.ws.close(); } catch (e) { /* already closed */ } }, Math.max(0, (S.playUntil || 0) - Date.now()) + 500);
    }
  } else if (g === S.gen && !onlyAck) {
    send(S, { type: 'error', message: problem ? problem.message : 'Thinking failed: the model sent an empty reply.' });
  }

  // She asked for a vehicle to be checked: search the GPS servers, then let her tell the caller what was found.
  const number = vehicleTag(raw);
  if (number && S.kind !== 'all') S.kind = S.kind === 'new' ? 'all' : 'old';   // a vehicle check means an existing customer
  if (number && !afterCheck) {
    S.vehicleNear = false; S.vehicleFact = '';
    if (!fullPlate(number)) {
      log('call', S.cfg.call_id, 'vehicle check skipped, not a full number:', number);
      S.vehicle = 'You tried to check "' + number + '", which is only part of a vehicle number, so nothing was checked. Ask the caller for the full vehicle number starting with the state letters, like A P three nine B P zero zero four two. Do not say you are checking until you have the full number.';
    } else if (S.checks >= 4) {
      S.vehicle = 'No more checks can be made on this call. Say you could not check right now and that the team will call them back.';
    } else {
      S.checks++;
      let found;
      try { found = await ivr('live_vehicle', { token: S.token, number, why: whyCalling(S) }, 22000); log('call', S.cfg.call_id, 'vehicle check', number, found.status); }
      catch (e) { log('vehicle check failed:', e.message); found = { text: 'The server could not be checked just now. Do not say the vehicle is missing. Say you could not check at the moment and continue without the expiry date.' }; }
      S.vehicle = found.text || '';
      S.vehicleFact = found.fact || '';
      S.vehicleNear = !!found.near;                         // she still has to ask whether the close number is theirs
      S.nearPlate = found.near ? String(found.plate || '') : ''; S.nearAsks = 0;
    }
    S.vehicleTold = false;
  }
  // She asked whether a place is inside the service area: look it up on the map.
  const place = placeTag(raw);
  if (place && !afterCheck) {
    if (S.placeChecks >= 4) { S.place = 'No more places can be checked on this call. Say the team will confirm whether we serve that place.'; S.placeFact = ''; }
    else {
      S.placeChecks++;
      let found;
      try { found = await ivr('live_place', { token: S.token, place }, 15000); log('call', S.cfg.call_id, 'place check', JSON.stringify(place), found.status); }
      catch (e) { log('place check failed:', e.message); found = { text: 'The map could not be checked just now. Do not say whether we serve that place. Say the team will confirm it, and continue.' }; }
      S.place = found.text || ''; S.placeFact = found.fact || '';
    }
    S.placeTold = false;
  }
  // She asked the caller for the mobile number registered for the vehicle: only a match lets her tell its status and place.
  const phone = phoneTag(raw);
  if (phone && !number && !afterCheck) {
    let found;
    try { found = await ivr('live_verify', { token: S.token, phone, why: whyCalling(S) }, 22000); log('call', S.cfg.call_id, 'caller check', found.status); }
    catch (e) { log('caller check failed:', e.message); found = { text: 'The mobile number could not be checked just now. Do not tell the caller anything about the vehicle. Say you could not verify at the moment and that the team will call them back.' }; }
    S.vehicle = found.text || ''; S.vehicleFact = found.fact || ''; S.vehicleNear = false; S.vehicleTold = false;
  }
  // She has the name and place for a booking: the task is made now, so that she can tell the caller its number.
  let book = bookTag(raw);
  let booked = false;
  // She is told to mark a booking with a tag, but often just says "our team will call" without it, and then no
  // booking ID exists. So when her reply sounds like the close of a booking, the call so far is read once more and,
  // if the customer has agreed to book, the booking is made here.
  if (!book && !S.book && !afterCheck && !S.flow && !S.cfg.outbound && !S.cfg.plain && S.kind !== 'old' && S.bookTries < 2 && BOOK_CLOSE.test(cleanReply(raw))) {
    S.bookTries++;
    const talk = S.turns.slice(-24).map((t) => (t.who === 'agent' ? 'Agent: ' : 'Customer: ') + t.text).join('\n');
    let out = '';
    try { out = await chatOnce(S.cfg, [{ role: 'system', content: 'This is a phone call to a GPS tracker company. Decide whether the customer has agreed to book or buy a GPS tracker on this call. If they have, write one line in exactly this form: name | location | product | when. Leave a part empty if it was not said; "when" is today, tomorrow or what they asked. If the customer has NOT agreed to a booking (still asking, undecided, refused, or the call is about an existing vehicle), write only NONE. Write nothing else.' }, { role: 'user', content: talk }], AbortSignal.timeout(9000)); }
    catch (e) { log('call', S.cfg.call_id, 'booking read failed:', e.message); }
    const line = plain(out).split('\n').map((x) => x.trim()).filter(Boolean).pop() || '';
    if (line.includes('|') && !/^NONE\b/i.test(line)) book = bookTag('[[BOOK: ' + line.replace(/[\[\]]/g, '') + ']]');
    log('call', S.cfg.call_id, 'booking read from the call:', book ? 'yes' : 'no');
  }
  if (book && !afterCheck && !S.book) {
    let made;
    try { made = await ivr('live_book', Object.assign({ token: S.token }, book), 25000); log('call', S.cfg.call_id, 'booking', made.status); }
    catch (e) { log('booking failed:', e.message); made = {}; }
    // The booking ID is said in fixed words by the server. Left to the model, she once made up a number that did not exist.
    S.bookSay = made.say ? String(made.say) : '';
    S.book = S.bookSay ? 'The booking for this call is created and the caller has been told its booking ID, ' + S.bookSay + '.' : 'A booking was noted on this call but it has no booking ID. Our team will call the customer with it.';
    S.bookTold = true;
    if (g === S.gen && !S.closed) { booked = true; await sayLine(S, S.bookSay ? 'మీ booking create అయింది. మీ booking ID ' + S.bookSay + '. మా team మీకు call చేసి confirm చేస్తారు.' : LINE.bookNoId, 0, !S.bookSay); }
  }
  if ((number || place || (phone && !number)) && !booked && !afterCheck && g === S.gen && !S.closed) await reply(S, 0, '', true);   // if the caller has started talking, the result is used in the next reply
}

function newState(ws, token, cfg, rate) {
  return { ws, token, cfg, rate, lang: cfg.lang || 'te', sttLang: '', gen: 0, abort: null, turns: [{ who: 'agent', text: cfg.greeting }], carry: '', out: null,
    pcm: [], pcmBytes: 0, parts: [], flushed: false, afterFlush: false, capturing: false, sttLive: false, stt: null, closed: false, replying: Promise.resolve(),
    pitch: [], gender: '', ackN: 0, langWant: '', vehicle: '', checks: 0, kind: cfg.trainer ? 'all' : '', promptCache: {}, vehicleTold: false, vehicleNear: false, vehicleFact: '', place: '', placeFact: '', placeTold: false, placeChecks: 0, nearPlate: '', nearAsks: 0, askedMore: false, flow: null, flowDone: false, book: '', bookTold: false, bookSay: '', bookTries: 0 };
}

function greet(S) {
  send(S, { type: 'ready', call_id: S.cfg.call_id, text: S.cfg.greeting });
  if (ACK_ON && S.cfg.allowed !== false) warmAcks(S, S.lang);
  const ctrl = new AbortController(); S.abort = ctrl;
  const g = S.gen;
  // The greeting is the same on every call, so its sound is made once and kept, like the quick "ok" clips.
  const k = clipKey(S.cfg, S.lang, 'greeting:' + S.cfg.greeting), kept = clips.get(k);
  S.replying = (kept ? Promise.resolve(kept) : tts(S.cfg, S.cfg.greeting, ctrl.signal, S.lang).then((a) => { clips.set(k, a); return a; }))
    .then((a) => { if (g === S.gen) send(S, { type: 'audio', audio: a }); })
    .catch((e) => { if (g === S.gen) send(S, { type: 'error', message: e.message }); });
}

async function endState(S) {
  if (S.closed) return;
  S.closed = true; S.gen++;
  if (S.abort) S.abort.abort();
  if (S.stt) try { S.stt.close(); } catch (e) { /* already closed */ }
  await S.replying;
  let secs = 0;
  try { secs = await recSave(S); } catch (e) { log('recording not saved:', e.message); }
  await syncCall(S, true, secs);
  log('call', S.cfg.call_id, 'ended,', S.turns.length, 'lines' + (secs ? ', recorded ' + secs + ' s' : ''));
}

// ---------- a test call from the dashboard ----------
async function startCall(ws, token) {
  let cfg;
  try { cfg = await ivr('live_config', { token }); }
  catch (e) { ws.send(JSON.stringify({ type: 'error', message: 'Could not start the live call: ' + e.message })); ws.close(); return; }

  const S = newState(ws, token, cfg, 16000);
  log('call', cfg.call_id, 'started,', cfg.lang_code, cfg.voice);
  openStt(S);
  greet(S);

  const limit = setTimeout(() => ws.close(), MAX_CALL_MS);
  ws.on('message', (data, isBinary) => {
    if (isBinary) return audioIn(S, data);
    let m; try { m = JSON.parse(data.toString()); } catch (e) { return; }
    if (m.type === 'speech_start') speechStart(S);
    else if (m.type === 'speech_end') speechEnd(S).catch((e) => log('turn crashed:', e.message));
    else if (m.type === 'speech_cancel') { S.capturing = false; S.pcm = []; S.pcmBytes = 0; }
    else if (m.type === 'end') ws.close();
  });
  ws.on('close', () => { clearTimeout(limit); endState(S); });
}

// ---------- a real phone call (Exotel Voicebot applet) ----------
// Exotel opens a connection per call and sends the caller's voice as small pieces of plain audio.
// There is no browser here to notice when the caller starts and stops talking, so this server does it.
function wavPcm(b64) {
  const b = Buffer.from(b64, 'base64');
  const i = b.indexOf('data');
  return b.toString('ascii', 0, 4) === 'RIFF' && i >= 0 ? b.subarray(i + 8) : b;
}

function phoneOut(S, msg) {
  if (msg.type === 'audio') {
    let pcm = wavPcm(msg.audio);
    recAgent(S, pcm);
    const pad = (320 - pcm.length % 320) % 320;          // Exotel wants pieces in multiples of 320 bytes, at least 3200
    if (pad) pcm = Buffer.concat([pcm, Buffer.alloc(pad)]);
    if (pcm.length < 3200) pcm = Buffer.concat([pcm, Buffer.alloc(3200 - pcm.length)]);
    for (let i = 0; i < pcm.length;) {
      const end = pcm.length - (i + 3200) < 3200 ? pcm.length : i + 3200;
      if (S.ws.readyState === WebSocket.OPEN) S.ws.send(JSON.stringify({ event: 'media', stream_sid: S.sid, media: { payload: pcm.subarray(i, end).toString('base64') } }));
      i = end;
    }
    S.playUntil = Math.max(Date.now(), S.playUntil) + pcm.length / (S.rate * 2) * 1000;
  } else if (msg.type === 'error') {
    log('call', S.cfg.call_id, 'problem:', msg.message);
    if (S.cfg.retry_text && !S.retrying) {               // do not leave the caller in silence
      S.retrying = true;
      tts(S.cfg, (S.cfg.retry && S.cfg.retry[S.lang]) || S.cfg.retry_text, AbortSignal.timeout(15000), S.lang).then((a) => phoneOut(S, { type: 'audio', audio: a })).catch(() => {}).finally(() => { S.retrying = false; });
    }
  }
}

function phoneAudio(S, pcm) {
  const n = pcm.length >> 1, V = S.vad;
  if (!n) return;
  let sum = 0;
  for (let i = 0; i < n; i++) { const v = pcm.readInt16LE(i * 2) / 32768; sum += v * v; }
  const rms = Math.sqrt(sum / n), ms = n / S.rate * 1000;
  const talking = Date.now() < S.playUntil;              // while she speaks, only a clearly louder voice interrupts her
  const limit = talking ? Math.max(0.06, V.noise * 8) : Math.max(0.02, V.noise * 3.5);
  if (!V.on) {
    V.pre.push(pcm); V.preMs += ms;
    while (V.preMs > 400 && V.pre.length > 1) V.preMs -= (V.pre.shift().length >> 1) / S.rate * 1000;
    if (rms > limit) V.loudMs += ms; else { V.loudMs = 0; if (!talking) V.noise = V.noise * 0.95 + rms * 0.05; }
    if (V.loudMs >= (talking ? 240 : 60)) {
      V.on = true; V.loudMs = 0; V.speech = ms; V.silent = 0; V.total = 0;
      S.clear();                                         // stop her mid-sentence
      recCut(S);
      S.playUntil = 0;
      speechStart(S);
      for (const p of V.pre) audioIn(S, p);
      V.pre = []; V.preMs = 0;
    }
    return;
  }
  audioIn(S, pcm); V.total += ms;
  if (rms > limit) { V.speech += ms; V.silent = 0; } else V.silent += ms;
  if (V.silent >= (S.waitMs || 350) || V.total >= 25000) {
    V.on = false;
    if (V.speech >= 250) speechEnd(S).catch((e) => log('turn crashed:', e.message));
    else { S.capturing = false; S.pcm = []; S.pcmBytes = 0; }
  }
}

function phoneCall(ws, key) {
  let S = null, starting = false;
  const limit = setTimeout(() => ws.close(), MAX_CALL_MS);
  ws.on('message', async (data) => {
    let m; try { m = JSON.parse(data.toString()); } catch (e) { return; }
    if (m.event === 'start' && !S && !starting) {
      starting = true;
      const st = m.start || {};
      const rate = +(st.media_format && st.media_format.sample_rate) === 16000 ? 16000 : 8000;
      let cfg;
      try { cfg = await ivr('phone_config', { key, from: String(st.from || ''), to: String(st.to || ''), call_sid: String(st.call_sid || '') }); }
      catch (e) { log('phone call refused:', e.message); ws.close(); return; }
      cfg.pcm_rate = rate;
      S = newState(ws, cfg.token, cfg, rate);
      S.sid = m.stream_sid || st.stream_sid; S.playUntil = 0; S.retrying = false;
      S.vad = { on: false, noise: 0.005, loudMs: 0, speech: 0, silent: 0, total: 0, pre: [], preMs: 0 };
      S.out = (msg) => phoneOut(S, msg);
      S.clear = () => { if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ event: 'clear', stream_sid: S.sid })); };
      log('call', cfg.call_id, 'phone call started,', cfg.allowed ? 'answering' : 'not a test number', cfg.lang_code, cfg.voice, rate + ' Hz');
      if (ws.readyState !== WebSocket.OPEN) { endState(S); return; }
      if (cfg.allowed) { openStt(S); recStart(S); }
      greet(S);
      // Not a number she answers yet: say the call-back message, then hang up.
      if (!cfg.allowed) S.replying.then(() => setTimeout(() => ws.close(), Math.max(0, S.playUntil - Date.now()) + 800));
    } else if (m.event === 'media' && S && S.cfg.allowed && !S.closed) {
      const pcm = Buffer.from((m.media && m.media.payload) || '', 'base64');
      recCaller(S, pcm);
      phoneAudio(S, pcm);
    } else if (m.event === 'stop') ws.close();
  });
  ws.on('close', () => { clearTimeout(limit); if (S) endState(S); else log('phone stream closed before the call was set up'); });
}

// ---------- a real phone call (Vobiz) ----------
// Vobiz first asks an "Answer URL" what to do with a call. We answer: stream it to this server.
// The caller's voice then arrives in the telephone format (mu-law) and her voice goes back as plain audio.
const vobizPending = new Map();              // call id -> { from, to } between the Answer URL and the stream

const MULAW = (() => {                        // mu-law byte -> 16-bit sample
  const t = new Int16Array(256);
  for (let i = 0; i < 256; i++) {
    const u = ~i & 0xff, v = (((u & 0x0f) << 3) + 0x84) << ((u & 0x70) >> 4);
    t[i] = (u & 0x80) ? 0x84 - v : v - 0x84;
  }
  return t;
})();
function mulawToPcm(buf) {
  const out = Buffer.alloc(buf.length * 2);
  for (let i = 0; i < buf.length; i++) out.writeInt16LE(MULAW[buf[i]], i * 2);
  return out;
}

const xmlSafe = (v) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

// Masked calls: a technician and a customer reach each other through the Vobiz number. Before a call is given to her,
// the dashboard is asked whether the caller is one of a pair; if so Vobiz is told to connect the two, showing the Vobiz
// number to the one being called. While the dashboard says there are no pairs at all, it is not asked for a minute.
const maskQuiet = new Map();   // per phone line: until when there is nothing to look up
async function maskFor(key, from, call, to) {
  if (Date.now() < (maskQuiet.get(key) || 0) || !from) return null;
  try {
    const m = await ivr('mask_find', { key, from, call: call || '', to: to || '' }, 2500);
    if (!m.any) maskQuiet.set(key, Date.now() + 60000);
    return m.to || m.menu ? m : null;
  } catch (e) { log('masked calls: the dashboard could not be asked:', e.message); return null; }
}

// The instruction that hands a call to her (the AI agent): stream its audio to this server.
function streamXml(req, q) {
  const ws = 'wss://' + (req.headers.host || 'call.someswara.com') + '/vobiz?' + new URLSearchParams(q);
  return '<?xml version="1.0" encoding="UTF-8"?><Response><Stream bidirectional="true" audioTrack="inbound" keepCallAlive="true" contentType="audio/x-mulaw;rate=8000">'
    + xmlSafe(ws) + '</Stream><Hangup/></Response>';
}
// A customer's call was ringing at Customer Care and that attempt is over. Answered and finished: end the call.
// Not answered, busy or failed: she (the AI agent) takes the call, so the customer is never left with nothing.
function vobizCareDone(req, res, url) {
  let body = '';
  req.on('data', (c) => { if (body.length < 10000) body += c; });
  req.on('end', async () => {
    const key = url.searchParams.get('key') || '';
    if (!/^[a-f0-9]{32}$/.test(key)) { res.writeHead(404); res.end(); return; }
    let form = new URLSearchParams(body);
    try { if (body.trim().startsWith('{')) form = new URLSearchParams(Object.entries(JSON.parse(body)).map(([k, v]) => [k, String(v)])); } catch (e) { /* not JSON */ }
    let status = '', bleg = '';
    for (const src of [form, url.searchParams]) for (const [k, v] of src) { if (k.toLowerCase() === 'dialstatus') status = String(v).toLowerCase(); if (k.toLowerCase() === 'dialbleguuid') bleg = String(v); }
    const q = { key, from: url.searchParams.get('from') || '', to: url.searchParams.get('to') || '', call: url.searchParams.get('call') || '', out: '' };
    // A Hamara Service caller who came through the call menu: the language and customer-or-provider they chose go with the call.
    const hl = (url.searchParams.get('hl') || '').replace(/[^a-z]/g, '').slice(0, 5), hw = (url.searchParams.get('hw') || '').replace(/[^cp]/g, '').slice(0, 1);
    if (hl) q.hl = hl; if (hw) q.hw = hw;
    const done = url.searchParams.get('done') || '';
    // The dashboard notes how the call ended, stops Customer Care's phone if it is still ringing, and, when Customer Care
    // pressed a key, answers with the instruction that rings the technician: that answer is passed on to Vobiz.
    let next = '';
    if (/^https:\/\//.test(done)) {
      try { const r = await fetch(done, { method: 'POST', body: new URLSearchParams({ DialStatus: status || 'ended', DialBLegUUID: bleg }), signal: AbortSignal.timeout(6000) }); next = await r.text(); } catch (e) { log('masked calls: the dashboard did not answer at the end of the Customer Care call:', e.message); }
    }
    res.writeHead(200, { 'Content-Type': 'application/xml' });
    if (/<Dial[ >]/.test(next)) { log('Masked call: Customer Care pressed a key - connecting the customer to the technician'); res.end(next); return; }
    if (status === 'completed' || status === '') { res.end('<?xml version="1.0" encoding="UTF-8"?><Response><Hangup/></Response>'); return; }
    log('Customer Care did not take the call (' + status + ') - she answers it');
    if (q.call) { vobizPending.set(q.call, { from: q.from, to: q.to }); setTimeout(() => vobizPending.delete(q.call), 60000); }
    res.end(streamXml(req, q));
  });
}

function vobizAnswer(req, res, url) {
  let body = '';
  req.on('data', (c) => { if (body.length < 10000) body += c; });
  req.on('end', async () => {
    const key = url.searchParams.get('key') || '';
    if (!/^[a-f0-9]{32}$/.test(key)) { log('Vobiz Answer URL refused: the key in the address is missing or malformed'); res.writeHead(404); res.end(); return; }
    let form = new URLSearchParams(body);
    try { if (body.trim().startsWith('{')) form = new URLSearchParams(Object.entries(JSON.parse(body)).map(([k, v]) => [k, String(v)])); } catch (e) { /* not JSON */ }
    const pick = (...names) => {             // field names differ in letter case between providers
      for (const src of [form, url.searchParams]) for (const [k, v] of src) if (names.includes(k.toLowerCase())) return v;
      return '';
    };
    const from = pick('from'), to = pick('to'), call = pick('calluuid', 'call_uuid', 'callid');
    const out = (url.searchParams.get('out') || '').replace(/[^A-Za-z0-9]/g, '').slice(0, 20);   // set on calls she makes: the call list entry
    if (call) {
      vobizPending.set(call, { from, to });
      setTimeout(() => vobizPending.delete(call), 60000);
    }
    const mask = out ? null : await maskFor(key, from, call, to);
    if (mask && mask.menu) {   // Hamara Service call menu: the dashboard gives the steps (language, customer or provider, team phone)
      log('Call menu: a caller is sent to the menu');
      res.writeHead(200, { 'Content-Type': 'application/xml' });
      res.end('<?xml version="1.0" encoding="UTF-8"?><Response><Redirect method="POST">' + xmlSafe(mask.menu) + '</Redirect></Response>');
      return;
    }
    if (mask) {
      log('Masked call: connecting a', mask.who || 'caller', 'to', mask.care ? 'Customer Care' : 'the other side', 'through', mask.caller_id);
      res.writeHead(200, { 'Content-Type': 'application/xml' });
      // Record first, so the whole talk between the two is kept; Vobiz tells the dashboard when the file is ready.
      const rec = mask.rec ? '<Record recordSession="true" maxLength="1800" playBeep="false" fileFormat="mp3" redirect="false" callbackUrl="' + xmlSafe(mask.rec) + '" callbackMethod="POST"/>' : '';
      if (mask.care) {
        // A customer calling back rings Customer Care. The keys Customer Care may press to pass the call on are reported
        // to the dashboard (callbackUrl); when the ringing is over, this server decides what comes next (action).
        const after = 'https://' + (req.headers.host || 'call.someswara.com') + '/vobiz/care?' + new URLSearchParams({ key, from, to, call, done: mask.done || '' });
        // The instruction that worked on a live call (25 s ring), plus, only when the owner switched it on, what the caller
        // hears while the phone rings (dialMusic). It is written to the log, with
        // the secret key hidden, so a call that Vobiz refuses can be read back.
        const xml = '<?xml version="1.0" encoding="UTF-8"?><Response>' + rec + '<Dial callerId="' + xmlSafe(mask.caller_id) + '" timeout="25" timeLimit="1800"'
          + (mask.music ? ' dialMusic="' + xmlSafe(mask.music) + '"' : '') + ' digitsMatchBLeg="' + xmlSafe(mask.keys || '0')
          + '" callbackUrl="' + xmlSafe(mask.cb || '') + '" callbackMethod="POST" action="' + xmlSafe(after) + '" method="POST" redirect="true"><Number>' + xmlSafe(mask.to) + '</Number></Dial><Hangup/></Response>';
        log('to Vobiz:', xml.replace(/key=[a-f0-9]{32}/g, 'key=…').replace(/key%3D[a-f0-9]{32}/g, 'key%3D…').replace(/\+91\d{6}(\d{4})/g, '+91······$1'));
        res.end(xml);
        return;
      }
      res.end('<?xml version="1.0" encoding="UTF-8"?><Response>' + rec + '<Dial callerId="' + xmlSafe(mask.caller_id) + '" timeout="40" timeLimit="1800"'
        + (mask.music ? ' dialMusic="' + xmlSafe(mask.music) + '"' : '') + (mask.done ? ' action="' + xmlSafe(mask.done) + '" method="POST"' : '') + '><Number>' + xmlSafe(mask.to) + '</Number></Dial><Hangup/></Response>');
      return;
    }
    log(out ? 'Outgoing call answered by' : 'Vobiz call from', (out ? to : from) || '(no number)', '- telling Vobiz to stream it here');
    res.writeHead(200, { 'Content-Type': 'application/xml' });
    res.end(streamXml(req, { key, from, to, call, out }));
  });
}

function vobizOut(S, msg) {
  if (msg.type === 'audio') {
    const pcm = wavPcm(msg.audio), step = S.rate * 2 * 20 / 1000;   // 20 ms pieces
    recAgent(S, pcm);
    for (let i = 0; i < pcm.length; i += step) {
      if (S.ws.readyState !== WebSocket.OPEN) return;
      S.ws.send(JSON.stringify({ event: 'playAudio', streamId: S.sid, media: { contentType: 'audio/x-l16', sampleRate: S.rate, payload: pcm.subarray(i, i + step).toString('base64') } }));
    }
    S.ws.send(JSON.stringify({ event: 'checkpoint', streamId: S.sid, name: 'tts' }));
    S.playUntil = Math.max(Date.now(), S.playUntil) + pcm.length / (S.rate * 2) * 1000;
  } else if (msg.type === 'error') {
    log('call', S.cfg.call_id, 'problem:', msg.message);
    if (S.cfg.retry_text && !S.retrying) {
      S.retrying = true;
      tts(S.cfg, (S.cfg.retry && S.cfg.retry[S.lang]) || S.cfg.retry_text, AbortSignal.timeout(15000), S.lang).then((a) => vobizOut(S, { type: 'audio', audio: a })).catch(() => {}).finally(() => { S.retrying = false; });
    }
  }
}

function vobizCall(ws, key, q) {
  let S = null, starting = false, mulaw = true;
  const limit = setTimeout(() => ws.close(), MAX_CALL_MS);
  ws.on('message', async (data) => {
    let m; try { m = JSON.parse(data.toString()); } catch (e) { return; }
    if (m.event === 'start' && !S && !starting) {
      starting = true;
      const st = m.start || {}, fmt = st.mediaFormat || {};
      mulaw = !/l16/i.test(String(fmt.encoding || 'audio/x-mulaw'));
      const rate = +fmt.sampleRate === 16000 ? 16000 : 8000;
      const known = vobizPending.get(st.callId || q.call) || {};
      let cfg;
      try { cfg = await ivr('phone_config', { key, from: q.from || known.from || '', to: q.to || known.to || '', call_sid: String(st.callId || q.call || ''), out: q.out || '', menu_lang: q.hl || '', menu_who: q.hw || '' }); }
      catch (e) { log('phone call refused:', e.message); ws.close(); return; }
      cfg.pcm_rate = rate;
      S = newState(ws, cfg.token, cfg, rate);
      if (cfg.lang_set) S.langSet = true;   // the caller chose this language in the call menu: she holds it
      S.sid = m.streamId || st.streamId; S.playUntil = 0; S.retrying = false;
      S.vad = { on: false, noise: 0.005, loudMs: 0, speech: 0, silent: 0, total: 0, pre: [], preMs: 0 };
      S.out = (msg) => vobizOut(S, msg);
      S.clear = () => { if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ event: 'clearAudio', streamId: S.sid })); };
      log('call', cfg.call_id, 'Vobiz call started,', cfg.allowed ? 'answering' : 'not a test number', cfg.lang_code, cfg.voice, rate + ' Hz', mulaw ? 'mu-law' : 'L16');
      if (ws.readyState !== WebSocket.OPEN) { endState(S); return; }
      if (cfg.allowed) { openStt(S); recStart(S); }
      greet(S);
      // A caller she does not answer hears one sentence, then the call is ended: her side is closed and Vobiz is told
      // to hang up, because closing her side alone left the caller on a silent line.
      if (!cfg.allowed) S.replying.then(() => setTimeout(() => {
        ws.close();
        const uuid = String(st.callId || q.call || '');
        if (uuid) ivr('call_end', { key, call: uuid }, 8000).then((r) => { if (!r.ok) log('the call could not be ended through Vobiz, code', r.code); }).catch((e) => log('the call could not be ended through Vobiz:', e.message));
      }, Math.max(0, S.playUntil - Date.now()) + 800));
    } else if (m.event === 'media' && S && S.cfg.allowed && !S.closed) {
      const raw = Buffer.from((m.media && m.media.payload) || '', 'base64'), pcm = mulaw ? mulawToPcm(raw) : raw;
      recCaller(S, pcm);
      phoneAudio(S, pcm);
    } else if (m.event === 'stop') ws.close();
  });
  ws.on('close', () => { clearTimeout(limit); if (S) endState(S); else log('phone stream closed before the call was set up'); });
}

// ---------- server ----------
const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://x');
  if (url.pathname === '/health') { res.writeHead(200, { 'Content-Type': 'text/plain' }); res.end('ok v' + VERSION); return; }
  if (url.pathname === '/vobiz/answer') return vobizAnswer(req, res, url);
  if (url.pathname === '/vobiz/care') return vobizCareDone(req, res, url);
  if (url.pathname === '/vobiz/hangup') { req.resume(); res.writeHead(204); res.end(); return; }
  if (url.pathname.startsWith('/rec/')) return void recServe(req, res, url).catch(() => { try { res.writeHead(500); res.end(); } catch (e) { /* already sent */ } });
  res.writeHead(404); res.end();
});
const wss = new WebSocketServer({ noServer: true, maxPayload: 256 * 1024 });
// A dropped line can raise an error on its connection; without a listener that would stop the whole server.
function guard(ws) { ws.on('error', (e) => log('call connection error:', e.message)); return ws; }

server.on('upgrade', (req, socket, head) => {
  const url = new URL(req.url, 'http://x');
  const token = url.searchParams.get('token') || '';
  const refuse = (code) => { socket.write('HTTP/1.1 ' + code + '\r\n\r\n'); socket.destroy(); };
  if (url.pathname === '/phone') {            // Exotel: no browser origin, the secret key in the address is the pass
    const key = url.searchParams.get('key') || '';
    if (!/^[a-f0-9]{32}$/.test(key)) return refuse('400 Bad Request');
    if (wss.clients.size >= MAX_CALLS) return refuse('503 Busy');
    return wss.handleUpgrade(req, socket, head, (ws) => phoneCall(guard(ws), key));
  }
  if (url.pathname === '/vobiz') {
    const key = url.searchParams.get('key') || '';
    if (!/^[a-f0-9]{32}$/.test(key)) return refuse('400 Bad Request');
    if (wss.clients.size >= MAX_CALLS) return refuse('503 Busy');
    const q = { from: url.searchParams.get('from') || '', to: url.searchParams.get('to') || '', call: url.searchParams.get('call') || '', out: url.searchParams.get('out') || '',
      hl: url.searchParams.get('hl') || '', hw: url.searchParams.get('hw') || '' };
    return wss.handleUpgrade(req, socket, head, (ws) => vobizCall(guard(ws), key, q));
  }
  if (url.pathname !== '/live' || !/^[a-f0-9]{48}$/.test(token)) return refuse('400 Bad Request');
  if (!ORIGINS.includes(req.headers.origin || '')) return refuse('403 Forbidden');
  if (wss.clients.size >= MAX_CALLS) return refuse('503 Busy');
  wss.handleUpgrade(req, socket, head, (ws) => startCall(guard(ws), token).catch((e) => { log('call failed:', e.message); ws.close(); }));
});

// One bad call must never take the server, and every other call, down with it.
process.on('uncaughtException', (e) => log('unexpected error (server kept running):', e && e.stack ? e.stack.split('\n').slice(0, 3).join(' | ') : e));
process.on('unhandledRejection', (e) => log('unexpected failure (server kept running):', e && e.message ? e.message : e));

server.listen(PORT, '127.0.0.1', () => log('live call server listening on', PORT));

// The dialler for outgoing calls lives on the website; it only needs a regular nudge. Each nudge places at most one
// call, and only when the owner has switched outgoing calls on and the time is inside the calling hours.
setInterval(() => {
  ivr('out_tick', {}, 30000).then((d) => { if (d.said && /^(called|could not)/.test(d.said)) log('outgoing:', d.said); }).catch(() => {});
}, 30000).unref();
