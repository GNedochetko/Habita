<?php
require dirname(__DIR__) . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
function habita_mass_error($message, $status): never { http_response_code($status); exit(json_encode(['error'=>$message],JSON_UNESCAPED_UNICODE)); }
if (Authentication::isGuest()) habita_mass_error('Entre na sua conta.',403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') habita_mass_error('Use o método POST.',405);
if (!csrf_token(true)) habita_mass_error('A sessão expirou. Atualize a página.',403);
$ids = $_POST['ids'] ?? [];
if (!is_array($ids) || !$ids || count($ids)>100) habita_mass_error('Selecione de 1 a 100 registros.',422);
foreach($ids as $id) if(!ctype_digit((string)$id) || !check_record_permission($habita_mass_table,$id,'edit')) habita_mass_error('Você não pode alterar um dos registros selecionados.',403);
$eo=[]; sql('START TRANSACTION',$eo);
try {
    foreach(array_unique($ids) as $id) {
        $data=getRecord($habita_mass_table,(int)$id);
        if(!$data) throw new RuntimeException('Registro não encontrado.');
        if ($habita_mass_table==='applications_leases' && $habita_mass_field==='status' && $data['status']!=='Application') throw new InvalidArgumentException('Selecione apenas propostas para aprovar.');
        $value=$habita_mass_field==='status' && $habita_mass_table==='applications_leases' ? 'Lease' : trim((string)($_POST['newValue']??''));
        if ($habita_mass_field==='notes') {
            if($value==='') throw new RuntimeException('Informe uma observação.');
            $value=($data['notes']??'')."\n".strip_tags($value);
        }
        $data[$habita_mass_field]=$value; $data['selectedID']=(int)$id; $args=[];
        if(!habita_validate($habita_mass_table,$data,$args)) throw new RuntimeException($args['error_message']);
        $error='';
        if(!update($habita_mass_table,backtick_keys_once([$habita_mass_field=>$value]),['`id`'=>(int)$id],$error)) throw new RuntimeException('Não foi possível salvar a alteração.');
        habita_changed($habita_mass_table,$data,'update');
    }
    sql('COMMIT',$eo); echo json_encode(['updated'=>count(array_unique($ids))]);
} catch(Throwable $error) { sql('ROLLBACK',$eo); habita_mass_error($error->getMessage(),422); }
