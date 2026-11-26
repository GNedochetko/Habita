<?php
require __DIR__ . '/lib.php';
if (!Authentication::isGuest()) { header('Location: index.php'); exit; }
$values = ['role'=>'owner','first_name'=>'','last_name'=>'','email'=>'','phone'=>'','newUsername'=>''];
foreach ($values as $key=>$value) if (isset($_POST[$key]) && is_string($_POST[$key])) $values[$key]=trim($_POST[$key]);
$error = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_token(true)) { http_response_code(403); $error='Sua sessão expirou. Atualize a página e tente novamente.'; }
    else {
        try {
            habita_register_account($_POST);
            header('Location: membership_thankyou.php?profile='.urlencode($values['role']));
            exit;
        } catch (InvalidArgumentException $e) { http_response_code(422); $error=$e->getMessage(); }
          catch (Throwable $e) { http_response_code(422); $error=$e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível concluir seu cadastro. Tente novamente.'; }
    }
}
$x = new stdClass; $x->TableTitle='Criar conta';
include __DIR__ . '/header.php';
?>
<div class="h-login h-signup"><section class="h-login-story"><a class="h-brand" href="index.php"><span class="h-brand-mark"><?= habita_icon('home') ?></span>habita<span class="h-brand-dot">.</span></a><span class="h-tag">UM ESPAÇO PARA CADA HISTÓRIA.</span><h1>Encontre seu<br>lugar no<br><em>Habita.</em></h1><p>Cuide dos seus imóveis ou acompanhe<br>sua locação com uma conta só sua.</p><div class="h-login-art" aria-hidden="true"><?php include __DIR__.'/habita/assets/neighborhood.svg'; ?></div><small>Habita · Gestão de locações</small></section>
<section class="h-login-form"><span class="h-eyebrow">VAMOS COMEÇAR</span><h2>Seu espaço começa aqui.</h2><p>Escolha seu perfil e crie sua conta.</p>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= habita_e($error) ?></div><?php endif; ?>
<form method="post" action="membership_signup.php">
<?= csrf_token() ?>
<fieldset class="h-role-fieldset"><legend>Quero me cadastrar como</legend><div class="h-role-options">
<?php foreach (['owner'=>['Proprietário','Gerenciar meus imóveis e contratos.','building'],'tenant'=>['Inquilino','Acompanhar minha locação.','key']] as $role=>[$label,$text,$icon]): ?><label class="h-role-choice"><input type="radio" name="role" value="<?= $role ?>" <?= $values['role']===$role?'checked':'' ?> required><span class="h-role-description"><?= habita_icon($icon) ?><strong><?= $label ?></strong><small><?= $text ?></small></span></label><?php endforeach; ?>
</div></fieldset>
<div class="h-form-grid"><div class="form-group"><label for="first_name">Nome</label><input class="form-control" id="first_name" name="first_name" autocomplete="given-name" value="<?= habita_e($values['first_name']) ?>" maxlength="40" required></div><div class="form-group"><label for="last_name">Sobrenome</label><input class="form-control" id="last_name" name="last_name" autocomplete="family-name" value="<?= habita_e($values['last_name']) ?>" maxlength="40" required></div></div>
<div class="form-group"><label for="email">E-mail</label><input class="form-control" type="email" id="email" name="email" autocomplete="email" maxlength="40" value="<?= habita_e($values['email']) ?>" required></div>
<div class="h-form-grid"><div class="form-group"><label for="phone">Telefone <span class="h-muted">(opcional)</span></label><input class="form-control" type="tel" id="phone" name="phone" autocomplete="tel" maxlength="15" value="<?= habita_e($values['phone']) ?>"></div><div class="form-group"><label for="newUsername">Usuário</label><input class="form-control" id="newUsername" name="newUsername" autocomplete="username" minlength="4" maxlength="40" pattern="[a-zA-Z0-9_][a-zA-Z0-9_.\-]{3,39}" value="<?= habita_e($values['newUsername']) ?>" required><small class="h-field-note">Letras sem acento, números, ponto, hífen ou _.</small></div></div>
<div class="h-form-grid"><div class="form-group"><label for="password">Senha</label><input class="form-control" type="password" id="password" name="password" autocomplete="new-password" minlength="8" maxlength="200" placeholder="No mínimo 8 caracteres" required></div><div class="form-group"><label for="confirmPassword">Confirmar senha</label><input class="form-control" type="password" id="confirmPassword" name="confirmPassword" autocomplete="new-password" minlength="8" maxlength="200" required></div></div>
<button class="h-button h-login-submit" name="signUp" value="1" type="submit">Criar minha conta <?= habita_icon('arrow') ?></button>
</form><p class="h-signup-prompt">Já tem uma conta? <a href="index.php?signIn=1">Entrar no Habita</a></p><p class="h-signup-note">Escolha seu perfil e comece a usar o Habita.</p></section></div>
<?php include __DIR__.'/footer.php'; ?>
