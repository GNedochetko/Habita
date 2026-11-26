<?php
require __DIR__ . '/bootstrap.php';
$eo = [];
sql("CREATE TABLE IF NOT EXISTS habita_activity (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, table_name VARCHAR(80) NOT NULL, record_id INT UNSIGNED NOT NULL, action VARCHAR(15) NOT NULL, member_id VARCHAR(100) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(member_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", $eo);
sql("CREATE TABLE IF NOT EXISTS habita_profiles (member_id VARCHAR(100) PRIMARY KEY, role ENUM('owner','tenant') NOT NULL, record_id INT UNSIGNED NOT NULL, link_code CHAR(24) NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY person_role (role,record_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", $eo);
sql("CREATE TABLE IF NOT EXISTS habita_owner_tenants (owner_id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(owner_id,tenant_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", $eo);
foreach (['Proprietarios'=>'Proprietários','Inquilinos'=>'Inquilinos'] as $name=>$description) {
    sql("INSERT IGNORE INTO membership_groups (name,description,allowSignup,needsApproval) VALUES ('$name','$description',1,0)",$eo);
}
$cfg = [];
foreach (['dbServer','dbUsername','dbPassword','dbDatabase','dbPort','appURI','host','dbSSL','dbUseCompression','adminConfig'] as $key) $cfg[$key] = config($key);
$cfg['adminConfig'] = array_merge($cfg['adminConfig'], ['MySQLDateFormat'=>'%d/%m/%Y','PHPDateFormat'=>'d/m/Y','PHPDateTimeFormat'=>'d/m/Y H:i','senderName'=>'Habita','hide_twitter_feed'=>true,'custom1'=>'Nome completo','custom2'=>'Endereço','custom3'=>'Cidade','custom4'=>'UF']);
if (save_config($cfg) !== true) throw new RuntimeException('Não foi possível salvar a configuração do Habita.');
chmod(configFileName(), 0600);
require_once __DIR__.'/migrate-listings.php';
habita_migrate_listings();
require_once __DIR__.'/retire-demo.php';
habita_retire_demo();
sql("UPDATE properties SET type='Multi-Family' WHERE type='Multi family'", $eo);
sql('UPDATE properties p SET p.number_of_units=(SELECT COUNT(*) FROM units u WHERE u.property=p.id)', $eo);
$images = $app . '/images';
if (!is_dir($images)) mkdir($images, 0700, true);
echo "Habita preparado: idioma, datas, permissões e histórico de atividade.\n";
