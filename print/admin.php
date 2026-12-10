<?php
// Self Print — owner dashboard: machines, QR stickers, jobs, earnings, settings
require __DIR__ . '/lib.php';
session_name('selfprint_admin');
session_start();

function admin_pass() {
    global $CFG;
    $s = settings();
    return $s['admin_pass_hash'] ?? password_hash($CFG['DEFAULT_ADMIN_PASS'], PASSWORD_DEFAULT);
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function go($q = '') { header('Location: admin.php' . $q); exit; }

if (isset($_GET['logout'])) { session_destroy(); go(); }
if (!empty($_POST['login'])) {
    if (password_verify($_POST['password'] ?? '', admin_pass())) { $_SESSION['ok'] = 1; go(); }
    $loginError = 'Wrong password';
}
$authed = !empty($_SESSION['ok']);

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['a'] ?? '';
    if ($a === 'add_machine' && trim($_POST['name'] ?? '') !== '') {
        add_machine(trim($_POST['name']), trim($_POST['location'] ?? ''));
    } elseif ($a === 'toggle') {
        db()->prepare('UPDATE machines SET active = 1 - active WHERE id = ?')->execute([(int)$_POST['id']]);
    } elseif ($a === 'edit_machine') {
        db()->prepare('UPDATE machines SET name = ?, location = ? WHERE id = ?')
            ->execute([trim($_POST['name']), trim($_POST['location']), (int)$_POST['id']]);
    } elseif ($a === 'job_status' && in_array($_POST['status'], ['done', 'failed', 'paid'], true)) {
        $j = get_job($_POST['id']);
        if ($j) {
            if ($_POST['status'] !== 'paid') delete_job_file($j);
            db()->prepare("UPDATE jobs SET status = ?, message = ?, file = CASE WHEN ? = 'paid' THEN file ELSE '' END WHERE id = ?")
                ->execute([$_POST['status'], $_POST['status'] === 'failed' ? 'Marked failed by admin' : $j['message'], $_POST['status'], $j['id']]);
        }
    } elseif ($a === 'settings') {
        $s = settings();
        $s['rz_key_id'] = trim($_POST['rz_key_id'] ?? '');
        if (trim($_POST['rz_key_secret'] ?? '') !== '') $s['rz_key_secret'] = trim($_POST['rz_key_secret']);
        if (!empty($_POST['clear_secret'])) $s['rz_key_secret'] = '';
        if (strlen($_POST['new_pass'] ?? '') >= 6) $s['admin_pass_hash'] = password_hash($_POST['new_pass'], PASSWORD_DEFAULT);
        save_settings($s);
        go('?saved=1#settings');
    }
    go();
}

// Printable QR sticker for one machine
if ($authed && isset($_GET['sticker'])) {
    $m = machine_by_code($_GET['sticker']);
    if (!$m) go();
    $url = base_url() . 'upload.php?m=' . $m['code'];
    ?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>QR — <?= h($m['name']) ?></title>
    <style>body{font-family:system-ui,Arial,sans-serif;text-align:center;margin:30px}.s{display:inline-block;border:3px solid #0f766e;border-radius:18px;padding:24px 30px;width:340px}
    h1{color:#0f766e;margin:0 0 4px;font-size:30px}.q svg{width:260px;height:260px}.p{font-size:18px;margin:6px 0}.c{color:#6b7280;font-size:13px}
    ol{text-align:left;font-size:15px;padding-left:22px}@media print{button{display:none}}</style></head><body>
    <div class="s"><h1><?= h($CFG['BRAND']) ?></h1><div class="p">Scan · Upload · Pay · Print</div>
    <div class="q" id="q"></div>
    <div class="p"><b>B&amp;W ₹<?= $CFG['PRICE_BW'] ?></b>/page &nbsp; <b>Colour ₹<?= $CFG['PRICE_COLOR'] ?></b>/page</div>
    <ol><li>Scan this QR with your phone camera</li><li>Choose your PDF or photo and copies</li><li>Pay by UPI — printing starts automatically</li></ol>
    <div class="c">Machine <?= h($m['code']) ?> · <?= h($m['name']) ?></div></div>
    <p><button onclick="print()">Print sticker</button></p>
    <script src="lib/qrcode.js"></script><script>const q=qrcode(0,'M');q.addData(<?= json_encode($url) ?>);q.make();
    document.getElementById('q').innerHTML=q.createSvgTag({cellSize:6,margin:2,scalable:true});</script></body></html><?php
    exit;
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Self Print — Admin</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f3f4f6; color: #111827; }
  header { background: #0f766e; color: #fff; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center; }
  header b { font-size: 19px; } header a { color: #fff; font-size: 14px; }
  .wrap { max-width: 1100px; margin: 0 auto; padding: 16px; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 16px; margin-bottom: 16px; overflow-x: auto; }
  h2 { font-size: 17px; margin: 0 0 12px; }
  .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 16px; }
  .stat { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px; }
  .stat small { color: #6b7280; display: block; font-size: 13px; } .stat b { font-size: 24px; }
  table { width: 100%; border-collapse: collapse; font-size: 14px; }
  th, td { text-align: left; padding: 8px 6px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; }
  th { color: #6b7280; font-weight: 500; font-size: 13px; }
  .dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; }
  .on { background: #16a34a; } .off { background: #dc2626; } .dis { background: #9ca3af; }
  .pill { font-size: 12px; padding: 2px 8px; border-radius: 10px; background: #f3f4f6; white-space: nowrap; }
  .pill.done { background: #dcfce7; color: #166534; } .pill.failed { background: #fee2e2; color: #991b1b; }
  .pill.paid, .pill.printing { background: #e0f2fe; color: #075985; } .pill.demo { background: #fef3c7; color: #92400e; }
  input, button, select { font: inherit; padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; }
  button { cursor: pointer; } button.p { background: #0f766e; color: #fff; border-color: #0f766e; }
  form.inline { display: inline; }
  .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  code { font-size: 12px; background: #f3f4f6; padding: 2px 5px; border-radius: 4px; word-break: break-all; }
  .muted { color: #6b7280; font-size: 13px; }
  .login { max-width: 340px; margin: 80px auto; }
</style>
</head>
<body>
<?php if (!$authed): ?>
  <div class="card login"><h2>Self Print admin</h2>
    <form method="post" class="row"><input type="password" name="password" placeholder="Password" autofocus style="flex:1">
    <button class="p" name="login" value="1">Log in</button></form>
    <?php if (!empty($loginError)): ?><p style="color:#b91c1c"><?= h($loginError) ?></p><?php endif; ?>
  </div>
<?php else:
    cleanup_unpaid();
    $today = strtotime('today');
    $sum = function ($where, $args) {
        $st = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(pages*copies),0) prints, COALESCE(SUM(amount),0) amt FROM jobs WHERE $where");
        $st->execute($args); return $st->fetch();
    };
    $t = $sum("status = 'done' AND demo = 0 AND done_at >= ?", [$today]);
    $all = $sum("status = 'done' AND demo = 0", []);
    $machines = db()->query('SELECT * FROM machines ORDER BY id')->fetchAll();
    $perMachine = [];
    foreach (db()->query("SELECT machine_id, COUNT(*) n, SUM(pages*copies) prints, SUM(amount) amt FROM jobs WHERE status='done' AND demo=0 GROUP BY machine_id") as $r) $perMachine[$r['machine_id']] = $r;
    $jobs = db()->query('SELECT j.*, m.code mcode, m.name mname FROM jobs j LEFT JOIN machines m ON m.id = j.machine_id ORDER BY j.created DESC LIMIT 60')->fetchAll();
    $s = settings();
    $online = 0; foreach ($machines as $m) if (machine_online($m)) $online++;
?>
<header><b>Self Print admin</b><a href="?logout=1">Log out</a></header>
<div class="wrap">
  <?php if (!rz_keys()): ?><div class="card" style="background:#fffbeb;border-color:#fde68a">Test mode: Razorpay keys are not set, so customers see a demo pay button. Add keys in <a href="#settings">Settings</a>.</div><?php endif; ?>
  <div class="stats">
    <div class="stat"><small>Today's earnings</small><b>₹<?= (int)$t['amt'] ?></b></div>
    <div class="stat"><small>Today's prints</small><b><?= (int)$t['prints'] ?></b></div>
    <div class="stat"><small>Total earnings</small><b>₹<?= (int)$all['amt'] ?></b></div>
    <div class="stat"><small>Machines online</small><b><?= $online ?> / <?= count($machines) ?></b></div>
  </div>

  <div class="card"><h2>Machines</h2>
    <table><tr><th>Machine</th><th>Status</th><th>Printer</th><th>Jobs</th><th>Earned</th><th></th></tr>
    <?php foreach ($machines as $m): $pm = $perMachine[$m['id']] ?? ['n' => 0, 'prints' => 0, 'amt' => 0]; ?>
      <tr><td><b><?= h($m['name']) ?></b> <span class="muted"><?= h($m['code']) ?></span><br><span class="muted"><?= h($m['location']) ?></span></td>
      <td><?php if (!$m['active']): ?><span class="dot dis"></span>Paused<?php elseif (machine_online($m)): ?><span class="dot on"></span>Online<?php else: ?><span class="dot off"></span>Offline<?php endif; ?>
        <br><span class="muted"><?= $m['last_seen'] ? 'seen ' . date('d M H:i', $m['last_seen']) : 'never connected' ?></span></td>
      <td class="muted"><?= h($m['printer_status'] ?: '—') ?></td>
      <td><?= (int)$pm['n'] ?> <span class="muted">(<?= (int)$pm['prints'] ?> prints)</span></td>
      <td>₹<?= (int)$pm['amt'] ?></td>
      <td class="row">
        <a href="?sticker=<?= h($m['code']) ?>" target="_blank"><button>QR sticker</button></a>
        <a href="sim.php?m=<?= h($m['code']) ?>&token=<?= h($m['token']) ?>" target="_blank"><button>Printer simulator</button></a>
        <form method="post" class="inline"><input type="hidden" name="a" value="toggle"><input type="hidden" name="id" value="<?= $m['id'] ?>"><button><?= $m['active'] ? 'Pause' : 'Resume' ?></button></form>
        <details><summary class="muted" style="cursor:pointer">Setup</summary>
          <p class="muted">Provider app (shop PC) setup code: <code style="user-select:all"><?= h('SP1:' . rtrim(strtr(base64_encode(base_url() . '|' . $m['code'] . '|' . $m['token']), '+/', '-_'), '=')) ?></code></p>
          <p class="muted">Pi agent: <code>python3 kiosk_agent.py <?= h(base_url()) ?> <?= h($m['code']) ?> <?= h($m['token']) ?></code></p>
          <form method="post" class="row"><input type="hidden" name="a" value="edit_machine"><input type="hidden" name="id" value="<?= $m['id'] ?>">
            <input name="name" value="<?= h($m['name']) ?>"><input name="location" value="<?= h($m['location']) ?>"><button>Save</button></form>
        </details></td></tr>
    <?php endforeach; ?></table>
    <form method="post" class="row" style="margin-top:12px"><input type="hidden" name="a" value="add_machine">
      <input name="name" placeholder="Machine name" required><input name="location" placeholder="Location"><button class="p">Add machine</button></form>
  </div>

  <div class="card"><h2>Recent jobs</h2>
    <table><tr><th>Time</th><th>Machine</th><th>File</th><th>Prints</th><th>Amount</th><th>Status</th><th>Payment</th><th></th></tr>
    <?php foreach ($jobs as $j): ?>
      <tr><td class="muted"><?= date('d M H:i', $j['created']) ?></td><td><?= h($j['mname']) ?></td>
      <td style="max-width:180px;word-break:break-all"><?= h($j['name']) ?></td>
      <td><?= $j['pages'] ?>p × <?= $j['copies'] ?> <?= $j['color'] ? 'colour' : 'B&amp;W' ?></td><td>₹<?= $j['amount'] ?></td>
      <td><span class="pill <?= h($j['status']) ?>"><?= h($j['status']) ?></span><?php if ($j['message']): ?><br><span class="muted"><?= h($j['message']) ?></span><?php endif; ?></td>
      <td><?php if ($j['demo']): ?><span class="pill demo">demo</span><?php else: ?><code><?= h($j['rz_payment'] ?: '—') ?></code><?php endif; ?></td>
      <td><?php if ($j['status'] === 'printing'): ?>
        <form method="post" class="inline"><input type="hidden" name="a" value="job_status"><input type="hidden" name="id" value="<?= h($j['id']) ?>">
          <button name="status" value="done">Mark printed</button> <button name="status" value="failed">Mark failed</button></form>
      <?php endif; ?></td></tr>
    <?php endforeach; if (!$jobs): ?><tr><td colspan="8" class="muted">No jobs yet.</td></tr><?php endif; ?></table>
  </div>

  <div class="card" id="settings"><h2>Settings</h2>
    <?php if (isset($_GET['saved'])): ?><p style="color:#166534">Saved.</p><?php endif; ?>
    <form method="post"><input type="hidden" name="a" value="settings">
      <p class="row"><label style="width:150px">Razorpay key ID</label><input name="rz_key_id" value="<?= h($s['rz_key_id'] ?? '') ?>" placeholder="rzp_test_..." style="flex:1;min-width:220px"></p>
      <p class="row"><label style="width:150px">Razorpay key secret</label><input name="rz_key_secret" type="password" placeholder="<?= !empty($s['rz_key_secret']) ? 'Saved — leave blank to keep' : 'Not set' ?>" style="flex:1;min-width:220px">
        <?php if (!empty($s['rz_key_secret'])): ?><label class="muted"><input type="checkbox" name="clear_secret" value="1"> remove</label><?php endif; ?></p>
      <p class="row"><label style="width:150px">New admin password</label><input name="new_pass" type="password" placeholder="6+ characters, leave blank to keep" style="flex:1;min-width:220px"></p>
      <button class="p">Save settings</button>
    </form>
  </div>
</div>
<?php endif; ?>
</body>
</html>
