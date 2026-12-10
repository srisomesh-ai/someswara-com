<?php
// Self Print — machine API. Used by the Raspberry Pi agent (agent/kiosk_agent.py)
// and by the browser printer simulator (sim.php). Auth: machine code + token.
require __DIR__ . '/lib.php';

$code = strtoupper(trim($_POST['m'] ?? $_GET['m'] ?? ''));
$token = $_POST['token'] ?? $_GET['token'] ?? ($_SERVER['HTTP_X_MACHINE_TOKEN'] ?? '');
$m = machine_by_code($code);
if (!$m || !hash_equals($m['token'], (string)$token)) json_out(['ok' => false, 'error' => 'unauthorised'], 401);

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function machine_job($m, $id) {
    $j = get_job($id);
    return ($j && (int)$j['machine_id'] === (int)$m['id']) ? $j : null;
}

switch ($action) {

case 'poll':
    $printer = mb_substr((string)($_POST['printer'] ?? ''), 0, 120);
    db()->prepare('UPDATE machines SET last_seen = ?, printer_status = ? WHERE id = ?')->execute([time(), $printer, $m['id']]);
    if (!$m['active']) json_out(['ok' => true, 'job' => null, 'active' => false]);
    $busy = db()->prepare("SELECT COUNT(*) FROM jobs WHERE machine_id = ? AND status = 'printing'");
    $busy->execute([$m['id']]);
    if ($busy->fetchColumn() > 0) json_out(['ok' => true, 'job' => null, 'busy' => true]);
    $st = db()->prepare("SELECT * FROM jobs WHERE machine_id = ? AND status = 'paid' ORDER BY paid_at LIMIT 1");
    $st->execute([$m['id']]);
    $j = $st->fetch();
    if (!$j) json_out(['ok' => true, 'job' => null]);
    db()->prepare("UPDATE jobs SET status = 'printing', sent_at = ? WHERE id = ?")->execute([time(), $j['id']]);
    $out = public_job($j);
    $out['ext'] = pathinfo($j['file'], PATHINFO_EXTENSION);
    json_out(['ok' => true, 'job' => $out]);

case 'list': // Provider app: waiting jobs + today's counts (also keeps the machine online)
    $printer = mb_substr((string)($_POST['printer'] ?? ''), 0, 120);
    db()->prepare('UPDATE machines SET last_seen = ?, printer_status = ? WHERE id = ?')->execute([time(), $printer, $m['id']]);
    $st = db()->prepare("SELECT * FROM jobs WHERE machine_id = ? AND status IN ('paid','printing') ORDER BY paid_at LIMIT 50");
    $st->execute([$m['id']]);
    $jobs = [];
    foreach ($st->fetchAll() as $j) {
        $o = public_job($j);
        $o['ext'] = pathinfo($j['file'], PATHINFO_EXTENSION);
        $o['paid_at'] = (int)$j['paid_at'];
        $o['payment'] = $j['rz_payment'] === 'counter' ? 'counter' : 'online';
        $jobs[] = $o;
    }
    $t = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(pages*copies),0) p FROM jobs WHERE machine_id = ? AND status = 'done' AND done_at >= ?");
    $t->execute([$m['id'], strtotime('today')]);
    $today = $t->fetch();
    json_out(['ok' => true, 'active' => (bool)$m['active'], 'name' => $m['name'], 'location' => $m['location'],
        'jobs' => $jobs, 'today_jobs' => (int)$today['n'], 'today_pages' => (int)$today['p']]);

case 'claim': // Provider app takes one job to print now
    $j = machine_job($m, $_POST['j'] ?? '');
    if (!$j || $j['status'] !== 'paid') json_out(['ok' => false, 'error' => 'job not waiting']);
    $up = db()->prepare("UPDATE jobs SET status = 'printing', sent_at = ? WHERE id = ? AND status = 'paid'");
    $up->execute([time(), $j['id']]);
    if ($up->rowCount() !== 1) json_out(['ok' => false, 'error' => 'job already taken']);
    $out = public_job(get_job($j['id']));
    $out['ext'] = pathinfo($j['file'], PATHINFO_EXTENSION);
    json_out(['ok' => true, 'job' => $out]);

case 'file':
    $j = machine_job($m, $_GET['j'] ?? '');
    if (!$j || $j['status'] !== 'printing' || !$j['file'] || !is_file(FILES_DIR . '/' . $j['file'])) {
        json_out(['ok' => false, 'error' => 'no file'], 404);
    }
    $path = FILES_DIR . '/' . $j['file'];
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $j['id'] . '.' . pathinfo($j['file'], PATHINFO_EXTENSION) . '"');
    readfile($path);
    exit;

case 'done':
case 'failed':
    $j = machine_job($m, $_POST['j'] ?? '');
    if (!$j || $j['status'] !== 'printing') json_out(['ok' => false, 'error' => 'job not printing']);
    delete_job_file($j);
    $msg = $action === 'failed' ? mb_substr((string)($_POST['message'] ?? 'Printer error'), 0, 200) : '';
    db()->prepare('UPDATE jobs SET status = ?, done_at = ?, message = ?, file = \'\' WHERE id = ?')
        ->execute([$action, time(), $msg, $j['id']]);
    json_out(['ok' => true]);

default:
    json_out(['ok' => false, 'error' => 'unknown action'], 400);
}
