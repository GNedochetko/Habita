<?php
require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/listings.php';
require_once __DIR__ . '/countries.php';

function habita_e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function habita_money($value): string { return 'R$ ' . number_format((float)$value, 2, ',', '.'); }
function habita_date($value): string { return $value ? date('d/m/Y', strtotime($value)) : '—'; }
function habita_label($value): string {
    $value=(string)$value;
    return habita_country_labels()[$value] ?? [
        'Applicant' => 'Interessado', 'Tenant' => 'Inquilino', 'Previous tenant' => 'Ex-inquilino',
        'Application' => 'Proposta', 'Lease' => 'Contrato', 'Historical lease' => 'Encerrado',
        'Occupied' => 'Ocupado', 'Listed' => 'Disponível', 'Unlisted' => 'Indisponível',
        'Residential' => 'Residencial', 'Condo/Townhome' => 'Condomínio', 'Multi-Family' => 'Multifamiliar', 'Single-Family' => 'Casa', 'stores' => 'Lojas', 'office' => 'Escritório', 'shops' => 'Comércio',
        'Operating bank account' => 'Conta de operação', 'Security deposit bank account' => 'Conta de caução',
        'Fixed' => 'Prazo determinado', 'Fixed with rollover' => 'Prazo com renovação', 'At-will' => 'Prazo indeterminado',
        'Monthly' => 'Mensal', 'Daily' => 'Diária', 'Weekly' => 'Semanal', 'Every two weeks' => 'Quinzenal',
        'Every two months' => 'Bimestral', 'Quarterly' => 'Trimestral', 'Every six months' => 'Semestral',
        'Yearly' => 'Anual', 'One time' => 'Parcela única', 'Single family' => 'Casa',
        'Multi family' => 'Residencial', 'Commercial' => 'Comercial', 'Brazil' => 'Brasil', 'Other' => 'Outro',
    ][$value] ?? (string)$value;
}
function habita_rows(string $query): array {
    $eo = ['silentErrors' => true, 'noErrorQueryLog' => true];
    $result = sql($query, $eo);
    if (!$result) return [];
    $rows = [];
    while ($row = db_fetch_assoc($result)) $rows[] = $row;
    return $rows;
}
function habita_active_sql(string $alias = 'applications_leases'): string {
    return "`$alias`.`status`='Lease' AND `$alias`.`start_date` <= CURDATE() AND (`$alias`.`end_date` IS NULL OR `$alias`.`end_date` >= CURDATE())";
}

/** All entry points (forms, imports, mass actions) share the same server rules. */
function habita_validate(string $table, array &$data, array &$args): bool {
    if (in_array($table, ['properties', 'rental_owners'], true) && empty($data['country'])) $data['country'] = 'Brazil';
    $profile = habita_profile();
    if ($table==='properties' && $profile && $profile['role']==='owner' && empty($data['owner'])) $data['owner']=(int)$profile['record_id'];
    if ($table === 'applications_leases' && empty($data['unit']) && !empty($data['property'])) {
        $propertyId = (int)$data['property'];
        $data['unit'] = sqlValue("SELECT MIN(id) FROM units WHERE property=$propertyId") ?: '';
    }
    $errors = \Habita\Rules::errors($table, $data);
    $parents = [
        'properties' => ['owner' => 'rental_owners'], 'units' => ['property' => 'properties'],
        'applications_leases' => ['tenants' => 'applicants_and_tenants', 'property' => 'properties', 'unit' => 'units'],
        'references' => ['tenant' => 'applicants_and_tenants'],
        'residence_and_rental_history' => ['tenant' => 'applicants_and_tenants'],
        'employment_and_income_history' => ['tenant' => 'applicants_and_tenants'],
        'property_photos' => ['property' => 'properties'], 'unit_photos' => ['unit' => 'units'],
    ];
    foreach ($parents[$table] ?? [] as $field => $parent) {
        if (empty($data[$field])) continue;
        if (!ctype_digit((string)$data[$field]) || !check_record_permission($parent, $data[$field]))
            $errors[] = 'O registro vinculado não existe ou você não tem acesso a ele.';
    }
    $id = (int)($data['selectedID'] ?? 0);
    if ($table === 'properties') {
        $data['number_of_units'] = $id ? (int)sqlValue("SELECT COUNT(*) FROM units WHERE property=$id") : 0;
    }
    if ($table === 'units' && !empty($data['property'])) {
        $unit = makeSafe(trim((string)($data['unit_number'] ?? '')));
        $property = (int)$data['property'];
        if (sqlValue("SELECT COUNT(*) FROM units WHERE property=$property AND unit_number='$unit' AND id<>$id"))
            $errors[] = 'Já existe uma unidade com essa identificação neste imóvel.';
        if ($id && (int)sqlValue("SELECT property FROM units WHERE id=$id") !== $property &&
            sqlValue("SELECT COUNT(*) FROM applications_leases WHERE unit=$id"))
            $errors[] = 'Uma unidade com contratos vinculados não pode ser transferida para outro imóvel.';
    }
    if ($table === 'applications_leases' && !empty($data['unit'])) {
        $unit = (int)$data['unit'];
        $property = (int)($data['property'] ?? 0);
        if ((int)sqlValue("SELECT property FROM units WHERE id=$unit") !== $property)
            $errors[] = 'A unidade selecionada não pertence ao imóvel informado.';
        if (($data['status'] ?? '') === 'Lease' && !$errors) {
            // Serialize lease checks until this request commits its write.
            $lock = 'habita-lease-' . $unit;
            if (!sqlValue("SELECT GET_LOCK('$lock', 5)")) $errors[] = 'A unidade está sendo atualizada. Tente novamente.';
            else {
                register_shutdown_function(function() use ($lock) { sqlValue("SELECT RELEASE_LOCK('$lock')"); });
                $start = makeSafe($data['start_date']);
                $end = makeSafe($data['end_date'] ?: '9999-12-31');
                if (sqlValue("SELECT COUNT(*) FROM applications_leases WHERE unit=$unit AND id<>$id AND status='Lease' AND start_date<='$end' AND (end_date IS NULL OR end_date>='$start')"))
                    $errors[] = 'Esta unidade já possui um contrato no período informado.';
            }
        }
    }
    if ($errors) { $args['error_message'] = implode(' ', array_unique($errors)); return false; }
    return true;
}

function habita_activity(string $table, $id, string $action): void {
    $eo = ['silentErrors' => true, 'noErrorQueryLog' => true];
    $user = makeSafe(getLoggedMemberID());
    $table = makeSafe($table); $id = (int)$id;
    sql("INSERT INTO habita_activity (table_name, record_id, action, member_id) VALUES ('$table', $id, '$action', '$user')", $eo);
}

function habita_changed(string $table, array $data, string $action, array $args = []): void {
    $id = (int)($data['selectedID'] ?? $data['id'] ?? 0);
    habita_activity($table, $id, $action);
    $old = $args['old_data'] ?? [];
    $eo = ['silentErrors'=>true, 'noErrorQueryLog'=>true];
    if ($table === 'units') {
        foreach (array_unique([(int)($data['property']??0), (int)($old['property']??0)]) as $property) {
            if ($property) sql("UPDATE properties SET number_of_units=(SELECT COUNT(*) FROM units WHERE property=$property) WHERE id=$property",$eo);
        }
    }
    if ($table === 'applications_leases') {
        foreach (array_unique([(int)($data['unit']??0), (int)($old['unit']??0)]) as $unit) {
            if (!$unit) continue;
            $occupied = (int)sqlValue("SELECT COUNT(*) FROM applications_leases WHERE unit=$unit AND " . habita_active_sql());
            sql("UPDATE units SET status=" . ($occupied ? "'Occupied'" : "IF(status='Occupied','Listed',status)") . " WHERE id=$unit",$eo);
        }
        foreach (array_unique([(int)($data['tenants']??0), (int)($old['tenants']??0)]) as $tenant) {
            if (!$tenant) continue;
            $occupied = (int)sqlValue("SELECT COUNT(*) FROM applications_leases WHERE tenants=$tenant AND " . habita_active_sql());
            $hasPast = (int)sqlValue("SELECT COUNT(*) FROM applications_leases WHERE tenants=$tenant AND (status='Historical lease' OR (status='Lease' AND end_date<CURDATE()))");
            $status = $occupied ? 'Tenant' : ($hasPast ? 'Previous tenant' : 'Applicant');
            sql("UPDATE applicants_and_tenants SET status='$status' WHERE id=$tenant",$eo);
        }
    }
}

function habita_icon(string $name): string {
    $paths = [
        'home' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'building' => '<path d="M4 21V5l10-2v18M14 9h6v12M2 21h20M8 7h2M8 11h2M8 15h2M17 13h1M17 17h1"/>',
        'users' => '<circle cx="9" cy="8" r="3"/><path d="M2 21v-3a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v3M17 5a3 3 0 0 1 0 6M22 21v-3a5 5 0 0 0-4-5"/>',
        'file' => '<path d="M14 2H5v20h14V7zM14 2v6h5M8 12h8M8 16h6"/>',
        'chart' => '<path d="M3 3v18h18M7 16v-5M12 16V7M17 16v-8"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18M8 15h2M14 15h2"/>',
        'arrow' => '<path d="M4 12h16m-6-6 6 6-6 6"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'leaf' => '<path d="M20 3C8 1 2 7 5 14s16 6 15-11ZM4 21 16 9"/>',
        'key' => '<circle cx="8" cy="8" r="5"/><path d="m12 12 9 9m-5-5 3-3m-6 0 3-3"/>',
        'logout' => '<path d="M9 4H4v16h5M9 12h12m-4-4 4 4-4 4"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
    ];
    return '<svg class="h-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['home']) . '</svg>';
}

function habita_shell(): void {
    if (defined('APPGINI_SETUP') || Request::val('Embedded') || Authentication::isGuest()) return;
    $p = defined('PREPEND_PATH') ? PREPEND_PATH : '';
    $current = basename($_SERVER['SCRIPT_NAME']);
    $user = getMemberInfo();
    $profile = habita_profile();
    $links = [
        ['index.php', $profile && $profile['role']==='tenant' ? 'Minha locação' : 'Visão geral', 'grid', null],
        ['habita-properties.php', $profile && $profile['role']==='tenant' ? 'Explorar imóveis' : 'Meus imóveis', 'building', null],
    ];
    if ($profile) $links[] = ['habita-profile.php','Meus dados','users',null];
    if (!$profile) $links[] = ['rental_owners_view.php','Proprietários','users','rental_owners'];
    if (!$profile || $profile['role']==='owner') $links[] = [$profile ? 'habita-tenants.php' : 'applicants_and_tenants_view.php','Inquilinos','users','applicants_and_tenants'];
    $links[] = ['applications_leases_view.php', $profile && $profile['role']==='tenant' ? 'Meus contratos' : 'Contratos','file','applications_leases'];
    echo '<div class="h-scrim" data-close-menu></div><aside class="h-sidebar" id="habita-navigation"><a class="h-brand" href="'.$p.'index.php"><span class="h-brand-mark">'.habita_icon('home').'</span>habita<span class="h-brand-dot">.</span></a><div class="h-nav-label">PRINCIPAL</div><nav aria-label="Navegação principal">';
    foreach ($links as [$url, $label, $icon, $table]) {
        if ($table && !getTablePermissions($table)['access']) continue;
        $active = $current === basename($url) || ($url==='habita-properties.php' && $current==='properties_view.php');
        echo '<a '.($active ? 'aria-current="page" ' : '').'class="h-nav-link '.($active ? 'is-active' : '').'" href="'.habita_e($p.$url).'">'.habita_icon($icon).'<span>'.$label.'</span></a>';
    }
    if (getLoggedAdmin()) echo '<a class="h-nav-link" href="'.$p.'habita-mail.php">'.habita_icon('file').'<span>Caixa de e-mails</span></a><div class="h-nav-label">ADMINISTRAÇÃO</div><a class="h-nav-link" href="'.$p.'admin/pageHome.php">'.habita_icon('grid').'<span>Usuários e permissões</span></a>';
    echo '</nav><div class="h-sidebar-bottom"><a class="h-nav-link" href="'.$p.'index.php?signOut=1">'.habita_icon('logout').'<span>Sair da conta</span></a></div></aside>';
    echo '<header class="h-topbar"><div><button type="button" class="h-menu-toggle" aria-label="Abrir navegação" aria-controls="habita-navigation" aria-expanded="false">☰</button><span class="h-breadcrumb">Habita</span></div><div class="h-topbar-right"><a class="h-user" href="'.$p.($profile ? 'habita-account.php' : 'membership_profile.php').'"><span class="h-avatar">'.habita_e(mb_strtoupper(mb_substr($user['username'], 0, 1))).'</span><span>'.habita_e($user['username']).'<small>'.(getLoggedAdmin() ? 'Administrador' : ($profile ? ($profile['role']==='owner'?'Proprietário':'Inquilino') : 'Gestão')).'</small></span></a></div></header>';
}
