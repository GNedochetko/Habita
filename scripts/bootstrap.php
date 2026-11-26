<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER += ['SCRIPT_NAME'=>'/habita-cli.php','PHP_SELF'=>'/habita-cli.php','HTTP_HOST'=>'127.0.0.1:8080','SERVER_NAME'=>'127.0.0.1','SERVER_PORT'=>'8080','REQUEST_URI'=>'/habita-cli.php','REQUEST_METHOD'=>'GET','REMOTE_ADDR'=>'127.0.0.1'];
$app = dirname(__DIR__) . '/app';
require_once $app . '/settings-manager.php';
if (!is_file(configFileName())) throw new RuntimeException('Prepare a configuração antes de continuar.');
$connectionOptions=['silentErrors'=>true];
$probe=openDBConnection($connectionOptions);
if (!$probe) throw new RuntimeException('Não foi possível conectar ao banco de dados.');
Authentication::initSession();
$_SESSION['memberID'] = config('adminConfig')['adminUsername'];
$_SESSION['adminUsername'] = config('adminConfig')['adminUsername'];
Authentication::getUser(true);
require_once $app . '/lib.php';
