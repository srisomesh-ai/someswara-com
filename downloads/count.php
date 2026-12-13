<?php
// Download count for the someswara.com app cards: {"reelcut": 123}
header('Content-Type: application/json');
header('Cache-Control: no-store');
$n = (int) @file_get_contents(__DIR__ . '/.counts/reelcut.txt');
echo json_encode(['reelcut' => $n]);
