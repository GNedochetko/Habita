<?php
/** File transport for the local academic demo. No messages leave this computer. */
function habita_local_mail(array $mail) {
    $dir = habita_mail_dir();
    if (!$dir) return null;
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) return 'Não foi possível criar a caixa local de e-mails.';
    $path = $dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(5)) . '.json';
    $record = ['created_at'=>date(DATE_ATOM),'to'=>$mail['to']??'','subject'=>$mail['subject']??'Habita','message'=>$mail['message']??''];
    if (file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) === false)
        return 'Não foi possível salvar o e-mail local.';
    chmod($path, 0600);
    return true;
}
