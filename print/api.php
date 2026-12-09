<?php
// Self Print Kiosk — API used by the kiosk screen (index.php), the phone page (upload.php)
// and, on the real kiosk, the coin acceptor script.
require __DIR__ . '/lib.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$ALLOWED = ['pdf' => 'pdf', 'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image'];

switch ($action) {

case 'config':
    json_out([
        'price_bw' => $CFG['PRICE_BW'], 'price_color' => $CFG['PRICE_COLOR'],
        'max_copies' => $CFG['MAX_COPIES'], 'max_pages' => $CFG['MAX_PAGES'], 'max_mb' => $CFG['MAX_MB'],
        'types' => array_keys($ALLOWED), 'mode' => $CFG['PRINT_MODE'],
    ]);

case 'state': // kiosk screen poll
    $out = with_state(function (&$st) {
        tick($st);
        return ['session' => $st['session'], 'job' => public_job($st['job'])];
    });
    $out['mode'] = $CFG['PRINT_MODE'];
    $out['wifi'] = ['ssid' => $CFG['WIFI_SSID'], 'pass' => $CFG['WIFI_PASS']];
    $out['name'] = $CFG['KIOSK_NAME'];
    $out['price_bw'] = $CFG['PRICE_BW'];
    $out['price_color'] = $CFG['PRICE_COLOR'];
    json_out($out);

case 'status': // phone poll
    $s = strtoupper(trim($_GET['s'] ?? ''));
    $j = $_GET['j'] ?? '';
    $out = with_state(function (&$st) use ($s, $j) {
        tick($st);
        $job = $st['job'];
        if ($job && $job['id'] === $j) return ['ok' => true, 'job' => public_job($job)];
        if ($j !== '') return ['ok' => true, 'job' => ['status' => 'finished']];
        if ($s !== '' && $s !== $st['session']) return ['ok' => false, 'error' => 'expired'];
        return ['ok' => true, 'busy' => (bool)$job, 'session' => $st['session']];
    });
    json_out($out);

case 'upload':
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST only'], 405);
    $s = strtoupper(trim($_POST['s'] ?? ''));
    $copies = (int)($_POST['copies'] ?? 1);
    $color = ($_POST['color'] ?? '0') === '1';
    $clientPages = (int)($_POST['pages'] ?? 0);

    if ($copies < 1 || $copies > $CFG['MAX_COPIES']) json_out(['ok' => false, 'error' => 'Choose 1 to ' . $CFG['MAX_COPIES'] . ' copies.']);
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        json_out(['ok' => false, 'error' => 'The file did not arrive. Try again (max ' . $CFG['MAX_MB'] . ' MB).']);
    }
    $f = $_FILES['file'];
    if ($f['size'] > $CFG['MAX_MB'] * 1048576) json_out(['ok' => false, 'error' => 'File is larger than ' . $CFG['MAX_MB'] . ' MB.']);
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($ALLOWED[$ext])) json_out(['ok' => false, 'error' => 'Only PDF, JPG and PNG files can be printed.']);

    $head = file_get_contents($f['tmp_name'], false, null, 0, 8);
    $kind = $ALLOWED[$ext];
    if ($kind === 'pdf' && strpos($head, '%PDF') !== 0) json_out(['ok' => false, 'error' => 'This is not a valid PDF file.']);
    if ($kind === 'image' && @getimagesize($f['tmp_name']) === false) json_out(['ok' => false, 'error' => 'This image could not be read.']);

    $id = bin2hex(random_bytes(8));
    $stored = $id . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], FILES_DIR . '/' . $stored)) json_out(['ok' => false, 'error' => 'Could not save the file.'], 500);

    $pages = $kind === 'image' ? 1 : count_pdf_pages(FILES_DIR . '/' . $stored);
    if ($pages < 1) $pages = max(1, $clientPages);
    if ($pages > $CFG['MAX_PAGES']) {
        @unlink(FILES_DIR . '/' . $stored);
        json_out(['ok' => false, 'error' => 'Files up to ' . $CFG['MAX_PAGES'] . ' pages only.']);
    }

    $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]/u', '', $f['name']), 0, 60);
    $res = with_state(function (&$st) use ($s, $id, $stored, $name, $pages, $copies, $color) {
        tick($st);
        if ($s !== '' && $s !== $st['session']) return ['ok' => false, 'error' => 'expired'];
        if ($st['job']) return ['ok' => false, 'error' => 'busy'];
        $st['job'] = [
            'id' => $id, 'file' => $stored, 'name' => $name, 'pages' => $pages, 'copies' => $copies,
            'color' => $color, 'amount' => job_amount($pages, $copies, $color), 'paid' => 0,
            'status' => 'waiting_payment', 'created' => time(), 'updated_at' => time(),
        ];
        return ['ok' => true, 'session' => $st['session'], 'job' => public_job($st['job'])];
    });
    if (!$res['ok']) @unlink(FILES_DIR . '/' . $stored);
    json_out($res);

case 'cancel':
    $j = $_POST['j'] ?? '';
    $res = with_state(function (&$st) use ($j) {
        $job = $st['job'];
        if (!$job || $job['id'] !== $j) return ['ok' => false, 'error' => 'Job not found.'];
        if ($job['paid'] > 0) return ['ok' => false, 'error' => 'Payment has started, so the job cannot be cancelled.'];
        log_job($job, 'cancelled');
        delete_job_file($job);
        $st = fresh_state();
        return ['ok' => true];
    });
    json_out($res);

case 'coin': // coin/note acceptor (real kiosk: localhost only) or test buttons (simulate mode)
    if ($CFG['PRINT_MODE'] !== 'simulate' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        json_out(['ok' => false, 'error' => 'forbidden'], 403);
    }
    $amt = (int)($_POST['amount'] ?? $_GET['amount'] ?? 0);
    if ($amt < 1 || $amt > 2000) json_out(['ok' => false, 'error' => 'bad amount']);
    $res = with_state(function (&$st) use ($amt) {
        $job = &$st['job'];
        if (!$job || $job['status'] !== 'waiting_payment') {
            @file_put_contents(LOG_FILE, date('Y-m-d H:i:s') . "\tunclaimed\t₹$amt\n", FILE_APPEND);
            return ['ok' => false, 'error' => 'No job waiting for payment.'];
        }
        $job['paid'] += $amt;
        $job['updated_at'] = time();
        if ($job['paid'] >= $job['amount']) {
            [$ok, $msg, $cupsId] = send_to_printer($job);
            if ($ok) {
                $job['status'] = 'printing';
                $job['print_started'] = time();
                $job['cups_id'] = $cupsId;
            } else {
                $job['status'] = 'error';
                $job['message'] = 'Printer problem. Please call the owner.';
                log_job($job, 'error: ' . $msg);
            }
        }
        return ['ok' => true, 'job' => public_job($job)];
    });
    json_out($res);

default:
    json_out(['ok' => false, 'error' => 'unknown action'], 400);
}
