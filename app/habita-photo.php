<?php
require __DIR__.'/lib.php';
$file=(string)($_GET['file']??'');
if(in_array($file,['blank.gif','blank.png','blank.jpg'],true)) {
    header('Content-Type: image/gif'); readfile(__DIR__.'/photo.gif'); exit;
}
if (!habita_media_allowed($file)) { http_response_code(403); exit('Foto indisponível para esta conta.'); }
$target=__DIR__.'/images/'.$file;
$info=@getimagesize($target);
if (!$info || !is_file($target)) { http_response_code(404); exit; }
header('Content-Type: '.$info['mime']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($target);
