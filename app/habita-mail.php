<?php
require __DIR__ . '/lib.php';
if (!getLoggedAdmin()) { http_response_code(403); exit('Acesso exclusivo do administrador.'); }
$x = new stdClass; $x->TableTitle = 'Caixa de e-mails';
include __DIR__ . '/header.php';
$dir = habita_mail_dir();
$files = $dir ? glob($dir . '/*.json') : [];
rsort($files);
?>
<section class="h-page-heading"><div><span class="h-eyebrow">MENSAGENS DO HABITA</span><h1>Caixa de e-mails<span class="h-heading-dot">.</span></h1><p><?= habita_mail_dir() ? 'Mensagens de cadastro e recuperação de senha salvas localmente. Nenhum e-mail é enviado pela internet.' : 'O envio de e-mails usa o serviço SMTP configurado. As mensagens não são armazenadas nesta caixa.' ?></p></div></section>
<?php if (!$files): ?><section class="h-card h-empty"><h3>Nenhuma mensagem por enquanto</h3><p>As mensagens geradas pelo Habita aparecerão aqui.</p></section><?php endif; ?>
<?php foreach (array_slice($files,0,30) as $file): $mail=json_decode(file_get_contents($file),true); if(!$mail) continue; ?>
<details class="h-card h-mail-message"><summary><strong><?= habita_e($mail['subject']) ?></strong><span><?= habita_e(date('d/m/Y H:i',strtotime($mail['created_at']))) ?></span></summary><p class="h-muted">Para: <?= habita_e(is_array($mail['to'])?json_encode($mail['to'],JSON_UNESCAPED_UNICODE):$mail['to']) ?></p><pre><?= habita_e(html_entity_decode(strip_tags(str_replace(['<br>','<br />','</p>'],"\n",$mail['message'])),ENT_QUOTES,'UTF-8')) ?></pre></details>
<?php endforeach; ?>
<?php include __DIR__ . '/footer.php'; ?>
