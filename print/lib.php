<?php
// Self Print — shared helpers: database, settings, Razorpay, page counting

date_default_timezone_set('Asia/Kolkata');
$CFG = require __DIR__ . '/config.php';
define('DATA_DIR', __DIR__ . '/data');
define('FILES_DIR', DATA_DIR . '/files');
define('SETTINGS_FILE', DATA_DIR . '/settings.json');
if (!is_dir(FILES_DIR)) @mkdir(FILES_DIR, 0775, true);

function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . DATA_DIR . '/print.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS machines (
        id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, name TEXT, location TEXT,
        token TEXT, active INTEGER DEFAULT 1, last_seen INTEGER DEFAULT 0, printer_status TEXT DEFAULT '',
        created INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
        id TEXT PRIMARY KEY, machine_id INTEGER, file TEXT, name TEXT, pages INTEGER, copies INTEGER,
        color INTEGER, amount INTEGER, status TEXT, rz_order TEXT, rz_payment TEXT, demo INTEGER DEFAULT 0,
        message TEXT DEFAULT '', created INTEGER, paid_at INTEGER, sent_at INTEGER, done_at INTEGER)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_machine ON jobs(machine_id, status)');
    if (!$pdo->query('SELECT COUNT(*) FROM machines')->fetchColumn()) {
        add_machine('Test machine', 'Office');
    }
    return $pdo;
}

function rand_code($len, $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789') {
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
    return $s;
}

function add_machine($name, $location) {
    $code = 'M' . rand_code(5);
    $token = bin2hex(random_bytes(20));
    db()->prepare('INSERT INTO machines (code, name, location, token, created) VALUES (?,?,?,?,?)')
        ->execute([$code, $name, $location, $token, time()]);
    return $code;
}

function machine_by_code($code) {
    $st = db()->prepare('SELECT * FROM machines WHERE code = ?');
    $st->execute([$code]);
    return $st->fetch() ?: null;
}

function machine_online($m) {
    global $CFG;
    return $m && time() - (int)$m['last_seen'] <= $CFG['OFFLINE_AFTER'];
}

function settings() {
    $s = is_file(SETTINGS_FILE) ? json_decode(file_get_contents(SETTINGS_FILE), true) : null;
    return is_array($s) ? $s : [];
}

function save_settings($s) {
    file_put_contents(SETTINGS_FILE, json_encode($s, JSON_PRETTY_PRINT), LOCK_EX);
}

// Demo mode = no Razorpay keys yet: the phone shows a "demo pay" button instead of Razorpay.
function rz_keys() {
    $s = settings();
    $id = trim($s['rz_key_id'] ?? '');
    $secret = trim($s['rz_key_secret'] ?? '');
    return ($id && $secret) ? [$id, $secret] : null;
}

function rz_request($method, $path, $body = null) {
    [$id, $secret] = rz_keys();
    $ch = curl_init('https://api.razorpay.com/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => $id . ':' . $secret, CURLOPT_TIMEOUT => 20,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string)$res, true);
    return [$code >= 200 && $code < 300, $data];
}

function job_amount($pages, $copies, $color) {
    global $CFG;
    return $pages * $copies * ($color ? $CFG['PRICE_COLOR'] : $CFG['PRICE_BW']);
}

function get_job($id) {
    $st = db()->prepare('SELECT * FROM jobs WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function mark_paid($jobId, $paymentId, $demo = 0) {
    db()->prepare("UPDATE jobs SET status = 'paid', rz_payment = ?, demo = ?, paid_at = ? WHERE id = ? AND status = 'created'")
        ->execute([$paymentId, $demo, time(), $jobId]);
}

// If the phone closed before confirming, ask Razorpay whether the order was paid.
function refresh_payment($job) {
    if ($job['status'] !== 'created' || !$job['rz_order'] || !rz_keys()) return $job;
    [$ok, $data] = rz_request('GET', 'orders/' . rawurlencode($job['rz_order']) . '/payments');
    if ($ok && !empty($data['items'])) {
        foreach ($data['items'] as $p) {
            if ($p['status'] === 'captured' || $p['status'] === 'authorized') {
                mark_paid($job['id'], $p['id']);
                return get_job($job['id']);
            }
        }
    }
    return $job;
}

function can_exec() {
    if (!function_exists('exec')) return false;
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('exec', $disabled, true);
}

function count_pdf_pages($path) {
    if (can_exec()) {
        $out = [];
        @exec('pdfinfo ' . escapeshellarg($path) . ' 2>/dev/null', $out);
        foreach ($out as $line) if (preg_match('/^Pages:\s+(\d+)/', $line, $m)) return (int)$m[1];
    }
    $data = @file_get_contents($path);
    if ($data === false) return 0;
    $n = preg_match_all('#/Type\s*/Page[^s]#', $data);
    if ($n > 0) return $n;
    if (preg_match_all('#/Count\s+(\d+)#', $data, $m)) return max(array_map('intval', $m[1]));
    return 0;
}

function delete_job_file($job) {
    if (!empty($job['file'])) @unlink(FILES_DIR . '/' . basename($job['file']));
}

function cleanup_unpaid() {
    global $CFG;
    $st = db()->prepare("SELECT * FROM jobs WHERE status = 'created' AND created < ?");
    $st->execute([time() - $CFG['UNPAID_EXPIRY']]);
    foreach ($st->fetchAll() as $j) {
        delete_job_file($j);
        db()->prepare("UPDATE jobs SET status = 'expired', file = '' WHERE id = ?")->execute([$j['id']]);
    }
}

function public_job($j) {
    return [
        'id' => $j['id'], 'name' => $j['name'], 'pages' => (int)$j['pages'], 'copies' => (int)$j['copies'],
        'color' => (bool)$j['color'], 'amount' => (int)$j['amount'], 'status' => $j['status'],
        'message' => $j['message'],
    ];
}

function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

function base_url() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $dir . '/';
}
