# Self Print

Self-service print machines. Each machine has a QR sticker. The customer scans it, uploads a PDF or photo, picks copies and B&W or colour, and pays by Razorpay (UPI or card). The machine prints automatically.

Each machine is a printer plus a Raspberry Pi with SIM internet (4G dongle). The web app runs on the server.

## Files
- `upload.php?m=CODE`: customer page (opened from the machine QR)
- `api.php`: customer API (upload, Razorpay order, verify, status, cancel)
- `agent.php`: machine API (poll for paid jobs, download file, report done or failed). Uses the machine code and token.
- `admin.php`: owner dashboard: earnings, machines online/offline, QR stickers, jobs, Razorpay keys, password
- `sim.php`: browser printer simulator. It acts as a machine for testing (opened from admin).
- `agent/kiosk_agent.py`: the real agent for the Raspberry Pi
- `config.php`: prices (B&W ₹2, colour ₹10 per page), limits
- `data/`: SQLite DB, settings (Razorpay keys), uploaded files. Web access is blocked, and files are deleted after printing.

## Test
1. Open `/print/admin.php` (first password `print@2026`; change it in Settings).
2. Click **Printer simulator** for the test machine and keep it open. The machine then shows as online.
3. Click **QR sticker** and scan it with your phone. Upload, pay, and the simulator "prints".
4. Without Razorpay keys, the phone shows a **Demo pay** button. Add the test key ID and secret in Settings to use real Razorpay test checkout.

## Real machine (Raspberry Pi)
1. Raspberry Pi OS Lite, 4G dongle or SIM HAT for internet.
2. `sudo apt install cups python3`, then `sudo usermod -aG lpadmin pi`. Add the USB printer in CUPS (`http://localhost:631`).
3. Copy `kiosk_agent.py` to the Pi and run the command shown in admin → Machines → Setup:
   `python3 kiosk_agent.py https://someswara.com/print/ <CODE> <TOKEN> [printer_name]`
4. Make it start on boot (systemd service with `Restart=always`).
5. Print the QR sticker from admin and stick it on the machine.

## Shop PC (Windows) — Provider app
Customers scan the shop QR, upload, and press **Submit to shop**. They pay at the counter (`PAYMENT_MODE = 'counter'` in `config.php`; set `'razorpay'` for online payment).
The job arrives in **SelfPrintProvider.exe** on the shop PC:
- **Auto print ON**: each job prints as soon as it arrives.
- **Auto print OFF**: jobs wait in the list; press **Print**.

Download: GitHub release `print-provider-latest` (built by `.github/workflows/print-provider.yml`, source in `print-provider/`).
First run: paste the setup code from admin → Machines → Setup (`SP1:...`) and pick the printer. Printing is silent via bundled SumatraPDF; files are deleted after printing.
