<?php
require __DIR__ . '/lib.php';

$action = $_GET['action'] ?? '';

function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

// Every change must be a POST sent by these pages (the custom header blocks cross-site forms).
if ($action !== 'state' && $action !== 'list') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_HS'] ?? '') !== '1') fail('Bad request.');
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;

// ---------- public: a sign-up from book.html or join.html ----------
if ($action === 'submit') {
    $type = (string)($in['type'] ?? '');
    if (!isset(TYPES[$type])) fail('Bad request.');
    if (clean($in['website'] ?? '') !== '') out(['ok' => true, 'id' => new_id($type)]);   // hidden field only robots fill
    $name = clean($in['name'] ?? '', 60);
    $mob = mobile($in['mobile'] ?? '');
    if (mb_strlen($name) < 2) fail('Please write your name.');
    if ($mob === '') fail('Please give a 10-digit mobile number.');
    if (empty($in['consent'])) fail('Please tick the box so we can contact you.');
    if (rate_limited()) fail('Too many sign-ups from this connection. Please try again in an hour, or message us on WhatsApp.', 429);

    $rec = [
        'id' => new_id($type),
        'at' => date('Y-m-d H:i'),
        'name' => $name,
        'mobile' => $mob,
        'whatsapp' => mobile($in['whatsapp'] ?? '') ?: $mob,
        'area' => clean($in['area'] ?? '', 80),
        'ref' => clean($in['ref'] ?? '', 40),
        'source' => clean($in['source'] ?? '', 40),
        'offers' => !empty($in['offers']) ? 'Yes' : 'No',
        'status' => 'New',
        'notes' => '',
    ];
    if ($type === 'customer') {
        $rec += [
            'service' => clean($in['service'] ?? '', 60),
            'when' => clean($in['when'] ?? '', 40),
            'slot' => clean($in['slot'] ?? '', 40),
            'address' => clean($in['address'] ?? '', 200),
            'details' => clean($in['details'] ?? '', 600),
        ];
        if ($rec['service'] === '') fail('Please choose the service you need.');
        if ($rec['area'] === '') fail('Please choose your area.');
    } else {
        $rec += [
            'services' => clean_list($in['services'] ?? []),
            'areas' => clean_list($in['areas'] ?? []),
            'gender' => clean($in['gender'] ?? '', 20),
            'experience' => clean($in['experience'] ?? '', 20),
            'work_type' => clean($in['work_type'] ?? '', 30),
            'business' => clean($in['business'] ?? '', 80),
            'team_size' => clean($in['team_size'] ?? '', 10),
            'availability' => clean($in['availability'] ?? '', 30),
            'vehicle' => clean($in['vehicle'] ?? '', 10),
            'tools' => clean($in['tools'] ?? '', 10),
            'registration' => clean($in['registration'] ?? '', 60),
            'charges' => clean($in['charges'] ?? '', 120),
            'languages' => clean_list($in['languages'] ?? []),
            'heard' => clean($in['heard'] ?? '', 40),
            'about' => clean($in['about'] ?? '', 600),
        ];
        if (!$rec['services']) fail('Please choose at least one service you do.');
        if (!$rec['areas']) fail('Please choose at least one area where you can work.');
    }

    // A provider who signs up again with the same mobile updates their entry instead of adding a second one.
    $saved = change_json(TYPES[$type], function (array &$list) use ($type, $rec) {
        if ($type === 'provider') {
            foreach ($list as $i => $old) {
                if (($old['mobile'] ?? '') === $rec['mobile']) {
                    $rec['id'] = $old['id'];
                    $rec['status'] = $old['status'] ?? 'New';
                    $rec['notes'] = trim(($old['notes'] ?? '') . "\nSigned up again " . $rec['at']);
                    $list[$i] = $rec;
                    return $rec;
                }
            }
        }
        $list[] = $rec;
        return $rec;
    });
    notify($type, $saved);
    out(['ok' => true, 'id' => $saved['id']]);
}

// ---------- admin ----------
start_session();

if ($action === 'state') out(['setup' => is_setup(), 'logged_in' => logged_in()]);

if ($action === 'setup') {
    if (is_setup()) fail('Already set up. Please log in.');
    $pw = (string)($in['password'] ?? '');
    if (strlen($pw) < 8) fail('Use a password of at least 8 characters.');
    write_json('settings.json', ['password_hash' => password_hash($pw, PASSWORD_DEFAULT)]);
    session_regenerate_id(true);
    $_SESSION['hs_admin'] = true;
    out(['ok' => true]);
}

if ($action === 'login') {
    if ($left = login_locked()) fail("Too many wrong tries. Wait " . ceil($left / 60) . " minutes.", 429);
    $s = settings();
    if (!empty($s['password_hash']) && password_verify((string)($in['password'] ?? ''), $s['password_hash'])) {
        write_json('login.json', []);
        session_regenerate_id(true);
        $_SESSION['hs_admin'] = true;
        out(['ok' => true]);
    }
    login_failed();
    fail('Wrong password.', 401);
}

if (!logged_in()) fail('Please log in.', 401);

switch ($action) {
case 'logout':
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);

case 'list':
    session_write_close();
    out([
        'customers' => array_reverse(read_json('customers.json')),
        'providers' => array_reverse(read_json('providers.json')),
        'notify_email' => (string)(settings()['notify_email'] ?? ''),
    ]);

case 'update':
case 'remove':
    $type = (string)($in['type'] ?? '');
    $id = (string)($in['id'] ?? '');
    if (!isset(TYPES[$type])) fail('Bad request.');
    $found = change_json(TYPES[$type], function (array &$list) use ($action, $id, $in) {
        foreach ($list as $i => $r) {
            if (($r['id'] ?? '') !== $id) continue;
            if ($action === 'remove') { array_splice($list, $i, 1); return true; }
            if (isset($in['status'])) $list[$i]['status'] = clean($in['status'], 30);
            if (isset($in['notes'])) $list[$i]['notes'] = clean($in['notes'], 1000);
            if (isset($in['provider'])) $list[$i]['provider'] = clean($in['provider'], 80);
            return true;
        }
        return false;
    });
    if (!$found) fail('Not found. Reload the page.', 404);
    out(['ok' => true]);

case 'settings':
    $s = settings();
    if (isset($in['notify_email'])) {
        $e = trim((string)$in['notify_email']);
        if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');
        $s['notify_email'] = $e;
    }
    if (!empty($in['password'])) {
        if (strlen((string)$in['password']) < 8) fail('Use a password of at least 8 characters.');
        $s['password_hash'] = password_hash((string)$in['password'], PASSWORD_DEFAULT);
    }
    write_json('settings.json', $s);
    out(['ok' => true]);
}
fail('Unknown action.');
