#!/usr/bin/env python3
"""Public registration and cross-account authorization, using disposable fixtures."""
import base64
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

ROOT = Path(__file__).resolve().parents[1]
BASE = 'http://127.0.0.1:' + os.environ.get('HABITA_PORT', '8080') + '/'
checks = 0
users = []
passwords = {}
records = {t: [] for t in ['applications_leases','property_photos','unit_photos','references','residence_and_rental_history','employment_and_income_history','units','properties','applicants_and_tenants','rental_owners']}
images = []

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)

def sql(query):
    client=['mariadb','--defaults-extra-file='+os.environ['HABITA_TEST_CNF']] if os.environ.get('HABITA_TEST_CNF') else ['mariadb','--no-defaults',f'--socket={ROOT / ".local/mysql.sock"}',f'--user={getpass.getuser()}']
    return subprocess.check_output(client+['--batch','--skip-column-names',os.environ.get('HABITA_TEST_DB','orpm'),'-e',query], text=True).strip()

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def request(self, path, data=None):
        encoded = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
        try:
            response = self.opener.open(BASE + path, encoded, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read()
        return response.code, body.decode('utf-8', errors='replace'), response.headers
    def token(self, path):
        code, body, _ = self.request(path)
        match = re.search(r'name="csrf_token"\s+value="([a-f0-9]+)"', body) or re.search(r'"csrfToken"\s*:\s*"([a-f0-9]+)"', body)
        check(code == 200 and match is not None, 'Formulário disponível: ' + path)
        return match[1]
    def login(self, username, password):
        self.request('index.php?signIn=1')
        code, _, headers = self.request('index.php', {'signIn':'signIn','username':username,'password':password})
        check(code == 302 and 'loginFailed' not in headers.get('Location',''), 'Login de conta independente')
    def insert(self, table, data):
        path = 'habita-properties.php' if table == 'properties' else table + '_view.php'
        token = self.token(path + ('?new=1' if table == 'properties' else '?addNew_x=1'))
        before = set(sql(f'SELECT id FROM {table}').splitlines())
        if table == 'properties':
            payload = dict(street='Rua dos Testes, 10', City='Guarapuava', State='PR', rental_amount='1700.50', deposit_amount='0', rooms='2', bathroom='1', action='save', id='0')
            payload.update(data)
        else:
            payload = dict(data, insert_x='1')
        code, body, headers = self.request(path, dict(payload, csrf_token=token))
        ids = set(sql(f'SELECT id FROM {table}').splitlines()) - before
        records[table].extend(map(int, ids))
        check(code == (303 if table == 'properties' else 302) and ids, 'Inclusão de ' + table + ': ' + headers.get('Location', body[:250]))
        check(len(ids) == 1, 'Uma única inclusão de ' + table)
        record = int(next(iter(ids)))
        if table == 'properties':
            units = sql(f'SELECT id FROM units WHERE property={record}').splitlines()
            records['units'].extend(map(int, units))
            check(len(units) == 1, 'Imóvel pronto para locação em uma única etapa')
        return record

def signup(role):
    user = 'role_' + secrets.token_hex(5)
    users.append(user)
    client = Client()
    token = client.token('membership_signup.php')
    password = secrets.token_urlsafe(15)
    passwords[user] = password
    fields = {'role':role,'newUsername':user,'first_name':user,'last_name':'Teste','email':user+'@habita.test','password':password,'confirmPassword':password,'csrf_token':token,'groupID':'1','record_id':'1'}
    code, body, headers = client.request('membership_signup.php', fields)
    check(code == 302 and 'membership_thankyou.php' in headers.get('Location',''), 'Cadastro público de ' + role + ': ' + body[:200])
    binding = sql(f"SELECT role,record_id,COALESCE(link_code,'') FROM habita_profiles WHERE member_id='{user}'").split('\t')
    check(binding[0] == role and int(binding[1]) > 0, 'Vínculo pessoal criado automaticamente')
    table = 'rental_owners' if role == 'owner' else 'applicants_and_tenants'
    record = int(binding[1]); records[table].append(record)
    expected = 'Proprietarios' if role == 'owner' else 'Inquilinos'
    check(sql(f"SELECT g.name FROM membership_users u JOIN membership_groups g ON u.groupID=g.groupID WHERE u.memberID='{user}'") == expected, 'Grupo definido no servidor, ignorando grupo forjado')
    check(sql(f"SELECT COUNT(*) FROM {table} WHERE id={record} AND first_name='{user}'") == '1', 'Registro pessoal persistido')
    # A duplicate request must not create an orphan login or person.
    before = sql(f'SELECT COUNT(*) FROM {table}')
    code, _, _ = client.request('membership_signup.php', fields)
    check(code == 422 and sql(f'SELECT COUNT(*) FROM {table}') == before, 'Cadastro duplicado rejeitado sem registros órfãos')
    client.login(user, password)
    return client, user, record, binding[2] if len(binding)>2 else ''

def lease_data(tenant, prop, unit):
    return {'tenants':tenant,'property':prop,'status':'Lease','type':'Fixed','recurring_charges_frequency':'Monthly','rent':'1700.50','start_dateYear':'2035','start_dateMonth':'1','start_dateDay':'1','end_dateYear':'2035','end_dateMonth':'12','end_dateDay':'31','total_number_of_occupants':'1'}

try:
    guest = Client()
    token = guest.token('membership_signup.php')
    before = sql('SELECT COUNT(*) FROM membership_users')
    code, _, _ = guest.request('membership_signup.php', {'role':'admin','csrf_token':token})
    check(code == 422 and sql('SELECT COUNT(*) FROM membership_users') == before, 'Cadastro não aceita perfil administrativo')
    code, _, _ = guest.request('membership_signup.php', {'role':'owner'})
    check(code == 403, 'Cadastro exige CSRF')

    a, au, ao, _ = signup('owner')
    b, bu, bo, _ = signup('owner')
    t, tu, ti, tc = signup('tenant')
    v, vu, vi, vc = signup('tenant')
    check(len(tc) == 24 and tc != vc, 'Código privado e distinto para cada inquilino')
    code, body, _ = t.request('index.php')
    check(code == 200 and 'Minha locação' in body and tc in body and 'ainda não tem uma locação vinculada' in body, 'Portal do inquilino inicia vazio com código de vínculo')
    code, body, _ = a.request('index.php')
    check(code == 200 and 'Proprietário' in body and 'Fatal error' not in body, 'Painel do proprietário independente')
    check(a.request('')[0] == 200, 'Endereço raiz abre o painel autenticado')

    csrf = a.token('habita-profile.php')
    code, _, _ = a.request('habita-profile.php', {'first_name':au,'last_name':'Atualizado','phone':'41999999999','date_of_birth':'1995-01-01','role':'admin','record_id':bo,'csrf_token':csrf})
    check(code == 200 and sql(f'SELECT last_name FROM rental_owners WHERE id={ao}') == 'Atualizado' and sql(f'SELECT last_name FROM rental_owners WHERE id={bo}') == 'Teste', 'Edição pessoal usa vínculo da sessão')
    check(sql(f"SELECT custom1 FROM membership_users WHERE memberID='{au}'")==au+' Atualizado','Nome completo da conta acompanha o cadastro pessoal')
    code, _, _ = a.request('habita-profile.php', {'first_name':'Invasao','last_name':'Teste'})
    check(code == 403 and sql(f'SELECT first_name FROM rental_owners WHERE id={ao}') == au, 'Edição pessoal exige CSRF')

    pa = a.insert('properties', {'property_name':'Carteira_'+au,'type':'Multi-Family','City':'Guarapuava','State':'PR'})
    pb = b.insert('properties', {'property_name':'Carteira_'+bu,'type':'Multi-Family','owner':bo})
    check(sql(f'SELECT owner FROM properties WHERE id={pa}') == str(ao), 'Imóvel vinculado ao proprietário autenticado')
    ua = int(sql(f'SELECT id FROM units WHERE property={pa}'))
    ub = int(sql(f'SELECT id FROM units WHERE property={pb}'))
    for client in [t,v]:
        code, body, _ = client.request('habita-properties.php?q=Carteira_')
        check(code == 200 and 'Carteira_'+au in body and 'Carteira_'+bu in body, 'Inquilino vê imóveis de todos os proprietários sem vínculo')
        code, body, _ = client.request('habita-properties.php?id='+str(pb))
        check(code == 200 and '1.700,50' in body, 'Detalhes públicos do imóvel disponíveis ao inquilino')
        check('property_reserve' not in body and 'operating_account' not in body and 'name="action"' not in body, 'Catálogo não oferece dados administrativos nem gravação')
    code, body, _ = t.request('habita-properties.php?id='+str(pa))
    check(code == 200 and 'Contato do proprietário' in body and 'href="tel:41999999999"' in body and 'href="mailto:'+au+'%40habita.test"' in body and bu+'@habita.test' not in body, 'Detalhes mostram os contatos do proprietário correto, sem exigir vínculo com o inquilino')
    check('1995-01-01' not in body, 'Exibição dos contatos não libera a data de nascimento do proprietário')
    code, body, _ = t.request('habita-properties.php?id='+str(pb))
    check('Não informado' in body and 'href="tel:' not in body and 'href="mailto:'+bu+'%40habita.test"' in body, 'Telefone ausente tem indicação clara e mantém o e-mail disponível')
    contact_token = b.token('habita-profile.php')
    code, _, _ = b.request('habita-profile.php', {'first_name':bu,'last_name':'Teste','phone':'+5542999991234','date_of_birth':'','csrf_token':contact_token})
    check(code == 200, 'Proprietário atualiza o telefone em seus dados')
    code, _, _ = b.request('habita-account.php', {'action':'email','email':bu+'@mail.test','csrf_token':contact_token})
    check(code == 200, 'Proprietário atualiza o e-mail nas configurações')
    code, body, _ = v.request('habita-properties.php?id='+str(pb))
    check(code == 200 and 'href="tel:+5542999991234"' in body and 'href="mailto:'+bu+'%40mail.test"' in body and bu+'@habita.test' not in body, 'Contatos atualizados aparecem imediatamente no imóvel para outro inquilino')
    code, body, _ = v.request('habita-properties.php?q=Carteira_')
    check('42999991234' not in body and bu+'@mail.test' not in body and 'href="mailto:' not in body, 'Contatos ficam na exibição do imóvel, sem serem incluídos nos cartões do catálogo')
    code, _, headers = guest.request('habita-properties.php?id='+str(pa))
    check(code == 302 and 'signIn=1' in headers.get('Location',''), 'Consultar imóvel e contatos continua exigindo login')
    for client in [a,t]:
        code,body,_=client.request('index.php')
        check('Ambiente acadêmico' not in body and 'Demonstração acadêmica' not in body and 'Meus relatórios' not in body and '>Calendário<' not in body, 'Navegação sem avisos acadêmicos, relatórios ou calendário')
        for route in ['habita-reports.php','hooks/calendar-lease-start-end.php','hooks/calendar-events-start-of-lease.json.php','hooks/summary-reports-list.php','units_view.php']:
            check(client.request(route)[0] == 404, 'Área removida: '+route)
    check(sql("SELECT COUNT(*) FROM membership_users WHERE memberID='demo'") == '0', 'Conta demo removida')
    token=a.token('habita-properties.php?new=1')
    before=sql('SELECT COUNT(*) FROM properties')
    invalid=dict(action='save',id='0',property_name='Inválido',type='Condo/Townhome',street='Rua de Teste',City='Guarapuava',State='PR',rental_amount='-5',deposit_amount='0',rooms='2',bathroom='1',csrf_token=token)
    check(a.request('habita-properties.php',invalid)[0]==422 and sql('SELECT COUNT(*) FROM properties')==before, 'Valor inválido não deixa cadastro parcial')
    payload=dict(invalid,rental_amount='1700.50',property_name='Carteira_'+au,id=pa,description='<script>alert(1)</script>',size='73.5')
    check(a.request('habita-properties.php',payload)[0]==303, 'Proprietário edita seu anúncio')
    code,body,_=t.request('habita-properties.php?id='+str(pa))
    check(code==200 and '&lt;script&gt;alert(1)&lt;/script&gt;' in body and '<script>alert(1)</script>' not in body and '73.5' in body, 'Descrição pública escapa HTML e edição aparece imediatamente')
    check(a.request('habita-properties.php',dict(payload,csrf_token='invalid'))[0]==403, 'Cadastro de imóveis exige token CSRF')
    payload.update(ZIP='01001-000',availability='Unlisted')
    check(a.request('habita-properties.php',payload)[0]==303, 'Proprietário informa disponibilidade e CEP com hífen')
    code,body,_=t.request('habita-properties.php?q=Carteira_'+au+'&availability=Unlisted')
    check(code==200 and 'Carteira_'+au in body and 'Indisponível' in body, 'Disponibilidade escolhida aparece no catálogo')
    check('value="01001000"' in a.request('habita-properties.php?id='+str(pa)+'&edit=1')[1], 'Edição preserva CEP iniciado com zero')
    check(a.request('habita-properties.php',dict(payload,State='ZZ'))[0]==422, 'UF inexistente é rejeitada')
    payload.update(availability='Listed')
    check(a.request('habita-properties.php',payload)[0]==303, 'Proprietário reativa a disponibilidade')

    check(sql(f'SELECT COUNT(*) FROM units WHERE property={pa}')=='1' and sql(f'SELECT number_of_units FROM properties WHERE id={pa}')=='1', 'Edição mantém um único imóvel locável')
    disposable=a.insert('properties',{'property_name':'Excluir_'+au,'type':'Condo/Townhome'})
    code,_,_=a.request('habita-properties.php',{'action':'delete','id':disposable,'csrf_token':token})
    check(code==303 and sql(f'SELECT COUNT(*) FROM properties WHERE id={disposable}')=='0' and sql(f'SELECT COUNT(*) FROM units WHERE property={disposable}')=='0', 'Exclusão remove o anúncio e seu registro interno juntos')
    check(t.request('habita-properties.php?id='+str(disposable))[0]==404, 'Imóvel excluído sai do catálogo')
    csa = a.token('properties_view.php')
    count = sql('SELECT COUNT(*) FROM properties')
    a.request('properties_view.php', {'action':'save','id':'0','property_name':'FORJADO','type':'Multi-Family','owner':bo,'csrf_token':csa})
    check(sql('SELECT COUNT(*) FROM properties') == count, 'Inclusão não aceita outro proprietário')
    a.request('properties_view.php', {'action':'save','id':pb,'property_name':'INVADIDO','owner':ao,'type':'Multi-Family','csrf_token':csa})
    check(sql(f'SELECT property_name FROM properties WHERE id={pb}') == 'Carteira_'+bu, 'Edição direta de imóvel alheio bloqueada')
    for suffix in ['', '?NoFilter_x=1&DisplayRecords=all', '?SelectedID='+str(pb), '?Print_x=1', '?csv=1']:
        code, body, _ = a.request('properties_view.php'+suffix)
        check('Carteira_'+bu not in body, 'Lista/detalhe/exportação não vaza outra carteira: '+suffix)
    code, body, _ = a.request('ajax_combo.php?t=units&f=property&id='+str(pb)+'&json=1')
    check('Carteira_'+bu not in body, 'Busca por ID não revela imóvel alheio')
    code, body, _ = a.request('ajax_combo.php?t=units&f=property&s=Carteira&json=1')
    check('Carteira_'+au in body and 'Carteira_'+bu not in body, 'Busca oferece somente imóveis próprios')
    for operation in ['get-records','get-count','get-records-printable']:
        code, body, _ = a.request('parent-children.php?'+urllib.parse.urlencode({'ChildTable':'units','ChildLookupField':'property','SelectedID':pb,'Operation':operation}))
        check('B-202' not in body and (operation!='get-count' or json.loads(body)['data']['counts'][str(pb)]==0), 'Consulta de filhos respeita carteira: '+operation)

    csa = a.token('habita-tenants.php')
    code, body, _ = a.request('habita-tenants.php', {'link_code':'0'*24,'csrf_token':csa})
    check(code == 422 and 'inválido' in body, 'Código de vínculo inexistente rejeitado')
    code, _, _ = a.request('habita-tenants.php', {'link_code':tc})
    check(code == 403, 'Vincular inquilino exige CSRF')
    code, body, _ = a.request('habita-tenants.php', {'link_code':tc,'csrf_token':csa})
    check(code == 200 and tu in body and vu not in body, 'Proprietário vincula somente o inquilino do código recebido')
    b.request('habita-tenants.php', {'link_code':vc,'csrf_token':b.token('habita-tenants.php')})
    code, body, _ = a.request('ajax_combo.php?t=applications_leases&f=tenants&json=1')
    check(tu in body and vu not in body, 'Contratos oferecem somente inquilinos vinculados')
    a.request('applicants_and_tenants_view.php', {'update_x':'1','SelectedID':ti,'first_name':'FORJADO','last_name':'X','status':'Tenant','csrf_token':csa})
    check(sql(f'SELECT first_name FROM applicants_and_tenants WHERE id={ti}') == tu, 'Proprietário não altera perfil de conta de inquilino')
    a.request('applicants_and_tenants_view.php', {'delete_x':'1','SelectedID':ti,'csrf_token':csa})
    check(sql(f'SELECT COUNT(*) FROM applicants_and_tenants WHERE id={ti}') == '1', 'Conta vinculada não pode ser excluída pela carteira')
    la = a.insert('applications_leases', lease_data(ti,pa,ua))
    lb = b.insert('applications_leases', lease_data(vi,pb,ub))
    check(sql(f'SELECT tenants FROM applications_leases WHERE id={la}') == str(ti), 'Contrato vinculado à conta de inquilino')
    check(sql(f'SELECT unit FROM applications_leases WHERE id={la}')==str(ua), 'Contrato seleciona registro interno automaticamente pelo imóvel')
    payload.update(rental_amount='1900.00')
    check(a.request('habita-properties.php',payload)[0]==303 and sql(f'SELECT rent FROM applications_leases WHERE id={la}')=='1700.50', 'Editar anúncio não altera o aluguel de contratos já negociados')
    payload.update(rental_amount='1700.50'); a.request('habita-properties.php',payload)
    code,body,_=a.request('applications_leases_view.php?addNew_x=1')
    check(re.search(r'<(?:input|select)\b[^>]*\bname="unit"',body) is None and 'for="unit"' not in body, 'Formulário de contrato não exige cadastro ou seleção de unidade')

    approval='hooks/ajax-mass-update-applications_leases-status-ghqe4agakj7de10gc0ba.php'
    check(a.request(approval,{'ids[]':[la],'csrf_token':csa})[0]==422 and sql(f'SELECT status FROM applications_leases WHERE id={la}')=='Lease', 'Aprovação em lote não altera contratos que já foram aprovados')
    proposal_home=b.insert('properties',{'property_name':'Proposta_'+bu,'type':'Condo/Townhome'})
    proposal_unit=int(sql(f'SELECT id FROM units WHERE property={proposal_home}'))
    proposal=b.insert('applications_leases',dict(lease_data(vi,proposal_home,proposal_unit),status='Application'))
    check(b.request(approval,{'ids[]':[proposal],'csrf_token':b.token('habita-profile.php')})[0]==200 and sql(f'SELECT status FROM applications_leases WHERE id={proposal}')=='Lease', 'Proprietário aprova uma proposta válida')
    count = sql('SELECT COUNT(*) FROM applications_leases')
    a.request('applications_leases_view.php', dict(lease_data(ti,pa,ua),insert_x='1',start_dateMonth='2',start_dateDay='30',csrf_token=csa))
    check(sql('SELECT COUNT(*) FROM applications_leases') == count, 'Data inexistente enviada pelo formulário é rejeitada')
    # Portfolio access follows the real landlord even when an administrator created a record.
    sql(f"UPDATE membership_userrecords SET memberID='admin' WHERE tableName='properties' AND pkValue='{pa}'")
    check('Carteira_'+au in a.request('properties_view.php')[1], 'Imóvel atribuído ao proprietário continua acessível independentemente do criador')
    code, body, _ = t.request('index.php')
    check(code == 200 and 'Carteira_'+au in body and 'Carteira_'+bu not in body and '1.700,50' in body, 'Portal mostra a locação da própria conta')
    for client, own, other in [(a,au,bu),(b,bu,au),(t,au,bu),(v,bu,au)]:
        for route in ['applications_leases_view.php']:
            code, body, _ = client.request(route)
            if code != 200 or 'Carteira_'+own not in body or 'Carteira_'+other in body:
                Path('/tmp/habita-role-response.html').write_text(body)
            check(code == 200 and 'Carteira_'+own in body and 'Carteira_'+other not in body, f'Contrato/relatório/calendário isolado: {route}; status {code}, próprio={"Carteira_"+own in body}, outro={"Carteira_"+other in body}')
    code, body, _ = t.request('applications_leases_view.php?SelectedID='+str(lb))
    check('Carteira_'+bu not in body and 'B-202' not in body, 'Inquilino não abre contrato de outro pelo ID')
    cst = t.token('habita-profile.php')
    code,_,_=t.request('habita-properties.php',{'action':'save','id':pa,'property_name':'INVADIDO','csrf_token':cst})
    check(code == 403 and sql(f'SELECT property_name FROM properties WHERE id={pa}') == 'Carteira_'+au, 'Inquilino não altera anúncio do catálogo')
    code,_,_=t.request('habita-properties.php',{'action':'delete','id':pa,'csrf_token':cst})
    check(code == 403 and sql(f'SELECT COUNT(*) FROM properties WHERE id={pa}') == '1', 'Inquilino não exclui imóvel')
    check(a.request('habita-properties.php',{'action':'delete','id':pa,'csrf_token':csa})[0] == 422, 'Imóvel com contrato tem histórico preservado')
    t.request('applications_leases_view.php', dict(lease_data(ti,pa,ua), update_x='1',SelectedID=la,rent='1',csrf_token=cst))
    check(sql(f'SELECT rent FROM applications_leases WHERE id={la}') == '1700.50', 'Inquilino não modifica valores do contrato')
    t.request('applications_leases_view.php', {'delete_x':'1','SelectedID':la,'csrf_token':cst})
    check(sql(f'SELECT COUNT(*) FROM applications_leases WHERE id={la}') == '1', 'Inquilino não exclui contrato')
    t.request('applications_leases_view.php', dict(lease_data(ti,pa,ua),insert_x='1',csrf_token=cst))
    check(sql(f'SELECT COUNT(*) FROM applications_leases WHERE tenants={ti}') == '1', 'Inquilino não cria contratos')
    code, _, _ = t.request('hooks/ajax-mass-update-applications_leases-status-ghqe4agakj7de10gc0ba.php', {'ids[]':[la],'newValue':'Historical lease','csrf_token':cst})
    check(code == 403 and sql(f'SELECT status FROM applications_leases WHERE id={la}') == 'Lease', 'Inquilino não executa ação em lote')
    for route in ['rental_owners_view.php','habita-tenants.php','admin/pageHome.php','import-csv.php']:
        code, _, _ = t.request(route)
        check(code == (302 if route.startswith('admin/') else 403), 'Área incompatível com perfil bloqueada: '+route)
    code, _, _ = t.request('habita-profile.php', {'first_name':tu,'last_name':'Meu cadastro','phone':'42999999999','birth_date':'1996-02-03','role':'owner','record_id':vi,'status':'Tenant','csrf_token':cst})
    check(code == 200 and sql(f'SELECT last_name FROM applicants_and_tenants WHERE id={ti}') == 'Meu cadastro' and sql(f"SELECT role FROM habita_profiles WHERE member_id='{tu}'") == 'tenant', 'Inquilino atualiza somente seus dados pessoais')
    t.request('membership_profile.php', {'action':'saveProfile','email':tu+'@habita.test','groupID':'1','role':'owner','csrf_token':cst})
    check(sql(f"SELECT g.name FROM membership_users u JOIN membership_groups g ON u.groupID=g.groupID WHERE u.memberID='{tu}'") == 'Inquilinos', 'Configurações não permitem trocar de grupo')
    code, _, _ = t.request('membership_profile.php', {'action':'saveProfile','email':au+'@habita.test','csrf_token':cst})
    check(code == 422 and sql(f"SELECT email FROM membership_users WHERE memberID='{tu}'") == tu+'@habita.test', 'Alteração de e-mail não assume e-mail de outra conta')
    code, _, _ = t.request('membership_profile.php', {'action':'saveProfile','email':tu+'@mail.test','csrf_token':cst})
    check(code == 200 and sql(f'SELECT email FROM applicants_and_tenants WHERE id={ti}') == tu+'@mail.test' and sql(f"SELECT email FROM membership_users WHERE memberID='{tu}'") == tu+'@mail.test', 'E-mail da conta e do cadastro pessoal ficam sincronizados')
    code, body, _ = v.request('ajax_combo.php?t=applications_leases&f=property&id='+str(pa)+'&json=1')
    check('Carteira_'+au not in body, 'Lookup do inquilino não revela outro imóvel')

    # Account settings preserve personal data and use the same password rules as registration/reset.
    code,body,_=t.request('habita-account.php')
    check(code==200 and 'Configurações da conta' in body and 'Sua senha' not in body and 'tab-preferences' not in body, 'Configurações oferecem apenas os controles funcionais da conta')
    code,_,headers=t.request('membership_profile.php')
    check(code==302 and 'habita-account.php' in headers.get('Location',''), 'Link antigo abre as configurações simplificadas')
    cst=t.token('habita-account.php')
    previous_custom=sql(f"SELECT custom1 FROM membership_users WHERE memberID='{tu}'")
    code,_,_=t.request('habita-account.php',{'action':'email','email':tu+'@mail.test','csrf_token':cst})
    check(code==200 and sql(f"SELECT custom1 FROM membership_users WHERE memberID='{tu}'")==previous_custom, 'Salvar e-mail não apaga os outros dados da conta')
    check(t.request('habita-account.php',{'action':'email','email':tu+'@mail.test'})[0]==403, 'Configurações exigem CSRF')
    original_hash=sql(f"SELECT passMD5 FROM membership_users WHERE memberID='{tu}'")
    new_password=secrets.token_urlsafe(16)
    for invalid in [dict(oldPassword='errada',newPassword=new_password,confirmPassword=new_password),dict(oldPassword=passwords[tu],newPassword='123',confirmPassword='123'),dict(oldPassword=passwords[tu],newPassword=new_password,confirmPassword='outra')]:
        check(t.request('habita-account.php',dict(invalid,action='password',csrf_token=cst))[0]==422 and sql(f"SELECT passMD5 FROM membership_users WHERE memberID='{tu}'")==original_hash, 'Alteração de senha inválida preserva a senha atual')
    sql(f"UPDATE membership_users SET pass_reset_key=REPEAT('a',64),pass_reset_expiry=UNIX_TIMESTAMP()+3600 WHERE memberID='{tu}'")
    code,_,_=t.request('habita-account.php',{'action':'password','oldPassword':passwords[tu],'newPassword':new_password,'confirmPassword':new_password,'csrf_token':cst})
    check(code==200 and sql(f"SELECT passMD5 FROM membership_users WHERE memberID='{tu}'")!=original_hash and sql(f"SELECT COALESCE(pass_reset_key,'') FROM membership_users WHERE memberID='{tu}'")=='', 'Troca de senha confirma a senha atual e invalida links de recuperação')
    Client().login(tu,new_password)
    passwords[tu]=new_password
    for client in [a,t]:
        for route in ['index.php','habita-properties.php','habita-profile.php']:
            code,body,_=client.request(route)
            check(code==200 and not any(text in body for text in ['class="h-workspace"','Um lugar para boas conexões.','SEU DIA, MAIS ORGANIZADO','ESPAÇOS QUE CONECTAM PESSOAS','Gestão de imóveis com mais leveza','CADA ESPAÇO, UMA NOVA HISTÓRIA','Altere o e-mail e a senha em Configurações da conta.']), 'Interface sem os blocos e slogans removidos: '+route)
    code,body,_=a.request('applications_leases_view.php?addNew_x=1')
    check(code==200 and not any(text in body for text in ['Select up to 4','placeholder="From"','placeholder="To"','The applicant must agree','Add all details']), 'Filtros e dicas dos contratos aparecem em português')

    # Test authenticated original images and thumbnails without making unrelated uploads.
    image_bytes=base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP1kAAAAASUVORK5CYII=')
    def upload_photo(content):
        boundary='HabitaBoundary'+secrets.token_hex(8)
        fields=dict(payload,csrf_token=a.token('habita-properties.php?id='+str(pa)+'&edit=1'))
        chunks=[]
        for name,value in fields.items():
            chunks.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        chunks.append(f'--{boundary}\r\nContent-Disposition: form-data; name="photo"; filename="foto.png"\r\nContent-Type: image/png\r\n\r\n'.encode()+content+b'\r\n')
        chunks.append(f'--{boundary}--\r\n'.encode())
        request=urllib.request.Request(BASE+'habita-properties.php',data=b''.join(chunks),headers={'Content-Type':'multipart/form-data; boundary='+boundary})
        try: response=a.opener.open(request,timeout=20)
        except urllib.error.HTTPError as error: response=error
        response.read()
        return response.code
    check(upload_photo(image_bytes)==303, 'Upload de foto pelo cadastro individual')
    image=sql(f'SELECT photo FROM properties WHERE id={pa}')
    images.append(ROOT/'app/images'/image)
    check(re.fullmatch(r'[a-f0-9]{32}\.png',image) is not None and images[-1].read_bytes()==image_bytes, 'Foto validada recebe nome aleatório e é preservada em disco')
    check(upload_photo(b'<?php echo 1;')==422 and sql(f'SELECT photo FROM properties WHERE id={pa}')==image, 'Arquivo disfarçado de imagem é rejeitado sem perder a foto atual')
    for client, allowed in [(a,True),(b,False),(t,True),(v,True),(Client(),False)]:
        code, _, _ = client.request('images/'+image)
        check(code == (200 if allowed else 403), 'Acesso à foto segue vínculo da locação')
        code, _, _ = client.request('thumbnail.php?i='+image+'&t=properties&f=photo&v=tv')
        check(code == (200 if allowed else 403), 'Miniatura segue vínculo da locação')

    # Removing a binding must never turn a role account into a legacy unrestricted user.
    sql(f"DELETE FROM habita_profiles WHERE member_id='{bu}'")
    code, body, _ = b.request('habita-properties.php')
    check(code == 403 and 'Carteira_'+au not in body, 'Conta sem vínculo falha com acesso fechado')
    print(f'{checks} verificações de perfis passaram: autocadastro, vínculos, carteira isolada e inquilino somente leitura.')
finally:
    for table, ids in records.items():
        if ids:
            joined = ','.join(map(str,ids))
            sql(f"DELETE FROM {table} WHERE id IN ({joined}); DELETE FROM membership_userrecords WHERE tableName='{table}' AND pkValue IN ({joined})")
    for user in users:
        sql(f"DELETE FROM membership_users WHERE memberID='{user}'; DELETE FROM habita_profiles WHERE member_id='{user}'; DELETE FROM membership_userrecords WHERE memberID='{user}'; DELETE FROM habita_activity WHERE member_id='{user}'")
    if records['rental_owners']:
        sql('DELETE FROM habita_owner_tenants WHERE owner_id IN ('+','.join(map(str,records['rental_owners']))+')')
    for path in images:
        for suffix in ['', '_tv', '_dv']:
            path.with_name(path.stem+suffix+path.suffix).unlink(missing_ok=True)
