<?php
require __DIR__.'/lib.php';
$profile=habita_profile();
if (!$profile) { header('Location: membership_profile.php'); exit; }
$table=$profile['role']==='owner'?'rental_owners':'applicants_and_tenants';
$id=(int)$profile['record_id'];
$person=getRecord($table,$id);
if (!$person) { http_response_code(403); exit('O cadastro pessoal desta conta não está disponível.'); }
$error=''; $saved=false;
$dateField=$profile['role']==='owner'?'date_of_birth':'birth_date';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_token(true)) { http_response_code(403); $error='Sua sessão expirou. Atualize a página.'; }
    else {
        $changes=[];
        foreach(['first_name','last_name','phone',$dateField] as $field) $changes[$field]=trim((string)($_POST[$field]??''));
        $validation=\Habita\Rules::errors($table,array_replace($person,$changes));
        if (mb_strlen($changes['first_name'])>40 || mb_strlen($changes['last_name'])>40 || strlen($changes['phone'])>15) $validation[]='Nome, sobrenome ou telefone excedem o tamanho permitido.';
        if ($validation) { http_response_code(422); $error=implode(' ',$validation); }
        else {
            $changes[$dateField]=$changes[$dateField]?:null; $dbError='';
            $eo=[]; sql('START TRANSACTION',$eo);
            try {
                if (!update($table,backtick_keys_once($changes),['id'=>$id],$dbError)
                    || !update('membership_users',backtick_keys_once(['custom1'=>$changes['first_name'].' '.$changes['last_name']]),['memberID'=>$profile['member_id']],$dbError)) throw new RuntimeException('Não foi possível salvar seus dados.');
                habita_activity($table,$id,'update'); sql('COMMIT',$eo);
                $saved=true; $person=array_replace($person,$changes);
            } catch (Throwable $e) { sql('ROLLBACK',$eo); $error='Não foi possível salvar seus dados.'; http_response_code(422); }
        }
    }
}
$x=new stdClass; $x->TableTitle='Meus dados'; include __DIR__.'/header.php';
?>
<section class="h-page-heading"><div><span class="h-eyebrow">UMA CONTA SÓ SUA</span><h1>Meus dados<span class="h-heading-dot">.</span></h1><p>Perfil: <?= $profile['role']==='owner'?'Proprietário':'Inquilino' ?> · Usuário <?= habita_e($profile['member_id']) ?></p></div><a class="h-text-link" href="habita-account.php">Configurações da conta <?= habita_icon('arrow') ?></a></section>
<?php if($error): ?><div class="alert alert-danger" role="alert"><?= habita_e($error) ?></div><?php endif; ?><?php if($saved): ?><div class="alert alert-success" role="status">Seus dados foram atualizados.</div><?php endif; ?>
<section class="h-card h-profile-grid"><form method="post"><?= csrf_token() ?><div class="h-form-grid"><div class="form-group"><label for="first_name">Nome</label><input class="form-control" id="first_name" name="first_name" maxlength="40" value="<?= habita_e($person['first_name']) ?>" required></div><div class="form-group"><label for="last_name">Sobrenome</label><input class="form-control" id="last_name" name="last_name" maxlength="40" value="<?= habita_e($person['last_name']) ?>" required></div></div><div class="h-form-grid"><div class="form-group"><label for="phone">Telefone</label><input class="form-control" id="phone" name="phone" type="tel" maxlength="15" value="<?= habita_e($person['phone']) ?>"></div><div class="form-group"><label for="<?= $dateField ?>">Data de nascimento</label><input class="form-control" id="<?= $dateField ?>" name="<?= $dateField ?>" type="date" max="<?= date('Y-m-d') ?>" value="<?= habita_e($person[$dateField]) ?>"></div></div><div class="form-group"><label for="account-email">E-mail da conta</label><input id="account-email" class="form-control" value="<?= habita_e(getMemberInfo()['email']) ?>" readonly></div><button class="h-button" type="submit">Salvar meus dados <?= habita_icon('check') ?></button></form></section>
<?php include __DIR__.'/footer.php'; ?>
