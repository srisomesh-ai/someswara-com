<?php
// Customers arrive via the machine QR (upload.php?m=CODE); the owner uses admin.php.
if (!empty($_GET['m'])) {
    header('Location: upload.php?m=' . rawurlencode($_GET['m']));
} else {
    header('Location: admin.php');
}
exit;
