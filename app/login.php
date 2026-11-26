<?php
if (!isset($Translation)) { header('Location: index.php?signIn=1'); exit; }
include __DIR__ . '/header.php';
?>
<div class="h-login h-login-simple">
<section class="h-login-form" aria-labelledby="login-heading">
<a class="h-brand" href="index.php" aria-label="Habita, página inicial">habita<span class="h-brand-dot">.</span></a>
<h1 id="login-heading">Entrar</h1>
<?php if (Request::val('loginFailed')): ?><div class="alert alert-danger" role="alert">Usuário ou senha incorretos. Confira os dados e tente novamente.</div><?php endif; ?>
<form method="post" action="index.php"><div class="form-group"><label for="username">Usuário</label><input class="form-control" name="username" id="username" autocomplete="username" required autofocus maxlength="100"></div><div class="form-group"><label for="password">Senha</label><div class="h-password-field"><input class="form-control" name="password" id="password" type="password" autocomplete="current-password" required><button type="button" data-toggle-password aria-label="Mostrar senha">Mostrar</button></div></div><div class="h-login-options"><label><input type="checkbox" name="rememberMe" value="1"> Lembrar de mim</label><a href="membership_passwordReset.php">Esqueci minha senha</a></div><button name="signIn" value="signIn" type="submit" class="h-button h-login-submit">Entrar</button></form>
<?php if (sqlValue('SELECT COUNT(*) FROM membership_groups WHERE allowSignup=1')): ?><p class="h-signup-prompt">Ainda não tem uma conta? <a href="membership_signup.php">Criar minha conta</a></p><?php endif; ?>
</section></div>
<?php include __DIR__ . '/footer.php'; ?>
