<?php
// Self Print — customer API (used by upload.php on the customer's phone)
require __DIR__ . '/lib.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$ALLOWED = ['pdf' => 'pdf', 'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image'];

function require_post() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST only'], 405);
}

switch ($action) {

case 'machine':
    $m = machine_by_code(strtoupper(trim($_GET['m'] ?? '')));
    if (!$m) json_out(['ok' => false, 'error' => 'unknown']);
    $keys = rz_keys();
    json_out([
        'ok' => true, 'code' => $m['code'], 'name' => $m['name'], 'location' => $m['location'],
        'active' => (bool)$m['active'], 'online' => machine_online($m),
        'price_bw' => $CFG['PRICE_BW'], 'price_color' => $CFG['PRICE_COLOR'],
        'max_copies' => $CFG['MAX_COPIES'], 'max_pages' => $CFG['MAX_PAGES'], 'max_mb' => $CFG['MAX_MB'],
        'types' => array_keys($ALLOWED), 'demo' => !$keys, 'brand' => $CFG['BRAND'],
        'payment' => $CFG['PAYMENT_MODE'] === 'razorpay' ? 'razorpay' : 'counter',
    ]);

case 'upload':
    require_post();
    cleanup_unpaid();
    $m = machine_by_code(strtoupper(trim($_POST['m'] ?? '')));
    if (!$m || !$m['active']) json_out(['ok' => false, 'error' => 'This machine is not available.']);
    if (!machine_online($m)) json_out(['ok' => false, 'error' => 'This machine is offline right now. Please try again later.']);

    $copies = (int)($_POST['copies'] ?? 1);
    $color = ($_POST['color'] ?? '0') === '1' ? 1 : 0;
    $clientPages = (int)($_POST['pages'] ?? 0);
    if ($copies < 1 || $copies > $CFG['MAX_COPIES']) json_out(['ok' => false, 'error' => 'Choose 1 to ' . $CFG['MAX_COPIES'] . ' copies.']);
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        json_out(['ok' => false, 'error' => 'The file did not arrive. Try again (max ' . $CFG['MAX_MB'] . ' MB).']);
    }
    $f = $_FILES['file'];
    if ($f['size'] > $CFG['MAX_MB'] * 1048576) json_out(['ok' => false, 'error' => 'File is larger than ' . $CFG['MAX_MB'] . ' MB.']);
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($ALLOWED[$ext])) json_out(['ok' => false, 'error' => 'Only PDF, JPG and PNG files can be printed.']);
    $kind = $ALLOWED[$ext];
    $head = file_get_contents($f['tmp_name'], false, null, 0, 8);
    if ($kind === 'pdf' && strpos($head, '%PDF') !== 0) json_out(['ok' => false, 'error' => 'This is not a valid PDF file.']);
    if ($kind === 'image' && @getimagesize($f['tmp_name']) === false) json_out(['ok' => false, 'error' => 'This image could not be read.']);

    $id = bin2hex(random_bytes(10));
    $stored = $id . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], FILES_DIR . '/' . $stored)) json_out(['ok' => false, 'error' => 'Could not save the file.'], 500);
    $pages = $kind === 'image' ? 1 : count_pdf_pages(FILES_DIR . '/' . $stored);
    if ($pages < 1) $pages = max(1, $clientPages);
    if ($pages > $CFG['MAX_PAGES']) {
        @unlink(FILES_DIR . '/' . $stored);
        json_out(['ok' => false, 'error' => 'Files up to ' . $CFG['MAX_PAGES'] . ' pages only.']);
    }
    $amount = job_amount($pages, $copies, $color);
    $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]/u', '', $f['name']), 0, 60);

    $order = null;
    $counter = $CFG['PAYMENT_MODE'] !== 'razorpay';
    $keys = $counter ? null : rz_keys();
    if ($keys) {
        [$ok, $data] = rz_request('POST', 'orders', [
            'amount' => $amount * 100, 'currency' => 'INR', 'receipt' => $id,
            'notes' => ['machine' => $m['code'], 'pages' => $pages, 'copies' => $copies, 'color' => $color ? 'yes' : 'no'],
        ]);
        if (!$ok || empty($data['id'])) {
            @unlink(FILES_DIR . '/' . $stored);
            json_out(['ok' => false, 'error' => 'Payment could not be started. Please try again.']);
        }
        $order = $data['id'];
    }

    db()->prepare("INSERT INTO jobs (id, machine_id, file, name, pages, copies, color, amount, status, rz_order, created)
        VALUES (?,?,?,?,?,?,?,?, 'created', ?, ?)")
        ->execute([$id, $m['id'], $stored, $name, $pages, $copies, $color, $amount, $order, time()]);
    if ($counter) mark_paid($id, 'counter'); // goes straight to the shop's queue; paid at the counter

    json_out([
        'ok' => true, 'job' => public_job(get_job($id)),
        'razorpay' => $keys ? ['key' => $keys[0], 'order_id' => $order, 'amount' => $amount * 100,
            'name' => $CFG['BRAND'], 'description' => $pages . ' page(s) x ' . $copies . ($color ? ' colour' : ' B&W')] : null,
    ]);

case 'verify':
    require_post();
    $job = get_job($_POST['j'] ?? '');
    $keys = rz_keys();
    if (!$job || !$keys) json_out(['ok' => false, 'error' => 'Job not found.']);
    $orderId = $_POST['razorpay_order_id'] ?? '';
    $payId = $_POST['razorpay_payment_id'] ?? '';
    $sig = $_POST['razorpay_signature'] ?? '';
    $expected = hash_hmac('sha256', $orderId . '|' . $payId, $keys[1]);
    if ($orderId !== $job['rz_order'] || !hash_equals($expected, $sig)) {
        json_out(['ok' => false, 'error' => 'Payment could not be verified.']);
    }
    mark_paid($job['id'], $payId);
    json_out(['ok' => true, 'job' => public_job(get_job($job['id']))]);

case 'demo_pay': // only while no Razorpay keys are set
    require_post();
    if (rz_keys()) json_out(['ok' => false, 'error' => 'Demo payment is off.'], 403);
    $job = get_job($_POST['j'] ?? '');
    if (!$job) json_out(['ok' => false, 'error' => 'Job not found.']);
    mark_paid($job['id'], 'demo_' . bin2hex(random_bytes(4)), 1);
    json_out(['ok' => true, 'job' => public_job(get_job($job['id']))]);

case 'status':
    $job = get_job($_GET['j'] ?? '');
    if (!$job) json_out(['ok' => false, 'error' => 'Job not found.']);
    $job = refresh_payment($job);
    $st = db()->prepare('SELECT * FROM machines WHERE id = ?');
    $st->execute([$job['machine_id']]);
    $m = $st->fetch();
    $queue = 0;
    if ($job['status'] === 'paid') {
        $q = db()->prepare("SELECT COUNT(*) FROM jobs WHERE machine_id = ? AND status IN ('paid','printing') AND paid_at < ?");
        $q->execute([$job['machine_id'], $job['paid_at']]);
        $queue = (int)$q->fetchColumn();
    }
    $rz = null;
    if ($job['status'] === 'created' && $job['rz_order'] && ($keys = rz_keys())) {
        $rz = ['key' => $keys[0], 'order_id' => $job['rz_order'], 'amount' => $job['amount'] * 100, 'name' => $CFG['BRAND'],
            'description' => $job['pages'] . ' page(s) x ' . $job['copies'] . ($job['color'] ? ' colour' : ' B&W')];
    }
    json_out(['ok' => true, 'job' => public_job($job), 'online' => machine_online($m), 'ahead' => $queue, 'razorpay' => $rz]);

case 'cancel':
    require_post();
    $job = get_job($_POST['j'] ?? '');
    if (!$job || $job['status'] !== 'created') json_out(['ok' => false, 'error' => 'This job cannot be cancelled.']);
    delete_job_file($job);
    db()->prepare("UPDATE jobs SET status = 'cancelled', file = '' WHERE id = ?")->execute([$job['id']]);
    json_out(['ok' => true]);

default:
    json_out(['ok' => false, 'error' => 'unknown action'], 400);
}
