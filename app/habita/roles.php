<?php
/** Account roles are stored server-side, independently of request/group parameters. */
function habita_profile(?string $username = null): ?array {
    $username = $username ?? getLoggedMemberID();
    if (!$username || $username === config('adminConfig')['anonymousMember']) return null;
    static $cache = [];
    if (array_key_exists($username, $cache)) return $cache[$username];
    $safe = makeSafe($username);
    $eo = ['silentErrors'=>true, 'noErrorQueryLog'=>true];
    $result = sql("SELECT * FROM habita_profiles WHERE member_id='$safe'", $eo);
    $profile = $result ? db_fetch_assoc($result) : null;
    if (!$profile) {
        // A role group with a damaged/missing binding must fail closed.
        $group = sqlValue("SELECT g.name FROM membership_users u JOIN membership_groups g ON g.groupID=u.groupID WHERE u.memberID='$safe'");
        if (in_array($group, ['Proprietarios','Inquilinos'], true))
            $profile = ['member_id'=>$username,'role'=>$group==='Proprietarios'?'owner':'tenant','record_id'=>0,'link_code'=>null];
    }
    return $cache[$username] = ($profile ?: null);
}

function habita_role_permissions(string $table): ?array {
    $profile = habita_profile();
    if (!$profile || getLoggedAdmin()) return null;
    $p = [0,0,0,0]; // insert, view, edit, delete; row predicates further restrict every operation.
    if ($profile['role'] === 'owner') {
        if ($table === 'rental_owners') $p = [0,3,3,0];
        if (in_array($table, ['properties','units','applicants_and_tenants','applications_leases','property_photos','unit_photos','references','residence_and_rental_history','employment_and_income_history'], true)) $p = [1,3,3,3];
    } elseif (in_array($table, ['applications_leases','applicants_and_tenants'], true)) {
        $p = [0,3,0,0];
    }
    if (!(int)$profile['record_id']) $p = [0,0,0,0];
    return ['insert'=>$p[0], 'view'=>$p[1], 'edit'=>$p[2], 'delete'=>$p[3], 'access'=>(bool)array_sum($p), 0=>(bool)array_sum($p), 1=>$p[0], 2=>$p[1], 3=>$p[2], 4=>$p[3]];
}

function habita_role_scope(string $table, string $operation = 'view'): ?string {
    $profile = habita_profile();
    if (!$profile || getLoggedAdmin()) return null;
    $id = (int)$profile['record_id'];
    if (!$id) return '1=0';
    $user = makeSafe($profile['member_id']);
    if ($profile['role'] === 'owner') {
        $ownTenant = "EXISTS (SELECT 1 FROM membership_userrecords hmr WHERE hmr.tableName='applicants_and_tenants' AND hmr.pkValue=applicants_and_tenants.id AND hmr.memberID='$user')";
        $linkedTenant = "EXISTS (SELECT 1 FROM habita_owner_tenants hot WHERE hot.owner_id=$id AND hot.tenant_id=applicants_and_tenants.id)";
        $leasedTenant = "EXISTS (SELECT 1 FROM applications_leases hal JOIN properties hp ON hp.id=hal.property WHERE hal.tenants=applicants_and_tenants.id AND hp.owner=$id)";
        $tenantAccess = "($ownTenant OR $linkedTenant OR $leasedTenant)";
        $map = [
            'rental_owners' => "rental_owners.id=$id",
            'properties' => "properties.owner=$id",
            'units' => "EXISTS (SELECT 1 FROM properties hp WHERE hp.id=units.property AND hp.owner=$id)",
            'applications_leases' => "EXISTS (SELECT 1 FROM properties hp WHERE hp.id=applications_leases.property AND hp.owner=$id)",
            'applicants_and_tenants' => $operation==='view' ? $tenantAccess : "($ownTenant AND NOT EXISTS (SELECT 1 FROM habita_profiles hpr WHERE hpr.role='tenant' AND hpr.record_id=applicants_and_tenants.id))",
            'property_photos' => "EXISTS (SELECT 1 FROM properties hp WHERE hp.id=property_photos.property AND hp.owner=$id)",
            'unit_photos' => "EXISTS (SELECT 1 FROM units hu JOIN properties hp ON hp.id=hu.property WHERE hu.id=unit_photos.unit AND hp.owner=$id)",
        ];
        foreach (['references','residence_and_rental_history','employment_and_income_history'] as $child) {
            $scope = "EXISTS (SELECT 1 FROM applicants_and_tenants WHERE applicants_and_tenants.id=`$child`.tenant AND $tenantAccess)";
            $scope .= " AND EXISTS (SELECT 1 FROM membership_userrecords hmr WHERE hmr.tableName='$child' AND hmr.pkValue=`$child`.id AND hmr.memberID='$user')";
            $map[$child] = $scope;
        }
        return $map[$table] ?? '1=0';
    }
    if ($operation !== 'view') return '1=0';
    return [
        'applicants_and_tenants'=>"applicants_and_tenants.id=$id",
        'applications_leases'=>"applications_leases.tenants=$id",
        'properties'=>"EXISTS (SELECT 1 FROM applications_leases hal WHERE hal.property=properties.id AND hal.tenants=$id)",
        'units'=>"EXISTS (SELECT 1 FROM applications_leases hal WHERE hal.unit=units.id AND hal.tenants=$id)",
        'property_photos'=>"EXISTS (SELECT 1 FROM applications_leases hal WHERE hal.property=property_photos.property AND hal.tenants=$id)",
        'unit_photos'=>"EXISTS (SELECT 1 FROM applications_leases hal WHERE hal.unit=unit_photos.unit AND hal.tenants=$id)",
    ][$table] ?? '1=0';
}

function habita_role_record_allowed(string $table, $id, string $operation = 'view'): bool {
    if (!ctype_digit((string)$id) || !($permissions = habita_role_permissions($table)) || empty($permissions[$operation])) return false;
    $scope = habita_role_scope($table, $operation) ?? '1=0';
    return (bool)sqlValue("SELECT COUNT(*) FROM `$table` WHERE `$table`.id=".(int)$id." AND ($scope)");
}

function habita_profile_delete_allowed(string $table, $id, array &$args): bool {
    if (!in_array($table,['rental_owners','applicants_and_tenants'],true)) return true;
    $role = $table==='rental_owners' ? 'owner' : 'tenant';
    if (sqlValue("SELECT COUNT(*) FROM habita_profiles WHERE role='$role' AND record_id=".(int)$id)) {
        $args['error_message']='Este cadastro possui uma conta vinculada e não pode ser excluído por esta tela.';
        return false;
    }
    return true;
}

/** Create login, person record and binding in one transaction. No client group is trusted. */
function habita_register_account(array $input): string {
    $role = (string)($input['role'] ?? '');
    if (!in_array($role,['owner','tenant'],true)) throw new InvalidArgumentException('Escolha Proprietário ou Inquilino.');
    $username = strtolower(trim((string)($input['newUsername']??'')));
    if (!preg_match('/^[a-z0-9_][a-z0-9_.-]{3,39}$/',$username)) throw new InvalidArgumentException('Use um usuário de 4 a 40 letras sem acentos, números, ponto, hífen ou sublinhado.');
    $first = trim((string)($input['first_name']??'')); $last = trim((string)($input['last_name']??''));
    if (!$first || !$last || mb_strlen($first)>40 || mb_strlen($last)>40) throw new InvalidArgumentException('Informe nome e sobrenome com até 40 caracteres cada.');
    $email = strtolower(trim((string)($input['email']??'')));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>40) throw new InvalidArgumentException('Informe um e-mail válido com até 40 caracteres.');
    $phone = trim((string)($input['phone']??''));
    if (strlen($phone)>15) throw new InvalidArgumentException('Informe um telefone com até 15 caracteres.');
    $password = (string)($input['password']??'');
    if ($error=\Habita\Rules::passwordError($password)) throw new InvalidArgumentException($error);
    if ($password !== ($input['confirmPassword']??'')) throw new InvalidArgumentException('As senhas não conferem.');
    $user = makeSafe($username); $safeEmail = makeSafe($email);
    $eo = ['silentErrors'=>true,'noErrorQueryLog'=>true];
    $lock = 'habita-signup-'.substr(hash('sha256',$email),0,32);
    if (!sqlValue("SELECT GET_LOCK('$lock',5)")) throw new RuntimeException('Tente novamente em alguns instantes.');
    sql('START TRANSACTION',$eo);
    try {
        if (sqlValue("SELECT COUNT(*) FROM membership_users WHERE memberID='$user' OR LOWER(email)='$safeEmail'")) throw new InvalidArgumentException('Usuário ou e-mail já cadastrado. Entre na sua conta ou recupere a senha.');
        $groupName = $role==='owner' ? 'Proprietarios' : 'Inquilinos';
        $group = (int)sqlValue("SELECT groupID FROM membership_groups WHERE name='$groupName'");
        if (!$group) throw new RuntimeException('O cadastro está em preparação. Tente novamente em instantes.');
        $error='';
        $account = ['memberID'=>$username,'passMD5'=>password_hash($password,PASSWORD_DEFAULT),'email'=>$email,'signupDate'=>date('Y-m-d'),'groupID'=>$group,'isApproved'=>1,'isBanned'=>0,'custom1'=>"$first $last",'comments'=>'Cadastro com perfil Habita'];
        if (!insert('membership_users',backtick_keys_once($account),$error)) throw new RuntimeException('Não foi possível criar a conta. Confira o usuário e tente novamente.');
        $table = $role==='owner' ? 'rental_owners' : 'applicants_and_tenants';
        $person = ['first_name'=>$first,'last_name'=>$last,'phone'=>$phone, $role==='owner'?'primary_email':'email'=>$email];
        $person[$role==='owner'?'country':'status'] = $role==='owner'?'Brazil':'Applicant';
        if (!insert($table,backtick_keys_once($person),$error)) throw new RuntimeException('Não foi possível criar seu cadastro pessoal.');
        $personId = (int)db_insert_id();
        if (!set_record_owner($table,$personId,$username)) throw new RuntimeException('Não foi possível vincular o cadastro.');
        $binding = ['member_id'=>$username,'role'=>$role,'record_id'=>$personId,'link_code'=>$role==='tenant'?bin2hex(random_bytes(12)):null];
        if (!insert('habita_profiles',backtick_keys_once($binding),$error)) throw new RuntimeException('Não foi possível vincular o perfil.');
        sql('COMMIT',$eo);
        return $username;
    } catch (Throwable $error) {
        sql('ROLLBACK',$eo);
        throw $error;
    } finally { sqlValue("SELECT RELEASE_LOCK('$lock')"); }
}

function habita_link_tenant(string $code): void {
    $profile = habita_profile();
    if (!$profile || $profile['role']!=='owner') throw new RuntimeException('Acesso exclusivo do proprietário.');
    $code = strtolower(trim($code));
    if (!preg_match('/^[a-f0-9]{24}$/',$code)) throw new InvalidArgumentException('Código de vínculo inválido. Confira com o inquilino.');
    $tenant = (int)sqlValue("SELECT record_id FROM habita_profiles WHERE role='tenant' AND link_code='$code'");
    if (!$tenant) throw new InvalidArgumentException('Código de vínculo inválido. Confira com o inquilino.');
    $owner = (int)$profile['record_id']; $eo=['silentErrors'=>true];
    if (!sql("INSERT IGNORE INTO habita_owner_tenants (owner_id,tenant_id) VALUES ($owner,$tenant)",$eo)) throw new RuntimeException('Não foi possível vincular o inquilino.');
}

function habita_save_account_profile(array $input): void {
    $profile=habita_profile();
    if (!$profile || !(int)$profile['record_id']) throw new RuntimeException('Seu cadastro pessoal não está disponível.');
    $email=strtolower(trim((string)($input['email']??'')));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>40) throw new InvalidArgumentException('Informe um e-mail válido com até 40 caracteres.');
    $safeEmail=makeSafe($email); $user=makeSafe($profile['member_id']);
    $account=['email'=>$email];
    foreach(['custom1','custom2','custom3','custom4'] as $field) {
        if (!array_key_exists($field,$input)) continue;
        $account[$field]=trim((string)$input[$field]);
        if(mb_strlen($account[$field])>100) throw new InvalidArgumentException('Os dados da conta devem ter até 100 caracteres por campo.');
    }
    $table=$profile['role']==='owner'?'rental_owners':'applicants_and_tenants';
    $field=$profile['role']==='owner'?'primary_email':'email';
    // Share the registration lock so simultaneous sign-up/email changes cannot claim the same email.
    $lock='habita-signup-'.substr(hash('sha256',$email),0,32);
    if (!sqlValue("SELECT GET_LOCK('$lock',5)")) throw new RuntimeException('Tente novamente em alguns instantes.');
    $error=''; $eo=['silentErrors'=>true]; sql('START TRANSACTION',$eo);
    try {
        if (sqlValue("SELECT COUNT(*) FROM membership_users WHERE LOWER(email)='$safeEmail' AND memberID<>'$user'")) throw new InvalidArgumentException('Este e-mail já está cadastrado em outra conta.');
        if(!update('membership_users',backtick_keys_once($account),['memberID'=>$profile['member_id']],$error) || !update($table,backtick_keys_once([$field=>$email]),['id'=>(int)$profile['record_id']],$error)) throw new RuntimeException('Não foi possível salvar seus dados.');
        habita_activity($table,(int)$profile['record_id'],'update');
        sql('COMMIT',$eo);
    } catch(Throwable $e) { sql('ROLLBACK',$eo); throw $e; }
    finally { sqlValue("SELECT RELEASE_LOCK('$lock')"); }
}

function habita_change_password(array $input): void {
    $profile=habita_profile();
    if (!$profile || !(int)$profile['record_id']) throw new RuntimeException('Seu cadastro pessoal não está disponível.');
    $password=(string)($input['newPassword']??'');
    if ($error=\Habita\Rules::passwordError($password)) throw new InvalidArgumentException($error);
    if ($password!==($input['confirmPassword']??'')) throw new InvalidArgumentException('As senhas não conferem.');
    $user=makeSafe($profile['member_id']); $eo=[]; sql('START TRANSACTION',$eo);
    try {
        $rows=habita_rows("SELECT passMD5 FROM membership_users WHERE memberID='$user' FOR UPDATE");
        if (!$rows || !password_match((string)($input['oldPassword']??''),$rows[0]['passMD5'])) throw new InvalidArgumentException('A senha atual está incorreta.');
        $error='';
        if (!update('membership_users',backtick_keys_once(['passMD5'=>password_hash($password,PASSWORD_DEFAULT),'pass_reset_key'=>null,'pass_reset_expiry'=>null]),['memberID'=>$profile['member_id']],$error)) throw new RuntimeException('Não foi possível alterar a senha.');
        sql('COMMIT',$eo);
    } catch (Throwable $e) { sql('ROLLBACK',$eo); throw $e; }
    session_regenerate_id(true);
}

function habita_guard_request(): void {
    if (PHP_SAPI==='cli') return;
    $path=trim((string)parse_url($_SERVER['SCRIPT_NAME'],PHP_URL_PATH),'/');
    $uri=trim((string)config('appURI'),'/');
    if($uri && str_starts_with($path,$uri.'/')) $path=substr($path,strlen($uri)+1);
    if (preg_match('~(?:^|/)(?:habita-reports\.php|calendar[^/]*\.php|summary-reports[^/]*\.php|units_view\.php)$~',$path)) { http_response_code(404); exit('Página não encontrada.'); }
    if (!habita_profile()) return;
    if (str_starts_with($path,'images/')) return; // The local router checks each requested file.
    if (preg_match('/^([a-z_]+)_view\.php$/',$path,$m) && !empty(getTablePermissions($m[1])['access'])) return;
    $allowed=['habita-photo.php','index.php','habita-profile.php','habita-account.php','habita-tenants.php','habita-properties.php','properties_view.php','membership_signup.php','membership_thankyou.php','membership_profile.php','membership_passwordReset.php','manifest.json.php','lang.js.php','ajax_combo.php','ajax_check_unique.php','ajax_check_login.php','ajax-saved-filters.php','parent-children.php','thumbnail.php','pwa-offline.php','2fa.php'];
    if (habita_profile()['role']==='owner') $allowed=array_merge($allowed,['ajax-update-calculated-fields.php','hooks/ajax-mass-update-applications_leases-status-ghqe4agakj7de10gc0ba.php','hooks/ajax-mass-update-applicants_and_tenants-status-m8xfpspfv9y3762768or.php','hooks/ajax-mass-update-applicants_and_tenants-notes-li3ml58uplm5oyp54b8x.php']);
    if (!in_array($path,$allowed,true)) { http_response_code(403); exit('Seu perfil não tem acesso a esta área.'); }
}

function habita_media_allowed(string $filename): bool {
    $filename=preg_replace('/_(tv|dv)(\.[a-z]+)$/i','$2',$filename);
    if (!preg_match('/^[a-z0-9_-]+\.(jpg|jpeg|gif|png|webp)$/i',$filename)) return false;
    if (Authentication::isGuest()) return false;
    $profile=habita_profile();
    if ($profile && $profile['role']==='tenant' && (int)$profile['record_id']) {
        $photo=makeSafe($filename);
        foreach ([
            "SELECT COUNT(*) FROM properties p JOIN rental_owners o ON o.id=p.owner WHERE p.photo='$photo'",
            "SELECT COUNT(*) FROM units u JOIN properties p ON p.id=u.property JOIN rental_owners o ON o.id=p.owner WHERE u.photo='$photo'",
            "SELECT COUNT(*) FROM property_photos f JOIN properties p ON p.id=f.property JOIN rental_owners o ON o.id=p.owner WHERE f.photo='$photo'",
            "SELECT COUNT(*) FROM unit_photos f JOIN units u ON u.id=f.unit JOIN properties p ON p.id=u.property JOIN rental_owners o ON o.id=p.owner WHERE f.photo='$photo'",
        ] as $query) if (sqlValue($query)) return true;
    }
    foreach(['properties','units','property_photos','unit_photos'] as $table) {
        $scope=habita_role_scope($table);
        $from=$scope!==null ? "`$table` WHERE ($scope)" : get_sql_from($table,false,true);
        if ($from && sqlValue("SELECT COUNT(*) FROM $from AND `$table`.photo='".makeSafe($filename)."'")) return true;
    }
    return false;
}
