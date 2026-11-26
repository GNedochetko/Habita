<?php
require __DIR__.'/lib.php';
if (Authentication::isGuest()) { header('Location: index.php?signIn=1'); exit; }
$profile=habita_profile();
if (!$profile) { header('Location: membership_profile.php'); exit; }
if (!(int)$profile['record_id']) { http_response_code(403); exit('Seu cadastro pessoal não está disponível.'); }
$email=(string)getMemberInfo()['email']; $error=''; $message=''; $action='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action=(string)($_POST['action']??'');
    if (!csrf_token(true)) { http_response_code(403); $error='Sua sessão expirou. Atualize a página.'; }
    else try {
        if ($action==='email') {
            habita_save_account_profile(['email'=>(string)($_POST['email']??'')]);
            $email=strtolower(trim((string)$_POST['email'])); $message='Seu e-mail foi atualizado.';
        } elseif ($action==='password') {
            habita_change_password($_POST); $message='Sua senha foi alterada.';
        } else throw new InvalidArgumentException('Operação inválida.');
    } catch (Throwable $e) { http_response_code(422); $error=$e->getMessage(); }
}
$x=new stdClass; $x->TableTitle='Configurações da conta';
include __DIR__.'/header.php';
?>
<section class="h-page-heading"><div><h1>Configurações da conta<span class="h-heading-dot">.</span></h1><p>Atualize seu e-mail e sua senha de acesso.</p></div><a class="h-text-link" href="habita-profile.php">Meus dados <?= habita_icon('arrow') ?></a></section>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= habita_e($error) ?></div><?php endif; ?>
<?php if ($message): ?><div class="alert alert-success" role="status"><?= habita_e($message) ?></div><?php endif; ?>
<div class="h-account-grid"><section class="h-card"><h2>E-mail da conta</h2><p>Usuário: <strong><?= habita_e($profile['member_id']) ?></strong></p><form method="post"><?= csrf_token() ?><input type="hidden" name="action" value="email"><div class="form-group"><label for="email">E-mail</label><input required type="email" class="form-control" id="email" name="email" maxlength="40" autocomplete="email" value="<?= habita_e($action==='email' && $error ? ($_POST['email']??$email) : $email) ?>"></div><button class="h-button" type="submit">Salvar e-mail <?= habita_icon('check') ?></button></form></section>
<section class="h-card"><h2>Alterar senha</h2><form method="post"><?= csrf_token() ?><input type="hidden" name="action" value="password"><div class="form-group"><label for="oldPassword">Senha atual</label><input class="form-control" id="oldPassword" name="oldPassword" type="password" autocomplete="current-password" required></div><div class="form-group"><label for="newPassword">Nova senha</label><div class="h-password-row"><input class="form-control" id="newPassword" name="newPassword" type="password" autocomplete="new-password" minlength="8" maxlength="200" aria-describedby="password-hint" required><button class="btn btn-default" type="button" data-toggle-password="newPassword" aria-label="Mostrar nova senha" aria-pressed="false">Mostrar</button></div><small class="h-field-note" id="password-hint">Pelo menos 8 caracteres, sem espaços no início ou no final.</small></div><div class="form-group"><label for="confirmPassword">Confirmar nova senha</label><input class="form-control" id="confirmPassword" name="confirmPassword" type="password" autocomplete="new-password" minlength="8" maxlength="200" required></div><button class="h-button" type="submit">Alterar senha <?= habita_icon('check') ?></button></form></section></div>
<?php include __DIR__.'/footer.php'; ?>
