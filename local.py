#!/usr/bin/env python3
"""Run Habita with the installed PHP and MariaDB."""
import getpass
import hashlib
import json
import os
from pathlib import Path
import secrets
import signal
import socket
import subprocess
import sys
import time
import shutil
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parent
STATE = ROOT / '.local'
SOCKET = STATE / 'mysql.sock'
PORT = int(os.environ.get('HABITA_PORT', '8080'))
if not 1024 <= PORT <= 65535:
    sys.exit('HABITA_PORT deve estar entre 1024 e 65535.')
URL = f'http://127.0.0.1:{PORT}'
os.umask(0o077)
STATE.mkdir(exist_ok=True)


def running(name):
    try:
        pid = int((STATE / f'{name}.pid').read_text())
        cmd = Path(f'/proc/{pid}/cmdline').read_bytes()
        expected = b'mariadbd' if name == 'mysql' else b'php'
        return pid if expected in cmd and str(ROOT).encode() in cmd else None
    except (OSError, ValueError):
        return None


def launch(name, args):
    env = dict(os.environ)
    if name == 'php':
        env['HABITA_MAIL_DIR'] = str(STATE / 'outbox')
    # User services survive the terminal/agent session without requiring sudo.
    if shutil.which('systemd-run') and subprocess.run(
            ['systemctl', '--user', 'show-environment'], capture_output=True).returncode == 0:
        unit = 'habita-' + hashlib.sha256(str(ROOT).encode()).hexdigest()[:8] + '-' + name
        command = ['systemd-run', '--user', '--quiet', '--collect', f'--unit={unit}',
                   f'--property=WorkingDirectory={ROOT}',
                   f'--property=StandardOutput=append:{STATE / (name + ".log")}',
                   f'--property=StandardError=append:{STATE / (name + ".log")}',
                   '--property=UMask=0077']
        if name == 'php':
            command.append(f'--setenv=HABITA_MAIL_DIR={STATE / "outbox"}')
        subprocess.run(command + ['--'] + args, check=True)
        pid = subprocess.check_output(['systemctl', '--user', 'show', unit,
                                       '--property=MainPID', '--value'], text=True).strip()
        if not pid.isdigit() or int(pid) <= 0:
            raise RuntimeError(f'O serviço {name} não iniciou. Consulte os logs.')
        (STATE / f'{name}.pid').write_text(pid)
        return
    with (STATE / f'{name}.log').open('ab') as log:
        process = subprocess.Popen(args, cwd=ROOT, stdin=subprocess.DEVNULL,
                                   stdout=log, stderr=log, start_new_session=True, env=env)
    (STATE / f'{name}.pid').write_text(str(process.pid))


def sql(query):
    return subprocess.run(['mariadb', '--no-defaults', f'--socket={SOCKET}',
                           f'--user={getpass.getuser()}', '--batch'],
                          input=query, text=True, capture_output=True, check=True)


def wait_for(check, name):
    for _ in range(100):
        try:
            if check():
                return
        except (OSError, subprocess.CalledProcessError):
            pass
        time.sleep(0.2)
    raise RuntimeError(f'{name} não iniciou. Consulte os logs em {STATE}.')


def start():
    for binary in ('php', 'mariadbd', 'mariadb', 'mariadb-install-db'):
        if not shutil.which(binary):
            raise RuntimeError(f'Dependência ausente: {binary}. Consulte README.md.')
    if not running('php'):
        with socket.socket() as probe:
            probe.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            probe.bind(('127.0.0.1', PORT))
    if not (STATE / 'db/mysql').is_dir():
        with (STATE / 'install.log').open('ab') as log:
            subprocess.run(['mariadb-install-db', '--no-defaults',
                            f'--datadir={STATE / "db"}',
                            '--auth-root-authentication-method=socket',
                            f'--auth-root-socket-user={getpass.getuser()}',
                            '--skip-test-db'], stdout=log, stderr=log, check=True)
    if not running('mysql'):
        launch('mysql', ['mariadbd', '--no-defaults', f'--datadir={STATE / "db"}',
                        f'--socket={SOCKET}', f'--pid-file={STATE / "mysql.pid"}',
                        '--skip-networking', '--innodb-buffer-pool-size=128M'])
    wait_for(lambda: sql('SELECT 1;').returncode == 0, 'MariaDB')

    if not (ROOT / 'app/config.php').exists():
        credentials_file = STATE / 'credentials.json'
        if not credentials_file.exists():
            credentials_file.write_text(json.dumps({
                'username': 'admin', 'password': secrets.token_urlsafe(15),
                'database_password': secrets.token_hex(24)
            }, indent=2) + '\n')
        credentials = json.loads(credentials_file.read_text())
        # Generated hex values contain no SQL quoting characters.
        password = credentials['database_password']
        if not all(c in '0123456789abcdef' for c in password):
            raise ValueError('Senha do banco local inválida.')
        sql("CREATE DATABASE IF NOT EXISTS orpm CHARACTER SET utf8mb4;"
            f"CREATE USER IF NOT EXISTS 'orpm'@'localhost' IDENTIFIED BY '{password}';"
            "GRANT ALL ON orpm.* TO 'orpm'@'localhost';")

    (STATE / 'sessions').mkdir(exist_ok=True)
    if not (ROOT / 'app/config.php').exists():
        run_php('scripts/install.php')
    if not running('php'):
        launch('php', ['php', '-d', f'mysqli.default_socket={SOCKET}',
                       '-d', f'session.save_path={STATE / "sessions"}',
                       '-d', 'date.timezone=America/Sao_Paulo',
                       '-S', f'127.0.0.1:{PORT}', '-t', str(ROOT / 'app'), str(ROOT / 'app/router.php')])
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    wait_for(lambda: opener.open(URL + '/index.php?signIn=1', timeout=3).status == 200, 'PHP')
    run_php('scripts/prepare.php')
    print(f'Habita disponível em {URL}')
    print(f'Credenciais: {STATE / "credentials.json"}')


def stop():
    for name in ('php', 'mysql'):
        pid = running(name)
        if pid:
            os.kill(pid, signal.SIGTERM)
            for _ in range(100):
                if not running(name):
                    break
                time.sleep(0.1)
            else:
                raise RuntimeError(f'{name} ainda está encerrando; consulte os logs.')
        (STATE / f'{name}.pid').unlink(missing_ok=True)
    print('Habita parado. Os dados foram preservados em .local/db.')


def run_php(script):
    subprocess.run(['php', '-d', f'mysqli.default_socket={SOCKET}',
                    '-d', f'session.save_path={STATE / "sessions"}',
                    str(ROOT / script)], cwd=ROOT, check=True)


def backup():
    if not running('mysql'):
        raise RuntimeError('Inicie o Habita antes de fazer o backup.')
    destination = STATE / 'backups'
    destination.mkdir(exist_ok=True)
    target = destination / (time.strftime('habita-%Y%m%d-%H%M%S') + '.sql')
    with target.open('wb') as output:
        subprocess.run(['mariadb-dump', '--no-defaults', f'--socket={SOCKET}',
                        f'--user={getpass.getuser()}', '--single-transaction', 'orpm'],
                       stdout=output, check=True)
    print(f'Backup salvo em {target}')


if __name__ == '__main__':
    command = sys.argv[1] if len(sys.argv) == 2 else ''
    try:
        if command == 'start':
            start()
        elif command == 'stop':
            stop()
        elif command == 'status':
            for service in ('php', 'mysql'):
                print(f'{service}: {"rodando" if running(service) else "parado"}')
        elif command == 'populate':
            start()
            run_php('scripts/seed-sample.php')
        elif command == 'backup':
            backup()
        elif command == 'test':
            start()
            run_php('tests/domain.php')
            run_php('tests/environment.php')
            run_php('tests/integration.php')
            subprocess.run([sys.executable, str(ROOT / 'tests/http_smoke.py')], cwd=ROOT, check=True)
            subprocess.run([sys.executable, str(ROOT / 'tests/roles_http.py')], cwd=ROOT, check=True)
        else:
            sys.exit('Uso: python3 local.py {start|stop|status|populate|backup|test}')
    except (OSError, RuntimeError, subprocess.CalledProcessError) as error:
        sys.exit(f'Erro: {error}')
