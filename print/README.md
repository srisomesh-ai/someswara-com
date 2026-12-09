# Self Print Kiosk

Offline coin-operated print kiosk. The customer joins the kiosk Wi-Fi, scans the QR code, uploads a file, and picks copies and B&W or colour. They pay coins or notes into the machine, and printing starts automatically.

- `index.php`: kiosk screen (2 QR codes, payment due, printing status)
- `upload.php`: phone page
- `api.php`: state, upload, cancel, coin
- `config.php`: prices (B&W ₹2, colour ₹10 per page), mode, Wi-Fi
- `data/`: state, job log (`jobs.log`), uploaded files (deleted after printing). Web access is blocked.

## Test (someswara.com/print)
`PRINT_MODE = 'simulate'`: printing is simulated, and the coin buttons on the kiosk screen act as the money input.

## Real kiosk (no internet, power only)
Hardware: Raspberry Pi 4/5 (or Zero 2 W), USB laser printer, coin/note acceptor, and a 7–10" screen (optional).

1. Raspberry Pi OS Lite → `sudo apt install apache2 php libapache2-mod-php cups poppler-utils`
2. `sudo usermod -aG lpadmin www-data`, then add the printer in CUPS (`http://localhost:631`) and set it as default.
3. Copy this `print/` folder to `/var/www/html/print`, `chown -R www-data data`.
4. Set `PRINT_MODE` to `'cups'` in `config.php`, and set `WIFI_SSID`/`WIFI_PASS`.
5. Hotspot: `nmcli dev wifi hotspot ifname wlan0 ssid PrintKiosk password print1234` (set autoconnect).
6. Screen: Chromium kiosk mode → `http://localhost/print/`
7. Coin acceptor (pulse output → GPIO): a small script posts each coin to
   `curl -d amount=5 http://127.0.0.1/print/api.php?action=coin` (localhost only in cups mode).

Without a screen: stick a printed QR of `http://<pi-ip>/print/upload.php` on the machine. The phone shows the amount and payment progress.
