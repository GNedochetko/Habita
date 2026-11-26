<?php
require_once __DIR__.'/lib.php';
if (Authentication::isGuest()) { header('Location: index.php?signIn=1'); exit; }
$profile=habita_profile();
if ($profile && !(int)$profile['record_id']) { http_response_code(403); exit('Seu cadastro pessoal não está disponível.'); }
$isTenant=$profile && $profile['role']==='tenant';
$canCreate=!$isTenant && getTablePermissions('properties')['insert'];
$rawId=(string)($_POST['id'] ?? $_GET['id'] ?? $_GET['SelectedID'] ?? '0');
if (!ctype_digit($rawId)) { http_response_code(404); exit('Imóvel não encontrado.'); }
$id=(int)$rawId;
$listing=$id ? habita_listing($id) : null;
if ($id && !$listing) { http_response_code(404); exit('Imóvel não encontrado.'); }
$canEdit=$listing && !$isTenant && check_record_permission('properties',$id,'edit');
$editing=isset($_GET['new']) || isset($_GET['addNew_x']) || isset($_GET['edit']);
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_token(true)) { http_response_code(403); $error='Sua sessão expirou. Atualize a página.'; }
    elseif ($isTenant) { http_response_code(403); $error='Seu perfil permite apenas consultar os imóveis.'; }
    else try {
        $action=(string)($_POST['action'] ?? '');
        if ($action==='save') {
            $saved=habita_save_listing($_POST,$_FILES['photo'] ?? []);
            header('Location: habita-properties.php?id='.$saved.'&saved=1',true,303); exit;
        }
        if ($action==='delete' && $id) {
            habita_delete_listing($id);
            header('Location: habita-properties.php?deleted=1',true,303); exit;
        }
        throw new InvalidArgumentException('Operação inválida.');
    } catch (Throwable $e) { http_response_code(422); $error=$e->getMessage(); $editing=($_POST['action'] ?? '')==='save'; }
}
if ($editing && !($id ? $canEdit : $canCreate)) { http_response_code(403); exit('Você não pode alterar este imóvel.'); }
$data=$listing ?? ['type'=>'Condo/Townhome','rooms'=>'2','bathroom'=>'1','deposit_amount'=>'0'];
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action'] ?? '')==='save') $data=array_replace($data,$_POST);
$x=new stdClass; $x->TableTitle=$editing ? ($id?'Editar imóvel':'Cadastrar imóvel') : ($listing?$listing['property_name']:($isTenant?'Explorar imóveis':'Meus imóveis'));
include __DIR__.'/header.php';
?>
<section class="h-page-heading"><div><h1><?= habita_e($x->TableTitle) ?><span class="h-heading-dot">.</span></h1><p><?= $editing?'Cadastre cada casa, apartamento ou sala individualmente.':($isTenant?'Conheça os imóveis cadastrados pelos proprietários e consulte a disponibilidade.':'Cadastre e acompanhe seus imóveis em um só lugar.') ?></p></div><?php if (!$editing && !$listing && $canCreate): ?><a class="h-button" href="habita-properties.php?new=1"><?= habita_icon('plus') ?> Cadastrar imóvel</a><?php elseif ($editing || $listing): ?><a class="h-text-link" href="habita-properties.php">Voltar aos imóveis</a><?php endif; ?></section>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= habita_e($error) ?></div><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><div class="alert alert-success" role="status">Imóvel salvo. O anúncio já pode ser consultado pelos inquilinos.</div><?php endif; ?>
<?php if (isset($_GET['deleted'])): ?><div class="alert alert-success" role="status">Imóvel excluído.</div><?php endif; ?>
<?php if ($editing):
    $field=function(string $name,string $label,string $type='text',string $attributes='') use ($data): void { ?>
        <div class="form-group"><label for="<?= $name ?>"><?= $label ?></label><input class="form-control" id="<?= $name ?>" name="<?= $name ?>" type="<?= $type ?>" value="<?= habita_e($data[$name] ?? '') ?>" <?= $attributes ?>></div>
    <?php };
?>
<section class="h-card h-listing-form"><form method="post" action="habita-properties.php" enctype="multipart/form-data"><?= csrf_token() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $id ?>">
<?php if (!$listing || $listing['availability']!=='Occupied'): ?><div class="form-group"><label for="listing-availability">Disponibilidade</label><select class="form-control" id="listing-availability" name="availability"><option value="Listed" <?= ($data['availability']??'Listed')==='Listed'?'selected':'' ?>>Disponível para locação</option><option value="Unlisted" <?= ($data['availability']??'')==='Unlisted'?'selected':'' ?>>Indisponível para novas locações</option></select><small class="h-field-note">O imóvel permanece no catálogo com a disponibilidade escolhida.</small></div><?php else: ?><p class="h-availability-note"><span class="h-status">Ocupado</span> A disponibilidade acompanha o contrato vigente.</p><?php endif; ?>
<?php $field('property_name','Título do imóvel','text','required maxlength="100" placeholder="Apartamento 101 · Residencial Araucária"'); ?>
<div class="h-form-grid"><div class="form-group"><label for="type">Tipo de imóvel</label><select class="form-control" name="type" id="type"><?php foreach (habita_listing_types() as $value=>$label): if (in_array($value,['Residential','Multi-Family'],true) && ($data['type']??'')!==$value) continue; ?><option value="<?= habita_e($value) ?>" <?= ($data['type']??'')===$value?'selected':'' ?>><?= habita_e($label) ?></option><?php endforeach; ?></select></div><?php $field('rental_amount','Aluguel mensal (R$)','number','required min="0.01" max="99999999.99" step="0.01"'); ?></div>
<?php $field('street','Endereço e complemento','text','required maxlength="40" placeholder="Rua das Flores, 120, ap. 101"'); ?>
<div class="h-form-grid"><?php $field('City','Cidade','text','required maxlength="40"'); $field('State','UF','text','required minlength="2" maxlength="2" pattern="[A-Za-z]{2}"'); ?></div>
<div class="h-form-grid"><?php $field('ZIP','CEP','text','maxlength="9" pattern="[0-9]{5}-?[0-9]{3}" inputmode="numeric" placeholder="00000-000"'); $field('size','Área (m²)','number','min="0.01" max="999999.99" step="0.01"'); ?></div>
<div class="h-form-grid"><?php $field('rooms','Quartos','number','required min="0" max="100" step="1"'); $field('bathroom','Banheiros','number','required min="0" max="100" step="1"'); ?></div>
<?php $field('deposit_amount','Caução (R$)','number','required min="0" max="99999999.99" step="0.01"'); ?>
<div class="form-group"><label for="description">Descrição</label><textarea class="form-control" id="description" name="description" rows="5" maxlength="10000" placeholder="Conte como é o imóvel e o que existe por perto."><?= habita_e($data['description']??'') ?></textarea></div>
<div class="form-group"><label for="features">Características</label><textarea class="form-control" id="features" name="features" rows="3" maxlength="2000" placeholder="Garagem, varanda, mobiliado..."><?= habita_e($data['features']??'') ?></textarea></div>
<div class="form-group"><label for="photo">Foto do imóvel</label><input class="form-control" id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/gif,image/webp"><small class="h-field-note">JPG, PNG, GIF ou WebP, até 2 MB. <?= $id?'Sem novo arquivo, a foto atual é preservada.':'' ?></small></div>
<?php if (!$profile): $ownerFrom=get_sql_from('rental_owners'); $owners=$ownerFrom?habita_rows('SELECT rental_owners.id,rental_owners.first_name,rental_owners.last_name FROM '.$ownerFrom):[]; ?><div class="form-group"><label for="owner">Proprietário</label><select required class="form-control" id="owner" name="owner"><option value="">Selecione</option><?php foreach ($owners as $owner): ?><option value="<?= (int)$owner['id'] ?>" <?= (int)($data['owner']??0)===(int)$owner['id']?'selected':'' ?>><?= habita_e($owner['first_name'].' '.$owner['last_name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
<p class="h-muted">Ao salvar, o imóvel aparece no catálogo dos inquilinos. Você não precisa de outra etapa de publicação.</p><div class="h-listing-actions"><button class="h-button" type="submit">Salvar imóvel <?= habita_icon('check') ?></button><a class="h-text-link" href="habita-properties.php<?= $id?'?id='.$id:'' ?>">Cancelar</a></div></form></section>
<?php elseif ($listing): ?>
<article class="h-card h-listing-detail"><div class="h-listing-detail-grid"><div class="h-property-cover h-listing-hero"><?php if ($listing['cover_photo']): ?><img src="habita-photo.php?file=<?= rawurlencode($listing['cover_photo']) ?>" alt="<?= habita_e($listing['property_name']) ?>"><?php else: ?><?= habita_icon('building') ?><?php endif; ?></div><div><span class="h-status <?= $listing['availability']==='Listed'?'is-green':'' ?>"><?= habita_e(habita_label($listing['availability'])) ?></span><p class="h-muted"><?= habita_e($listing['street'].' · '.$listing['City'].' / '.$listing['State']) ?></p><p class="h-listing-price"><?= (float)$listing['rental_amount']>0?habita_money($listing['rental_amount']):'Consulte o valor' ?><small>/ mês</small></p><dl class="h-lease-details"><div><dt>Área</dt><dd><?= habita_e($listing['size']?:'—') ?> m²</dd></div><div><dt>Quartos</dt><dd><?= habita_e($listing['rooms']??'—') ?></dd></div><div><dt>Banheiros</dt><dd><?= habita_e($listing['bathroom']??'—') ?></dd></div><div><dt>Caução</dt><dd><?= habita_money($listing['deposit_amount']) ?></dd></div><div><dt>Tipo</dt><dd><?= habita_e(habita_listing_types()[$listing['type']]??habita_label($listing['type'])) ?></dd></div><div><dt>Proprietário</dt><dd><?= habita_e($listing['owner_name']) ?></dd></div></dl></div></div>
<?php
    $ownerPhone=trim((string)($listing['owner_phone']??''));
    $ownerEmail=trim((string)($listing['owner_email']??''));
    $phoneDigits=preg_replace('/\D/','',$ownerPhone);
    $phoneHref=$phoneDigits ? 'tel:'.(str_starts_with($ownerPhone,'+')?'+':'').$phoneDigits : '';
    $emailHref=filter_var($ownerEmail,FILTER_VALIDATE_EMAIL) ? 'mailto:'.rawurlencode($ownerEmail) : '';
?>
<section class="h-owner-contact" aria-labelledby="owner-contact-heading">
    <h2 id="owner-contact-heading">Contato do proprietário</h2>
    <p>Fale com <?= habita_e($listing['owner_name']) ?> para saber mais sobre o imóvel.</p>
    <dl class="h-owner-contact-details">
        <div><dt>Telefone / celular</dt><dd><?php if ($phoneHref): ?><a href="<?= habita_e($phoneHref) ?>"><?= habita_e($ownerPhone) ?></a><?php else: ?><?= habita_e($ownerPhone?:'Não informado') ?><?php endif; ?></dd></div>
        <div><dt>E-mail</dt><dd><?php if ($emailHref): ?><a href="<?= habita_e($emailHref) ?>"><?= habita_e($ownerEmail) ?></a><?php else: ?><?= habita_e($ownerEmail?:'Não informado') ?><?php endif; ?></dd></div>
    </dl>
</section>
<?php if ($listing['description']): ?><h2>Sobre o imóvel</h2><p class="h-listing-description"><?= nl2br(habita_e($listing['description'])) ?></p><?php endif; ?>
<?php if ($listing['features']): ?><h2>Características</h2><p class="h-listing-description"><?= nl2br(habita_e($listing['features'])) ?></p><?php endif; ?>
<?php $unitId=(int)$listing['internal_unit_id']; $photos=habita_rows("SELECT photo,description FROM property_photos WHERE property=$id UNION ALL SELECT photo,description FROM unit_photos WHERE unit=$unitId"); if ($photos): ?><div class="h-listing-gallery"><?php foreach ($photos as $photo): if (!$photo['photo']) continue; ?><figure><img loading="lazy" src="habita-photo.php?file=<?= rawurlencode($photo['photo']) ?>" alt="<?= habita_e($photo['description']?:$listing['property_name']) ?>"><figcaption><?= habita_e($photo['description']) ?></figcaption></figure><?php endforeach; ?></div><?php endif; ?>
<?php if ($canEdit): ?><div class="h-listing-actions"><a class="h-button" href="habita-properties.php?id=<?= $id ?>&amp;edit=1">Editar imóvel</a><a class="h-text-link" href="applications_leases_view.php?addNew_x=1&amp;filterer_property=<?= $id ?>">Criar proposta ou contrato <?= habita_icon('arrow') ?></a><?php if (check_record_permission('properties',$id,'delete')): ?><form method="post" action="habita-properties.php"><?= csrf_token() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="delete"><button class="btn btn-default" type="submit" data-confirm-delete>Excluir imóvel</button></form><?php endif; ?></div><?php endif; ?></article>
<?php else:
    $search=mb_substr(trim((string)($_GET['q']??'')),0,100);
    $status=(string)($_GET['availability']??'');
    if (!in_array($status,['','Listed','Occupied','Unlisted'],true)) $status='';
    $conditions='1=1';
    if ($search!=='') { $safe=makeSafe($search); $conditions.=" AND (property_name LIKE '%$safe%' OR City LIKE '%$safe%' OR street LIKE '%$safe%')"; }
    if ($status) $conditions.=" AND availability='".makeSafe($status)."'";
    $base='FROM ('.habita_listing_query().") listings WHERE $conditions";
    $total=(int)sqlValue('SELECT COUNT(*) '.$base);
    $page=max(1,min((int)($_GET['page']??1),max(1,(int)ceil($total/12)))); $offset=($page-1)*12;
    $listings=habita_rows('SELECT * '.$base." ORDER BY id DESC LIMIT 12 OFFSET $offset");
?>
<form method="get" action="habita-properties.php" class="h-card h-catalog-filters"><div class="form-group"><label for="q">Buscar imóvel ou cidade</label><input class="form-control" id="q" name="q" maxlength="100" value="<?= habita_e($search) ?>" placeholder="Apartamento, endereço, cidade..."></div><div class="form-group"><label for="availability">Disponibilidade</label><select class="form-control" id="availability" name="availability"><option value="">Todos os imóveis</option><?php foreach (['Listed'=>'Disponíveis','Occupied'=>'Ocupados','Unlisted'=>'Indisponíveis'] as $value=>$label): ?><option value="<?= $value ?>" <?= $status===$value?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></div><button class="h-button" type="submit">Buscar</button><a class="h-text-link" href="habita-properties.php">Limpar</a></form><p class="h-muted h-catalog-count"><?= $total ?> <?= $total===1?'imóvel encontrado':'imóveis encontrados' ?></p>
<?php if (!$listings): ?><section class="h-card h-empty"><?= habita_icon('building') ?><h2>Nenhum imóvel por aqui ainda</h2><p><?= $search||$status?'Experimente outros termos ou limpe os filtros.':($isTenant?'Os imóveis aparecerão aqui assim que forem cadastrados pelos proprietários.':'Cadastre seu primeiro imóvel para começar.') ?></p></section><?php else: ?><section class="h-property-grid h-catalog-grid" aria-label="Catálogo de imóveis"><?php foreach ($listings as $item): ?><a class="h-property-card" href="habita-properties.php?id=<?= (int)$item['id'] ?>"><div class="h-property-cover"><?php if ($item['cover_photo']): ?><img loading="lazy" src="thumbnail.php?t=units&amp;f=photo&amp;v=tv&amp;i=<?= rawurlencode($item['cover_photo']) ?>" alt="<?= habita_e($item['property_name']) ?>"><?php else: ?><?= habita_icon('building') ?><?php endif; ?><span><?= habita_e(habita_label($item['availability'])) ?></span></div><div class="h-property-copy"><h2><?= habita_e($item['property_name']) ?></h2><p><?= habita_e($item['City'].' / '.$item['State']) ?></p><p class="h-listing-specs"><?= habita_e($item['rooms']??0) ?> <?= (int)$item['rooms']===1?'quarto':'quartos' ?> · <?= habita_e($item['bathroom']??0) ?> <?= (int)$item['bathroom']===1?'banheiro':'banheiros' ?><?= $item['size']?' · '.habita_e($item['size']).' m²':'' ?></p><strong class="h-listing-price"><?= (float)$item['rental_amount']>0?habita_money($item['rental_amount']):'Consulte o valor' ?><small>/ mês</small></strong><div><span><?= habita_e($item['owner_name']) ?></span><?= habita_icon('arrow') ?></div></div></a><?php endforeach; ?></section><?php endif; ?>
<?php if ($total>12): ?><nav class="h-catalog-pages" aria-label="Páginas do catálogo"><?php if ($page>1): ?><a class="h-button" href="?<?= habita_e(http_build_query(['q'=>$search,'availability'=>$status,'page'=>$page-1])) ?>">Anterior</a><?php endif; ?><span>Página <?= $page ?> de <?= (int)ceil($total/12) ?></span><?php if ($page*12<$total): ?><a class="h-button" href="?<?= habita_e(http_build_query(['q'=>$search,'availability'=>$status,'page'=>$page+1])) ?>">Próxima</a><?php endif; ?></nav><?php endif; ?>
<?php endif; ?>
<?php include __DIR__.'/footer.php'; ?>
