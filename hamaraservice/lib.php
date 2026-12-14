<?php
// HamaraService sign-ups: shared helpers (where data is kept, login, sign-up storage).

// Data lives next to the website folder (hs-data/), outside what a deploy replaces.
// If that place cannot be used, it falls back to data/ here, which is blocked from the web.
function pick_data_dir(): string {
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    if ($root !== '' && strpos(__DIR__, $root) === 0) {
        $dir = dirname($root) . '/hs-data';
        if ((@is_dir($dir) || @mkdir($dir, 0700, true)) && @is_writable($dir)) return $dir;
    }
    return __DIR__ . '/data';
}
define('DATA_DIR', pick_data_dir());
const TYPES = ['customer' => 'customers.json', 'provider' => 'providers.json'];
const MAX_PER_HOUR = 8;   // sign-ups allowed from one internet address in an hour

date_default_timezone_set('Asia/Kolkata');
if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0700, true);

// ---------- storage ----------
function read_json(string $file, $default = []) {
    $p = DATA_DIR . "/$file";
    if (!is_file($p)) return $default;
    $d = json_decode((string)file_get_contents($p), true);
    return is_array($d) ? $d : $default;
}

function write_json(string $file, $data): void {
    $p = DATA_DIR . "/$file";
    $tmp = $p . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false || !rename($tmp, $p)) @unlink($tmp);
}

// Read, change and save a file while holding a lock, so two sign-ups at the same moment both get saved.
function change_json(string $file, callable $fn) {
    $lock = fopen(DATA_DIR . '/.lock', 'c');
    flock($lock, LOCK_EX);
    $data = read_json($file);
    $result = $fn($data);
    write_json($file, $data);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $result;
}

function settings(): array { return read_json('settings.json'); }
function is_setup(): bool { return !empty(settings()['password_hash']); }

// ---------- login ----------
function start_session(): void {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    session_name('hsadmin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $dir === '' ? '/' : $dir . '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
function logged_in(): bool { return !empty($_SESSION['hs_admin']); }

function login_locked(): int {
    $left = (int)(read_json('login.json')['until'] ?? 0) - time();
    return $left > 0 ? $left : 0;
}
function login_failed(): void {
    $fails = (int)(read_json('login.json')['fails'] ?? 0) + 1;
    write_json('login.json', ['fails' => $fails >= 8 ? 0 : $fails, 'until' => $fails >= 8 ? time() + 600 : 0]);
}

// ---------- sign-ups ----------
function clean($v, int $max = 200): string {
    $s = is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v;
    $s = preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $s);
    return mb_substr(trim($s), 0, $max);
}
function clean_list($v, int $maxItems = 30): array {
    $out = [];
    foreach ((array)$v as $x) { $x = clean($x, 60); if ($x !== '') $out[] = $x; }
    return array_slice(array_values(array_unique($out)), 0, $maxItems);
}
function mobile($v): string {
    $d = preg_replace('~\D~', '', (string)$v);
    if (strlen($d) > 10 && substr($d, 0, 2) === '91') $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('~^[6-9]\d{9}$~', $d) ? $d : '';
}

// Too many sign-ups from one address in the last hour? Keeps a short list per hashed address.
function rate_limited(): bool {
    $ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|hs');
    return change_json('rate.json', function (array &$r) use ($ip) {
        $now = time();
        foreach ($r as $k => $times) {
            $r[$k] = array_values(array_filter($times, fn($t) => $t > $now - 3600));
            if (!$r[$k]) unset($r[$k]);
        }
        if (count($r[$ip] ?? []) >= MAX_PER_HOUR) return true;
        $r[$ip][] = $now;
        return false;
    });
}

function new_id(string $type): string {
    return ($type === 'customer' ? 'C' : 'P') . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
}

function notify(string $type, array $rec): void {
    $to = trim((string)(settings()['notify_email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    $what = $type === 'customer' ? 'New customer request' : 'New provider sign-up';
    $lines = [];
    foreach ($rec as $k => $v) if ($v !== '' && $v !== [] && !in_array($k, ['status', 'notes', 'history'], true)) $lines[] = "$k: " . (is_array($v) ? implode(', ', $v) : $v);
    $host = preg_replace('~[^a-z0-9.\-]~i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    @mail($to, "HamaraService: $what ({$rec['name']})", implode("\n", $lines), "From: HamaraService <no-reply@$host>\r\nContent-Type: text/plain; charset=utf-8");
}
