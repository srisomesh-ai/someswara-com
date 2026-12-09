#!/usr/bin/env python3
"""Self Print — machine agent for the Raspberry Pi inside each print machine.

Polls the cloud server for paid jobs, downloads the file, prints it with CUPS,
waits for the printer to finish, reports back, and deletes the local copy.

Usage:  python3 kiosk_agent.py <server_url> <machine_code> <machine_token> [printer_name]
e.g.    python3 kiosk_agent.py https://someswara.com/print/ MAB12C 3f9e... HP_LaserJet
The exact command for each machine is shown in the admin page (Machines > Setup).
"""
import json
import os
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request

if len(sys.argv) < 4:
    print(__doc__)
    sys.exit(1)

SERVER = sys.argv[1].rstrip('/') + '/'
CODE, TOKEN = sys.argv[2], sys.argv[3]
PRINTER = sys.argv[4] if len(sys.argv) > 4 else ''
POLL_SECONDS = 3
PRINT_TIMEOUT = 15 * 60


def log(msg):
    print(time.strftime('%Y-%m-%d %H:%M:%S'), msg, flush=True)


def call(action, **data):
    data.update(m=CODE, token=TOKEN)
    body = urllib.parse.urlencode(data).encode()
    req = urllib.request.Request(SERVER + 'agent.php?action=' + action, data=body)
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read().decode())


def download(job_id, ext):
    q = urllib.parse.urlencode({'action': 'file', 'j': job_id, 'm': CODE, 'token': TOKEN})
    fd, path = tempfile.mkstemp(suffix='.' + ext, prefix='selfprint_')
    with urllib.request.urlopen(SERVER + 'agent.php?' + q, timeout=120) as r, os.fdopen(fd, 'wb') as f:
        while True:
            chunk = r.read(65536)
            if not chunk:
                break
            f.write(chunk)
    return path


def printer_status():
    try:
        out = subprocess.run(['lpstat', '-p'] + ([PRINTER] if PRINTER else []),
                             capture_output=True, text=True, timeout=10).stdout.strip()
        return (out.splitlines() or ['no printer'])[0][:120]
    except Exception as e:
        return 'lpstat error: %s' % e


def send_to_printer(path, copies, color):
    cmd = ['lp', '-n', str(copies), '-o', 'fit-to-page']
    if PRINTER:
        cmd += ['-d', PRINTER]
    if color:
        cmd += ['-o', 'print-color-mode=color', '-o', 'ColorModel=RGB']
    else:
        cmd += ['-o', 'print-color-mode=monochrome', '-o', 'ColorModel=Gray']
    cmd.append(path)
    res = subprocess.run(cmd, capture_output=True, text=True, timeout=60)
    if res.returncode != 0:
        raise RuntimeError((res.stderr or res.stdout).strip() or 'lp failed')
    # "request id is HP-12 (1 file(s))"
    words = res.stdout.split()
    return words[3] if len(words) > 3 and words[0] == 'request' else None


def wait_for_cups(cups_id):
    start = time.time()
    while time.time() - start < PRINT_TIMEOUT:
        out = subprocess.run(['lpstat', '-o'], capture_output=True, text=True).stdout
        if not any(line.startswith(cups_id + ' ') for line in out.splitlines()):
            return True
        time.sleep(2)
    return False


def handle(job):
    log('Job %s: %s, %d page(s) x %d, %s, Rs %d' % (
        job['id'], job['name'], job['pages'], job['copies'], 'colour' if job['color'] else 'B&W', job['amount']))
    path = None
    try:
        path = download(job['id'], job.get('ext', 'pdf'))
        cups_id = send_to_printer(path, job['copies'], job['color'])
        log('Sent to printer as %s' % cups_id)
        if cups_id and not wait_for_cups(cups_id):
            raise RuntimeError('printer did not finish in time')
        call('done', j=job['id'])
        log('Done')
    except Exception as e:
        log('FAILED: %s' % e)
        try:
            call('failed', j=job['id'], message=str(e)[:190])
        except Exception:
            pass
    finally:
        if path and os.path.exists(path):
            os.remove(path)


def main():
    log('Self Print agent started for machine %s -> %s' % (CODE, SERVER))
    while True:
        try:
            r = call('poll', printer=printer_status())
            if r.get('job'):
                handle(r['job'])
                continue
        except Exception as e:
            log('Server not reachable (%s), retrying' % e)
        time.sleep(POLL_SECONDS)


if __name__ == '__main__':
    main()
