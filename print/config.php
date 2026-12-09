<?php
// Self Print Kiosk — settings
// On someswara.com this runs in 'simulate' mode (no real printer, coin buttons on screen).
// On the real kiosk (Raspberry Pi + printer, no internet) set PRINT_MODE to 'cups'.

return [
    'PRINT_MODE'     => 'simulate',   // 'simulate' or 'cups'
    'PRINTER'        => '',           // CUPS printer name ('' = default printer)
    'PRICE_BW'       => 2,            // ₹ per page, black & white
    'PRICE_COLOR'    => 10,           // ₹ per page, colour
    'MAX_COPIES'     => 50,
    'MAX_PAGES'      => 200,          // pages per file
    'MAX_MB'         => 20,
    'PAY_TIMEOUT'    => 300,          // seconds to start paying before the job is cancelled
    'WIFI_SSID'      => 'PrintKiosk', // kiosk's own Wi-Fi hotspot (shown as QR 1)
    'WIFI_PASS'      => 'print1234',
    'KIOSK_NAME'     => 'Self Print',
    // Coin/note acceptor on the real kiosk posts to api.php?action=coin from 127.0.0.1 only.
];
