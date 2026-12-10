<?php
// Self Print — settings (cloud web app + machines with SIM internet)
// Razorpay keys and the admin password are set from the admin page (Settings)
// and stored in data/settings.json, so no secrets live in git.

return [
    'PRICE_BW'        => 2,      // ₹ per page, black & white
    'PRICE_COLOR'     => 10,     // ₹ per page, colour
    'MAX_COPIES'      => 50,
    'MAX_PAGES'       => 200,
    'MAX_MB'          => 20,
    'OFFLINE_AFTER'   => 60,     // seconds without a machine poll = offline
    'UNPAID_EXPIRY'   => 1800,   // unpaid uploads deleted after 30 min
    'BRAND'           => 'Self Print',
    'PAYMENT_MODE'    => 'counter', // 'counter' = customer submits, pays at the shop counter; 'razorpay' = pay online first
    'DEFAULT_ADMIN_PASS' => 'print@2026', // used until a password is set in Settings
];
