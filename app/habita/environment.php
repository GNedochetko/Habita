<?php
/** Cloud settings are opt-in; local.py continues to use the local configuration. */
function habita_is_azure(): bool { return getenv('HABITA_ENV') === 'azure'; }

function habita_storage_dir(): string {
    $path=rtrim(getenv('HABITA_STORAGE_DIR') ?: '/home/habita','/');
    if (!$path || $path[0]!=='/' || preg_match('~(?:^|/)\.\.(?:/|$)~',$path)) throw new RuntimeException('HABITA_STORAGE_DIR deve ser um caminho absoluto.');
    return $path;
}

// PHP's file-session handler checks Unix ownership. Azure's /home share can
// report files as nobody, so sessions use the container's local filesystem.
function habita_session_dir(): string {
    $path=rtrim(getenv('HABITA_SESSION_DIR') ?: sys_get_temp_dir().'/habita-sessions','/');
    if (!$path || $path[0]!=='/' || preg_match('~(?:^|/)\.\.(?:/|$)~',$path)) throw new RuntimeException('HABITA_SESSION_DIR deve ser um caminho absoluto.');
    return $path;
}

function habita_app_url(): string {
    $url=rtrim((string)getenv('HABITA_APP_URL'),'/');
    $parts=parse_url($url);
    if (!$parts || empty($parts['host']) || !in_array($parts['scheme']??'',['http','https'],true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !empty($parts['path'])) throw new RuntimeException('HABITA_APP_URL deve informar a URL pública, sem caminho ou credenciais.');
    if ($parts['scheme']!=='https' && !in_array($parts['host'],['localhost','127.0.0.1'],true)) throw new RuntimeException('Use HTTPS em HABITA_APP_URL.');
    return $url;
}

function habita_environment_config(array $config): array {
    if (!habita_is_azure()) return $config;
    foreach (['dbServer'=>'HABITA_DB_HOST','dbUsername'=>'HABITA_DB_USER','dbPassword'=>'HABITA_DB_PASSWORD','dbDatabase'=>'HABITA_DB_NAME'] as $key=>$name) {
        $value=getenv($name);
        if ($value===false || $value==='') throw new RuntimeException("Configure $name no ambiente da aplicação.");
        $config[$key]=$value;
    }
    $port=getenv('HABITA_DB_PORT') ?: '3306';
    if (!ctype_digit($port) || (int)$port<1 || (int)$port>65535) throw new RuntimeException('HABITA_DB_PORT inválida.');
    $config['dbPort']=(int)$port;
    $url=habita_app_url(); $parts=parse_url($url);
    $config['host']=$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
    $config['appURI']='';
    $tls=getenv('HABITA_DB_TLS') !== '0';
    if (!$tls && !in_array($config['dbServer'],['localhost','127.0.0.1'],true)) throw new RuntimeException('A conexão com o banco remoto exige TLS.');
    $ca=getenv('HABITA_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
    if ($tls && !is_readable($ca)) throw new RuntimeException('O certificado de confiança do banco não está disponível.');
    $config['dbSSL']=$tls?['ca'=>$ca,'no_verify'=>false]:[];
    $config['adminConfig']['baseUploadPath']='images';
    $mode=getenv('HABITA_MAIL_MODE') ?: 'file';
    if (!in_array($mode,['file','smtp'],true)) throw new RuntimeException('HABITA_MAIL_MODE deve ser file ou smtp.');
    if ($mode==='smtp') {
        foreach (['smtp_server'=>'HABITA_SMTP_HOST','smtp_user'=>'HABITA_SMTP_USER','smtp_pass'=>'HABITA_SMTP_PASSWORD','senderEmail'=>'HABITA_SENDER_EMAIL'] as $key=>$name) {
            $value=getenv($name);
            if ($value===false || $value==='') throw new RuntimeException("Configure $name para enviar e-mails.");
            $config['adminConfig'][$key]=$value;
        }
        $encryption=getenv('HABITA_SMTP_ENCRYPTION') ?: 'tls';
        if (!in_array($encryption,['tls','ssl'],true)) throw new RuntimeException('Use tls ou ssl em HABITA_SMTP_ENCRYPTION.');
        $smtpPort=getenv('HABITA_SMTP_PORT') ?: ($encryption==='ssl'?'465':'587');
        if(!ctype_digit($smtpPort) || (int)$smtpPort<1 || (int)$smtpPort>65535) throw new RuntimeException('Porta SMTP inválida.');
        if(!filter_var($config['adminConfig']['senderEmail'],FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail do remetente inválido.');
        $config['adminConfig']['mail_function']='smtp';
        $config['adminConfig']['smtp_port']=(int)$smtpPort;
        $config['adminConfig']['smtp_encryption']=$encryption;
        $config['adminConfig']['senderName']='Habita';
    }
    return $config;
}

/** Secrets supplied by Azure must not be copied into configuration files or backups. */
function habita_config_for_disk(array $config): array {
    if (!habita_is_azure()) return $config;
    foreach(['dbServer','dbUsername','dbPassword','dbDatabase','dbPort','host','appURI'] as $key) $config[$key]='';
    $config['dbSSL']=[];
    foreach(['smtp_server','smtp_user','smtp_pass'] as $key) $config['adminConfig'][$key]='';
    return $config;
}

function habita_mail_dir(): string {
    if (habita_is_azure()) return (getenv('HABITA_MAIL_MODE')?:'file')==='file' ? habita_storage_dir().'/outbox' : '';
    return getenv('HABITA_MAIL_DIR') ?: '';
}

function habita_cloud_bootstrap(): void {
    if (!habita_is_azure()) return;
    if (PHP_SAPI!=='cli') {
        ini_set('display_errors','0');
        $path=(string)parse_url($_SERVER['SCRIPT_NAME']??'',PHP_URL_PATH);
        if (preg_match('~/(?:setup|updateDB)\.php$~i',$path)) { http_response_code(404); exit; }
    }
    $sessions=habita_session_dir();
    if (!is_dir($sessions) || !is_writable($sessions)) {
        if(PHP_SAPI==='cli') throw new RuntimeException('Execute scripts/cloud-prepare.php antes de iniciar o site.');
        http_response_code(503); exit('O Habita está sendo preparado. Tente novamente em instantes.');
    }
    ini_set('session.save_path',$sessions);
    ini_set('session.cookie_samesite','Lax');
    if (str_starts_with(habita_app_url(),'https://')) ini_set('session.cookie_secure','1');
}
