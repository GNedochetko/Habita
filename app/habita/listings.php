<?php
/** Each property is one rentable home. The legacy unit is an internal compatibility record. */
function habita_listing_scope(): string {
    $profile = habita_profile();
    if ($profile && !(int)$profile['record_id']) return '1=0';
    if ($profile && $profile['role'] === 'tenant') return '1=1';
    if ($profile && $profile['role'] === 'owner') return 'p.owner=' . (int)$profile['record_id'];
    $from = get_sql_from('properties', false, true);
    return $from ? "p.id IN (SELECT properties.id FROM $from)" : '1=0';
}

function habita_listing_query(string $where = '1=1', bool $includeContact = false): string {
    // Only the authenticated detail page needs the owner's contact; other personal/banking data stay private.
    $active = habita_active_sql('hl');
    $contact = $includeContact ? ',o.phone AS owner_phone,o.primary_email AS owner_email' : '';
    return "SELECT p.id,p.property_name,p.type,p.street,p.City,p.State,LPAD(CAST(p.ZIP AS CHAR),8,'0') AS ZIP,p.photo,p.owner,
        u.id AS internal_unit_id,u.size,u.rooms,u.bathroom,u.rental_amount,u.deposit_amount,u.description,u.features,
        COALESCE(NULLIF(u.photo,''),p.photo) AS cover_photo,
        CASE WHEN EXISTS(SELECT 1 FROM applications_leases hl WHERE hl.unit=u.id AND $active)
            THEN 'Occupied' WHEN u.status='Unlisted' THEN 'Unlisted' ELSE 'Listed' END AS availability,
        CONCAT_WS(' ',o.first_name,o.last_name) AS owner_name$contact
        FROM properties p JOIN rental_owners o ON o.id=p.owner
        JOIN units u ON u.id=(SELECT MIN(hu.id) FROM units hu WHERE hu.property=p.id)
        WHERE (" . habita_listing_scope() . ") AND ($where)";
}

function habita_listing(int $id): ?array {
    $rows = habita_rows(habita_listing_query("p.id=$id", true));
    return $rows[0] ?? null;
}

function habita_listing_types(): array {
    return ['Condo/Townhome'=>'Apartamento','Single-Family'=>'Casa','Residential'=>'Residencial',
        'Multi-Family'=>'Residencial','office'=>'Escritório','stores'=>'Loja','shops'=>'Comercial','Other'=>'Outro'];
}

function habita_save_listing(array $input, array $upload = []): int {
    $profile = habita_profile();
    if ($profile && ($profile['role'] !== 'owner' || !(int)$profile['record_id'])) throw new RuntimeException('Você não pode cadastrar ou alterar imóveis.');
    $rawId = (string)($input['id'] ?? '0');
    if (!ctype_digit($rawId)) throw new InvalidArgumentException('Imóvel inválido.');
    $id = (int)$rawId;
    if ($id ? !check_record_permission('properties',$id,'edit') : !getTablePermissions('properties')['insert']) throw new RuntimeException('Você não tem permissão para alterar este imóvel.');
    $existing = $id ? habita_listing($id) : null;
    if ($id && !$existing) throw new RuntimeException('Imóvel indisponível.');
    $owner = $profile ? (int)$profile['record_id'] : (int)($input['owner'] ?? $existing['owner'] ?? 0);
    if ($profile && isset($input['owner']) && (int)$input['owner'] !== $owner) throw new InvalidArgumentException('O imóvel deve pertencer ao proprietário da conta.');
    $property = ['owner'=>$owner,'country'=>'Brazil','number_of_units'=>1];
    foreach (['property_name'=>100,'street'=>40,'City'=>40,'State'=>2] as $field=>$limit) {
        $value = trim((string)($input[$field] ?? ''));
        if ($value === '' || mb_strlen($value)>$limit) throw new InvalidArgumentException('Informe título, endereço, cidade e UF dentro dos limites do formulário.');
        $property[$field] = $field === 'State' ? strtoupper($value) : $value;
    }
    if (!in_array($property['State'],['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'],true)) throw new InvalidArgumentException('Informe uma UF brasileira válida.');
    $property['type'] = (string)($input['type'] ?? 'Condo/Townhome');
    if (!array_key_exists($property['type'],habita_listing_types())) throw new InvalidArgumentException('Selecione um tipo de imóvel válido.');
    $zip = trim((string)($input['ZIP'] ?? ''));
    if ($zip !== '' && !preg_match('/^\d{5}-?\d{3}$/',$zip)) throw new InvalidArgumentException('Informe o CEP com oito números.');
    $property['ZIP'] = $zip ? str_replace('-','',$zip) : null;
    $availability=(string)($input['availability']??'Listed');
    if (!in_array($availability,['Listed','Unlisted'],true)) throw new InvalidArgumentException('Selecione uma disponibilidade válida.');
    $rent = trim((string)($input['rental_amount'] ?? ''));
    $deposit = trim((string)($input['deposit_amount'] ?? '0'));
    foreach ([$rent,$deposit] as $amount) if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$amount)) throw new InvalidArgumentException('Informe valores válidos com até duas casas decimais.');
    if ((float)$rent <= 0) throw new InvalidArgumentException('O aluguel deve ser maior que zero.');
    $unit = ['unit_number'=>'Principal','status'=>$availability,'rental_amount'=>$rent,'deposit_amount'=>$deposit,'market_rent'=>$rent];
    foreach (['rooms','bathroom'] as $field) {
        $value = trim((string)($input[$field] ?? '0'));
        if (!ctype_digit($value) || (int)$value>100) throw new InvalidArgumentException('Informe quantidades válidas para quartos e banheiros.');
        $unit[$field] = $value;
    }
    $size = trim((string)($input['size'] ?? ''));
    if ($size !== '' && (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/',$size) || (float)$size<=0)) throw new InvalidArgumentException('Informe uma área válida em metros quadrados.');
    $unit['size'] = $size ?: null;
    foreach (['description'=>10000,'features'=>2000] as $field=>$limit) {
        $unit[$field] = trim((string)($input[$field] ?? ''));
        if (mb_strlen($unit[$field])>$limit) throw new InvalidArgumentException('A descrição ou as características excedem o tamanho permitido.');
    }
    $args=[];
    $validation=$property+['selectedID'=>$id];
    if (!habita_validate('properties',$validation,$args)) throw new InvalidArgumentException($args['error_message']);
    $newPhoto = null;
    if ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($upload['error'] !== UPLOAD_ERR_OK || ($upload['size'] ?? 0)>2*1024*1024 || !is_uploaded_file($upload['tmp_name'])) throw new InvalidArgumentException('Envie uma imagem de até 2 MB.');
        $image = @getimagesize($upload['tmp_name']);
        $extension = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'][$image['mime'] ?? ''] ?? null;
        if (!$extension) throw new InvalidArgumentException('Use uma imagem JPG, PNG, GIF ou WebP válida.');
        $newPhoto = bin2hex(random_bytes(16)).'.'.$extension;
        if (!move_uploaded_file($upload['tmp_name'],getUploadDir('').$newPhoto)) throw new RuntimeException('Não foi possível salvar a imagem.');
        chmod(getUploadDir('').$newPhoto,0600);
    }
    $eo=[]; $error=''; sql('START TRANSACTION',$eo);
    try {
        $property['photo'] = $newPhoto ?? ($existing['cover_photo'] ?? null);
        if ($id) {
            if (!update('properties',backtick_keys_once($property),['id'=>$id],$error)) throw new RuntimeException('Não foi possível salvar o imóvel.');
            $unitId = (int)$existing['internal_unit_id'];
            // Preserve manual availability and contract-derived occupancy when editing an advertisement.
            $unit['status'] = array_key_exists('availability',$input) ? $availability : (string)sqlValue("SELECT status FROM units WHERE id=$unitId");
            $unit['photo'] = $property['photo'];
            if (!update('units',backtick_keys_once($unit),['id'=>$unitId],$error)) throw new RuntimeException('Não foi possível salvar os dados do imóvel.');
            habita_changed('properties',$property+['selectedID'=>$id],'update');
        } else {
            $id = (int)tableInsert('properties',$property,getLoggedMemberID(),$error);
            if (!$id) throw new RuntimeException($error ?: 'Não foi possível cadastrar o imóvel.');
            $unit['property']=$id; $unit['photo']=$property['photo'];
            if (!tableInsert('units',$unit,getLoggedMemberID(),$error)) throw new RuntimeException($error ?: 'Não foi possível completar o cadastro do imóvel.');
        }
        sql('COMMIT',$eo);
        return $id;
    } catch (Throwable $e) {
        sql('ROLLBACK',$eo);
        if ($newPhoto) @unlink(getUploadDir('').$newPhoto);
        throw $e;
    }
}

function habita_delete_listing(int $id): void {
    if (!check_record_permission('properties',$id,'delete')) throw new RuntimeException('Você não pode excluir este imóvel.');
    $eo=[]; sql('START TRANSACTION',$eo);
    try {
        sql("SELECT id FROM properties WHERE id=$id FOR UPDATE",$eo);
        if (sqlValue("SELECT COUNT(*) FROM applications_leases WHERE property=$id")) throw new InvalidArgumentException('Este imóvel possui propostas ou contratos. Preserve o histórico e encerre a locação quando necessário.');
        foreach (['unit_photos'=>"unit IN (SELECT id FROM units WHERE property=$id)",'property_photos'=>"property=$id",'units'=>"property=$id",'properties'=>"id=$id"] as $table=>$where) {
            sql("DELETE FROM membership_userrecords WHERE tableName='$table' AND pkValue IN (SELECT id FROM `$table` WHERE $where)",$eo);
            if (!sql("DELETE FROM `$table` WHERE $where",$eo)) throw new RuntimeException('Não foi possível excluir o imóvel.');
        }
        habita_activity('properties',$id,'delete');
        sql('COMMIT',$eo);
    } catch (Throwable $e) { sql('ROLLBACK',$eo); throw $e; }
}
