<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/habita/environment.php';
if (!habita_is_azure()) throw new RuntimeException('Defina HABITA_ENV=azure para preparar a publicação.');
umask(0077);
$storage=habita_storage_dir(); $sessions=habita_session_dir(); $app=dirname(__DIR__).'/app';
foreach([$storage,$storage.'/images',$storage.'/outbox',$sessions] as $directory) {
    if (!is_dir($directory) && !mkdir($directory,0700,true)) throw new RuntimeException('Não foi possível preparar o armazenamento do Habita.');
}
if (str_starts_with(realpath($storage).'/',realpath($app).'/')) throw new RuntimeException('O armazenamento deve ficar fora da pasta pública.');
if (str_starts_with(realpath($sessions).'/',realpath($app).'/')) throw new RuntimeException('As sessões devem ficar fora da pasta pública.');
// Serialize preparation on the persistent volume, including first installation.
$lock=fopen($storage.'/prepare.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('Não foi possível obter o bloqueio de instalação.');
try {
    $images=$app.'/images';
    if (is_link($images)) {
        if (realpath($images)!==realpath($storage.'/images')) throw new RuntimeException('O diretório de fotos aponta para outro armazenamento.');
    } elseif (file_exists($images)) {
        throw new RuntimeException('A publicação deve excluir app/images. Não substitua fotos existentes automaticamente.');
    } elseif (!symlink($storage.'/images',$images)) throw new RuntimeException('Não foi possível vincular as fotos persistentes.');
    $php=[PHP_BINARY];
    // Preserve explicit local-test ini overrides; Azure uses its configured PHP runtime.
    foreach(['mysqli.default_socket','session.save_path'] as $key) if(ini_get($key)) array_push($php,'-d',$key.'='.ini_get($key));
    foreach(['mysqli','mbstring','iconv','fileinfo','xml','session'] as $extension) if(!extension_loaded($extension)) throw new RuntimeException("Extensão PHP necessária: $extension.");
    if (!function_exists('gd_info') && !is_executable('/usr/bin/magick')) throw new RuntimeException('Ative GD na versão PHP selecionada para gerar miniaturas.');
    foreach (!is_file($storage.'/config.php')?['install.php','prepare.php']:['prepare.php'] as $script) {
        $process=proc_open(array_merge($php,[__DIR__.'/'.$script]),[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__));
        if (!is_resource($process) || proc_close($process)!==0) throw new RuntimeException('A preparação falhou. Consulte o log e corrija antes de publicar.');
    }
    // The App Service startup may run as root while PHP-FPM workers use www-data.
    if (function_exists('posix_geteuid') && posix_geteuid()===0 && ($worker=posix_getpwnam(getenv('HABITA_PHP_USER')?:'www-data'))) {
        $paths=[$storage,$sessions];
        // Never scan old session files on Azure's shared volume. A failed
        // session loop can leave millions of entries and block PHP startup.
        $directories=new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($storage,FilesystemIterator::SKIP_DOTS),
            fn($entry)=>!$entry->isLink() && $entry->getPathname()!==$storage.'/sessions'
        );
        $entries=new RecursiveIteratorIterator($directories);
        foreach($entries as $entry) if(!$entry->isLink()) $paths[]=$entry->getPathname();
        foreach(['images','outbox'] as $dir) $paths[]=$storage.'/'.$dir;
        // Some mounted Azure filesystems manage ownership through mount permissions.
        foreach($paths as $path) { @chown($path,$worker['uid']); @chgrp($path,$worker['gid']); }
    }
    echo "Habita preparado para Azure App Service.\n";
} finally { flock($lock,LOCK_UN); fclose($lock); }
