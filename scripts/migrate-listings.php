<?php
/** Idempotent, non-destructive conversion of old buildings/units into individual homes. */
function habita_migrate_listings(): void {
    $eo=[];
    sql("CREATE TABLE IF NOT EXISTS habita_schema_versions (version VARCHAR(80) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",$eo);
    if (!sqlValue("SELECT GET_LOCK('habita-individual-properties',5)")) throw new RuntimeException('A migração de imóveis está em andamento.');
    try {
        if (sqlValue("SELECT COUNT(*) FROM habita_schema_versions WHERE version='individual-properties-v1'")) return;
        sql('START TRANSACTION',$eo);
        foreach (habita_rows('SELECT * FROM properties ORDER BY id') as $property) {
            $oldId=(int)$property['id'];
            $units=habita_rows("SELECT * FROM units WHERE property=$oldId ORDER BY id");
            $recordOwner=sqlValue("SELECT memberID FROM membership_userrecords WHERE tableName='properties' AND pkValue='$oldId'") ?: getLoggedMemberID();
            if (!$units) {
                $error='';
                if (!insert('units',backtick_keys_once(['property'=>$oldId,'unit_number'=>'Principal','status'=>'Listed','rental_amount'=>0]),$error)) throw new RuntimeException('Falha ao preparar imóvel existente.');
                set_record_owner('units',(int)db_insert_id(),$recordOwner);
                sql("UPDATE properties SET number_of_units=1 WHERE id=$oldId",$eo);
                continue;
            }
            foreach ($units as $index=>$unit) {
                $copy=$property; unset($copy['id']);
                $copy['number_of_units']=1;
                if (count($units)>1) $copy['property_name']=mb_substr($property['property_name'].' · '.$unit['unit_number'],0,100);
                $copy['photo']=$unit['photo'] ?: $property['photo'];
                $error='';
                if ($index===0) {
                    $propertyId=$oldId;
                    if (!update('properties',backtick_keys_once($copy),['id'=>$oldId],$error)) throw new RuntimeException('Falha ao migrar imóvel.');
                } else {
                    if (!insert('properties',backtick_keys_once($copy),$error)) throw new RuntimeException('Falha ao separar imóvel.');
                    $propertyId=(int)db_insert_id();
                    set_record_owner('properties',$propertyId,$recordOwner);
                    foreach (habita_rows("SELECT photo,description FROM property_photos WHERE property=$oldId") as $photo) {
                        if (!insert('property_photos',backtick_keys_once($photo+['property'=>$propertyId]),$error)) throw new RuntimeException('Falha ao preservar as fotos.');
                        set_record_owner('property_photos',(int)db_insert_id(),$recordOwner);
                    }
                }
                $unitId=(int)$unit['id'];
                if (!sql("UPDATE units SET property=$propertyId WHERE id=$unitId",$eo) || !sql("UPDATE applications_leases SET property=$propertyId WHERE unit=$unitId",$eo)) throw new RuntimeException('Falha ao preservar os vínculos de contratos.');
            }
        }
        sql("INSERT INTO habita_schema_versions (version) VALUES ('individual-properties-v1')",$eo);
        sql('COMMIT',$eo);
        echo "Imóveis convertidos para cadastros individuais; contratos e fotos preservados.\n";
    } catch (Throwable $e) { sql('ROLLBACK',$eo); throw $e; }
    finally { sqlValue("SELECT RELEASE_LOCK('habita-individual-properties')"); }
}
