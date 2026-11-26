#!/usr/bin/env python3
"""End-to-end local HTTP checks. Creates and removes only its own fixtures."""
import getpass
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import urllib.error
import urllib.parse
import urllib.request

ROOT=Path(__file__).resolve().parents[1]
BASE='http://127.0.0.1:'+os.environ.get('HABITA_PORT','8080')+'/'
checks=0
accounts=[]
owner_ids=[]
tenant_ids=[]

def check(value, message):
 global checks
 checks+=1
 if not value: raise AssertionError(message)

def sql(query):
 return subprocess.check_output(['mariadb','--no-defaults',f'--socket={ROOT / ".local/mysql.sock"}',f'--user={getpass.getuser()}','--batch','--skip-column-names','orpm','-e',query],text=True).strip()

class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args,**kwargs):return None

class Client:
 def __init__(self):
  self.opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect(),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
 def request(self,path,data=None):
  encoded=urllib.parse.urlencode(data,doseq=True).encode() if data is not None else None
  try:r=self.opener.open(BASE+path,encoded,timeout=20)
  except urllib.error.HTTPError as error:r=error
  return r.code,r.read().decode('utf-8',errors='replace'),r.headers
 def token(self,path):
  code,body,_=self.request(path)
  match=re.search(r'name="csrf_token"\s+value="([a-f0-9]+)"',body)
  if not match:match=re.search(r'"csrfToken"\s*:\s*"([a-f0-9]+)"',body)
  check(code==200 and match is not None,'Token de formulário: '+path)
  return match[1]
 def login(self,username,password):
  self.request('index.php?signIn=1')
  code,_,headers=self.request('index.php',{'signIn':'signIn','username':username,'password':password})
  check(code==302 and 'loginFailed' not in headers.get('Location',''),'Autenticação de '+username)

try:
 groupname='LegacyTest_'+secrets.token_hex(4)
 sql(f"INSERT INTO membership_groups(name,description,allowSignup,needsApproval) VALUES('{groupname}','Teste temporário',0,0)")
 group=sql(f"SELECT groupID FROM membership_groups WHERE name='{groupname}'")
 for table in ['rental_owners','properties','units','applicants_and_tenants','applications_leases','property_photos','unit_photos','references','residence_and_rental_history','employment_and_income_history']:
  sql(f"INSERT INTO membership_grouppermissions(groupID,tableName,allowInsert,allowView,allowEdit,allowDelete) VALUES({group},'{table}',1,2,1,1)")
 password=secrets.token_urlsafe(14)
 password_hash=subprocess.check_output(['php','-r','echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'],input=password,text=True)
 clients=[]
 for _ in range(2):
  username='habita_test_'+secrets.token_hex(4)
  accounts.append(username)
  # Legacy demonstration fixtures: public sign-up is tested separately with real roles.
  sql(f"INSERT INTO membership_users (memberID,passMD5,email,signupDate,groupID,isApproved,isBanned) VALUES ('{username}','{password_hash}','{username}@habita.test',CURDATE(),{group},1,0)")
  c=Client()
  c.login(username,password);clients.append(c)
 a,b=clients
 for route in ['properties_view.php','applicants_and_tenants_view.php','applications_leases_view.php','property_photos_view.php','unit_photos_view.php','references_view.php','residence_and_rental_history_view.php','employment_and_income_history_view.php','membership_profile.php']:
  code,body,_=a.request(route)
  check(code==200 and 'Fatal error' not in body,'Tela funcional: '+route)
 token=a.token('rental_owners_view.php?addNew_x=1')
 code,body,headers=a.request('rental_owners_view.php',{'insert_x':'1','first_name':'Teste','last_name':'Habita HTTP','primary_email':'fixture@habita.test','csrf_token':token})
 location=headers.get('Location','');ids=urllib.parse.parse_qs(urllib.parse.urlsplit(location).query).get('SelectedID',[])
 check(code==302 and ids,'Cadastro de proprietário pelo formulário: '+body[:200])
 owner=int(ids[0]);owner_ids.append(owner)
 check(sql(f"SELECT first_name FROM rental_owners WHERE id={owner}")=='Teste','Cadastro persistido')
 code,body,_=a.request('rental_owners_view.php',{'update_x':'1','SelectedID':owner,'first_name':'Atualizado','last_name':'Habita HTTP','csrf_token':token})
 check(code==302 and sql(f"SELECT first_name FROM rental_owners WHERE id={owner}")=='Atualizado','Edição persistida')
 token_tenant=a.token('applicants_and_tenants_view.php?addNew_x=1')
 code,_,headers=a.request('applicants_and_tenants_view.php',{'insert_x':'1','first_name':'Pessoa','last_name':'Teste HTTP','status':'Applicant','csrf_token':token_tenant})
 tenant_query=urllib.parse.parse_qs(urllib.parse.urlsplit(headers.get('Location','')).query)
 check(code==302 and bool(tenant_query.get('SelectedID')),'Cadastro de inquilino pelo formulário')
 tenant_id=int(tenant_query['SelectedID'][0]);tenant_ids.append(tenant_id)
 code,body,_=a.request('hooks/ajax-mass-update-applicants_and_tenants-status-m8xfpspfv9y3762768or.php',{'ids[]':[tenant_id],'newValue':'Tenant','csrf_token':token_tenant})
 check(code==200 and sql(f'SELECT status FROM applicants_and_tenants WHERE id={tenant_id}')=='Tenant','Atualização em lote autorizada')
 token_b=b.token('rental_owners_view.php')
 # A normal user can view the shared group, but cannot edit somebody else's records.
 mass='hooks/ajax-mass-update-applicants_and_tenants-status-m8xfpspfv9y3762768or.php'
 demo_tenant=str(tenant_id)
 code,_,_=b.request(mass,{'ids[]':[demo_tenant],'newValue':'Tenant','csrf_token':token_b})
 check(code==403,'Atualização em lote respeita proprietário do registro')
 code,_,_=a.request('rental_owners_view.php',{'update_x':'1','SelectedID':owner,'first_name':'Invasão','last_name':'Teste'})
 check(code==403 and sql(f"SELECT first_name FROM rental_owners WHERE id={owner}")=='Atualizado','Escrita sem CSRF bloqueada')
 code,_,_=a.request(f'rental_owners_view.php?delete_x=1&SelectedID={owner}&csrf_token={token}')
 check(code==403 and sql(f"SELECT COUNT(*) FROM rental_owners WHERE id={owner}")=='1','Escrita por GET bloqueada')
 code,body,_=b.request('habita-mail.php');check(code==403,'Caixa de e-mails restrita ao administrador')
 for route in ['habita-reports.php','hooks/calendar-lease-start-end.php','units_view.php']:
  check(a.request(route)[0]==404,'Área removida: '+route)
 token_reset=Client();csrf=token_reset.token('membership_passwordReset.php')
 code,_,_=token_reset.request('membership_passwordReset.php',{'reset':'1','username':accounts[0],'csrf_token':csrf})
 check(code==200,'Solicitação de recuperação de senha')
 mails=[]
 for path in (ROOT/'.local/outbox').glob('*.json'):
  record=json.loads(path.read_text())
  if accounts[0] in json.dumps(record):mails.append((path,record))
 check(bool(mails),'Recuperação gerou e-mail local')
 key=re.search(r'key=([a-f0-9]{48})',mails[-1][1]['message']).group(1)
 stored=sql("SELECT pass_reset_key FROM membership_users WHERE memberID='"+accounts[0]+"'")
 check(stored!=key and len(stored)==64,'Token de recuperação armazenado como hash')
 csrf=token_reset.token('membership_passwordReset.php?key='+key)
 new_password=secrets.token_urlsafe(15)
 code,_,_=token_reset.request('membership_passwordReset.php',{'changePassword':'1','key':key,'newPassword':'123','confirmPassword':'123','csrf_token':csrf})
 check(code==422 and sql("SELECT pass_reset_key FROM membership_users WHERE memberID='"+accounts[0]+"'")==stored,'Recuperação rejeita senha curta sem consumir o token')
 code,body,_=token_reset.request('membership_passwordReset.php',{'changePassword':'1','key':key,'newPassword':new_password,'confirmPassword':new_password,'csrf_token':csrf})
 check(code==200 and sql("SELECT COALESCE(pass_reset_key,'') FROM membership_users WHERE memberID='"+accounts[0]+"'")=='','Token consumido após recuperação')
 Client().login(accounts[0],new_password)
 # Tokens cannot be reused after a successful reset.
 code,body,_=token_reset.request('membership_passwordReset.php?key='+key)
 check('name="newPassword"' not in body,'Token de uso único')
 for path,_ in mails:path.unlink()
 code,_,_=a.request('rental_owners_view.php',{'delete_x':'1','SelectedID':owner,'csrf_token':token})
 check(sql(f"SELECT COUNT(*) FROM rental_owners WHERE id={owner}")=='0','Exclusão de registro sem dependentes')
 guest=Client();code,body,_=guest.request('habita-reports.php');check(code==404,'Relatórios removidos')
 print(f'{checks} verificações HTTP passaram: cadastro, CRUD, CSRF, permissões, áreas removidas e recuperação de senha.')
finally:
 # Fixture IDs/usernames are generated by this script and contain no SQL metacharacters.
 for tenant_id in tenant_ids:
  sql(f"DELETE FROM applicants_and_tenants WHERE id={tenant_id}; DELETE FROM membership_userrecords WHERE tableName='applicants_and_tenants' AND pkValue='{tenant_id}'")
 for owner in owner_ids:
  sql(f"DELETE FROM rental_owners WHERE id={owner}; DELETE FROM membership_userrecords WHERE tableName='rental_owners' AND pkValue='{owner}'")
 for user in accounts:
  sql(f"DELETE FROM membership_users WHERE memberID='{user}'; DELETE FROM membership_userrecords WHERE memberID='{user}'; DELETE FROM habita_activity WHERE member_id='{user}'")

 if 'group' in locals():sql(f"DELETE FROM membership_grouppermissions WHERE groupID={group}; DELETE FROM membership_groups WHERE groupID={group}")
