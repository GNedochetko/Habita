<?php
function habita_retire_demo(): void {
    if (sqlValue("SELECT COUNT(*) FROM habita_schema_versions WHERE version='retired-demo-v1'")) return;
    $eo=[]; $admin=makeSafe(config('adminConfig')['adminUsername']);
    $adminGroup=(int)sqlValue("SELECT groupID FROM membership_users WHERE memberID='$admin'");
    sql("UPDATE membership_userrecords SET memberID='$admin',groupID=$adminGroup WHERE memberID='demo'",$eo);
    sql("DELETE FROM membership_userpermissions WHERE memberID='demo'",$eo);
    sql("DELETE FROM habita_profiles WHERE member_id='demo'",$eo);
    sql("DELETE FROM membership_users WHERE memberID='demo'",$eo);
    $group=(int)sqlValue("SELECT groupID FROM membership_groups WHERE name='Demonstracao'");
    if ($group && !(int)sqlValue("SELECT COUNT(*) FROM membership_users WHERE groupID=$group")) {
        sql("DELETE FROM membership_grouppermissions WHERE groupID=$group",$eo);
        sql("DELETE FROM membership_groups WHERE groupID=$group",$eo);
    } elseif ($group) sql("UPDATE membership_groups SET name='Gestao',description='Contas de gestão',allowSignup=0 WHERE groupID=$group",$eo);
    sql("INSERT INTO habita_schema_versions(version) VALUES('retired-demo-v1')",$eo);
    $state=habita_is_azure()?habita_storage_dir():dirname(__DIR__).'/.local';
    foreach (['demo-credentials.json','demo-seeded.json'] as $file) if (is_file($state.'/'.$file)) unlink($state.'/'.$file);
}
