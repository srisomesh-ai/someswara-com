<?php
require __DIR__ . '/lib.php';
start_session();
set_time_limit(90);

$action = $_GET['action'] ?? '';

function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

// Anything that changes data must be a POST sent by this page (custom header blocks cross-site forms).
$writes = ['setup', 'login', 'logout', 'save_settings', 'call_start', 'call_turn', 'call_text', 'call_end', 'call_flag',
    'training_save', 'correction_save', 'correction_ignore', 'live_token', 'phone_save', 'phone_newkey', 'train_save', 'product_save', 'product_remove', 'product_notes', 'gps_save', 'rec_token', 'areas_key', 'out_auth', 'out_test', 'mask_save', 'mask_add', 'mask_remove', 'mask_care', 'mask_ext', 'hsm_save', 'hsm_nums', 'hsm_tell', 'hsx_save', 'hsx_add', 'hsx_remove', 'hsx_del', 'mask_music_save', 'areas_save', 'area_tech_add', 'area_tech_remove'];
if (in_array($action, $writes, true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_IVR'] ?? '') !== '1') fail('Bad request.', 400);
}

// ---------- public actions ----------
if ($action === 'state') out(['setup' => is_setup(), 'logged_in' => logged_in()]);

if ($action === 'setup') {
    if (is_setup()) fail('Already set up.', 403);
    $pw = (string)($_POST['password'] ?? '');
    if (strlen($pw) < 8) fail('Use a password of at least 8 characters.');
    write_json('settings.json', [
        'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
        'sarvam_key' => trim((string)($_POST['sarvam_key'] ?? '')),
        'voice' => VOICES[0],
    ]);
    session_regenerate_id(true);
    $_SESSION['ivr_admin'] = true;
    out(['ok' => true]);
}

if ($action === 'login') {
    if ($left = login_locked()) fail('Too many wrong tries. Try again in ' . ceil($left / 60) . ' minutes.', 429);
    $s = settings();
    if (!empty($s['password_hash']) && password_verify((string)($_POST['password'] ?? ''), $s['password_hash'])) {
        write_json('login.json', ['fails' => 0, 'until' => 0]);
        session_regenerate_id(true);
        $_SESSION['ivr_admin'] = true;
        out(['ok' => true]);
    }
    login_failed();
    sleep(1);
    fail('Wrong password.', 401);
}

// ---------- live call server ----------
// The VPS has no login of its own. The dashboard hands the browser a one-time token (live_token, below);
// the VPS trades it here for what the call needs, and reports the transcript back with the same token.
// Every request from the call server says which version of server.js is running on the VPS. Remember the latest.
if (isset($_GET['sv']) && ctype_digit((string)$_GET['sv']) && in_array($action, ['phone_config', 'live_config'], true)) {
    write_json('server.json', ['v' => (int)$_GET['sv'], 'at' => time()]);
}

// The call server asks whether a pass for one recording is good. The pass itself is the secret.
if ($action === 'rec_check') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $p = read_json('rec.json')[(string)($_POST['t'] ?? '')] ?? null;
    if (!is_array($p) || ($p['exp'] ?? 0) < time() || !hash_equals((string)$p['id'], (string)($_POST['id'] ?? ''))) fail('Bad pass.', 403);
    out(['ok' => true]);
}

// A real phone call has reached the live call server. The secret key in the address Exotel was given is the pass.
if ($action === 'out_tick') out(['said' => out_tick()]);

// The call server asks for a call to be ended for certain (after the "our team will call you back" message to a caller
// who is not answered): closing its own side alone left the caller on a silent line.
if ($action === 'call_end') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $k = (string)($_POST['key'] ?? ''); $ok = false;
    foreach ([(string)(settings()['phone_key'] ?? ''), (string)(hs()['phone_key'] ?? '')] as $have) if ($have !== '' && hash_equals($have, $k)) $ok = true;
    if (!$ok) fail('Bad key.', 403);
    $call = clean_line((string)($_POST['call'] ?? ''), 80);
    if (!preg_match('~^[A-Za-z0-9-]{8,80}$~', $call)) fail('Which call?');
    $code = vobiz_api('DELETE', '/Call/' . rawurlencode($call) . '/');
    out(['ok' => $code >= 200 && $code < 300, 'code' => $code]);
}
// Hamara Service's admin panel asks for the calls of its bookings, one recording, or deletes a call. The pass is the
// connection code (sent in a header, over https).
if (in_array($action, ['hsx_list', 'hsx_rec_get', 'hsx_remove_call'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $got = (string)($_SERVER['HTTP_X_HS_MASK'] ?? '');
    if (strlen($got) !== 40 || !hash_equals(hsx_code(), $got)) fail('Bad code.', 403);
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_POST['id'] ?? ''));
    if ($action === 'hsx_rec_get') {
        $f = DATA_DIR . "/hsrec/$id.mp3";
        if ($id === '' || !is_file($f)) fail('This recording is not here any more.', 404);
        header('Content-Type: audio/mpeg'); header('Content-Length: ' . filesize($f));
        readfile($f); exit;
    }
    $d = hsx_data();
    if ($action === 'hsx_remove_call') {   // one call (id), or every call of the given bookings (bk: ids separated by commas)
        $bks = array_values(array_filter(array_map(fn($v) => clean_line(trim($v), 40), explode(',', (string)($_POST['bk'] ?? ''))), fn($v) => $v !== ''));
        if ($id === '' && !$bks) fail('Which call?');
        $gone = [];
        foreach ($d['log'] as $l) if (($id !== '' && ($l['id'] ?? '') === $id) || ($bks && in_array((string)($l['bk'] ?? ''), $bks, true))) $gone[] = (string)($l['id'] ?? '');
        $d['log'] = array_values(array_filter($d['log'], fn($l) => !in_array((string)($l['id'] ?? ''), $gone, true)));
        write_json('hsmask.json', $d);
        foreach ($gone as $g) { $g = preg_replace('~[^a-f0-9]~', '', $g); if ($g !== '') @unlink(DATA_DIR . "/hsrec/$g.mp3"); }
        out(['ok' => true, 'removed' => count($gone)]);
    }
    $rows = [];   // only calls that belong to a booking (test calls stay on this dashboard)
    foreach (array_reverse($d['log']) as $l) if (($l['bk'] ?? '') !== '') $rows[] = ['id' => (string)$l['id'], 'bk' => (string)$l['bk'], 'at' => (int)($l['at'] ?? 0), 'who' => (string)($l['who'] ?? ''),
        'status' => (string)($l['status'] ?? ''), 'secs' => (int)($l['secs'] ?? 0), 'rec' => (int)($l['rec'] ?? 0)];
    out(['ok' => true, 'calls' => $rows]);
}
// Hamara Service masked calls (test): one step of a call between a customer and a provider, asked for by Vobiz.
if ($action === 'hsx') {
    $hk = (string)(hs()['phone_key'] ?? '');
    if ($hk === '' || !hash_equals($hk, (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $step = (string)($_GET['step'] ?? '');
    if ($step === 'audio') {
        $f = ($_GET['f'] ?? '') === 'music' ? (is_file(__DIR__ . '/hold.mp3') ? ['path' => __DIR__ . '/hold.mp3', 'mime' => 'audio/mpeg'] : null) : hsx_file((string)($_GET['f'] ?? ''));
        if (!$f) fail('Not here.', 404);
        header('Content-Type: ' . $f['mime']); header('Content-Length: ' . filesize($f['path'])); header('Cache-Control: public, max-age=86400');
        readfile($f['path']); exit;
    }
    $x = fn(string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1);
    $play = function (string $id) use ($x) { $f = $id === 'music' ? (is_file(__DIR__ . '/hold.mp3') ? ['ext' => 'mp3'] : null) : hsx_file($id); return $f ? '<Play>' . $x(hsx_url('audio', ['f' => $id, 'n' => 'a.' . $f['ext']])) . '</Play>' : ''; };
    $send = function (string $xml) { header('Content-Type: application/xml'); echo '<?xml version="1.0" encoding="UTF-8"?><Response>' . $xml . '</Response>'; exit; };
    $in = array_change_key_case($_POST + $_GET, CASE_LOWER);
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    $set = function (string $id, array $change) { $d = hsx_data(); foreach ($d['log'] as &$l) if (($l['id'] ?? '') === $id) $l = $change + $l; unset($l); write_json('hsmask.json', $d); };
    // While the other phone rings: welcome (English), tag line (Hindi), "connecting" in Hindi then English, then music.
    if ($step === 'music') { $w = ($_GET['w'] ?? '') === 'to_cust' ? 'to_cust' : 'to_prov'; $send($play('welcome') . $play('tag') . $play($w . '_hi') . $play($w . '_en') . $play('music') . $play('music')); }
    if ($step === 'call') {
        $from = phone_digits($_GET['from'] ?? ''); $to = phone_digits($_GET['to'] ?? '');
        $m = hsx_find($from);
        if (!$m) $send('<Hangup/>');
        $id = bin2hex(random_bytes(6)); $w = $m['who'] === 'customer' ? 'to_prov' : 'to_cust';
        $d = hsx_data();
        $d['log'][] = ['id' => $id, 'at' => time(), 'who' => $m['who'], 'prov' => (string)$m['pair']['prov'], 'cust' => (string)$m['pair']['cust'], 'note' => (string)($m['pair']['note'] ?? ''), 'bk' => (string)($m['pair']['bk'] ?? ''), 'status' => 'connecting', 'call' => clean_line((string)($_GET['call'] ?? ''), 80)];
        $d['log'] = array_slice($d['log'], -1500);
        write_json('hsmask.json', $d);
        foreach (['welcome', 'tag', $w . '_hi', $w . '_en', 'noans_hi', 'noans_en'] as $mk) hsx_file($mk, true);   // made once, the first time they are needed
        $send('<Record recordSession="true" maxLength="1800" playBeep="false" fileFormat="mp3" redirect="false" callbackUrl="' . $x(hsx_url('rec', ['id' => $id])) . '" callbackMethod="POST"/>'
            . '<Dial callerId="' . $x($to !== '' ? '+91' . $to : OUT_FROM) . '" timeout="40" timeLimit="1800"' . (hsx_file($w . '_hi') ? ' dialMusic="' . $x(hsx_url('music', ['w' => $w])) . '"' : '')
            . ' action="' . $x(hsx_url('done', ['id' => $id])) . '" method="POST" redirect="true"><Number>+91' . $m['to'] . '</Number></Dial><Hangup/>');
    }
    if ($step === 'done') {   // the other phone stopped ringing, or the talk is over
        $st = strtolower(clean_line((string)($in['dialstatus'] ?? ''), 20)) ?: 'ended';
        if ($id !== '') $set($id, ['status' => $st]);
        $send(($st === 'completed' ? '' : $play('noans_hi') . $play('noans_en')) . '<Hangup/>');
    }
    if ($step === 'rec') {   // Vobiz says the recording is ready: copy it here (kept 30 days)
        $url = (string)($in['recordurl'] ?? ($in['recordfile'] ?? ''));
        if ($id === '' || !preg_match('~^https://~', $url)) out(['ok' => false]);
        $dir = DATA_DIR . '/hsrec';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        foreach (glob($dir . '/*.mp3') ?: [] as $old) if (filemtime($old) < time() - 30 * 86400) @unlink($old);
        $saved = false; [$vid, $vtok] = vobiz_auth();
        $tries = [[]];   // first as a plain link; the Vobiz pass is sent only to Vobiz's own servers
        if (preg_match('~(^|\.)vobiz\.ai$~i', (string)parse_url($url, PHP_URL_HOST)) && $vid !== '') $tries[] = ['X-Auth-ID: ' . $vid, 'X-Auth-Token: ' . $vtok];
        foreach ($tries as $hdr) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $bin = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($code === 200 && is_string($bin) && strlen($bin) > 2000 && strlen($bin) < 40 * 1024 * 1024 && $bin[0] !== '<' && $bin[0] !== '{') { $saved = file_put_contents("$dir/$id.mp3", $bin) !== false; break; }
        }
        $set($id, ['rec' => $saved ? 1 : -1, 'secs' => (int)round((float)($in['recordingduration'] ?? 0))]);
        out(['ok' => $saved]);
    }
    $send('<Hangup/>');
}

// Hamara Service call menu: one step of the call, asked for by Vobiz. Answers with instructions (XML) or a sound file.
if ($action === 'hsm') {
    $hk = (string)(hs()['phone_key'] ?? '');
    if ($hk === '' || !hash_equals($hk, (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $step = (string)($_GET['step'] ?? '');
    if ($step === 'audio') {
        $f = ($_GET['f'] ?? '') === 'music' ? (is_file(__DIR__ . '/hold.mp3') ? ['path' => __DIR__ . '/hold.mp3', 'mime' => 'audio/mpeg', 'ext' => 'mp3'] : null) : hsm_file((string)($_GET['f'] ?? ''));
        if (!$f) fail('Not here.', 404);
        header('Content-Type: ' . $f['mime']); header('Content-Length: ' . filesize($f['path'])); header('Cache-Control: public, max-age=86400');
        readfile($f['path']); exit;
    }
    $x = fn(string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1);
    $play = function (string $id) use ($x) { $f = hsm_file($id); return $f ? '<Play>' . $x(hsm_url('audio', ['f' => $id, 'n' => 'a.' . $f['ext']])) . '</Play>' : ''; };
    $send = function (string $xml) { header('Content-Type: application/xml'); echo '<?xml version="1.0" encoding="UTF-8"?><Response>' . $xml . '</Response>'; exit; };
    $lang = isset((HSM_NAMES + HSM_AI_NAMES)[$_GET['lang'] ?? '']) ? (string)$_GET['lang'] : '';
    $who = in_array($_GET['who'] ?? '', ['c', 'p'], true) ? (string)$_GET['who'] : '';
    if ($step === 'music') {   // while the team phone rings: the sentence, then music, twice
        $music = is_file(__DIR__ . '/hold.mp3') ? '<Play>' . $x(hsm_url('audio', ['f' => 'music', 'n' => 'a.mp3'])) . '</Play>' : '';
        $send(str_repeat($play('conn_' . ($lang ?: 'te')) . $music, 2));
    }
    if ($step === 'tell') $send($play('tell_' . ($lang ?: 'te') . '_' . ($who ?: 'c')));
    $in = array_change_key_case($_POST + $_GET, CASE_LOWER);
    $id = $step === '1' ? bin2hex(random_bytes(6)) : preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));   // a new call gets its id here
    $keep = ['id' => $id, 'from' => phone_digits($_GET['from'] ?? ''), 'to' => phone_digits($_GET['to'] ?? ''), 'call' => clean_line((string)($_GET['call'] ?? ''), 80)];
    $note = function (array $change) use (&$keep) {   // write what is known about this call into the list on the dashboard
        $d = hsm_data(); $hit = false;
        foreach ($d['log'] as &$l) if (($l['id'] ?? '') === $keep['id']) { $l = $change + $l; $hit = true; }
        unset($l);
        if (!$hit) $d['log'][] = $change + ['id' => $keep['id'], 'at' => time(), 'from' => $keep['from'], 'lang' => '', 'who' => '', 'status' => 'in the menu'];
        $d['log'] = array_slice($d['log'], -200);
        write_json('hsmenu.json', $d);
    };
    if ($step === 'done') {   // the team phone stopped ringing or the talk is over (told by the call server)
        $st = strtolower(clean_line((string)($in['dialstatus'] ?? ''), 20));
        $was = ''; foreach (hsm_data()['log'] as $l) if (($l['id'] ?? '') === $id) $was = (string)($l['status'] ?? '');
        if ($id !== '' && $was === 'ringing the team') $note(['status' => $st === 'completed' ? 'team answered' : 'team did not pick up - she answered']);
        $send('<Hangup/>');
    }
    $ask = fn(string $next, array $q, string $sounds) => '<Gather action="' . $x(hsm_url($next, $q + $keep)) . '" method="POST" inputType="dtmf" numDigits="1" executionTimeout="8">' . $sounds . '</Gather>'
        . '<Redirect method="POST">' . $x(hsm_url($next, $q + $keep + ['none' => 1])) . '</Redirect>';   // no key pressed: the same step decides what comes next
    $try = (int)($_GET['try'] ?? 1);
    $digit = empty($_GET['none']) ? substr(preg_replace('~\D~', '', (string)($in['digits'] ?? '')), 0, 1) : '';
    $langs = ''; foreach (['te', 'hi', 'en', 'ta', 'ml', 'kn', 'mr', 'bn', 'other'] as $l0) $langs .= $play('lang_' . $l0);
    $askLang = fn(int $t) => str_replace('executionTimeout="8"', 'executionTimeout="30"', $ask('2', ['try' => $t], ($t === 1 ? $play('welcome') : '') . $langs));   // nine choices take longer to hear
    $askWho = fn(string $l, int $t) => $ask('3', ['lang' => $l, 'try' => $t], $play('who_' . ($l === 'other' ? 'en' : $l)));
    // Hands the call to her, with what the caller chose: language (none for "other": she follows their speech) and customer or provider.
    $careUrl = fn(array $more = []) => dirname(VOBIZ_URL) . '/care?' . http_build_query(['key' => (string)hs()['phone_key'], 'from' => $keep['from'], 'to' => $keep['to'], 'call' => $keep['call']] + $more);
    $toHer = function (string $l, string $w) use ($x, $send, $note, $careUrl) {
        $note(['lang' => $l, 'who' => $w, 'status' => 'she answered']);
        $send('<Redirect method="POST">' . $x($careUrl(['hl' => $l === 'other' ? '' : $l, 'hw' => $w, 'DialStatus' => 'no-answer'])) . '</Redirect>');
    };
    $connect = function (string $l, string $w) use ($x, $send, $note, $careUrl, $toHer, &$keep) {
        if (!isset(HSM_NAMES[$l])) $toHer($l, $w);   // a language with no team phone
        $d = hsm_data(); $num = (string)$d['nums'][$l];
        if ($num === '') {   // no team phone saved for this language: she answers
            $note(['lang' => $l, 'who' => $w, 'status' => 'no team phone saved - she answered']);
            $send('<Redirect method="POST">' . $x($careUrl(['hl' => $l, 'hw' => $w, 'DialStatus' => 'no-answer'])) . '</Redirect>');
        }
        $note(['lang' => $l, 'who' => $w, 'status' => 'ringing the team']);
        hsm_file('conn_' . $l, true);   // made once if it is not there yet
        $send('<Dial callerId="' . $x($keep['to'] !== '' ? '+91' . $keep['to'] : OUT_FROM) . '" timeout="' . HSM_RING . '" timeLimit="3600"'
            . (hsm_file('conn_' . $l) ? ' dialMusic="' . $x(hsm_url('music', ['lang' => $l])) . '"' : '')
            . (!empty($d['tell']) && hsm_file('tell_' . $l . '_' . $w) ? ' confirmSound="' . $x(hsm_url('tell', ['lang' => $l, 'who' => $w])) . '"' : '')
            . ' action="' . $x($careUrl(['hl' => $l, 'hw' => $w, 'done' => hsm_url('done', ['id' => $keep['id']])])) . '" method="POST" redirect="true"><Number>+91' . $num . '</Number></Dial><Hangup/>');
    };
    if ($step === '1') {
        $note([]);
        $send($askLang(1));
    }
    if ($step === '2') {
        if (isset(HSM_KEYS[$digit])) { $note(['lang' => HSM_KEYS[$digit]]); $send($askWho(HSM_KEYS[$digit], 1)); }
        if (isset(HSM_AI[$digit])) { $note(['lang' => HSM_AI[$digit]]); $send($askWho(HSM_AI[$digit], 1)); }   // no team phone for these: she answers after the next question
        if ($try < 2) $send($askLang(2));
        $connect('te', 'c');   // nothing usable pressed twice: Telugu phone, as a customer
    }
    if ($step === '3' && $lang !== '') {
        if ($digit === '1' || $digit === '2') $connect($lang, $digit === '2' ? 'p' : 'c');
        if ($try < 2) $send($askWho($lang, 2));
        $connect($lang, 'c');
    }
    $send('<Hangup/>');
}

// Masked calls. The call server asks, before it answers a call on the Bharat GPS number: is this caller one of a
// technician and customer pair? "any" tells it whether there is anything to look up at all, so it can skip asking.
if ($action === 'mask_find') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    // The Hamara Service line: when its call menu is on, the call starts with the menu instead of her.
    $hk = (string)(hs()['phone_key'] ?? '');
    if ($hk !== '' && hash_equals($hk, (string)($_POST['key'] ?? ''))) {
        // Masked calls test: a caller who is in a pair skips the menu and rings the other number of the pair.
        $hx = true;   // a test pair, or (live) a running booking in Hamara Service: hsx_find asks both
        if (hsx_find(phone_digits($_POST['from'] ?? ''))) out(['to' => '', 'any' => true, 'menu' => hsx_url('call', ['from' => phone_digits($_POST['from'] ?? ''), 'to' => phone_digits($_POST['to'] ?? ''), 'call' => clean_line((string)($_POST['call'] ?? ''), 80)])]);
        if (empty(hsm_data()['on'])) out(['to' => '', 'any' => $hx]);
        out(['to' => '', 'any' => true, 'menu' => hsm_url('1', ['from' => phone_digits($_POST['from'] ?? ''), 'to' => phone_digits($_POST['to'] ?? ''), 'call' => clean_line((string)($_POST['call'] ?? ''), 80)])]);
    }
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_POST['key'] ?? ''))) out(['to' => '', 'any' => false]);
    $d = mask_data();
    $any = $d['on'] && count($d['pairs']) > 0;
    $from = phone_digits($_POST['from'] ?? '');
    $m = $any ? mask_find($from) : null;
    if (!$m) out(['to' => '', 'any' => $any]);
    $id = bin2hex(random_bytes(6));
    // A customer who calls back reaches Customer Care first (when a care number is saved). Customer Care presses 0 to
    // pass the call to this customer's technician, or 1 to 9 for another technician.
    $care = $m['who'] === 'customer' && preg_match('~^[6-9]\d{9}$~', (string)$d['care']) && $d['care'] !== $from;
    $d['log'][] = ['id' => $id, 'at' => time(), 'who' => $m['who'], 'from' => $from, 'to' => $care ? (string)$d['care'] : $m['to'], 'note' => (string)($m['pair']['note'] ?? ''),
        'status' => 'connecting', 'care' => $care ? 1 : 0, 'tech' => $m['who'] === 'customer' ? $m['to'] : '', 'call' => clean_line((string)($_POST['call'] ?? ''), 80)];
    $d['log'] = array_slice($d['log'], -200);
    write_json('mask.json', $d);
    $pay = ['to' => '+91' . ($care ? $d['care'] : $m['to']), 'caller_id' => OUT_FROM, 'any' => true, 'id' => $id, 'who' => $m['who'], 'done' => mask_url('mask_done', $id), 'rec' => mask_url('mask_rec', $id)];
    if ($care && !empty($d['music']) && mask_hello_file(true)) $pay['music'] = mask_url('mask_music', $id);   // welcome note for the caller while Customer Care rings
    // A direct call (technician to customer, or customer to technician): the caller hears who is being connected.
    if (!$care && !empty($d['music'])) { $w = $m['who'] === 'customer' ? 'tech' : 'cust'; if (mask_hello_file(true, $w)) $pay['music'] = mask_url('mask_music', $id, '&w=' . $w); }
    if ($care) $pay += ['care' => true, 'keys' => implode(',', array_merge(['0'], array_map('strval', array_keys($d['exts'])))), 'cb' => mask_url('mask_key', $id)];
    out($pay);
}
// Vobiz asks what the caller should hear while Customer Care's phone rings: the welcome note, three times.
if ($action === 'mask_music') {
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $w = in_array($_GET['w'] ?? '', ['tech', 'cust'], true) ? (string)$_GET['w'] : '';
    $hf = mask_hello_file(false, $w);
    $u = $hf ? htmlspecialchars(mask_url('mask_hello', 'x', '&w=' . $w . '&f=welcome.' . $hf['ext']), ENT_QUOTES | ENT_XML1) : '';
    header('Content-Type: application/xml');
    // Customer Care ringing, or a technician calling a customer: the note, then music, twice. The note a customer hears
    // after Customer Care pressed a key is only repeated.
    $music = $w !== 'tech' && is_file(__DIR__ . '/hold-bgt.mp3') ? '<Play>' . htmlspecialchars(mask_url('mask_hello', 'x', '&m=1&f=music.mp3'), ENT_QUOTES | ENT_XML1) . '</Play>' : '';
    echo '<?xml version="1.0" encoding="UTF-8"?><Response>' . ($u !== '' ? ($music !== '' ? str_repeat('<Play>' . $u . '</Play>' . $music, 2) : str_repeat('<Play>' . $u . '</Play>', 3)) : '') . '</Response>';
    exit;
}
// The welcome note a customer hears while Customer Care rings. Only a sound file; nothing private in it.
if ($action === 'mask_hello') {
    $f = !empty($_GET['m']) ? (is_file(__DIR__ . '/hold-bgt.mp3') ? ['path' => __DIR__ . '/hold-bgt.mp3', 'mime' => 'audio/mpeg'] : null) : mask_hello_file(false, in_array($_GET['w'] ?? '', ['tech', 'cust'], true) ? (string)$_GET['w'] : '');
    if (!$f) fail('Not here.', 404);
    header('Content-Type: ' . $f['mime']);
    header('Content-Length: ' . filesize($f['path']));
    header('Cache-Control: public, max-age=86400');
    readfile($f['path']);
    exit;
}
// Customer Care pressed a key during the call. 0 = this customer's own technician, 1 to 9 = the technician with that
// number. The customer's side of the call is moved to that technician, and Customer Care's side is ended.
if ($action === 'mask_key') {
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $in = array_change_key_case($_POST + $_GET, CASE_LOWER);
    $digit = preg_replace('~\D~', '', (string)($in['dialdigitsmatch'] ?? ''));
    if ($digit === '' || (($in['dialdigitspressedby'] ?? 'bleg') !== 'bleg')) out(['ok' => true]);   // other call events: nothing to do
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    $d = mask_data(); $entry = null;
    foreach ($d['log'] as $l) if (($l['id'] ?? '') === $id) $entry = $l;
    if (!$entry || empty($entry['care']) || (string)($entry['fwd'] ?? '') !== '') out(['ok' => false]);   // already passed on: a second key does nothing
    $to = $digit === '0' ? (string)($entry['tech'] ?? '') : (string)(($d['exts'][$digit] ?? [])['phone'] ?? '');
    if (!preg_match('~^[6-9]\d{9}$~', $to)) out(['ok' => false, 'why' => 'no technician on that key']);
    // How the call is passed on: the technician is noted on the call first, then Customer Care's side is ended. Vobiz
    // then asks what to do with the customer (see mask_done) and is told to ring the technician. Ending Customer Care's
    // side after a transfer made Vobiz hang up the customer as well, on a live call.
    if (!empty($d['music'])) mask_hello_file(true, 'tech');   // made once, the first time it is needed
    $bleg = clean_line((string)($in['dialbleguuid'] ?? ''), 80);
    $mark = function (bool $ok, int $code, bool $dialed) use ($id, $digit, $to) {
        $d = mask_data();
        foreach ($d['log'] as &$l) if (($l['id'] ?? '') === $id) { if ($ok) { $l['fwd'] = $digit; $l['to2'] = $to; $l['status'] = 'forwarded'; if ($dialed) $l['fwd_dialed'] = 1; } else { unset($l['fwd'], $l['to2']); $l['status'] = 'forward failed (' . $code . ')'; } }
        unset($l);
        write_json('mask.json', $d);
    };
    if ($bleg !== '') {
        $mark(true, 0, false);
        $code = vobiz_api('DELETE', '/Call/' . rawurlencode($bleg) . '/');
        $ok = $code >= 200 && $code < 300;
        if (!$ok) $mark(false, $code, false);
    } else {   // Vobiz did not say which side Customer Care is: move the customer's side directly
        $aleg = clean_line((string)($in['dialaleguuid'] ?? ($in['calluuid'] ?? ($entry['call'] ?? ''))), 80);
        if ($aleg === '') $aleg = (string)($entry['call'] ?? '');
        $code = $aleg !== '' ? vobiz_api('POST', '/Call/' . rawurlencode($aleg) . '/', ['legs' => 'aleg', 'aleg_url' => mask_url('mask_fwd', $id, '&n=' . $digit), 'aleg_method' => 'POST']) : 0;
        $ok = $code >= 200 && $code < 300;
        $mark($ok, $code, true);
    }
    out(['ok' => $ok]);
}
// The customer's side of a forwarded call asks what to do next: ring the technician Customer Care chose.
if ($action === 'mask_fwd') {
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    $to = '';
    foreach (mask_data()['log'] as $l) if (($l['id'] ?? '') === $id) $to = (string)($l['to2'] ?? '');
    header('Content-Type: application/xml');
    $x = fn(string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1);
    $fmusic = fn(string $i) => (!empty(mask_data()['music']) && mask_hello_file(false, 'tech')) ? ' dialMusic="' . $x(mask_url('mask_music', $i, '&w=tech')) . '"' : '';   // "connecting you to your technician", while the technician's phone rings
    echo '<?xml version="1.0" encoding="UTF-8"?><Response>' . (preg_match('~^[6-9]\d{9}$~', $to)
        ? '<Dial callerId="' . $x(OUT_FROM) . '" timeout="40" timeLimit="1800"' . $fmusic($id) . ' action="' . $x(mask_url('mask_done', $id, '&fwd=1')) . '" method="POST"><Number>+91' . $to . '</Number></Dial>' : '') . '<Hangup/></Response>';
    exit;
}
// Vobiz reports that the recording of a masked call is ready. The file is copied here, next to the dashboard's own
// data, so it plays only for the logged-in owner; it is removed after 30 days.
if ($action === 'mask_rec') {
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $in = array_change_key_case($_POST + $_GET, CASE_LOWER);
    $url = (string)($in['recordurl'] ?? ($in['recordfile'] ?? ''));
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    if ($id === '' || !preg_match('~^https://~', $url)) out(['ok' => false]);
    $dir = DATA_DIR . '/maskrec';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    foreach (glob($dir . '/*.mp3') ?: [] as $old) if (filemtime($old) < time() - 30 * 86400) @unlink($old);
    $saved = false;
    [$vid, $vtok] = vobiz_auth();
    $tries = [[]];   // first as a plain link; the Vobiz pass is sent only to Vobiz's own servers
    if (preg_match('~(^|\.)vobiz\.ai$~i', (string)parse_url($url, PHP_URL_HOST)) && $vid !== '') $tries[] = ['X-Auth-ID: ' . $vid, 'X-Auth-Token: ' . $vtok];
    foreach ($tries as $hdr) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $bin = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code === 200 && is_string($bin) && strlen($bin) > 2000 && strlen($bin) < 40 * 1024 * 1024 && $bin[0] !== '<' && $bin[0] !== '{') { $saved = file_put_contents("$dir/$id.mp3", $bin) !== false; break; }
    }
    $d = mask_data();
    foreach ($d['log'] as &$l) if (($l['id'] ?? '') === $id) { $l['rec'] = $saved ? 1 : -1; $l['secs'] = (int)round((float)($in['recordingduration'] ?? 0)); }
    unset($l);
    write_json('mask.json', $d);
    out(['ok' => $saved]);
}
// TaskManager says which customer a technician is about to call (the technician pressed Call on a task), or that a
// task is closed. The pass is the SHA-256 of the key the call agent uses towards TaskManager, which TaskManager keeps.
// The pair goes to the end of the list, so this technician's next call reaches this customer; his older pairs stay,
// so those customers can still reach him. Pairs are dropped after 30 days.
if ($action === 'mask_set') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $auth = (string)($_POST['auth'] ?? '');
    if (strlen($auth) !== 64 || !hash_equals(hash('sha256', task_key()), strtolower($auth))) fail('Bad key.', 403);
    $tech = phone_digits($_POST['tech'] ?? ''); $cust = phone_digits($_POST['cust'] ?? '');
    if (!preg_match('~^[6-9]\d{9}$~', $tech) || !preg_match('~^[6-9]\d{9}$~', $cust) || $tech === $cust) fail('Send the technician and the customer mobile, 10 digits each.');
    $d = mask_data();
    $d['pairs'] = array_values(array_filter($d['pairs'], fn($p) => !(($p['tech'] ?? '') === $tech && ($p['cust'] ?? '') === $cust) && (int)($p['at'] ?? 0) > time() - 30 * 86400));
    if (empty($_POST['remove'])) $d['pairs'][] = ['id' => bin2hex(random_bytes(6)), 'tech' => $tech, 'cust' => $cust, 'note' => clean_line($_POST['note'] ?? '', 80), 'at' => time(), 'by' => 'taskmanager'];
    $d['pairs'] = array_slice($d['pairs'], -500);
    write_json('mask.json', $d);
    out(['ok' => true, 'on' => (bool)$d['on'], 'call' => OUT_FROM]);
}
// TaskManager's admin page "Masked calls" asks for the list of calls, and for one recording. Same pass as mask_set.
// Full numbers go out here: only TaskManager's server can ask, and it shows them to its admin alone.
if ($action === 'mask_list' || $action === 'mask_rec_get' || $action === 'mask_del') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $auth = (string)($_POST['auth'] ?? '');
    if (strlen($auth) !== 64 || !hash_equals(hash('sha256', task_key()), strtolower($auth))) fail('Bad key.', 403);
    if ($action === 'mask_rec_get') {
        $id = preg_replace('~[^a-f0-9]~', '', (string)($_POST['id'] ?? ''));
        $f = DATA_DIR . "/maskrec/$id.mp3";
        if ($id === '' || !is_file($f)) fail('This recording is not here any more.', 404);
        header('Content-Type: audio/mpeg'); header('Content-Length: ' . filesize($f));
        readfile($f); exit;
    }
    if ($action === 'mask_del') {   // the admin removed a call from the list: its line and its recording go, nothing else
        $id = preg_replace('~[^a-f0-9]~', '', (string)($_POST['id'] ?? ''));
        if ($id === '') fail('Which call?');
        $d = mask_data(); $n = count($d['log']);
        $d['log'] = array_values(array_filter($d['log'], fn($l) => ($l['id'] ?? '') !== $id));
        if (count($d['log']) === $n) fail('This call is not in the list any more.', 404);
        write_json('mask.json', $d);
        @unlink(DATA_DIR . "/maskrec/$id.mp3");
        out(['ok' => true]);
    }
    $d = mask_data(); $rows = [];
    foreach (array_slice(array_reverse($d['log']), 0, 200) as $l) {
        $byTech = ($l['who'] ?? '') === 'technician';
        $tech = $byTech ? (string)($l['from'] ?? '') : ((string)($l['fwd'] ?? '') !== '' && ($l['to2'] ?? '') !== '' ? (string)$l['to2'] : (($l['tech'] ?? '') !== '' ? (string)$l['tech'] : (empty($l['care']) ? (string)($l['to'] ?? '') : '')));
        $rows[] = ['id' => (string)($l['id'] ?? ''), 'at' => (int)($l['at'] ?? 0), 'who' => $byTech ? 'technician' : 'customer', 'tech' => $tech, 'cust' => $byTech ? (string)($l['to'] ?? '') : (string)($l['from'] ?? ''),
            'care' => !empty($l['care']), 'fwd' => (string)($l['fwd'] ?? ''), 'status' => (string)($l['status'] ?? ''), 'status2' => (string)($l['status2'] ?? ''), 'secs' => (int)($l['secs'] ?? 0), 'rec' => (int)($l['rec'] ?? 0), 'note' => (string)($l['note'] ?? '')];
    }
    out(['ok' => true, 'on' => (bool)$d['on'], 'calls' => $rows]);
}
// Vobiz reports how the connected call ended (answered, busy, no answer).
if ($action === 'mask_done') {
    $s = settings();
    if (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], (string)($_GET['key'] ?? ''))) fail('Bad key.', 403);
    $st = '';
    foreach ($_POST + $_GET as $k => $v) if (strtolower((string)$k) === 'dialstatus') $st = clean_line((string)$v, 20);
    $bleg = '';
    foreach ($_POST + $_GET as $k => $v) if (strtolower((string)$k) === 'dialbleguuid') $bleg = clean_line((string)$v, 80);
    $d = mask_data();
    // Customer Care did not take the call and the AI agent is answering it: make sure the Customer Care phone stops ringing.
    if ($bleg !== '' && $st !== 'completed' && empty($_GET['fwd'])) foreach ($d['log'] as $l0) if (($l0['id'] ?? '') === (string)($_GET['id'] ?? '') && !empty($l0['care'])) vobiz_api('DELETE', '/Call/' . rawurlencode($bleg) . '/');
    foreach ($d['log'] as &$l) if (($l['id'] ?? '') === (string)($_GET['id'] ?? '')) { if (!empty($_GET['fwd'])) $l['status2'] = $st !== '' ? $st : 'ended'; elseif ((string)($l['fwd'] ?? '') === '') $l['status'] = $st !== '' ? $st : 'ended'; }
    unset($l);
    // Customer Care pressed a key and its side has ended: the customer is now connected to that technician (once).
    $next = '';
    if (empty($_GET['fwd'])) { foreach ($d['log'] as &$l) if (($l['id'] ?? '') === (string)($_GET['id'] ?? '') && (string)($l['fwd'] ?? '') !== '' && empty($l['fwd_dialed']) && preg_match('~^[6-9]\d{9}$~', (string)($l['to2'] ?? ''))) { $l['fwd_dialed'] = 1; $next = (string)$l['to2']; } unset($l); }
    write_json('mask.json', $d);
    header('Content-Type: application/xml');
    $x = fn(string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_XML1);
    $fmusic = fn(string $i) => (!empty(mask_data()['music']) && mask_hello_file(false, 'tech')) ? ' dialMusic="' . $x(mask_url('mask_music', $i, '&w=tech')) . '"' : '';   // "connecting you to your technician", while the technician's phone rings
    echo '<?xml version="1.0" encoding="UTF-8"?><Response>' . ($next !== '' ? '<Dial callerId="' . $x(OUT_FROM) . '" timeout="40" timeLimit="1800"' . $fmusic((string)preg_replace('~[^a-f0-9]~', '', (string)$_GET['id'])) . ' action="' . $x(mask_url('mask_done', (string)preg_replace('~[^a-f0-9]~', '', (string)$_GET['id']), '&fwd=1')) . '" method="POST"><Number>+91' . $next . '</Number></Dial>' : '') . '<Hangup/></Response>';
    exit;
}

if ($action === 'phone_config') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $s = settings();
    $key = (string)($_POST['key'] ?? ''); $hk = (string)(($s['hs'] ?? [])['phone_key'] ?? '');
    set_biz($hk !== '' && hash_equals($hk, $key) ? 'hs' : '');   // each business has its own key in its Answer URL
    if (biz() === '' && (empty($s['phone_key']) || !hash_equals((string)$s['phone_key'], $key))) fail('Bad key.', 403);
    if (sarvam_key() === '') fail('Add your Sarvam API key in Settings first.');
    $from = phone_digits($_POST['from'] ?? '');
    if (biz() === 'hs') {   // Hamara Service: she only explains. No outgoing calls, no training by voice, no memory of earlier calls.
        $h = hs();
        $allowed = $h['phone_mode'] === 'all' || ($from !== '' && in_array($from, $h['phone_tests'], true));
        $greeting = $allowed ? call_greeting() : HS_BUSY;
        $call = ['id' => bin2hex(random_bytes(8)), 'started' => time(), 'last' => time(), 'voice' => $h['voice'], 'lang' => 'auto', 'biz' => 'hs',
            'live' => true, 'phone' => true, 'from' => $from, 'answered' => (bool)$allowed, 'turns' => [['who' => 'agent', 'text' => $greeting]]];
        call_save($call);
        $all = array_filter(read_json('live.json'), fn($r) => is_array($r) && ($r['exp'] ?? 0) > time());
        $tok = bin2hex(random_bytes(24));
        $all[$tok] = ['exp' => time() + 7200, 'call_id' => $call['id'], 'trainer' => false, 'biz' => 'hs'];
        write_json('live.json', $all);
        hs_set(['phone_last' => time()]);
        $pay = hs_payload();
        // The caller came through the call menu: she starts in the language chosen there and knows customer or provider.
        $ml = (string)($_POST['menu_lang'] ?? ''); $mw = (string)($_POST['menu_who'] ?? '');
        if ($allowed && isset(HSM_WHO[$mw])) { foreach ($pay['prompts'] as $l => $p0) $pay['prompts'][$l] = $p0 . "\n\n" . HSM_WHO[$mw]; $pay['prompt'] = $pay['prompts']['en']; }
        if ($allowed && isset(HS_LANGS[$ml]) && isset($pay['prompts'][$ml])) {
            if (isset(HSM_GREET[$ml])) { $greeting = HSM_GREET[$ml]; $call['turns'] = [['who' => 'agent', 'text' => $greeting]]; call_save($call); }
            $pay = ['lang' => $ml, 'lang_code' => HS_LANGS[$ml]['code'], 'voice' => $pay['voices'][$ml], 'prompt' => $pay['prompts'][$ml], 'lang_set' => true] + $pay;
        }
        out(['allowed' => $allowed, 'token' => $tok, 'greeting' => $greeting, 'call_id' => $call['id'], 'returning' => false] + $pay);
    }
    // An outgoing call she made (a renewal reminder): the customer has just picked up. "out" is the call list entry.
    $outId = (string)($_POST['out'] ?? ''); $entry = null;
    if ($outId !== '') {
        $od = out_data();
        $entry = $outId === 'test' ? ($od['test'] ?? null) : ($od['jobs'][$outId] ?? null);   // tm<number> = a call TaskManager asked for
        if (!is_array($entry) || ($entry['mobile'] ?? '') === '') fail('Unknown outgoing call.', 404);
        $from = (string)$entry['mobile'];           // the person on the line is the customer, not the number Vobiz shows as "from"
    }
    $trainer = !$entry && !empty($s['train_on']) && $from !== '' && in_array($from, (array)($s['train_nums'] ?? []), true);
    $allowed = $entry || $trainer || ($s['phone_mode'] ?? 'test') === 'all' || ($from !== '' && in_array($from, (array)($s['phone_tests'] ?? []), true));
    $lang = lang(); $voice = current_voice();
    $greeting = $entry ? out_line($entry) : ($allowed ? call_greeting() : ($lang === 'hi' ? BUSY_HI : BUSY_TE));
    $call = ['id' => bin2hex(random_bytes(8)), 'started' => time(), 'last' => time(), 'voice' => $voice, 'lang' => $lang,
        'live' => true, 'phone' => true, 'from' => $from, 'answered' => (bool)$allowed, 'turns' => [['who' => 'agent', 'text' => $greeting]]];
    if ($entry) {
        $many = (int)($entry['count'] ?? 1) > 1;
        $call['out'] = $outId === 'test' ? 'test' : ($many ? (int)$entry['count'] . ' vehicles' : (string)$entry['plate']);
        if (!$many) $call['vehicles'] = [(string)$entry['plate']];
        if (!empty($entry['job'])) $call['out_job'] = (int)$entry['job'];
    }
    call_save($call);
    $all = array_filter(read_json('live.json'), fn($r) => is_array($r) && ($r['exp'] ?? 0) > time());
    $tok = bin2hex(random_bytes(24));
    $all[$tok] = ['exp' => time() + 7200, 'call_id' => $call['id'], 'trainer' => $trainer];   // lets the server report this call's transcript
    write_json('live.json', $all);
    $s['phone_last'] = time();
    write_json('settings.json', $s);
    $pay = live_payload($lang, $trainer);
    $memory = $allowed && !$trainer && !$entry ? caller_memory($from, $call['id']) : '';   // an earlier call from this same number
    if ($entry) {   // what this call is, for anything she has to answer beyond the fixed lines
        $n = max(1, (int)($entry['count'] ?? 1));
        $pay['outbound'] = ['plate' => (string)$entry['plate']];
        if ($n > 1) $pay['outbound']['price'] = 'ఒక్కో vehicle కి ఒక సంవత్సరం renewal ఒక వెయ్యి రెండు వందల రూపాయలు. Renewal చేయమంటారా?';
        // a call TaskManager asked for: a yes makes TaskManager send the WhatsApp pay link at once
        if (!empty($entry['job'])) $pay['outbound']['yes'] = 'Thank you సర్. Payment link ఇప్పుడే మీ WhatsApp కి పంపిస్తున్నాము. Payment చేసిన వెంటనే renewal అవుతుంది.';
        $what = $n > 1 ? "their $n vehicles expires around " : "their vehicle {$entry['plate']} expires on ";
        $link = !empty($entry['job']) ? 'say the payment link is being sent to their WhatsApp now' : 'say our team will send the payment link on WhatsApp';
        $pay['prompt'] = (string)$pay['prompt'] . "\n\nThis call is different: YOU phoned this customer. It is an outgoing reminder call. They are an existing customer, and the GPS subscription of " . $what . date('j F Y', strtotime((string)$entry['expiry'])) . ". You have already told them this and asked whether they want to renew. Do not ask for the vehicle number and do not sell a new tracker. One year renewal is one thousand two hundred rupees for each vehicle. If they agree, $link. If they do not want it now, accept that politely and end. Keep every reply to one short sentence.";
    }
    if ($memory !== '') {   // with one language (Telugu only) there is no per-language list, only the one prompt
        foreach ((array)($pay['prompts'] ?? []) as $l => $x) $pay['prompts'][$l] = $x . "\n\n" . $memory;
        $pay['prompt'] = (string)$pay['prompt'] . "\n\n" . $memory;
    }
    out(['allowed' => $allowed, 'token' => $tok, 'greeting' => $greeting, 'call_id' => $call['id'], 'returning' => $memory !== ''] + $pay);
}

if (in_array($action, ['live_config', 'live_sync', 'live_rule', 'live_vehicle', 'live_place', 'live_verify', 'live_last4', 'live_book', 'out_result'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Bad request.', 400);
    $tok = (string)($_POST['token'] ?? '');
    $all = read_json('live.json');
    if (!preg_match('~^[a-f0-9]{48}$~', $tok) || !isset($all[$tok]) || ($all[$tok]['exp'] ?? 0) < time()) fail('Bad token.', 403);
    set_biz((string)($all[$tok]['biz'] ?? ''));
    if ($action === 'live_config') {
        if (!empty($all[$tok]['call_id'])) fail('Token already used.', 403);
        if (sarvam_key() === '') fail('Add your Sarvam API key in Settings first.');
        if (biz() === 'hs') {   // a Talk test for Hamara Service
            $greeting = call_greeting();
            $call = ['id' => bin2hex(random_bytes(8)), 'started' => time(), 'last' => time(), 'voice' => hs()['voice'], 'lang' => 'auto', 'biz' => 'hs',
                'live' => true, 'turns' => [['who' => 'agent', 'text' => $greeting]]];
            call_save($call);
            $all[$tok]['call_id'] = $call['id']; $all[$tok]['trainer'] = false;
            write_json('live.json', $all);
            out(['greeting' => $greeting, 'call_id' => $call['id']] + hs_payload());
        }
        $lang = lang(); $voice = current_voice(); $greeting = call_greeting();
        $call = ['id' => bin2hex(random_bytes(8)), 'started' => time(), 'last' => time(), 'voice' => $voice, 'lang' => $lang,
            'live' => true, 'turns' => [['who' => 'agent', 'text' => $greeting]]];
        call_save($call);
        $trainer = !empty(settings()['train_on']);   // a Talk test is made by the logged-in admin
        $all[$tok]['call_id'] = $call['id'];
        $all[$tok]['trainer'] = $trainer;
        write_json('live.json', $all);
        out(['greeting' => $greeting, 'call_id' => $call['id']] + live_payload($lang, $trainer));
    }
    if ($action === 'live_place') {   // the caller said where the vehicle is: is it inside the service area?
        if (empty($all[$tok]['call_id'])) fail('Bad token.', 403);
        $n = (int)($all[$tok]['places'] ?? 0);
        if ($n >= 6) fail('Too many checks on this call.', 429);
        $all[$tok]['places'] = $n + 1;
        write_json('live.json', $all);
        $r = area_check((string)($_POST['place'] ?? ''));
        out(['status' => $r['status'], 'text' => area_result_text($r), 'fact' => area_result_fact($r)]);
    }
    if ($action === 'live_vehicle') {   // the caller confirmed a vehicle number: look it up on the GPS servers
        if (empty($all[$tok]['call_id'])) fail('Bad token.', 403);
        $n = (int)($all[$tok]['lookups'] ?? 0);
        if ($n >= 6) fail('Too many checks on this call.', 429);
        $all[$tok]['lookups'] = $n + 1;
        write_json('live.json', $all);
        session_write_close();
        $r = gps_find((string)($_POST['number'] ?? ''));
        if (($c = call_find((string)$all[$tok]['call_id'])) && ($r['number'] ?? '') !== '' && empty($r['near'])) {   // remembered for the next call from this number
            $c['vehicles'] = array_values(array_unique(array_merge((array)($c['vehicles'] ?? []), [$r['status'] === 'found' ? $r['plate'] : $r['number']])));
            call_save($c);
        }
        $why = in_array($_POST['why'] ?? '', ['renew', 'trouble', 'missing'], true) ? $_POST['why'] : '';
        // Anything beyond the expiry date (online or offline, last signal, location) is told only to the owner. The
        // owner is known by the mobile number saved for the vehicle: the number they are calling from, or one they say.
        $found = $r['status'] === 'found' && empty($r['near']);
        // Mobile check paused: a validity or renewal call gets the expiry date only; nothing else about the vehicle is given out.
        if (!VERIFY_ON) {
            if (!empty($_POST['script']) && $r['status'] === 'none') out(['status' => 'none', 'near' => false, 'text' => '', 'fact' => '', 'data' => ['state' => 'none']]);
            if ($found && $why !== 'renew' && $why !== '') out(['status' => 'found, status not shared', 'near' => false, 'plate' => '', 'text' => "The check is done. " . NO_STATUS . ($why === 'missing' ? ' straight away.' : '.'), 'fact' => '', 'data' => ['state' => 'noted']]);
            if (!$found && $r['status'] === 'none' && in_array($why, ['trouble', 'missing'], true)) out(['status' => 'none, not shared', 'near' => false, 'plate' => '', 'text' => "The check is done. " . NO_STATUS . ($why === 'missing' ? ' straight away.' : '.'), 'fact' => '', 'data' => ['state' => 'noted']]);
            $data = $found ? ['state' => 'ok', 'plate' => (string)$r['plate'], 'online' => false, 'off_hours' => null, 'last_ts' => 0, 'expiry' => (string)($r['expiry'] ?? ''), 'days' => ($r['expiry'] ?? '') !== '' ? (int)$r['days'] : null]
                : (!empty($r['near']) ? ['state' => 'near', 'plate' => (string)$r['plate']] : ['state' => $r['status'] === 'none' ? 'none' : 'down']);
            out(['status' => $r['status'], 'near' => !empty($r['near']), 'plate' => !empty($r['near']) ? (string)$r['plate'] : '', 'text' => gps_result_text($r, $why, false), 'fact' => gps_result_fact($r, false), 'data' => $data]);
        }
        $direct = false;
        if ($found && !$r['phones']) { $r['phones'] = gps_more_phones($r); $direct = (bool)$r['phones']; }   // not in the list: read the vehicle's own page
        $key = $found ? $r['plate'] : (string)($r['number'] ?? '');
        $all = read_json('live.json');
        $ver = $found && (in_array($key, (array)($all[$tok]['verified'] ?? []), true) || (($f = phone10((string)(($c ?: [])['from'] ?? ''))) !== '' && in_array($f, $r['phones'], true)));
        if ($ver && !in_array($key, (array)($all[$tok]['verified'] ?? []), true)) { $all[$tok]['verified'][] = $key; write_json('live.json', $all); }
        // The fixed-script flow asks for the full number again when it is not found (it is usually misheard), so it is told plainly.
        if (!empty($_POST['script']) && $r['status'] === 'none') out(['status' => 'none', 'near' => false, 'text' => '', 'fact' => '', 'data' => ['state' => 'none']]);
        // A complaint or a missing vehicle: she may not even say whether the number is in our records until verified.
        if (!$ver && in_array($why, ['trouble', 'missing'], true) && in_array($r['status'], ['found', 'none'], true) && empty($r['near'])) {
            $all[$tok]['pending'] = ['number' => (string)($r['number'] ?? ''), 'why' => $why, 'tries' => 0];
            write_json('live.json', $all);
            out(['status' => 'verify', 'near' => false, 'text' => 'The check is done. ' . VERIFY_ASK, 'fact' => '', 'data' => ['state' => 'verify']]);
        }
        if (!$ver && $found) { $all[$tok]['pending'] = ['number' => (string)$r['number'], 'why' => $why, 'tries' => 0]; write_json('live.json', $all); }
        if ($found && ($cc = call_find((string)$all[$tok]['call_id']))) {   // a plain note for the Call history page
            $cc['verify_note'] = "Vehicle {$r['plate']} found; customer mobiles saved on it: " . (count($r['phones']) ? count($r['phones']) . ' (ending ' . implode(', ', array_map(fn($n) => substr($n, -4), $r['phones'])) . ')' . ($direct ? ', read from the vehicle\'s own page' : '') : 'none, in the list and on the vehicle\'s own page') . '. '
                . ($ver ? 'Verified: the caller was phoning from a saved mobile, or was verified earlier on this call.' : 'The caller was not phoning from a saved mobile.');
            call_save($cc);
        }
        // For the fixed-script flow: plain values. Nothing about the vehicle's status leaves here until the owner is verified.
        $data = $ver ? gps_data($r) : ($found ? ['state' => 'verify'] : (!empty($r['near']) ? ['state' => 'near', 'plate' => (string)$r['plate']] : ['state' => $r['status'] === 'none' ? 'none' : 'down']));
        out(['status' => $r['status'] . ($ver ? ' verified' : ''), 'near' => !empty($r['near']), 'plate' => !empty($r['near']) ? (string)$r['plate'] : '', 'text' => gps_result_text($r, $why, $ver), 'fact' => gps_result_fact($r, $ver), 'data' => $data]);
    }
    if ($action === 'out_result') {   // how the customer answered the renewal question
        if (empty($all[$tok]['call_id'])) fail('Bad token.', 403);
        session_write_close();
        $res = in_array($_POST['result'] ?? '', ['yes', 'later', 'wrong', 'unclear'], true) ? $_POST['result'] : 'unclear';
        $c = call_find((string)$all[$tok]['call_id']);
        if (!$c || ($c['out'] ?? '') === '') fail('Not an outgoing call.', 400);
        $c['out_result'] = $res; call_save($c);
        if (!empty($c['out_job'])) tm_call_result((int)$c['out_job'], $res);   // TaskManager keeps the list; a yes sends the WhatsApp pay link
        out(['ok' => true]);
    }
    if ($action === 'live_book') {   // she has the name and place for a booking: make the task now, so she can say its number
        if (empty($all[$tok]['call_id'])) fail('Bad token.', 403);
        if (!empty($all[$tok]['booked'])) out(['status' => 'already', 'text' => 'The booking for this call is already made: ' . $all[$tok]['booked'] . ' Do not make another one.']);
        session_write_close();
        $c = call_find((string)$all[$tok]['call_id']);
        $soft = 'Say that the booking is noted and that our team will call them with the booking ID. Do not say any booking ID yourself.';
        $why = function (string $note) use (&$c) { if ($c && ($c2 = call_find((string)$c['id']))) { $c2['book_note'] = $note; call_save($c2); } };   // shown on the Call history page
        if (!$c || empty($c['phone'])) { $why('No task: this was a test inside the dashboard, not a phone call.'); out(['status' => 'test', 'text' => "This is a test inside the dashboard, so no real booking is made and there is no booking ID. $soft"]); }
        $from = phone10((string)($c['from'] ?? ''));
        if ($from === '') { $why('No task: the caller\'s number was hidden.'); out(['status' => 'no number', 'text' => "The caller's number is hidden, so the booking could not be numbered. Ask for a mobile number our team can call. $soft"]); }
        $name = clean_line($_POST['name'] ?? '', 150); $place = clean_line($_POST['location'] ?? '', 200);
        $product = clean_line($_POST['product'] ?? '', 120); $when = clean_line($_POST['when'] ?? '', 60);
        $x = ['type' => 'new', 'name' => $name, 'location' => $place, 'vehicle' => '', 'product' => $product];
        $r = http_post(TASK_URL, [], ['key' => task_key(), 'type' => 'new', 'phone' => $from, 'call_id' => (string)$c['id'], 'name' => $name, 'location' => $place, 'product' => $product,
            'summary' => 'Booking taken by the AI call agent during the call.' . ($when !== '' ? " Customer wants it: $when." : ''), 'suggest' => tech_suggest($place), 'todo' => task_todo($x)], 20);
        if ($r['code'] !== 200 || empty($r['data']['task_id'])) {
            $err = (string)($r['data']['error'] ?? ($r['err'] ?: 'no answer'));
            $why("No task: TaskManager answered {$r['code']}: $err");
            out(['status' => "failed {$r['code']}: $err", 'text' => "The booking could not be given a number just now. $soft"]);
        }
        $id = (string)$r['data']['task_id'];
        $text = 'The booking is created. The booking ID is ' . say_task_id($id) . '. Tell the customer the booking ID exactly in those words, once, slowly. Then say once that our team will call them to confirm the time. Do not promise that a technician will come today or at any time, and do not say whether their place is in our service area unless a place check said so.';
        $all = read_json('live.json'); $all[$tok]['booked'] = $text; write_json('live.json', $all);
        if ($c2 = call_find((string)$c['id'])) { $c2['task_id'] = $id; $c2['book_note'] = "Task $id created and its number told to the caller."; call_save($c2); }
        out(['status' => 'booked ' . $id, 'text' => $text, 'id' => $id, 'say' => say_task_id($id)]);
    }
    if ($action === 'live_last4') {   // fixed-script flow: the caller said the last four digits of the vehicle number
        if (empty($all[$tok]['call_id'])) fail('Bad token.', 403);
        $n = (int)($all[$tok]['lookups'] ?? 0);
        if ($n >= 8) fail('Too many checks on this call.', 429);
        $all[$tok]['lookups'] = $n + 1;
        $d4 = substr(preg_replace('~\D~', '', (string)($_POST['last4'] ?? '')), -4);
        $why = in_array($_POST['why'] ?? '', ['renew', 'trouble'], true) ? $_POST['why'] : 'trouble';
        $all[$tok]['pending'] = ['last4' => $d4, 'why' => $why, 'tries' => 0];
        write_json('live.json', $all);
        session_write_close();
        $found = gps_last4($d4);
        // A plain note for the Call history page, so the owner can see why a caller was or was not verified.
        $withMobile = count(array_filter($found['list'], fn($e) => !empty($e[7])));
        $bad = [];
        foreach ((array)(read_json('gps.json')['servers'] ?? []) as $sid => $sv) if (is_array($sv) && !in_array($sv['state'] ?? '', ['ok', 'nokey'], true)) $bad[] = "server $sid could not be read just now (" . ($sv['state'] ?? '?') . '), its older list was used';
        $vnote = "Last four digits $d4: " . count($found['list']) . ' vehicle' . (count($found['list']) === 1 ? '' : 's') . ' found' . ($found['list'] ? ", a customer mobile is saved on $withMobile of them" : '') . ($bad ? '; ' . implode('; ', $bad) : '') . '.';
        $note = function (string $more) use (&$all, $tok, $vnote) { if ($cc = call_find((string)$all[$tok]['call_id'])) { $cc['verify_note'] = trim($vnote . ' ' . $more); call_save($cc); } };
        if ($found['state'] !== 'found') $note('');
        if ($found['state'] !== 'found') out(['status' => 'last4 ' . $found['state'], 'data' => ['state' => $found['state']]]);
        // Calling from the mobile number saved for one of these vehicles: that is their vehicle, and they are verified.
        $c = call_find((string)$all[$tok]['call_id']);
        $r = gps_pick($found['list'], phone10((string)(($c ?: [])['from'] ?? '')));
        if (!$r) $note('The caller was not phoning from a saved mobile, so she asked for the registered mobile.');
        else $note('Verified: the caller was phoning from the mobile saved for ' . $r['plate'] . '.');
        if (!$r) out(['status' => 'last4 found ' . count($found['list']) . ' (' . count(array_filter($found['list'], fn($e) => !empty($e[7]))) . ' with a customer mobile saved), verify', 'data' => ['state' => 'verify']]);
        $all = read_json('live.json');
        $all[$tok]['verified'][] = $r['plate']; unset($all[$tok]['pending']);
        write_json('live.json', $all);
        if ($c) { $c['vehicles'] = array_values(array_unique(array_merge((array)($c['vehicles'] ?? []), [$r['plate']]))); call_save($c); }
        out(['status' => 'last4 verified by caller number', 'fact' => gps_result_fact($r, true), 'data' => gps_data($r)]);
    }
    if ($action === 'live_verify') {   // the caller said the mobile number registered for the vehicle
        $p = (array)($all[$tok]['pending'] ?? []);
        $no = 'Do not tell the caller anything about the vehicle, not even whether it is in our records.';
        if (empty($p['number']) && empty($p['last4'])) out(['status' => 'nothing', 'text' => "No vehicle is waiting to be verified. $no Ask for the full vehicle number first.", 'fact' => '']);
        $tries = (int)($p['tries'] ?? 0) + 1;
        $all[$tok]['pending']['tries'] = $tries;
        write_json('live.json', $all);
        session_write_close();
        $said = phone10((string)($_POST['phone'] ?? ''));
        if (isset($p['last4'])) {   // asked by the last four digits: the mobile number picks the vehicle among those that end with them
            $r = $tries <= 3 ? gps_pick(gps_last4((string)$p['last4'])['list'], $said) : null;
            if ($cc = call_find((string)$all[$tok]['call_id'])) {
                $cc['verify_note'] = trim(($cc['verify_note'] ?? '') . ' Mobile said' . ($said !== '' ? ' (ending ' . substr($said, -4) . ')' : ' (not ten digits)') . ($r ? ': matched ' . $r['plate'] . ', verified.' : ': no match.'));
                call_save($cc);
            }
            if ($r) {
                $all = read_json('live.json');
                $all[$tok]['verified'][] = $r['plate']; unset($all[$tok]['pending']);
                write_json('live.json', $all);
                if ($c = call_find((string)$all[$tok]['call_id'])) { $c['vehicles'] = array_values(array_unique(array_merge((array)($c['vehicles'] ?? []), [$r['plate']]))); call_save($c); }
                out(['status' => 'verified', 'text' => '', 'fact' => gps_result_fact($r, true), 'data' => gps_data($r)]);
            }
            out(['status' => 'no match', 'text' => "The details could not be verified. $no Say politely that our team will check and call them back.", 'fact' => '', 'data' => ['state' => 'nomatch', 'final' => $tries >= 2]]);
        }
        $r = $tries <= 3 ? gps_find((string)$p['number']) : ['status' => 'none'];
        $why = in_array($_POST['why'] ?? '', ['renew', 'trouble', 'missing'], true) ? $_POST['why'] : (string)($p['why'] ?? '');
        if ($why === 'renew') $why = (string)($p['why'] ?? '') ?: 'trouble';   // they were asked to verify, so it is not about validity only
        if ($r['status'] === 'found' && empty($r['near']) && !$r['phones']) $r['phones'] = gps_more_phones($r);
        $hit = $said !== '' && $r['status'] === 'found' && empty($r['near']) && in_array($said, $r['phones'], true);
        if ($cc = call_find((string)$all[$tok]['call_id'])) {
            $cc['verify_note'] = trim(($cc['verify_note'] ?? '') . ' Mobile said' . ($said !== '' ? ' (ending ' . substr($said, -4) . ')' : ' (not ten digits)') . ($hit ? ': matched, verified.' : ': no match.'));
            call_save($cc);
        }
        if ($hit) {
            $all = read_json('live.json');
            $all[$tok]['verified'][] = $r['plate']; unset($all[$tok]['pending']);
            write_json('live.json', $all);
            out(['status' => 'verified', 'text' => "The mobile number matches: the caller is verified as the owner of vehicle {$r['plate']}. Do not say the mobile number back.\n" . gps_facts($r, $why, true), 'fact' => gps_result_fact($r, true), 'data' => gps_data($r)]);
        }
        if ($tries < 2) out(['status' => 'no match', 'text' => "The details could not be verified with that mobile number. $no Say that the number did not match and ask them, once more, to tell the mobile number that was given when the GPS was installed. When they tell it, check it with the PHONE tag again.", 'fact' => '', 'data' => ['state' => 'nomatch', 'final' => false]]);
        out(['status' => 'no match', 'text' => "The details could not be verified. $no Say politely that you could not verify the details, so for security you cannot share vehicle information on this call, and that our team will check and call them back. Do not ask for the number again.", 'fact' => '', 'data' => ['state' => 'nomatch', 'final' => true]]);
    }    if ($action === 'live_rule') {   // she was taught something on a call and the owner said yes
        if (empty($all[$tok]['trainer'])) fail('This call cannot teach her.', 403);
        $rule = clean_line($_POST['rule'] ?? '', 300);
        if ($rule === '') fail('Empty rule.');
        $t = read_json(train_file());
        $rules = array_values(array_filter((array)($t['rules'] ?? []), 'is_string'));
        if (!in_array($rule, $rules, true)) {
            if (count($rules) >= 40) fail('The rule list is full.');
            $rules[] = $rule;
            $t['rules'] = $rules;
            $t['learned'][$rule] = time();
            write_json(train_file(), $t);
        }
        out(['ok' => true]);
    }
    $call = call_find((string)($all[$tok]['call_id'] ?? ''));
    if (!$call) fail('Call not found.', 404);
    $turns = [];
    foreach ((array)json_decode((string)($_POST['turns'] ?? '[]'), true) as $t) {
        if (!is_array($t)) continue;
        $text = clean_line($t['text'] ?? '', 1000);
        if ($text === '') continue;
        $row = ['who' => ($t['who'] ?? '') === 'agent' ? 'agent' : 'caller', 'text' => $text];
        $old = $call['turns'][count($turns)] ?? null;          // keep a "marked wrong" already made on this line
        if ($old && !empty($old['flagged']) && $old['text'] === $text) $row['flagged'] = true;
        $turns[] = $row;
    }
    if ($turns) $call['turns'] = array_slice($turns, 0, 200);
    $call['last'] = time();
    if (($_POST['ended'] ?? '') === '1' && empty($call['ended'])) $call['ended'] = time();
    if ((int)($_POST['rec_secs'] ?? 0) > 0) $call['rec'] = (int)$_POST['rec_secs'];   // the call server kept a recording
    // A real phone call has ended: understand it, raise a task if the team has work, and email the team, once.
    // The owner's own training calls are left out. The call server gets its answer first; the rest takes a few seconds.
    $wrap = !empty($call['ended']) && !empty($call['phone']) && empty($call['mailed']) && empty($all[$tok]['trainer']) && ($call['biz'] ?? '') === '';   // Hamara Service calls: no task, no email
    if ($wrap) $call['mailed'] = 2;   // being done
    call_save($call);
    if (!$wrap) out(['ok' => true]);
    ignore_user_abort(true); @set_time_limit(90);
    $body = json_encode(['ok' => true]);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('Content-Length: ' . strlen($body)); header('Connection: close');
    echo $body;
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    else { while (ob_get_level()) ob_end_flush(); flush(); }
    $keep = call_wrap($call);
    $fresh = call_find($call['id']) ?: $call;
    call_save($keep + $fresh);
    exit;
}

if (!logged_in()) fail('Log in first.', 401);

// ---------- admin actions ----------
function need_key(): void {
    session_write_close();
    if (sarvam_key() === '') fail('Add your Sarvam API key in Settings first.');
}

function current_voice(): string {
    $list = voices_for(lang());   // each language remembers its own voice
    $v = (string)(settings()[lang() === 'hi' ? 'voice_hi' : 'voice'] ?? '');
    return in_array($v, $list, true) ? $v : $list[0];
}

function open_call(): array {
    $c = call_find((string)($_POST['call_id'] ?? ''));
    if (!$c) fail('Call not found.', 404);
    if (!empty($c['ended'])) fail('This call has ended.');
    return $c;
}

switch ($action) {

case 'logout':
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);

case 'overview':
    $all = array_values(array_filter(calls_all(), fn($c) => ($c['biz'] ?? '') === biz()));   // each business sees its own calls
    $today = date('Y-m-d');
    $count = 0; $secs = 0;
    foreach ($all as $c) {
        if (date('Y-m-d', $c['started']) !== $today) continue;
        $count++;
        $secs += call_summary($c)['seconds'];
    }
    out([
        'has_key' => sarvam_key() !== '',
        'key_hint' => sarvam_key() !== '' ? substr(sarvam_key(), -4) : '',
        'voice' => biz() === 'hs' ? hs()['voice'] : current_voice(),
        'voices' => biz() === 'hs' ? hs_voices() : voices_for(lang()),
        'lang' => biz() === 'hs' ? 'auto' : lang(),
        'biz' => biz(),
        'stats' => ['calls' => $count, 'leads' => 0, 'staff' => 0, 'avg_seconds' => $count ? (int)round($secs / $count) : 0],
        'calls' => array_map('call_summary', array_slice($all, 0, 50)),
        'server_old' => (int)(read_json('server.json')['v'] ?? 0) < LIVE_VERSION,   // the VPS still runs an older call server
    ]);

case 'save_settings':
    $s = settings();
    $key = trim((string)($_POST['sarvam_key'] ?? ''));
    if ($key !== '') $s['sarvam_key'] = $key;
    if (biz() === 'hs' && in_array((string)($_POST['voice'] ?? ''), hs_voices(), true)) { $s['hs'] = ['voice' => (string)$_POST['voice']] + (array)($s['hs'] ?? []); $_POST['voice'] = ''; }
    $lang = (string)($_POST['lang'] ?? '');
    if (isset(LANGS[$lang])) $s['lang'] = $lang;
    $cur = isset(LANGS[$s['lang'] ?? '']) ? $s['lang'] : 'te';
    $voice = (string)($_POST['voice'] ?? '');
    if (in_array($voice, voices_for($cur), true)) $s[$cur === 'hi' ? 'voice_hi' : 'voice'] = $voice;
    $pw = (string)($_POST['password'] ?? '');
    if ($pw !== '') {
        if (strlen($pw) < 8) fail('Use a password of at least 8 characters.');
        $s['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
    }
    write_json('settings.json', $s);
    out(['ok' => true]);

case 'phone_get':
    if (biz() === 'hs') { if (hs()['phone_key'] === '') hs_set(['phone_key' => bin2hex(random_bytes(16))]); out(phone_view([])); }
    $s = settings();
    if (empty($s['phone_key'])) { $s['phone_key'] = bin2hex(random_bytes(16)); write_json('settings.json', $s); }
    out(phone_view($s));

case 'phone_newkey':   // the old address stops working at once
    if (biz() === 'hs') { hs_set(['phone_key' => bin2hex(random_bytes(16))]); out(phone_view([])); }
    $s = settings();
    $s['phone_key'] = bin2hex(random_bytes(16));
    write_json('settings.json', $s);
    out(phone_view($s));

case 'phone_save':
    $s = settings();
    $s['phone_mode'] = ($_POST['mode'] ?? '') === 'all' ? 'all' : 'test';
    $tests = [];
    foreach (preg_split('~[\r\n,]+~', (string)($_POST['tests'] ?? '')) as $line) {
        $n = phone_digits($line);
        if (strlen($n) === 10 && !in_array($n, $tests, true)) $tests[] = $n;
    }
    if (biz() === 'hs') { hs_set(['phone_mode' => $s['phone_mode'], 'phone_tests' => array_slice($tests, 0, 20)]); out(phone_view([])); }
    $s['phone_tests'] = array_slice($tests, 0, 20);
    write_json('settings.json', $s);
    out(phone_view($s));

case 'live_token':   // a one-time pass for the browser to open a call on the live call server
    need_key();
    $all = array_filter(read_json('live.json'), fn($r) => is_array($r) && ($r['exp'] ?? 0) > time());
    $tok = bin2hex(random_bytes(24));
    $all[$tok] = ['exp' => time() + 7200, 'biz' => biz()];
    write_json('live.json', $all);
    out(['url' => LIVE_URL, 'token' => $tok]);

case 'call_start':
    need_key();
    $voice = current_voice();
    $typed = ($_POST['mode'] ?? '') === 'type';
    $lang = lang();
    $greeting = call_greeting();
    $audio = null;
    if (!$typed || ($_POST['speak'] ?? '') === '1') {
        $tts = sarvam_tts($greeting, $voice, $lang);
        if (isset($tts['error'])) fail($tts['error'], 502);
        $audio = $tts['audio'];
    }
    $call = [
        'id' => bin2hex(random_bytes(8)),
        'started' => time(),
        'last' => time(),
        'voice' => $voice,
        'lang' => $lang,
        'typed' => $typed,
        'turns' => [['who' => 'agent', 'text' => $greeting]],
    ];
    call_save($call);
    out(['call_id' => $call['id'], 'text' => $greeting, 'audio' => $audio]);

case 'call_turn':
    need_key();
    $call = open_call();
    $f = $_FILES['audio'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('No audio received.');
    if ($f['size'] > 2 * 1024 * 1024) fail('That recording is too long.');
    if (file_get_contents($f['tmp_name'], false, null, 0, 4) !== 'RIFF') fail('Audio must be WAV.');

    $t0 = microtime(true);
    $stt = sarvam_stt($f['tmp_name']);
    $t1 = microtime(true);
    if (isset($stt['error'])) fail($stt['error'], 502);
    if ($stt['text'] === '') out(['heard' => '', 'reply' => null]);

    $call['turns'][] = ['who' => 'caller', 'text' => $stt['text']];
    $chat = sarvam_chat($call['turns'], $call['lang'] ?? 'te');
    $t2 = microtime(true);
    if (isset($chat['error'])) fail($chat['error'], 502);
    $tts = sarvam_tts($chat['text'], $call['voice'], $call['lang'] ?? 'te');
    $t3 = microtime(true);
    if (isset($tts['error'])) fail($tts['error'], 502);

    $call['turns'][] = ['who' => 'agent', 'text' => $chat['text']];
    $call['last'] = time();
    call_save($call);
    out(['heard' => $stt['text'], 'reply' => $chat['text'], 'audio' => $tts['audio'], 'turn' => count($call['turns']) - 1,
        'ms' => ['hear' => (int)(($t1 - $t0) * 1000), 'think' => (int)(($t2 - $t1) * 1000), 'speak' => (int)(($t3 - $t2) * 1000)]]);

case 'call_text':   // the caller's line typed instead of spoken
    need_key();
    $call = open_call();
    $text = clean_line($_POST['text'] ?? '', 500);
    if ($text === '') fail('Type something first.');
    $call['turns'][] = ['who' => 'caller', 'text' => $text, 'typed' => true];
    $t1 = microtime(true);
    $chat = sarvam_chat($call['turns'], $call['lang'] ?? 'te');
    $t2 = microtime(true);
    if (isset($chat['error'])) fail($chat['error'], 502);
    $audio = null;
    if (($_POST['speak'] ?? '') === '1') {
        $tts = sarvam_tts($chat['text'], $call['voice'], $call['lang'] ?? 'te');
        if (isset($tts['error'])) fail($tts['error'], 502);
        $audio = $tts['audio'];
    }
    $t3 = microtime(true);
    $call['turns'][] = ['who' => 'agent', 'text' => $chat['text']];
    $call['last'] = time();
    call_save($call);
    out(['reply' => $chat['text'], 'audio' => $audio, 'turn' => count($call['turns']) - 1,
        'ms' => ['hear' => 0, 'think' => (int)(($t2 - $t1) * 1000), 'speak' => (int)(($t3 - $t2) * 1000)]]);

case 'call_end':
    $call = open_call();
    $call['ended'] = time();
    call_save($call);
    out(['ok' => true]);

case 'call_flag':   // mark one of her replies as wrong; it then waits in Training for the right answer
    $call = call_find((string)($_POST['call_id'] ?? ''));
    if (!$call) fail('Call not found.', 404);
    $i = (int)($_POST['turn'] ?? -1);
    if (!isset($call['turns'][$i]) || $call['turns'][$i]['who'] !== 'agent') fail('Reply not found.', 404);
    if (empty($call['turns'][$i]['flagged'])) {
        $call['turns'][$i]['flagged'] = true;
        $call['flagged'] = true;
        call_save($call);
        $q = '';
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($call['turns'][$j]['who'] === 'caller') { $q = $call['turns'][$j]['text']; break; }
        }
        $t = read_json(train_file());
        $t['corrections'][] = ['id' => bin2hex(random_bytes(6)), 'q' => $q, 'said' => $call['turns'][$i]['text'], 'created' => time()];
        $t['corrections'] = array_slice($t['corrections'], -100);
        write_json(train_file(), $t);
    }
    out(['ok' => true]);

case 'know_get':
    $h = hs();
    out(['know' => $h['know'], 'own' => $h['know_own']]);

case 'know_save':   // empty brings back the text made from the website
    $k = trim(str_replace("\r", '', mb_substr((string)($_POST['know'] ?? ''), 0, 12000)));
    hs_set(['know' => $k === trim(HS_KNOW) ? '' : $k]);
    $h = hs();
    out(['know' => $h['know'], 'own' => $h['know_own']]);

case 'training_get':
    out(training());

case 'training_save':
    $rules = []; $examples = [];
    foreach ((array)json_decode((string)($_POST['rules'] ?? '[]'), true) as $r) {
        $r = clean_line(is_string($r) ? $r : '', 300);
        if ($r !== '') $rules[] = $r;
    }
    foreach ((array)json_decode((string)($_POST['examples'] ?? '[]'), true) as $e) {
        if (!is_array($e)) continue;
        $q = clean_line($e['q'] ?? '', 300); $a = clean_line($e['a'] ?? '', 500);
        if ($q !== '' && $a !== '') $examples[] = ['q' => $q, 'a' => $a];
    }
    $t = read_json(train_file());
    $t[biz() !== 'hs' && lang() === 'hi' ? 'greeting_hi' : 'greeting'] = clean_line($_POST['greeting'] ?? '', 400);
    $t['rules'] = array_slice($rules, 0, 40);
    $t['examples'] = array_slice($examples, 0, 60);
    $t['learned'] = array_intersect_key((array)($t['learned'] ?? []), array_flip($t['rules']));   // forget labels of removed rules
    write_json(train_file(), $t);
    out(training());

case 'train_save':   // who may teach her by voice
    $s = settings();
    $s['train_on'] = ($_POST['on'] ?? '') === '1';
    $nums = [];
    foreach (preg_split('~[\r\n,]+~', (string)($_POST['nums'] ?? '')) as $line) {
        $n = phone_digits($line);
        if (strlen($n) === 10 && !in_array($n, $nums, true)) $nums[] = $n;
    }
    $s['train_nums'] = array_slice($nums, 0, 10);
    write_json('settings.json', $s);
    out(training());

case 'out_get':
    out(out_view());

case 'mask_get':
    out(mask_view());

case 'hsx_get':
    out(hsx_view());
case 'hsx_save': {   // masked calls test on or off
    $on = !empty($_POST['on']);
    if ($on && (string)(hs()['phone_key'] ?? '') === '') fail('First set up the Hamara Service phone line on the Phone line page.');
    if ($on) { @set_time_limit(120); foreach (HSX_SAY as $mk => $x0) hsx_file($mk, true); }   // her voice for every sentence, so the first call does not wait
    $d = hsx_data(); $d['on'] = $on; write_json('hsmask.json', $d);
    out(hsx_view());
}
case 'hsx_add': {
    $pv = phone_digits($_POST['prov'] ?? ''); $cu = phone_digits($_POST['cust'] ?? '');
    if (!preg_match('~^[6-9]\d{9}$~', $pv)) fail('Provider mobile: type a 10 digit mobile number.');
    if (!preg_match('~^[6-9]\d{9}$~', $cu)) fail('Customer mobile: type a 10 digit mobile number.');
    if ($pv === $cu) fail('The provider and the customer must be two different numbers.');
    $d = hsx_data();
    $d['pairs'] = array_values(array_filter($d['pairs'], fn($p) => !(($p['prov'] ?? '') === $pv && ($p['cust'] ?? '') === $cu)));
    $d['pairs'][] = ['id' => bin2hex(random_bytes(5)), 'prov' => $pv, 'cust' => $cu, 'note' => clean_line((string)($_POST['note'] ?? ''), 60), 'at' => time()];
    $d['pairs'] = array_slice($d['pairs'], -50);
    write_json('hsmask.json', $d);
    out(hsx_view());
}
case 'hsx_remove': {
    $id = (string)($_POST['id'] ?? ''); $d = hsx_data();
    $d['pairs'] = array_values(array_filter($d['pairs'], fn($p) => ($p['id'] ?? '') !== $id));
    write_json('hsmask.json', $d);
    out(hsx_view());
}
case 'hsx_del': {   // remove one call and its recording
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_POST['id'] ?? '')); $d = hsx_data();
    $d['log'] = array_values(array_filter($d['log'], fn($l) => ($l['id'] ?? '') !== $id));
    write_json('hsmask.json', $d);
    if ($id !== '') @unlink(DATA_DIR . "/hsrec/$id.mp3");
    out(hsx_view());
}
case 'hsx_audio': {   // play one recording (logged-in owner only)
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    $f = DATA_DIR . "/hsrec/$id.mp3";
    if ($id === '' || !is_file($f)) fail('This recording is not here any more.', 404);
    header('Content-Type: audio/mpeg'); header('Content-Length: ' . filesize($f)); header('Cache-Control: private, max-age=3600');
    readfile($f);
    exit;
}

case 'hsm_get':
    out(hsm_view());
case 'hsm_save': {   // call menu on or off
    $on = !empty($_POST['on']);
    if ($on) {
        if ((string)(hs()['phone_key'] ?? '') === '') fail('First set up the Hamara Service phone line on the Phone line page.');
        @set_time_limit(120);
        if (hsm_make_all() > 0) fail('Her voice for the menu could not be made just now. Check the Sarvam key and balance, then press Turn on again.');
    }
    $d = hsm_data(); $d['on'] = $on; write_json('hsmenu.json', $d);
    out(hsm_view());
}
case 'hsm_tell': {   // say the caller's choice to the team before connecting: on or off
    $d = hsm_data(); $d['tell'] = !empty($_POST['on']); write_json('hsmenu.json', $d);
    out(hsm_view());
}
case 'hsm_nums': {
    $d = hsm_data();
    foreach (HSM_NAMES as $l => $name) {
        $raw = trim((string)($_POST[$l] ?? '')); $n = phone_digits($raw);
        if ($raw !== '' && !preg_match('~^[6-9]\d{9}$~', $n)) fail($name . ' phone: type a 10 digit mobile number, or leave it empty.');
        $d['nums'][$l] = $raw === '' ? '' : $n;
    }
    write_json('hsmenu.json', $d);
    out(hsm_view());
}

case 'mask_audio': {   // play one masked call's recording (logged-in owner only)
    $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
    $f = DATA_DIR . "/maskrec/$id.mp3";
    if ($id === '' || !is_file($f)) fail('This recording is not here any more.', 404);
    header('Content-Type: audio/mpeg');
    header('Content-Length: ' . filesize($f));
    header('Cache-Control: private, max-age=3600');
    readfile($f);
    exit;
}

case 'mask_save': {   // masked calls on or off
    $d = mask_data();
    $d['on'] = !empty($_POST['on']);
    write_json('mask.json', $d);
    out(mask_view());
}
case 'mask_add': {
    $tech = phone_digits($_POST['tech'] ?? ''); $cust = phone_digits($_POST['cust'] ?? '');
    if (!preg_match('~^[6-9]\d{9}$~', $tech) || !preg_match('~^[6-9]\d{9}$~', $cust)) fail('Enter both mobile numbers, 10 digits each.');
    if ($tech === $cust) fail('The technician and the customer must be two different numbers.');
    $d = mask_data();
    if (count($d['pairs']) >= 200) fail('Remove some old pairs first.');
    $d['pairs'][] = ['id' => bin2hex(random_bytes(6)), 'tech' => $tech, 'cust' => $cust, 'note' => clean_line($_POST['note'] ?? '', 80), 'at' => time()];
    write_json('mask.json', $d);
    out(mask_view());
}
case 'mask_care': {   // Customer Care mobile: customers who call back reach it first. Empty = customers go straight to their technician.
    $c = trim((string)($_POST['care'] ?? '')); $n = phone_digits($c);
    if ($c !== '' && !preg_match('~^[6-9]\d{9}$~', $n)) fail('Enter the Customer Care mobile, 10 digits.');
    $d = mask_data(); $d['care'] = $c === '' ? '' : $n;
    write_json('mask.json', $d);
    out(mask_view());
}
case 'mask_music_save': {   // welcome note for the caller while Customer Care rings: on or off
    $on = !empty($_POST['on']);
    if ($on && !mask_hello_file(true)) fail('The welcome note could not be made just now. Check the Sarvam key and try again.');
    if ($on) { mask_hello_file(true, 'tech'); mask_hello_file(true, 'cust'); }
    $d = mask_data(); $d['music'] = $on;
    write_json('mask.json', $d);
    out(mask_view());
}
case 'mask_ext': {   // a technician's forwarding number (1 to 9). An empty mobile removes it.
    $n = (int)($_POST['n'] ?? 0); $ph = trim((string)($_POST['phone'] ?? '')); $p10 = phone_digits($ph);
    if ($n < 1 || $n > 9) fail('Choose a number from 1 to 9.');
    if ($ph !== '' && !preg_match('~^[6-9]\d{9}$~', $p10)) fail('Enter the technician mobile, 10 digits.');
    $d = mask_data();
    if ($ph === '') unset($d['exts'][(string)$n]); else $d['exts'][(string)$n] = ['phone' => $p10, 'name' => clean_line($_POST['name'] ?? '', 60)];
    write_json('mask.json', $d);
    out(mask_view());
}
case 'mask_remove': {
    $d = mask_data();
    $d['pairs'] = array_values(array_filter($d['pairs'], fn($p) => ($p['id'] ?? '') !== (string)($_POST['id'] ?? '')));
    write_json('mask.json', $d);
    out(mask_view());
}
case 'out_auth': {   // save the Vobiz Auth ID and Auth Token, then ask Vobiz whether it accepts them
    $s = settings();
    foreach (['id' => 'vobiz_id', 'token' => 'vobiz_token'] as $f => $k) {
        $v = trim((string)($_POST[$f] ?? ''));
        if ($v === '' || strpos($v, '•') !== false) continue;          // left as it was
        if (strlen($v) < 6 || strlen($v) > 200 || preg_match('~\s~', $v)) fail('That does not look right. Paste the full value from your Vobiz console.');
        $s[$k] = $v;
    }
    write_json('settings.json', $s);
    out(out_view() + ['check' => vobiz_check()]);
}
case 'out_test': {   // one call to the owner's own number, to hear exactly what a customer will hear
    $m = phone_digits($_POST['mobile'] ?? '');
    if (!preg_match('~^[6-9]\d{9}$~', $m)) fail('Type a ten-digit mobile number.');
    $d = out_data();
    if (time() - (int)($d['test_at'] ?? 0) < 40) fail('Wait a little before the next test call.');
    $d['test'] = ['plate' => 'AP39AB1234', 'expiry' => date('Y-m-d', time() + 7 * 86400), 'mobile' => $m];
    $d['test_at'] = time();
    write_json('out.json', $d);
    $r = vobiz_dial($m, 'test');
    if (!$r['ok']) fail($r['why']);
    out(['ok' => true]);
}
case 'areas_get':
case 'areas_key':
case 'areas_save':
case 'area_tech_add':
case 'area_tech_remove':
    $d = read_json('areas.json');
    $d['techs'] = array_values(array_filter((array)($d['techs'] ?? []), 'is_array'));
    $keyState = '';
    if ($action === 'areas_key') {
        $v = trim((string)($_POST['key'] ?? ''));
        $s = settings();
        if ($v === '-') $s['maps_key'] = '';
        elseif ($v !== '' && strpos($v, '•') === false) {
            if (strlen($v) < 20 || strlen($v) > 120 || preg_match('~\s~', $v)) fail('That does not look like a Google Maps API key. Paste the full key.');
            $s['maps_key'] = $v;
        }
        write_json('settings.json', $s);
        if (maps_key() !== '') {   // try it once
            $t = geo_find('Visakhapatnam', false);
            $keyState = $t['ok'] ? 'ok' : ($t['why'] === 'key' ? 'bad' : 'down');
            $s['maps_ok'] = $keyState; $s['maps_msg'] = $t['msg'] ?? ''; write_json('settings.json', $s);
        }
    }
    if ($action === 'areas_save') {
        $km = (int)preg_replace('~\D~', '', (string)($_POST['km'] ?? ''));
        if ($km < 1 || $km > 2000) fail('Type the distance in km, from 1 to 2000.');
        $d['km'] = $km;
        $d['outside'] = mb_substr(trim(preg_replace('~\s+~u', ' ', (string)($_POST['outside'] ?? ''))), 0, 300);
        write_json('areas.json', $d);
    }
    if ($action === 'area_tech_add') {
        $name = clean_line($_POST['name'] ?? '', 60); $place = clean_line($_POST['place'] ?? '', 120);
        if ($name === '') fail('Type the technician name.');
        if ($place === '') fail('Type the town or area.');
        if (count($d['techs']) >= 60) fail('The list is full. Remove one first.');
        session_write_close();
        $g = geo_find($place, false);
        if (!$g['ok']) fail($g['why'] === 'none' ? 'The map could not find "' . $place . '". Add the town or district name too.' : ($g['why'] === 'key' ? 'Google did not accept the Maps key. Check it in step 1.' : 'The map could not be reached just now. Try again.'));
        $d['techs'][] = ['id' => bin2hex(random_bytes(6)), 'name' => $name, 'place' => $place, 'lat' => $g['lat'], 'lng' => $g['lng'], 'found' => $g['label'], 'via' => $g['via']];
        write_json('areas.json', $d);
    }
    if ($action === 'area_tech_remove') {
        $id = (string)($_POST['id'] ?? '');
        $d['techs'] = array_values(array_filter($d['techs'], fn($t) => ($t['id'] ?? '') !== $id));
        write_json('areas.json', $d);
    }
    $a = areas(); $s = settings(); $key = maps_key();
    out(['techs' => $a['techs'], 'km' => $a['km'], 'outside' => $a['outside'],
        'key' => ['has' => $key !== '', 'hint' => $key !== '' ? substr($key, -4) : '', 'state' => $key === '' ? 'free' : (string)($s['maps_ok'] ?? 'ok'), 'msg' => (string)($s['maps_msg'] ?? '')]]);

case 'area_try':
    session_write_close();
    out(area_check((string)($_GET['q'] ?? '')));

case 'gps_get':
case 'gps_save':
    if ($action === 'gps_save') {
        $s = settings(); $keys = gps_keys();
        foreach (GPS_SERVERS as $id => $host) {
            $v = trim((string)($_POST['k' . $id] ?? ''));
            if ($v === '' || strpos($v, '•') !== false) continue;   // empty or still the hidden one: keep what is saved
            if ($v === '-') { $keys[$id] = ''; continue; }           // a single dash removes the key
            if (strlen($v) < 20 || strlen($v) > 200 || preg_match('~\s~', $v)) fail('The key for ' . $host . ' does not look right. Paste the full API key.');
            $keys[$id] = $v;
        }
        $s['gps_keys'] = $keys; write_json('settings.json', $s);
        session_write_close();
        $ix = gps_index(true);
    } else { $ix = read_json('gps.json'); }
    $rows = [];
    foreach (GPS_SERVERS as $id => $host) {
        $key = gps_keys()[$id];
        $st = (array)($ix['servers'][$id] ?? []);
        $rows[] = ['id' => $id, 'host' => $host, 'has_key' => $key !== '', 'hint' => $key !== '' ? substr($key, -4) : '',
            'state' => $key === '' ? 'nokey' : ($st['state'] ?? 'unknown'), 'count' => (int)($st['count'] ?? 0)];
    }
    out(['servers' => $rows]);

case 'gps_find':
    session_write_close();
    $r = gps_find((string)($_GET['q'] ?? ''));
    // The page only needs to show that a customer mobile is saved, not the whole number.
    if (($r['status'] ?? '') === 'found') $r['raw_numbers'] = gps_raw_numbers((int)$r['server'], (string)$r['name']);
    if (isset($r['phones'])) { $r['phone_ends'] = array_map(fn($n) => substr((string)$n, -4), (array)$r['phones']); unset($r['phones'], $r['lat'], $r['lng'], $r['speed']); }
    out($r);

case 'products_get':
    $n = import_site_products();   // the website's products are copied in once, the first time this page opens
    out(products() + ['imported' => $n]);

case 'product_save':   // a new product, or a changed one when its id is sent
    $d = read_json('products.json');
    $list = array_values(array_filter((array)($d['products'] ?? []), 'is_array'));
    $name = clean_line($_POST['name'] ?? '', 80);
    $price = (int)preg_replace('~\D~', '', (string)($_POST['price'] ?? ''));
    if ($name === '') fail('Type the product name.');
    if ($price < 1 || $price > 9999999) fail('Type the price in rupees, numbers only.');
    $fits = array_values(array_intersect(FITS, (array)json_decode((string)($_POST['fits'] ?? '[]'), true)));
    $feat = [];
    foreach (preg_split('~[\r\n]+~', (string)($_POST['feat'] ?? '')) as $line) { $line = clean_line($line, 120); if ($line !== '' && count($feat) < 8) $feat[] = $line; }
    $row = ['id' => (string)($_POST['id'] ?? ''), 'name' => $name, 'price' => $price, 'fits' => $fits,
        'for' => clean_line($_POST['for'] ?? '', 200), 'inc' => clean_line($_POST['inc'] ?? '', 200), 'feat' => $feat];
    $found = false;
    foreach ($list as $i => $x) if ($row['id'] !== '' && ($x['id'] ?? '') === $row['id']) { $list[$i] = $row; $found = true; }
    if (!$found) {
        if (count($list) >= 40) fail('The list is full. Remove a product first.');
        $row['id'] = bin2hex(random_bytes(6));
        $list[] = $row;
    }
    $d['products'] = $list;
    write_json('products.json', $d);
    out(products());

case 'product_remove':
    $d = read_json('products.json');
    $id = (string)($_POST['id'] ?? '');
    $d['products'] = array_values(array_filter((array)($d['products'] ?? []), fn($x) => is_array($x) && ($x['id'] ?? '') !== $id));
    write_json('products.json', $d);
    out(products());

case 'product_notes':
    $d = read_json('products.json');
    $d['notes'] = mb_substr(trim(preg_replace('~[ \t]+~u', ' ', str_replace("\r", '', (string)($_POST['notes'] ?? '')))), 0, 1500);
    write_json('products.json', $d);
    out(products());

case 'correction_save':   // the right answer for a marked reply becomes a new example
case 'correction_ignore':
    $t = read_json(train_file());
    $id = (string)($_POST['id'] ?? '');
    $found = null; $rest = [];
    foreach ((array)($t['corrections'] ?? []) as $c) {
        if (is_array($c) && ($c['id'] ?? '') === $id) $found = $c; else $rest[] = $c;
    }
    if (!$found) fail('Correction not found.', 404);
    if ($action === 'correction_save') {
        $a = clean_line($_POST['answer'] ?? '', 500);
        if ($a === '') fail('Type what she should have said.');
        $q = clean_line($found['q'] ?? '', 300);
        $t['examples'][] = ['q' => $q !== '' ? $q : '(start of the call)', 'a' => $a];
        $t['examples'] = array_slice($t['examples'], -60);
    }
    $t['corrections'] = $rest;
    write_json(train_file(), $t);
    out(training());

case 'rec_token':   // a two-hour pass for the logged-in owner to play one call's recording
    $call = call_find((string)($_POST['id'] ?? ''));
    if (!$call || empty($call['rec'])) fail('This call has no recording.', 404);
    $all = array_filter(read_json('rec.json'), fn($r) => is_array($r) && ($r['exp'] ?? 0) > time());
    $tok = bin2hex(random_bytes(24));
    $all[$tok] = ['id' => $call['id'], 'exp' => time() + 7200];
    write_json('rec.json', $all);
    out(['url' => REC_URL . '/' . $call['id'] . '.wav?t=' . $tok]);

case 'call_get':
    $call = call_find((string)($_GET['id'] ?? ''));
    if (!$call) fail('Call not found.', 404);
    out(['call' => call_summary($call) + ['lines' => $call['turns'], 'after' => call_after($call)]]);

default:
    fail('Unknown action.', 404);
}
