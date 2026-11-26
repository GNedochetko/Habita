<?php
require __DIR__.'/bootstrap.php';
$state=habita_is_azure()?habita_storage_dir():dirname(__DIR__).'/.local';
$file=$state.'/sample-credentials.json';
$credentials=is_file($file)?json_decode(file_get_contents($file),true):[];
$eo=[];
if (!sqlValue("SELECT GET_LOCK('habita-sample-data',5)")) throw new RuntimeException('Os dados de exemplo estão sendo preparados.');
function sample_account(string $role,string $username,array $name,string $email,string $legacyEmail): int {
    global $credentials,$file;
    $safe=makeSafe($username);
    $binding=habita_rows("SELECT role,record_id FROM habita_profiles WHERE member_id='$safe'");
    if ($binding) {
        if ($binding[0]['role']!==$role) throw new RuntimeException('Já existe uma conta com outro perfil: '.$username);
        return (int)$binding[0]['record_id'];
    }
    if (sqlValue("SELECT COUNT(*) FROM membership_users WHERE memberID='$safe'")) throw new RuntimeException('Nome de usuário já utilizado; nenhuma conta foi alterada: '.$username);
    $password=$credentials[$username]['password']??bin2hex(random_bytes(8));
    $credentials[$username]=['username'=>$username,'password'=>$password,'role'=>$role==='owner'?'Proprietário':'Inquilino'];
    file_put_contents($file,json_encode($credentials,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); chmod($file,0600);
    $table=$role==='owner'?'rental_owners':'applicants_and_tenants'; $field=$role==='owner'?'primary_email':'email';
    $legacy=makeSafe($legacyEmail); $first=makeSafe($name[0]); $last=makeSafe($name[1]);
    $id=(int)sqlValue("SELECT id FROM `$table` WHERE `$field`='$legacy' AND first_name='$first' AND last_name='$last' AND NOT EXISTS(SELECT 1 FROM habita_profiles hp WHERE hp.role='$role' AND hp.record_id=`$table`.id) LIMIT 1");
    if ($id) {
        $group=(int)sqlValue("SELECT groupID FROM membership_groups WHERE name='".($role==='owner'?'Proprietarios':'Inquilinos')."'");
        $error='';
        $account=['memberID'=>$username,'passMD5'=>password_hash($password,PASSWORD_DEFAULT),'email'=>$email,'signupDate'=>date('Y-m-d'),'groupID'=>$group,'isApproved'=>1,'isBanned'=>0,'custom1'=>implode(' ',$name)];
        if (!insert('membership_users',backtick_keys_once($account),$error) || !insert('habita_profiles',backtick_keys_once(['member_id'=>$username,'role'=>$role,'record_id'=>$id,'link_code'=>$role==='tenant'?bin2hex(random_bytes(12)):null]),$error)) throw new RuntimeException('Não foi possível criar a conta de exemplo.');
        if (!update($table,backtick_keys_once([$field=>$email]),['id'=>$id],$error)) throw new RuntimeException('Não foi possível vincular os contatos.');
        set_record_owner($table,$id,$username);
    } else {
        habita_register_account(['role'=>$role,'newUsername'=>$username,'first_name'=>$name[0],'last_name'=>$name[1],'email'=>$email,'phone'=>'42999990000','password'=>$password,'confirmPassword'=>$password]);
        $id=(int)sqlValue("SELECT record_id FROM habita_profiles WHERE member_id='$safe'");
    }
    return $id;
}
function sample_insert(string $table,array $data,string $owner): int {
    $error=''; $id=(int)tableInsert($table,$data,$owner,$error);
    if (!$id) throw new RuntimeException($error ?: 'Falha ao criar '.$table);
    return $id;
}
try {
    if (sqlValue("SELECT COUNT(*) FROM habita_schema_versions WHERE version='sample-data-v2'")) {
        echo "Os dados de exemplo já estão disponíveis. Credenciais em $file\n";
        exit;
    }
    sql('START TRANSACTION',$eo);
    $ownerSpecs=[['marina.oliveira',['Marina','Oliveira'],'marina@habita.test'],['carlos.almeida',['Carlos','Almeida'],'carlos@habita.test'],['helena.santos',['Helena','Santos'],'helena@habita.test']];
    $tenantSpecs=[['ana.costa',['Ana','Costa'],'ana@habita.test'],['lucas.ferreira',['Lucas','Ferreira'],'lucas@habita.test'],['beatriz.lima',['Beatriz','Lima'],'beatriz@habita.test'],['pedro.rocha',['Pedro','Rocha'],'pedro@habita.test'],['julia.martins',['Júlia','Martins'],'julia@habita.test'],['mateus.silva',['Mateus','Silva'],'mateus@habita.test']];
    $owners=[]; $tenants=[];
    foreach ($ownerSpecs as $i=>$spec) $owners[]=sample_account('owner',$spec[0],$spec[1],$spec[2],'proprietario'.($i+1).'@habita.test');
    foreach ($tenantSpecs as $i=>$spec) $tenants[]=sample_account('tenant',$spec[0],$spec[1],$spec[2],'inquilino'.($i+1).'@habita.test');
    $titles=['Apartamento com varanda · Centro','Casa com jardim · Santa Cruz','Studio mobiliado · Centro','Apartamento ensolarado · Bonsucesso'];
    $streets=['Rua das Araucárias, 120, ap. 101','Rua das Flores, 85','Av. dos Ipês, 240, ap. 202','Rua XV de Novembro, 310, ap. 303'];
    foreach ($owners as $i=>$owner) {
        $count=(int)sqlValue("SELECT COUNT(*) FROM properties WHERE owner=$owner");
        for ($j=$count;$j<4;$j++) {
            $property=habita_save_listing(['owner'=>$owner,'property_name'=>$titles[$j].' · '.($i+1),'type'=>$j===1?'Single-Family':'Condo/Townhome','street'=>$streets[$j],'City'=>'Guarapuava','State'=>'PR','ZIP'=>'85010000','size'=>(string)(45+$j*12+$i*5),'rooms'=>$j===2?'1':'2','bathroom'=>'1','rental_amount'=>(string)(1100+$j*250+$i*100),'deposit_amount'=>(string)(2200+$j*500+$i*200),'description'=>'Ambientes iluminados, boa ventilação e localização próxima a mercados e serviços. Um espaço acolhedor para sua próxima história.','features'=>$j===1?'Jardim, garagem e área de serviço':'Cozinha integrada, área de serviço e acesso fácil ao centro']);
            $unit=(int)sqlValue("SELECT id FROM units WHERE property=$property");
            set_record_owner('properties',$property,$ownerSpecs[$i][0]); set_record_owner('units',$unit,$ownerSpecs[$i][0]);
        }
    }
    $today=new DateTimeImmutable('today');
    // Supply current, proposed, historical and future contracts on a clean install.
    foreach ([['Lease',0,0,'-3 months','+9 months'],['Lease',1,1,'-2 months','+10 months'],['Lease',2,2,'-1 month','+11 months'],['Historical lease',0,3,'-18 months','-6 months'],['Application',1,4,'+1 month','+13 months'],['Lease',2,5,'+2 months','+14 months']] as [$status,$oi,$ti,$start,$end]) {
        $owner=$owners[$oi]; $tenant=$tenants[$ti];
        if (sqlValue("SELECT COUNT(*) FROM applications_leases a JOIN properties p ON p.id=a.property WHERE p.owner=$owner AND a.tenants=$tenant AND a.status='".makeSafe($status)."'")) continue;
        $rows=habita_rows("SELECT p.id,u.id AS unit,u.rental_amount,u.deposit_amount FROM properties p JOIN units u ON u.property=p.id WHERE p.owner=$owner AND NOT EXISTS(SELECT 1 FROM applications_leases a WHERE a.unit=u.id) ORDER BY p.id LIMIT 1");
        if (!$rows) continue;
        $home=$rows[0];
        sample_insert('applications_leases',['tenants'=>$tenant,'property'=>$home['id'],'unit'=>$home['unit'],'status'=>$status,'type'=>'Fixed','recurring_charges_frequency'=>'Monthly','rent'=>$home['rental_amount'],'security_deposit'=>$home['deposit_amount'],'start_date'=>$today->modify($start)->format('Y-m-d'),'end_date'=>$today->modify($end)->format('Y-m-d'),'next_due_date'=>$today->modify('first day of next month')->format('Y-m-d'),'total_number_of_occupants'=>'2','notes'=>'Locação residencial.'],$ownerSpecs[$oi][0]);
    }
    // Attach legacy sample records to their real Habita accounts, including their existing contracts.
    foreach ($owners as $i=>$owner) {
        $user=makeSafe($ownerSpecs[$i][0]); $group=(int)sqlValue("SELECT groupID FROM membership_users WHERE memberID='$user'");
        foreach (['properties'=>"id IN(SELECT id FROM properties WHERE owner=$owner)",'units'=>"id IN(SELECT u.id FROM units u JOIN properties p ON p.id=u.property WHERE p.owner=$owner)",'applications_leases'=>"id IN(SELECT a.id FROM applications_leases a JOIN properties p ON p.id=a.property WHERE p.owner=$owner)"] as $table=>$where) {
            foreach (habita_rows("SELECT id FROM `$table` WHERE $where") as $row) set_record_owner($table,(int)$row['id'],$user);
        }
        sql("INSERT IGNORE INTO habita_owner_tenants(owner_id,tenant_id) SELECT DISTINCT $owner,a.tenants FROM applications_leases a JOIN properties p ON p.id=a.property WHERE p.owner=$owner",$eo);
    }
    sql("UPDATE units SET description='Imóvel com boa iluminação e localização próxima a serviços.' WHERE description='Unidade fictícia para apresentação do Habita.'",$eo);
    sql("UPDATE applicants_and_tenants SET notes='' WHERE notes='Pessoa fictícia. Dados exclusivos para demonstração.'",$eo);
    sql("UPDATE rental_owners SET comments='' WHERE comments='Cadastro fictício da demonstração Habita.'",$eo);
    sql("UPDATE applications_leases SET notes='Locação residencial.' WHERE notes='Contrato fictício para a apresentação acadêmica.'",$eo);
    sql("INSERT INTO habita_schema_versions(version) VALUES('sample-data-v2')",$eo);
    sql('COMMIT',$eo);
    echo "Dados preparados: 3 contas de proprietários, 6 de inquilinos, 12 imóveis e contratos com diferentes situações.\nCredenciais em $file\n";
} catch (Throwable $e) { sql('ROLLBACK',$eo); throw $e; }
finally { sqlValue("SELECT RELEASE_LOCK('habita-sample-data')"); }
