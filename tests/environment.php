<?php
require dirname(__DIR__).'/app/habita/environment.php';
$checks=0;
function check($value,$message) { global $checks; $checks++; if(!$value) throw new RuntimeException($message); }
function rejected(callable $fn,$message) { try { $fn(); } catch(RuntimeException $e) { check(true,$message); return; } check(false,$message); }
$base=['adminConfig'=>['adminPassword'=>'hash-preservado','smtp_pass'=>'segredo']];
putenv('HABITA_ENV');
check(habita_environment_config($base)===$base,'Ambiente local preservado');
check(habita_config_for_disk($base)===$base,'Configuração local preservada');
$ca=tempnam(sys_get_temp_dir(),'habita-ca-');
try {
    putenv('HABITA_SESSION_DIR');
    check(habita_session_dir()===sys_get_temp_dir().'/habita-sessions','Sessões usam disco local do contêiner');
    putenv('HABITA_SESSION_DIR=/tmp/habita-environment-sessions');
    check(habita_session_dir()==='/tmp/habita-environment-sessions','Diretório de sessões pode ser isolado');
    putenv('HABITA_SESSION_DIR=../public');
    rejected(fn()=>habita_session_dir(),'Sessões com caminho relativo rejeitadas');
    putenv('HABITA_SESSION_DIR');
    foreach(['HABITA_ENV'=>'azure','HABITA_APP_URL'=>'https://habita.example.test','HABITA_DB_HOST'=>'db.example.test','HABITA_DB_USER'=>'app','HABITA_DB_PASSWORD'=>'segredo-banco','HABITA_DB_NAME'=>'habita','HABITA_DB_SSL_CA'=>$ca,'HABITA_STORAGE_DIR'=>'/tmp/habita-environment-test','HABITA_MAIL_MODE'=>'file'] as $key=>$value) putenv("$key=$value");
    $cfg=habita_environment_config($base);
    check($cfg['dbServer']==='db.example.test' && $cfg['dbPort']===3306,'Banco configurado pelo ambiente');
    check($cfg['dbSSL']===['ca'=>$ca,'no_verify'=>false],'Certificado do banco é verificado');
    check($cfg['host']==='habita.example.test' && $cfg['appURI']==='','URL pública canônica');
    $disk=habita_config_for_disk($cfg);
    check($disk['dbPassword']==='' && $disk['adminConfig']['smtp_pass']==='' && $disk['adminConfig']['adminPassword']==='hash-preservado','Segredos externos omitidos e hash preservado');
    check(habita_mail_dir()==='/tmp/habita-environment-test/outbox','Caixa acadêmica persistente');
    putenv('HABITA_DB_PASSWORD');rejected(fn()=>habita_environment_config($base),'Senha ausente rejeitada');putenv('HABITA_DB_PASSWORD=segredo-banco');
    putenv('HABITA_DB_TLS=0');rejected(fn()=>habita_environment_config($base),'TLS obrigatório para banco remoto');putenv('HABITA_DB_TLS');
    foreach(['http://habita.example.test','https://user:pass@habita.example.test','https://habita.example.test/app','https://habita.example.test?token=abc'] as $url) { putenv('HABITA_APP_URL='.$url);rejected(fn()=>habita_environment_config($base),'URL pública inválida rejeitada'); }
    putenv('HABITA_APP_URL=https://habita.example.test');
    putenv('HABITA_DB_PORT=70000');rejected(fn()=>habita_environment_config($base),'Porta inválida rejeitada');putenv('HABITA_DB_PORT');
    putenv('HABITA_MAIL_MODE=smtp');rejected(fn()=>habita_environment_config($base),'SMTP incompleto rejeitado');
    foreach(['HABITA_SMTP_HOST'=>'smtp.example.test','HABITA_SMTP_USER'=>'app','HABITA_SMTP_PASSWORD'=>'segredo-email','HABITA_SENDER_EMAIL'=>'habita@example.test'] as $key=>$value) putenv("$key=$value");
    $cfg=habita_environment_config($base);
    check($cfg['adminConfig']['smtp_port']===587 && $cfg['adminConfig']['smtp_encryption']==='tls','SMTP autenticado com TLS');
    check(habita_mail_dir()==='','SMTP não desvia e-mails para arquivos');
    putenv('HABITA_STORAGE_DIR=../public');rejected(fn()=>habita_storage_dir(),'Armazenamento relativo rejeitado');
    echo "$checks verificações de configuração de ambiente passaram.\n";
} finally { unlink($ca); }
