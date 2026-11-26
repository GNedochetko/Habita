<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$app = dirname(__DIR__) . '/app';
require_once $app.'/habita/environment.php';
$_SERVER = array_merge($_SERVER, ['SCRIPT_NAME'=>'/habita-install.php','PHP_SELF'=>'/habita-install.php','HTTP_HOST'=>'127.0.0.1:'.(getenv('HABITA_PORT')?:'8080'),'SERVER_PORT'=>getenv('HABITA_PORT')?:'8080','SERVER_NAME'=>'127.0.0.1','REQUEST_URI'=>'/habita-install.php','REQUEST_METHOD'=>'GET','REMOTE_ADDR'=>'127.0.0.1']);
define('APPGINI_SETUP',true);
require $app.'/settings-manager.php';
if (file_exists(configFileName())) throw new RuntimeException('A instalação já possui configuração.');
if (habita_is_azure()) {
    $credentials=['username'=>getenv('HABITA_ADMIN_USER')?:'admin','password'=>getenv('HABITA_ADMIN_PASSWORD')?:''];
    if(!preg_match('/^[a-z0-9_][a-z0-9_.-]{3,39}$/',$credentials['username']) || $credentials['username']==='guest') throw new RuntimeException('Usuário administrativo inválido.');
    if(strlen($credentials['password'])<16 || strlen($credentials['password'])>200) throw new RuntimeException('Defina HABITA_ADMIN_PASSWORD com 16 a 200 caracteres para a primeira instalação.');
} else $credentials=json_decode(file_get_contents(dirname(__DIR__).'/.local/credentials.json'),true,512,JSON_THROW_ON_ERROR);
$cfg=default_config();
if (habita_is_azure()) $cfg=habita_environment_config($cfg);
else $cfg=array_replace($cfg,['dbServer'=>'localhost','dbUsername'=>'orpm','dbPassword'=>$credentials['database_password'],'dbDatabase'=>'orpm','dbPort'=>3306,'appURI'=>'','host'=>$_SERVER['HTTP_HOST']]);
$cfg['adminConfig']=array_replace($cfg['adminConfig'],['adminUsername'=>$credentials['username'],'adminPassword'=>password_hash($credentials['password'],PASSWORD_DEFAULT),'senderEmail'=>'admin@localhost.test','senderName'=>'Habita']);
if(save_config($cfg)!==true) throw new RuntimeException('Não foi possível gravar a configuração.');
Authentication::signInAsAdmin();
foreach(membership_table_functions() as $function) $function();
configure_anonymous_group();configure_admin_group();
ob_start();
require $app.'/updateDB.php';
ob_end_clean();
chmod(configFileName(),0600);
echo "Instalação inicial do Habita concluída.\n";
