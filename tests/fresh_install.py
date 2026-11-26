#!/usr/bin/env python3
"""Verify a clean local install in a temporary workspace and private database."""
import os
import getpass
import base64
from pathlib import Path
import shutil
import subprocess
import tempfile
import urllib.request

source=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='habita-install-') as name:
 root=Path(name)
 shutil.copytree(source/'app',root/'app',ignore=shutil.ignore_patterns('config.php','config.bak.php','setup.md5','rand','images','plugins','*.log'))
 shutil.copytree(source/'scripts',root/'scripts')
 (root/'tests').mkdir()
 shutil.copy(source/'tests/roles_http.py',root/'tests/roles_http.py')
 shutil.copy(source/'local.py',root/'local.py')
 env=dict(os.environ,HABITA_PORT='8081')
 try:
  subprocess.run(['python3','local.py','start'],cwd=root,env=env,check=True,timeout=90)
  opener=urllib.request.build_opener(urllib.request.ProxyHandler({}))
  body=opener.open('http://127.0.0.1:8081/index.php?signIn=1',timeout=10).read().decode()
  if not all(field in body for field in ('name="username"', 'name="password"', 'name="signIn"')):
   raise AssertionError('Formulário de login ausente na instalação limpa.')
  subprocess.run(['python3','local.py','populate'],cwd=root,env=env,check=True,timeout=45)
  def db(query):
   return subprocess.check_output(['mariadb','--no-defaults',f'--socket={root / ".local/mysql.sock"}',f'--user={getpass.getuser()}','--batch','--skip-column-names','orpm','-e',query],text=True).strip()
  if db("SELECT COUNT(*) FROM habita_profiles WHERE role='owner'")!='3' or db("SELECT COUNT(*) FROM habita_profiles WHERE role='tenant'")!='6':raise AssertionError('Contas de exemplo incompletas.')
  if db('SELECT COUNT(*) FROM properties')!='12' or db('SELECT COUNT(*) FROM applications_leases')!='6':raise AssertionError('População inicial incompleta.')
  passwords=db('SELECT memberID,passMD5 FROM membership_users ORDER BY memberID')
  subprocess.run(['python3','local.py','populate'],cwd=root,env=env,check=True,timeout=45)
  if db('SELECT COUNT(*) FROM properties')!='12' or passwords!=db('SELECT memberID,passMD5 FROM membership_users ORDER BY memberID'):raise AssertionError('População repetida alterou dados ou senhas.')
  photo=root/'app/images/legacy.png'
  photo.write_bytes(base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP1kAAAAASUVORK5CYII='))
  original_photo=photo.read_bytes()
  db("""INSERT INTO rental_owners(id,first_name,last_name) VALUES(900001,'Legado','Proprietário');
  INSERT INTO applicants_and_tenants(id,first_name,last_name,status) VALUES(900001,'Legado','Inquilino','Applicant');
  INSERT INTO properties(id,property_name,type,owner,photo) VALUES(900001,'Prédio anterior','Multi-Family',900001,'legacy.png');
  INSERT INTO units(id,property,unit_number,status,rental_amount) VALUES(900001,900001,'101','Listed',1500),(900002,900001,'102','Listed',1700);
  INSERT INTO applications_leases(id,tenants,property,unit,status,type,recurring_charges_frequency) VALUES(900001,900001,900001,900002,'Application','Fixed','Monthly');
  INSERT INTO property_photos(property,photo,description) VALUES(900001,'legacy.png','Foto preservada');
  DELETE FROM habita_schema_versions WHERE version='individual-properties-v1';""")
  subprocess.run(['python3','local.py','start'],cwd=root,env=env,check=True,timeout=45)
  if db('SELECT COUNT(*) FROM properties WHERE owner=900001')!='2':raise AssertionError('Apartamentos antigos não foram separados.')
  if db('SELECT COUNT(*) FROM applications_leases a JOIN units u ON u.id=a.unit WHERE a.property<>u.property')!='0':raise AssertionError('Migração quebrou vínculo de contrato.')
  if db("SELECT COUNT(*) FROM property_photos WHERE photo='legacy.png'")!='2' or photo.read_bytes()!=original_photo:raise AssertionError('Migração perdeu fotos.')
  subprocess.run(['python3','local.py','start'],cwd=root,env=env,check=True,timeout=45)
  if db('SELECT COUNT(*) FROM properties')!='14':raise AssertionError('Migração repetida duplicou imóveis.')
  subprocess.run(['python3','tests/roles_http.py'],cwd=root,env=env,check=True,timeout=90)
  subprocess.run(['python3','local.py','backup'],cwd=root,env=env,check=True,timeout=20)
  print('Instalação limpa, população idempotente, migração com contratos e fotos e backup passaram.')
 finally:
  subprocess.run(['python3','local.py','stop'],cwd=root,env=env,check=True,timeout=25)
