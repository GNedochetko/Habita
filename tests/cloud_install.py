#!/usr/bin/env python3
"""Exercise the Azure deployment artifact locally against disposable MySQL 8.4 with verified TLS."""
import http.cookiejar
import getpass
import grp
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile

ROOT=Path(__file__).resolve().parents[1]

def run(args,**kwargs):
    return subprocess.run(args,check=True,**kwargs)

def free_port():
    with socket.socket() as probe:
        probe.bind(('127.0.0.1',0))
        return probe.getsockname()[1]

def check(value,message):
    if not value: raise AssertionError(message)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None

with tempfile.TemporaryDirectory(prefix='habita-cloud-') as name:
    temp=Path(name); tls=temp/'tls'; tls.mkdir(mode=0o755)
    site=temp/'site'; site.mkdir(); storage=temp/'persistent'
    image='docker.io/library/mysql:8.4'; nginx='docker.io/library/nginx:stable-alpine'
    container='habita-cloud-test-'+secrets.token_hex(4)
    db_port=free_port(); web_port=free_port(); fpm_port=free_port()
    password=secrets.token_hex(24); admin_password=secrets.token_urlsafe(20)
    envfile=temp/'mysql.env'; envfile.write_text(f'MYSQL_ROOT_PASSWORD={secrets.token_hex(24)}\nMYSQL_DATABASE=habita\nMYSQL_USER=habita\nMYSQL_PASSWORD={password}\n');envfile.chmod(0o600)
    server=None; log=None; started=False; nginx_started=False
    nginx_container=container+'-web'
    try:
        run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=Habita test CA','-keyout',str(tls/'ca.key'),'-out',str(tls/'ca.pem')],capture_output=True)
        run(['openssl','req','-newkey','rsa:2048','-nodes','-subj','/CN=localhost','-keyout',str(tls/'server.key'),'-out',str(tls/'server.csr')],capture_output=True)
        (tls/'extensions').write_text('subjectAltName=DNS:localhost,IP:127.0.0.1\nextendedKeyUsage=serverAuth\n')
        run(['openssl','x509','-req','-days','1','-in',str(tls/'server.csr'),'-CA',str(tls/'ca.pem'),'-CAkey',str(tls/'ca.key'),'-CAcreateserial','-extfile',str(tls/'extensions'),'-out',str(tls/'server.pem')],capture_output=True)
        # Disposable server key must be readable by mysqld's mapped container user.
        for path in tls.iterdir(): path.chmod(0o644)
        run(['podman','run','--rm','-d','--name',container,'--env-file',str(envfile),'-p',f'127.0.0.1:{db_port}:3306','-v',f'{tls}:/habita-tls:ro,Z',image,'--ssl-ca=/habita-tls/ca.pem','--ssl-cert=/habita-tls/server.pem','--ssl-key=/habita-tls/server.key','--require_secure_transport=ON'],capture_output=True)
        started=True
        cnf=temp/'client.cnf'; cnf.write_text(f'[client]\nhost=127.0.0.1\nport={db_port}\nuser=habita\npassword={password}\nssl-ca={tls}/ca.pem\nssl-verify-server-cert\n');cnf.chmod(0o600)
        def sql(query):
            return subprocess.check_output(['mariadb','--defaults-extra-file='+str(cnf),'--batch','--skip-column-names','habita','-e',query],text=True,stderr=subprocess.DEVNULL).strip()
        for attempt in range(90):
            try:
                if sql('SELECT 1')=='1': break
            except subprocess.CalledProcessError: pass
            time.sleep(1)
        else:
            logs=subprocess.check_output(['podman','logs',container],text=True,stderr=subprocess.STDOUT)
            raise RuntimeError('MySQL temporário não iniciou: '+logs[-3000:])
        print('MySQL 8.4 temporário disponível com TLS verificado.',flush=True)
        artifact=temp/'habita.zip'
        run(['python3',str(ROOT/'scripts/package-azure.py'),'--output',str(artifact)])
        with zipfile.ZipFile(artifact) as archive:
            names=archive.namelist()
            check(not any(p.startswith('app/images/') or p.startswith('.local/') or p.endswith(('config.php','config.bak.php','.env','.log','.sql')) for p in names),'O pacote inclui arquivos privados')
            check('app/resources/images/appgini-icon.png' in names and 'app/.user.ini' in names,'Assets públicos ou configuração PHP ausentes')
            archive.extractall(site)
        env=dict(os.environ,HABITA_ENV='azure',HABITA_STORAGE_DIR=str(storage),HABITA_SESSION_DIR=str(temp/'runtime-sessions'),HABITA_APP_URL=f'http://127.0.0.1:{web_port}',HABITA_DB_HOST='127.0.0.1',HABITA_DB_PORT=str(db_port),HABITA_DB_NAME='habita',HABITA_DB_USER='habita',HABITA_DB_PASSWORD=password,HABITA_DB_SSL_CA=str(tls/'ca.pem'),HABITA_ADMIN_PASSWORD=admin_password,HABITA_MAIL_MODE='file',HABITA_PORT=str(web_port),HABITA_TEST_CNF=str(cnf),HABITA_TEST_DB='habita')
        run(['php','scripts/cloud-prepare.php'],cwd=site,env=env,timeout=45)
        disk=(storage/'config.php').read_text()
        check(password not in disk and admin_password not in disk,'Senha em texto claro gravada na configuração')
        check((site/'app/images').resolve()==storage/'images','Fotos sem volume persistente')
        # Retest initialization after the bootstrap-only administrative secret is removed.
        del env['HABITA_ADMIN_PASSWORD']
        run(['php','scripts/cloud-prepare.php'],cwd=site,env=env,timeout=45)
        migration_bundle=os.environ.get('HABITA_TRANSFER_TEST_BUNDLE')
        if migration_bundle:
            import tarfile
            bundle=temp/'transfer'; bundle.mkdir()
            with tarfile.open(migration_bundle) as archive: archive.extractall(bundle,filter='data')
            payload=json.loads((bundle/'data.json').read_text())
            import_env=dict(env,HABITA_APP_DIR=str(site/'app'))
            admin_hash=sql("SELECT passMD5 FROM membership_users WHERE memberID='admin'")
            # Force an invalid relationship after all inserts to exercise rollback.
            broken=json.loads(json.dumps(payload))
            broken['tables']['properties']['rows'][0]['owner']='4294967294'
            (bundle/'broken.json').write_text(json.dumps(broken))
            failed=subprocess.run(['php',str(bundle/'transfer-data.php'),'import',str(bundle/'broken.json')],env=import_env,capture_output=True,text=True,timeout=45)
            check(failed.returncode!=0 and sql('SELECT COUNT(*) FROM properties')=='0','Importação inválida não desfez os dados')
            check(sql("SELECT passMD5 FROM membership_users WHERE memberID='admin'")==admin_hash,'Rollback alterou o administrador')
            check(not list((storage/'images').glob('*')),'Rollback deixou fotos parcialmente importadas')
            run(['php',str(bundle/'transfer-data.php'),'import',str(bundle/'data.json')],env=import_env,timeout=45)
            check(sql("SELECT passMD5 FROM membership_users WHERE memberID='admin'")==admin_hash,'Importação alterou a senha administrativa')
            for table in ['properties','applications_leases','habita_profiles']:
                check(int(sql('SELECT COUNT(*) FROM '+table))==len(payload['tables'][table]['rows']),'Registros locais incompletos: '+table)
            for filename,digest in payload['photos'].items():
                import hashlib
                check(hashlib.sha256((storage/'images'/filename).read_bytes()).hexdigest()==digest,'Foto local alterada')
            for user in payload['tables']['membership_users']['rows']:
                if user['memberID']=='marina.oliveira':
                    check(sql("SELECT passMD5 FROM membership_users WHERE memberID='marina.oliveira'")==user['passMD5'],'Senha do proprietário não foi preservada')
            repeated=subprocess.run(['php',str(bundle/'transfer-data.php'),'import',str(bundle/'data.json')],env=import_env,capture_output=True,text=True,timeout=45)
            check(repeated.returncode!=0 and sql('SELECT COUNT(*) FROM properties')=='12','Importação repetida alterou dados')
            print('Transferência local validada: rollback, administrador, senhas, fotos e bloqueio de repetição.',flush=True)
        run(['php','scripts/seed-sample.php'],cwd=site,env=env,timeout=45)
        (site/'tests').mkdir()
        for script in ['roles_http.py','integration.php']: shutil.copy(ROOT/'tests'/script,site/'tests'/script)
        run(['php','tests/integration.php'],cwd=site,env=env,timeout=30)
        log=(temp/'php.log').open('w')
        fpm=temp/'php-fpm.conf'
        fpm.write_text(f'[global]\npid={temp}/php-fpm.pid\nerror_log={temp}/fpm.log\ndaemonize=no\n[habita]\nlisten=127.0.0.1:{fpm_port}\nuser={getpass.getuser()}\ngroup={grp.getgrgid(os.getgid()).gr_name}\npm=static\npm.max_children=2\nclear_env=no\ncatch_workers_output=yes\nchdir={site}/app\n')
        nginx_config=(ROOT/'deploy/azure/nginx.conf').read_text().replace('listen 8080;',f'listen 127.0.0.1:{web_port};').replace('listen [::]:8080;','').replace('fastcgi_pass 127.0.0.1:9000;',f'fastcgi_pass 127.0.0.1:{fpm_port};').replace('$document_root$fastcgi_script_name',str(site/'app')+'$fastcgi_script_name')
        (temp/'nginx.conf').write_text(nginx_config)
        def launch():
            return subprocess.Popen(['php-fpm','-F','-y',str(fpm)],cwd=site,env=env,stdout=log,stderr=log)
        server=launch()
        run(['podman','run','--rm','-d','--name',nginx_container,'--network','host','--entrypoint','nginx','-v',f'{temp / "nginx.conf"}:/etc/nginx/conf.d/default.conf:ro,Z','-v',f'{site}:/home/site/wwwroot:ro,Z',nginx,'-g','daemon off;'],capture_output=True)
        nginx_started=True
        opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect(),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        def request(path,data=None):
            try: response=opener.open(env['HABITA_APP_URL']+'/'+path,urllib.parse.urlencode(data).encode() if data else None,timeout=10)
            except urllib.error.HTTPError as error: response=error
            return response.code,response.read().decode(errors='replace')
        for attempt in range(40):
            try:
                if request('healthz.php')[0]==200: break
            except (OSError,urllib.error.URLError): pass
            time.sleep(.25)
        else: raise RuntimeError((temp/'php.log').read_text()[-3000:])
        check(request('setup.php')[0]==404,'Instalador web exposto')
        check(request('.user.ini')[0]==404 and request('habita/environment.php')[0]==404,'Arquivos internos expostos')
        check(request('habita-photo.php?file=../config.php')[0]==403,'Endpoint de fotos permite caminho arbitrário')
        run(['python3','tests/roles_http.py'],cwd=site,env=env,timeout=90)
        request('index.php?signIn=1')
        check(request('index.php',{'signIn':'signIn','username':'admin','password':admin_password})[0]==302,'Login administrativo')
        check('Administrador' in request('index.php')[1],'Sessão administrativa não foi preservada')
        properties_before_restart=sql('SELECT COUNT(*) FROM properties')
        check(properties_before_restart=='12','População inicial de imóveis incompleta')
        (storage/'images/persistence-marker').write_text('persisted')
        server.terminate();server.wait(timeout=10);server=None
        run(['php','scripts/cloud-prepare.php'],cwd=site,env=env,timeout=45)
        server=launch()
        for attempt in range(40):
            try:
                if request('healthz.php')[0]==200: break
            except (OSError,urllib.error.URLError): pass
            time.sleep(.25)
        check('Administrador' in request('index.php')[1] and (storage/'images/persistence-marker').read_text()=='persisted','Sessões/fotos não persistem após reiniciar')
        check(sql('SELECT COUNT(*) FROM properties')==properties_before_restart,'Preparação duplicou ou removeu dados')
        run(['podman','run','--rm','--entrypoint','nginx','-v',f'{ROOT / "deploy/azure/nginx.conf"}:/etc/nginx/conf.d/default.conf:ro,Z',nginx,'-t'],capture_output=True)
        print('Publicação local validada: ZIP sem segredos, instalação e reinício, MySQL 8.4/TLS, sessões, fotos e Nginx/PHP-FPM.',flush=True)
    finally:
        if server is not None:
            server.terminate();server.wait(timeout=10)
        if log is not None: log.close()
        if nginx_started: subprocess.run(['podman','rm','--force',nginx_container],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        if started: subprocess.run(['podman','rm','--force','--volumes',container],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
