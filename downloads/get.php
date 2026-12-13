<?php
// ReelCut download counter (owner, 13 Dec 2026): counts each download, then hands over the APK.
// someswara.com/reelcut and /downloads/ReelCut.apk both come here (.htaccess); ?c=1 is the real file.
$apps = ['reelcut' => '/downloads/ReelCut.apk'];
$app = $_GET['app'] ?? '';
if (!isset($apps[$app])) { http_response_code(404); exit('Not found'); }

$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$range = $_SERVER['HTTP_RANGE'] ?? '';
$isBot = $ua === '' || preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|twitter|slack|discord|skype|curl|wget|python|headless/i', $ua);
$resume = $range !== '' && !preg_match('/^bytes=0-/', $range);   // a download carrying on, not a new one
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$isBot && !$resume) {
    $dir = __DIR__ . '/.counts';
    if (!is_dir($dir)) @mkdir($dir, 0755);
    $f = @fopen("$dir/$app.txt", 'c+');
    if ($f && flock($f, LOCK_EX)) {
        $n = (int) stream_get_contents($f) + 1;
        ftruncate($f, 0); rewind($f); fwrite($f, (string) $n); fflush($f);
        flock($f, LOCK_UN);
    }
    if ($f) fclose($f);
}
header('Cache-Control: no-store');
header('Location: ' . $apps[$app] . '?c=1', true, 302);
