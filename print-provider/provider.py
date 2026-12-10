"""Self Print — Provider app for the shop PC (Windows).

Customers scan the shop QR, upload a PDF/photo and submit. The job arrives here and
prints on this PC's printer, either automatically (Auto print ON) or when the shop
owner presses Print (Auto print OFF). Printing is silent via the bundled SumatraPDF.
Files are deleted from the PC after printing.
"""
import base64
import json
import os
import queue
import subprocess
import sys
import tempfile
import threading
import time
import tkinter as tk
import urllib.parse
import urllib.request
from tkinter import messagebox, ttk

APP_NAME = 'Self Print'
POLL_SECONDS = 3
CFG_DIR = os.path.join(os.environ.get('APPDATA') or os.path.expanduser('~'), 'SelfPrint')
CFG_FILE = os.path.join(CFG_DIR, 'config.json')
LOG_FILE = os.path.join(CFG_DIR, 'provider.log')
NO_WINDOW = 0x08000000 if os.name == 'nt' else 0

TEAL = '#0f766e'
GREEN = '#15803d'
RED = '#b91c1c'
GREY = '#6b7280'
BG = '#f3f4f6'


def log(msg):
    try:
        os.makedirs(CFG_DIR, exist_ok=True)
        with open(LOG_FILE, 'a', encoding='utf-8') as f:
            f.write(time.strftime('%Y-%m-%d %H:%M:%S ') + msg + '\n')
    except OSError:
        pass


def load_cfg():
    try:
        with open(CFG_FILE, encoding='utf-8') as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}


def save_cfg(cfg):
    os.makedirs(CFG_DIR, exist_ok=True)
    with open(CFG_FILE, 'w', encoding='utf-8') as f:
        json.dump(cfg, f, indent=2)


def parse_setup_code(code):
    """Setup code from the admin page: SP1:<base64 of server|machine|token>."""
    code = code.strip()
    if not code.startswith('SP1:'):
        raise ValueError('Setup code should start with SP1:')
    raw = base64.urlsafe_b64decode(code[4:] + '=' * (-len(code[4:]) % 4)).decode()
    server, machine, token = raw.split('|')
    return {'server': server.rstrip('/') + '/', 'code': machine, 'token': token}


def sumatra_path():
    base = getattr(sys, '_MEIPASS', os.path.dirname(os.path.abspath(__file__)))
    return os.path.join(base, 'SumatraPDF.exe')


def list_printers():
    if os.name != 'nt':
        return [], ''
    try:
        ps = ('$d=(Get-CimInstance Win32_Printer | Where-Object Default).Name; '
              '"DEFAULT:" + $d; Get-Printer | ForEach-Object { $_.Name }')
        out = subprocess.run(['powershell', '-NoProfile', '-Command', ps], capture_output=True,
                             text=True, timeout=20, creationflags=NO_WINDOW).stdout
        lines = [l.strip() for l in out.splitlines() if l.strip()]
        default = ''
        names = []
        for l in lines:
            if l.startswith('DEFAULT:'):
                default = l[8:]
            elif l not in names:
                names.append(l)
        return names, default
    except Exception as e:
        log('printer list failed: %s' % e)
        return [], ''


class Api:
    def __init__(self, cfg):
        self.server, self.code, self.token = cfg['server'], cfg['code'], cfg['token']

    def call(self, action, **data):
        data.update(m=self.code, token=self.token)
        req = urllib.request.Request(self.server + 'agent.php?action=' + action,
                                     data=urllib.parse.urlencode(data).encode())
        with urllib.request.urlopen(req, timeout=30) as r:
            return json.loads(r.read().decode())

    def download(self, job_id, ext):
        q = urllib.parse.urlencode({'action': 'file', 'j': job_id, 'm': self.code, 'token': self.token})
        fd, path = tempfile.mkstemp(suffix='.' + (ext or 'pdf'), prefix='selfprint_')
        with urllib.request.urlopen(self.server + 'agent.php?' + q, timeout=180) as r, os.fdopen(fd, 'wb') as f:
            while True:
                chunk = r.read(65536)
                if not chunk:
                    break
                f.write(chunk)
        return path


def print_file(path, copies, color, printer):
    exe = sumatra_path()
    if not os.path.exists(exe):
        raise RuntimeError('SumatraPDF.exe is missing next to the app')
    settings = '%dx,%s,fit' % (copies, 'color' if color else 'monochrome')
    cmd = [exe]
    cmd += ['-print-to', printer] if printer else ['-print-to-default']
    cmd += ['-print-settings', settings, '-silent', path]
    res = subprocess.run(cmd, capture_output=True, text=True, timeout=600, creationflags=NO_WINDOW)
    if res.returncode != 0:
        raise RuntimeError((res.stderr or res.stdout or 'print failed (code %d)' % res.returncode).strip())


class SetupDialog(tk.Toplevel):
    def __init__(self, master, cfg):
        super().__init__(master)
        self.title('Self Print — Setup')
        self.configure(bg='white', padx=20, pady=16)
        self.resizable(False, False)
        self.result = None
        self.cfg = dict(cfg)
        tk.Label(self, text='Connect this PC to your shop', font=('Segoe UI', 13, 'bold'), bg='white').pack(anchor='w')
        tk.Label(self, text='Paste the setup code from the admin page (Machines → Setup).',
                 fg=GREY, bg='white').pack(anchor='w', pady=(2, 8))
        self.code = tk.Entry(self, width=60)
        self.code.pack(fill='x')
        if cfg.get('code'):
            tk.Label(self, text='Currently connected as %s. Leave blank to keep.' % cfg['code'],
                     fg=GREY, bg='white').pack(anchor='w', pady=(2, 0))
        tk.Label(self, text='Printer', font=('Segoe UI', 10, 'bold'), bg='white').pack(anchor='w', pady=(14, 2))
        names, default = list_printers()
        self.printer = ttk.Combobox(self, values=['(Windows default printer)'] + names, state='readonly', width=57)
        current = cfg.get('printer') or ''
        self.printer.set(current if current in names else '(Windows default printer)')
        self.printer.pack(fill='x')
        if default:
            tk.Label(self, text='Windows default: %s' % default, fg=GREY, bg='white').pack(anchor='w', pady=(2, 0))
        tk.Button(self, text='Save', bg=TEAL, fg='white', relief='flat', padx=18, pady=6,
                  command=self.save).pack(anchor='e', pady=(16, 0))
        self.grab_set()
        self.code.focus_set()

    def save(self):
        cfg = dict(self.cfg)
        text = self.code.get().strip()
        if text:
            try:
                cfg.update(parse_setup_code(text))
            except Exception:
                messagebox.showerror(APP_NAME, 'That setup code is not valid. Copy it again from the admin page.', parent=self)
                return
        if not cfg.get('code'):
            messagebox.showerror(APP_NAME, 'Please paste the setup code.', parent=self)
            return
        p = self.printer.get()
        cfg['printer'] = '' if p.startswith('(') else p
        self.result = cfg
        self.destroy()


class App(tk.Tk):
    def __init__(self):
        super().__init__()
        self.title(APP_NAME)
        self.geometry('560x620')
        self.minsize(480, 480)
        self.configure(bg=BG)
        self.cfg = load_cfg()
        self.cfg.setdefault('auto', True)
        self.events = queue.Queue()
        self.printing = None          # job id currently printing on this PC
        self.recent = []              # finished jobs shown as Done / Failed
        self.jobs = []                # waiting / printing jobs from the server
        self.online = None
        self.lock = threading.Lock()
        self.build_ui()
        if not self.cfg.get('code'):
            self.after(200, self.open_setup)
        threading.Thread(target=self.worker, daemon=True).start()
        self.after(300, self.drain)

    # ---------- UI ----------
    def build_ui(self):
        card = tk.Frame(self, bg='white', highlightbackground='#e5e7eb', highlightthickness=1)
        card.pack(fill='both', expand=True, padx=14, pady=14)
        top = tk.Frame(card, bg='white')
        top.pack(fill='x', padx=16, pady=(14, 8))
        left = tk.Frame(top, bg='white')
        left.pack(side='left')
        self.title_lbl = tk.Label(left, text=APP_NAME, font=('Segoe UI', 15, 'bold'), bg='white')
        self.title_lbl.pack(anchor='w')
        self.status_lbl = tk.Label(left, text='Connecting…', fg=GREY, bg='white', font=('Segoe UI', 9))
        self.status_lbl.pack(anchor='w')
        right = tk.Frame(top, bg='white')
        right.pack(side='right')
        self.auto_btn = tk.Button(right, relief='flat', padx=12, pady=5, command=self.toggle_auto)
        self.auto_btn.pack(side='left')
        tk.Button(right, text='⚙', relief='flat', bg='white', command=self.open_setup).pack(side='left', padx=(6, 0))
        self.paint_auto()

        stats = tk.Frame(card, bg='white')
        stats.pack(fill='x', padx=16, pady=(0, 10))
        self.today_jobs = self.stat(stats, "Today's jobs")
        self.today_pages = self.stat(stats, 'Pages printed')

        tk.Label(card, text='Incoming jobs', font=('Segoe UI', 10, 'bold'), bg='white').pack(anchor='w', padx=16)
        wrap = tk.Frame(card, bg='white')
        wrap.pack(fill='both', expand=True, padx=16)
        self.canvas = tk.Canvas(wrap, bg='white', highlightthickness=0)
        sb = ttk.Scrollbar(wrap, orient='vertical', command=self.canvas.yview)
        self.list_frame = tk.Frame(self.canvas, bg='white')
        self.list_frame.bind('<Configure>', lambda e: self.canvas.configure(scrollregion=self.canvas.bbox('all')))
        self.win = self.canvas.create_window((0, 0), window=self.list_frame, anchor='nw')
        self.canvas.bind('<Configure>', lambda e: self.canvas.itemconfigure(self.win, width=e.width))
        self.canvas.configure(yscrollcommand=sb.set)
        self.canvas.pack(side='left', fill='both', expand=True)
        sb.pack(side='right', fill='y')
        tk.Label(card, text='Files are deleted from the PC after printing.', fg=GREY, bg='white',
                 font=('Segoe UI', 9)).pack(anchor='w', padx=16, pady=(6, 12))

    def stat(self, parent, label):
        f = tk.Frame(parent, bg=BG, padx=10, pady=8)
        f.pack(side='left', fill='x', expand=True, padx=(0, 8))
        tk.Label(f, text=label, fg=GREY, bg=BG, font=('Segoe UI', 9)).pack(anchor='w')
        v = tk.Label(f, text='0', bg=BG, font=('Segoe UI', 17, 'bold'))
        v.pack(anchor='w')
        return v

    def paint_auto(self):
        on = self.cfg.get('auto', True)
        self.auto_btn.configure(text='Auto print: ON' if on else 'Auto print: OFF',
                                bg=TEAL if on else '#e5e7eb', fg='white' if on else '#111827')

    def toggle_auto(self):
        self.cfg['auto'] = not self.cfg.get('auto', True)
        save_cfg(self.cfg)
        self.paint_auto()
        self.render_jobs()

    def open_setup(self):
        d = SetupDialog(self, self.cfg)
        self.wait_window(d)
        if d.result:
            d.result['auto'] = self.cfg.get('auto', True)
            self.cfg = d.result
            save_cfg(self.cfg)
            self.status_lbl.configure(text='Connecting…', fg=GREY)

    def describe(self, j):
        kind = 'Colour' if j.get('color') else 'B&W'
        return '%s · %dp × %d · %s' % (j.get('name') or 'file', j.get('pages', 1), j.get('copies', 1), kind)

    def render_jobs(self):
        for w in self.list_frame.winfo_children():
            w.destroy()
        rows = list(self.jobs) + self.recent
        if not rows:
            tk.Label(self.list_frame, text='No jobs right now. Waiting for customers…', fg=GREY,
                     bg='white').pack(anchor='w', pady=10)
            return
        auto = self.cfg.get('auto', True)
        for j in rows:
            row = tk.Frame(self.list_frame, bg='white')
            row.pack(fill='x')
            tk.Frame(row, bg='#e5e7eb', height=1).pack(fill='x')
            inner = tk.Frame(row, bg='white')
            inner.pack(fill='x', pady=7)
            icon = '🖼' if j.get('ext') in ('jpg', 'jpeg', 'png') else '📄'
            tk.Label(inner, text=icon, bg='white').pack(side='left')
            tk.Label(inner, text=self.describe(j), bg='white', anchor='w').pack(side='left', fill='x', expand=True, padx=6)
            st = j.get('_local') or j.get('status')
            if st == 'done':
                tk.Label(inner, text='✓ Done', fg=GREEN, bg='white').pack(side='right')
            elif st == 'failed':
                tk.Label(inner, text='Failed', fg=RED, bg='white').pack(side='right')
            elif st == 'printing' or j['id'] == self.printing:
                tk.Label(inner, text='Printing…', fg=TEAL, bg='white').pack(side='right')
            elif not auto:
                tk.Button(inner, text='Print', relief='flat', bg=TEAL, fg='white', padx=10,
                          command=lambda jid=j['id']: self.start_print(jid)).pack(side='right')
            else:
                tk.Label(inner, text='Waiting', fg=GREY, bg='white').pack(side='right')

    # ---------- background ----------
    def worker(self):
        while True:
            cfg = self.cfg
            if cfg.get('code'):
                try:
                    printer = cfg.get('printer') or 'Windows default printer'
                    r = Api(cfg).call('list', printer=printer)
                    self.events.put(('list', r))
                    if r.get('ok') and cfg.get('auto', True) and r.get('active', True):
                        waiting = [j for j in r['jobs'] if j['status'] == 'paid']
                        if waiting and self.printing is None:
                            self.start_print(waiting[0]['id'])
                except Exception as e:
                    self.events.put(('offline', str(e)))
            time.sleep(POLL_SECONDS)

    def start_print(self, job_id):
        with self.lock:
            if self.printing is not None:
                return
            self.printing = job_id
        self.events.put(('redraw', None))
        threading.Thread(target=self.do_print, args=(job_id,), daemon=True).start()

    def do_print(self, job_id):
        api = Api(self.cfg)
        path = None
        job = {'id': job_id}
        try:
            r = api.call('claim', j=job_id)
            if not r.get('ok'):
                raise RuntimeError(r.get('error', 'could not take job'))
            job = r['job']
            log('Printing %s: %s' % (job_id, self.describe(job)))
            path = api.download(job_id, job.get('ext'))
            print_file(path, int(job['copies']), bool(job['color']), self.cfg.get('printer', ''))
            api.call('done', j=job_id)
            job['_local'] = 'done'
            log('Done %s' % job_id)
        except Exception as e:
            log('FAILED %s: %s' % (job_id, e))
            job['_local'] = 'failed'
            try:
                api.call('failed', j=job_id, message=str(e)[:190])
            except Exception:
                pass
        finally:
            if path and os.path.exists(path):
                try:
                    os.remove(path)
                except OSError:
                    pass
            with self.lock:
                self.printing = None
            self.events.put(('finished', job))

    def drain(self):
        changed = False
        while True:
            try:
                kind, data = self.events.get_nowait()
            except queue.Empty:
                break
            changed = True
            if kind == 'list':
                if data.get('ok'):
                    self.online = True
                    self.jobs = data['jobs']
                    name = data.get('name') or APP_NAME
                    loc = data.get('location')
                    self.title_lbl.configure(text=name + (' · ' + loc if loc else ''))
                    printer = self.cfg.get('printer') or 'Windows default printer'
                    paused = '' if data.get('active', True) else ' · machine paused in admin'
                    self.status_lbl.configure(text='● Online · %s%s' % (printer, paused), fg=GREEN)
                    self.today_jobs.configure(text=str(data.get('today_jobs', 0)))
                    self.today_pages.configure(text=str(data.get('today_pages', 0)))
                else:
                    self.status_lbl.configure(text='● Setup code not accepted — open ⚙ and paste it again', fg=RED)
            elif kind == 'offline':
                self.online = False
                self.status_lbl.configure(text='● Offline — check the internet connection', fg=RED)
            elif kind == 'finished':
                ids = {j['id'] for j in self.recent}
                if data['id'] not in ids:
                    self.recent.insert(0, data)
                    self.recent = self.recent[:8]
                self.jobs = [j for j in self.jobs if j['id'] != data['id']]
        if changed:
            self.render_jobs()
        self.after(300, self.drain)


if __name__ == '__main__':
    App().mainloop()
