<?php
require __DIR__.'/lib.php';
$profile = habita_profile();
if (!$profile || $profile['role']!=='owner') { http_response_code(403); exit('Acesso exclusivo do proprietário.'); }
$error=''; $message='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_token(true)) { http_response_code(403); $error='Sua sessão expirou. Atualize a página.'; }
    else try { habita_link_tenant((string)($_POST['link_code']??'')); $message='Inquilino vinculado. Você já pode selecioná-lo ao cadastrar uma proposta ou contrato.'; }
    catch (Throwable $e) { http_response_code(422); $error=$e->getMessage(); }
}
$from=get_sql_from('applicants_and_tenants');
$people=habita_rows("SELECT applicants_and_tenants.*, EXISTS(SELECT 1 FROM habita_profiles hpr WHERE hpr.role='tenant' AND hpr.record_id=applicants_and_tenants.id) AS has_account FROM $from ORDER BY applicants_and_tenants.first_name, applicants_and_tenants.last_name");
$x=new stdClass; $x->TableTitle='Meus inquilinos'; include __DIR__.'/header.php';
?>
<section class="h-page-heading"><div><span class="h-eyebrow">PESSOAS E BOAS CONEXÕES</span><h1>Meus inquilinos<span class="h-heading-dot">.</span></h1><p>Vincule contas cadastradas no Habita ou cadastre pessoas que ainda não usam o sistema.</p></div><a class="h-button" href="applicants_and_tenants_view.php?addNew_x=1"><?= habita_icon('plus') ?> Cadastrar sem conta</a></section>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= habita_e($error) ?></div><?php endif; ?>
<?php if ($message): ?><div class="alert alert-success" role="status"><?= habita_e($message) ?></div><?php endif; ?>
<section class="h-card"><div class="h-card-heading"><div><span class="h-eyebrow">CONECTAR UMA CONTA</span><h2>Recebeu um código do inquilino?</h2></div></div><p class="h-muted">O código aparece no painel Minha locação da conta do inquilino. O vínculo permite selecioná-lo nos seus contratos.</p><form method="post" class="h-link-form"><?= csrf_token() ?><div class="form-group"><label for="link_code">Código do inquilino</label><input class="form-control h-tenant-code" name="link_code" id="link_code" maxlength="24" minlength="24" pattern="[a-fA-F0-9]{24}" placeholder="Cole o código de 24 caracteres" required></div><button class="h-button" type="submit">Vincular inquilino <?= habita_icon('arrow') ?></button></form></section>
<section class="h-card" style="margin-top:22px"><div class="h-card-heading"><h2>Pessoas vinculadas à minha carteira</h2></div><?php if (!$people): ?><div class="h-empty"><p>Nenhum inquilino vinculado ainda. Use um código acima ou cadastre uma pessoa sem conta.</p></div><?php else: ?><div class="h-table-scroll"><table class="h-table h-tenants-table"><thead><tr><th>Nome</th><th>Contato</th><th>Conta</th><th>Próximo passo</th></tr></thead><tbody><?php foreach($people as $person): ?><tr><td><?= habita_e($person['first_name'].' '.$person['last_name']) ?></td><td><?= habita_e($person['email']) ?><small><?= habita_e($person['phone']) ?></small></td><td><span class="h-status <?= $person['has_account']?'is-green':'' ?>"><?= $person['has_account']?'Conta de inquilino':'Cadastro sem conta' ?></span></td><td><a class="h-text-link" href="applications_leases_view.php?addNew_x=1&amp;filterer_tenants=<?= (int)$person['id'] ?>">Criar proposta <?= habita_icon('arrow') ?></a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php include __DIR__.'/footer.php'; ?>
