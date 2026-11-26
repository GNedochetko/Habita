<?php
require __DIR__.'/lib.php';
$x = new stdClass; $x->TableTitle='Conta criada';
include __DIR__.'/header.php';
$role = Request::val('profile')==='tenant' ? 'inquilino' : 'proprietário';
?>
<section class="h-card h-empty h-signup-success"><span><?= habita_icon('check') ?></span><h1>Seu espaço está pronto.</h1><p>Sua conta de <?= $role ?> foi criada. Entre com seu usuário e senha para começar.</p><a class="h-button" href="index.php?signIn=1">Entrar no Habita <?= habita_icon('arrow') ?></a></section>
<?php include __DIR__.'/footer.php'; ?>
