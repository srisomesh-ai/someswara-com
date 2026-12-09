<?php
// Self Print Kiosk — shared helpers (single kiosk, state kept in data/state.json)

date_default_timezone_set('Asia/Kolkata');
$CFG = require __DIR__ . '/config.php';
define('DATA_DIR', __DIR__ . '/data');
define('FILES_DIR', DATA_DIR . '/files');
define('STATE_FILE', DATA_DIR . '/state.json');
define('LOG_FILE', DATA_DIR . '/jobs.log');

if (!is_dir(FILES_DIR)) @mkdir(FILES_DIR, 0775, true);

function new_session_code() {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 6; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
    return $s;
}

function fresh_state() {
    return ['session' => new_session_code(), 'job' => null, 'updated' => time()];
}

// Run $fn(&$state) under an exclusive lock and save the result.
function with_state(callable $fn) {
    $fp = fopen(STATE_FILE, 'c+');
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $state = $raw ? json_decode($raw, true) : null;
    if (!is_array($state) || empty($state['session'])) $state = fresh_state();
    $result = $fn($state);
    $state['updated'] = time();
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

function price_per_page($color) {
    global $CFG;
    return $color ? $CFG['PRICE_COLOR'] : $CFG['PRICE_BW'];
}

function job_amount($pages, $copies, $color) {
    return $pages * $copies * price_per_page($color);
}

function can_exec() {
    if (!function_exists('exec')) return false;
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('exec', $disabled, true);
}

// Count PDF pages: pdfinfo if available, else scan the file, else 0.
function count_pdf_pages($path) {
    if (can_exec()) {
        $out = [];
        @exec('pdfinfo ' . escapeshellarg($path) . ' 2>/dev/null', $out, $rc);
        foreach ($out as $line) {
            if (preg_match('/^Pages:\s+(\d+)/', $line, $m)) return (int)$m[1];
        }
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

function log_job($job, $result) {
    $line = date('Y-m-d H:i:s') . "\t" . $result . "\t" . $job['id'] . "\t" . $job['pages'] . 'p x' . $job['copies']
        . "\t" . ($job['color'] ? 'color' : 'bw') . "\t₹" . $job['amount'] . "\tpaid ₹" . $job['paid'] . "\n";
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}

// Send the job to the printer. Returns [ok, message, cupsJobId].
function send_to_printer($job) {
    global $CFG;
    if ($CFG['PRINT_MODE'] !== 'cups') return [true, 'simulated', null];
    if (!can_exec()) return [false, 'exec disabled', null];
    $path = FILES_DIR . '/' . basename($job['file']);
    $cmd = 'lp';
    if ($CFG['PRINTER'] !== '') $cmd .= ' -d ' . escapeshellarg($CFG['PRINTER']);
    $cmd .= ' -n ' . (int)$job['copies'];
    $cmd .= ' -o fit-to-page';
    $cmd .= $job['color']
        ? ' -o print-color-mode=color -o ColorModel=RGB'
        : ' -o print-color-mode=monochrome -o ColorModel=Gray';
    $cmd .= ' ' . escapeshellarg($path) . ' 2>&1';
    $out = [];
    exec($cmd, $out, $rc);
    $text = implode(' ', $out);
    if ($rc !== 0) return [false, $text, null];
    $id = preg_match('/request id is (\S+)/', $text, $m) ? $m[1] : null;
    return [true, $text, $id];
}

// Is the CUPS job still in the queue?
function printer_job_active($cupsId) {
    if (!$cupsId || !can_exec()) return false;
    $out = [];
    exec('lpstat -o 2>/dev/null', $out);
    foreach ($out as $line) if (strpos($line, $cupsId . ' ') === 0) return true;
    return false;
}

// Advance timers: payment timeout, printing finished, done screen expiry.
function tick(&$state) {
    global $CFG;
    $job = &$state['job'];
    if (!$job) return;
    $now = time();
    if ($job['status'] === 'waiting_payment' && $job['paid'] == 0 && $now - $job['created'] > $CFG['PAY_TIMEOUT']) {
        log_job($job, 'timeout');
        delete_job_file($job);
        $state = fresh_state();
        return;
    }
    if ($job['status'] === 'printing') {
        $finished = $CFG['PRINT_MODE'] === 'cups'
            ? !printer_job_active($job['cups_id'] ?? null) && $now - $job['print_started'] >= 2
            : $now - $job['print_started'] >= min(3 + $job['pages'] * $job['copies'], 15);
        if ($finished) {
            $job['status'] = 'done';
            $job['done_at'] = $now;
            delete_job_file($job);
            log_job($job, 'printed');
        }
    }
    if ($job['status'] === 'done' && $now - $job['done_at'] > 10) {
        $state = fresh_state();
    }
    if ($job['status'] === 'error' && $now - $job['updated_at'] > 60) {
        delete_job_file($job);
        $state = fresh_state();
    }
}

function public_job($job) {
    if (!$job) return null;
    return [
        'id' => $job['id'], 'name' => $job['name'], 'pages' => $job['pages'], 'copies' => $job['copies'],
        'color' => $job['color'], 'amount' => $job['amount'], 'paid' => $job['paid'],
        'status' => $job['status'], 'message' => $job['message'] ?? '',
        'expires_in' => $job['status'] === 'waiting_payment' && $job['paid'] == 0
            ? max(0, $GLOBALS['CFG']['PAY_TIMEOUT'] - (time() - $job['created'])) : null,
    ];
}

function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
