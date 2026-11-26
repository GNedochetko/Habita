<?php
// Private CLI transfer between MariaDB/local and MySQL/Azure. Never a web endpoint.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
$app=getenv('HABITA_APP_DIR') ?: dirname(__DIR__).'/app';
$_SERVER += ['SCRIPT_NAME'=>'/transfer-data.php','PHP_SELF'=>'/transfer-data.php','HTTP_HOST'=>'localhost','SERVER_NAME'=>'localhost','SERVER_PORT'=>'80','REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/transfer-data.php','REMOTE_ADDR'=>'127.0.0.1'];
require $app.'/settings-manager.php';
if(!detect_config(false)) throw new RuntimeException('Instale o Habita antes da transferência.');
$db=db_connect(config('dbServer'),config('dbUsername'),config('dbPassword'),config('dbDatabase'),(int)config('dbPort'),null,config('dbSSL'));
if(!$db) throw new RuntimeException('Não foi possível conectar ao banco.');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db->set_charset('utf8mb4');
$db->query("SET time_zone='+00:00'");
$tables=['membership_groups','membership_grouppermissions','membership_users','membership_userpermissions','rental_owners','applicants_and_tenants','properties','units','property_photos','unit_photos','applications_leases','residence_and_rental_history','employment_and_income_history','references','habita_profiles','habita_owner_tenants','membership_userrecords','habita_activity','habita_schema_versions'];
$business=array_slice($tables,4,12);
$mode=$argv[1]??'';
$file=$argv[2]??__DIR__.'/data.json';
function snapshot(mysqli $db,array $tables): array {
    $result=[];
    foreach($tables as $table) $result[$table]=[
        'columns'=>array_column($db->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC),'Field'),
        'rows'=>$db->query("SELECT * FROM `$table`")->fetch_all(MYSQLI_ASSOC)
    ];
    return $result;
}
function save_private(string $file,array $data): void {
    $handle=fopen($file,'x');
    if(!$handle) throw new RuntimeException('Não foi possível criar arquivo privado de transferência.');
    try {
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if(fwrite($handle,$json)!==strlen($json) || !fflush($handle)) throw new RuntimeException('Arquivo incompleto.');
        chmod($file,0600);
    } finally { fclose($handle); }
}
function insert_rows(mysqli $db,string $table,array $columns,array $rows): void {
    if(!$rows) return;
    $quoted=implode(',',array_map(fn($column)=>'`'.$column.'`',$columns));
    $statement=$db->prepare("INSERT INTO `$table` ($quoted) VALUES (".implode(',',array_fill(0,count($columns),'?')).')');
    try {
        foreach($rows as $row) $statement->execute(array_map(fn($column)=>$row[$column],$columns));
    } finally { $statement->close(); }
}
if($mode==='export') {
    if(habita_is_azure()) throw new RuntimeException('Exporte somente o banco local.');
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try { $data=snapshot($db,$tables); } finally { $db->rollback(); }
    $admin=config('adminConfig')['adminUsername'];
    $data['membership_users']['rows']=array_values(array_filter($data['membership_users']['rows'],fn($row)=>strcasecmp($row['memberID'],$admin)!==0));
    foreach($data['membership_users']['rows'] as &$row) { $row['pass_reset_key']=null; $row['pass_reset_expiry']=null; }
    unset($row);
    $photos=[];
    foreach(glob($app.'/images/*') as $photo) {
        if(is_link($photo) || !is_file($photo) || !preg_match('/\.(?:jpe?g|png|gif|webp)$/i',$photo)) continue;
        if(!getimagesize($photo)) throw new RuntimeException('Imagem inválida: '.basename($photo));
        $photos[basename($photo)]=hash_file('sha256',$photo);
    }
    save_private($file,['format'=>'habita-transfer-v1','source_admin'=>$admin,'created_at'=>gmdate('c'),'tables'=>$data,'photos'=>$photos]);
    foreach($data as $table=>$value) echo $table.': '.count($value['rows'])." registros\n";
    echo count($photos)." imagens incluídas. Senha administrativa e tokens locais não exportados.\n";
    exit;
}
if($mode!=='import') throw new RuntimeException('Uso: php transfer-data.php export|import caminho/data.json');
if(!habita_is_azure()) throw new RuntimeException('A importação exige a configuração de nuvem.');
$bundle=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
if(($bundle['format']??'')!=='habita-transfer-v1' || array_keys($bundle['tables']??[])!==$tables) throw new RuntimeException('Pacote de dados incompatível.');
$data=$bundle['tables'];
$admin=config('adminConfig')['adminUsername'];
$sourceAdmin=$bundle['source_admin'];
$groups=array_values(array_filter($data['membership_groups']['rows'],fn($row)=>$row['name']==='Admins'));
if(count($groups)!==1) throw new RuntimeException('Grupo administrativo de origem inválido.');
$adminGroup=$groups[0]['groupID'];
$lock=$db->query("SELECT GET_LOCK('habita-local-transfer',5)")->fetch_row()[0];
if($lock!='1') throw new RuntimeException('Há outra importação em andamento.');
$createdPhotos=[]; $transaction=false;
try {
    // No DDL or TRUNCATE: every database change can be rolled back.
    foreach($tables as $table) {
        $statement=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $statement->execute([$table]);
        if(($statement->get_result()->fetch_row()[0]??'')!=='InnoDB') throw new RuntimeException('Tabela sem suporte a transação: '.$table);
        $statement->close();
        $columns=array_column($db->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC),'Field');
        if($columns!==$data[$table]['columns']) throw new RuntimeException('Estrutura diferente em '.$table.'. Atualize o aplicativo antes de importar.');
        foreach($data[$table]['rows'] as $row) if(array_keys($row)!==$columns) throw new RuntimeException('Registro inválido em '.$table);
    }
    $db->begin_transaction(); $transaction=true;
    foreach($business as $table) if($db->query("SELECT COUNT(*) FROM `$table`")->fetch_row()[0]!='0') throw new RuntimeException('Importação interrompida: a nuvem já contém dados em '.$table.'. Nada foi substituído.');
    $existingUsers=$db->query('SELECT * FROM membership_users FOR UPDATE')->fetch_all(MYSQLI_ASSOC);
    $preservedAdmin=null;
    foreach($existingUsers as $user) {
        if(strcasecmp($user['memberID'],$admin)===0) $preservedAdmin=$user;
        elseif(strcasecmp($user['memberID'],config('adminConfig')['anonymousMember'])!==0) throw new RuntimeException('A nuvem já possui outras contas. Importação interrompida.');
    }
    if(!$preservedAdmin) throw new RuntimeException('Conta administrativa da nuvem não encontrada.');
    foreach($data['membership_users']['rows'] as $user) if(strcasecmp($user['memberID'],$admin)===0) throw new RuntimeException('Nome da conta administrativa conflita com uma conta local.');
    $backupDir=habita_storage_dir().'/migration-backups';
    if(!is_dir($backupDir) && !mkdir($backupDir,0700,true)) throw new RuntimeException('Não foi possível preparar o backup.');
    $backup=$backupDir.'/before-local-import-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
    save_private($backup,['format'=>'habita-backup-v1','tables'=>snapshot($db,$tables)]);
    $destination=habita_storage_dir().'/images';
    if(!is_dir($destination)) throw new RuntimeException('Armazenamento de fotos não preparado.');
    // Validate all image names, hashes and collisions before writing anything.
    foreach($bundle['photos'] as $name=>$hash) {
        if(basename($name)!==$name || !preg_match('/\.(?:jpe?g|png|gif|webp)$/i',$name)) throw new RuntimeException('Nome de imagem inválido.');
        $source=dirname($file).'/photos/'.$name; $target=$destination.'/'.$name;
        if(is_link($source) || !is_file($source) || hash_file('sha256',$source)!==$hash || !getimagesize($source)) throw new RuntimeException('Imagem ausente ou alterada: '.$name);
        if(is_link($target) || (file_exists($target) && hash_file('sha256',$target)!==$hash)) throw new RuntimeException('Uma foto da nuvem tem conteúdo diferente: '.$name);
    }
    foreach($bundle['photos'] as $name=>$hash) {
        $target=$destination.'/'.$name;
        if(file_exists($target)) continue;
        $output=fopen($target,'x');
        if(!$output) throw new RuntimeException('Não foi possível copiar a foto: '.$name);
        $createdPhotos[]=$target;
        $input=fopen(dirname($file).'/photos/'.$name,'r');
        try {
            if(stream_copy_to_stream($input,$output)===false) throw new RuntimeException('Cópia de foto incompleta.');
        } finally { fclose($input); fclose($output); }
        // Root CLI writes files; PHP-FPM must be able to read their contents.
        chmod($target,0644);
        if(hash_file('sha256',$target)!==$hash) throw new RuntimeException('Falha ao conferir a foto copiada.');
    }
    foreach(array_reverse($tables) as $table) $db->query("DELETE FROM `$table`");
    $preservedAdmin['groupID']=$adminGroup;
    $data['membership_users']['rows'][]=$preservedAdmin;
    foreach(['membership_userrecords'=>'memberID','membership_userpermissions'=>'memberID','habita_activity'=>'member_id'] as $table=>$column) {
        foreach($data[$table]['rows'] as &$row) if(strcasecmp($row[$column]??'',$sourceAdmin)===0) $row[$column]=$admin;
        unset($row);
    }
    foreach($tables as $table) insert_rows($db,$table,$data[$table]['columns'],$data[$table]['rows']);
    $invalid=[
        'SELECT COUNT(*) FROM properties p LEFT JOIN rental_owners o ON o.id=p.owner WHERE p.owner IS NOT NULL AND o.id IS NULL',
        'SELECT COUNT(*) FROM units u LEFT JOIN properties p ON p.id=u.property WHERE p.id IS NULL',
        'SELECT COUNT(*) FROM applications_leases a LEFT JOIN units u ON u.id=a.unit LEFT JOIN applicants_and_tenants t ON t.id=a.tenants WHERE u.id IS NULL OR t.id IS NULL OR a.property<>u.property',
        "SELECT COUNT(*) FROM habita_profiles p LEFT JOIN membership_users u ON u.memberID=p.member_id WHERE u.memberID IS NULL"
    ];
    foreach($invalid as $query) if($db->query($query)->fetch_row()[0]!='0') throw new RuntimeException('A importação produziria vínculos inválidos.');
    foreach($tables as $table) if((int)$db->query("SELECT COUNT(*) FROM `$table`")->fetch_row()[0]!==count($data[$table]['rows'])) throw new RuntimeException('Quantidade diferente em '.$table);
    $db->commit(); $transaction=false;
    echo "Importação concluída. Administrador e senha da nuvem preservados.\n";
    foreach(['rental_owners','applicants_and_tenants','properties','applications_leases','habita_profiles'] as $table) echo $table.': '.count($data[$table]['rows'])." registros\n";
    echo count($bundle['photos'])." imagens conferidas.\nBackup anterior: $backup\n";
} catch(Throwable $error) {
    if($transaction) $db->rollback();
    foreach($createdPhotos as $photo) unlink($photo);
    throw $error;
} finally { $db->query("SELECT RELEASE_LOCK('habita-local-transfer')"); }
