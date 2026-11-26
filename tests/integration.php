<?php
require dirname(__DIR__) . '/scripts/bootstrap.php';
$checks=0;
function check($value,$message) {global $checks;$checks++;if(!$value)throw new RuntimeException($message);}
function create_test($table,$data) {$error='';$id=tableInsert($table,$data,getLoggedMemberID(),$error);if(!$id)throw new RuntimeException("$table: $error");return (int)$id;}
function invalid_test($table,$data,$text) {$error='';$id=tableInsert($table,$data,getLoggedMemberID(),$error);check(!$id && str_contains($error,$text),"Esperado $text; recebido $error");}
$eo=[];sql('START TRANSACTION',$eo);
try {
 $owner=create_test('rental_owners',['first_name'=>'Teste','last_name'=>'Habita','primary_email'=>'teste@habita.test']);
 $property=create_test('properties',['property_name'=>'Imóvel de teste','type'=>'Multi family','owner'=>$owner,'City'=>'Guarapuava','State'=>'PR']);
 $other=create_test('properties',['property_name'=>'Outro imóvel','type'=>'Multi family','owner'=>$owner]);
 $unit=create_test('units',['property'=>$property,'unit_number'=>'T-101','status'=>'Listed','rental_amount'=>'1500.25']);
 check((int)getRecord('properties',$property)['number_of_units']===1,'Contagem de unidades atualizada');
 $tenant=create_test('applicants_and_tenants',['first_name'=>'Pessoa','last_name'=>'Fictícia','status'=>'Applicant']);
 check((int)getRecord('properties',$property)['owner']===$owner,'Vínculo proprietário');
 invalid_test('units',['property'=>$property,'unit_number'=>'T-101','status'=>'Listed'],'Já existe');
 invalid_test('applications_leases',['tenants'=>$tenant,'property'=>$other,'unit'=>$unit,'status'=>'Application','type'=>'Fixed','recurring_charges_frequency'=>'Monthly'],'não pertence');
 $lease=['tenants'=>$tenant,'property'=>$property,'unit'=>$unit,'status'=>'Lease','type'=>'Fixed','recurring_charges_frequency'=>'Monthly','start_date'=>'2030-01-01','end_date'=>'2030-12-31','rent'=>'1500.25'];
 $id=create_test('applications_leases',$lease);
 check((float)getRecord('applications_leases',$id)['rent']===1500.25,'Centavos preservados');
 invalid_test('applications_leases',array_replace($lease,['start_date'=>'2030-06-01']),'já possui');
 invalid_test('applications_leases',array_replace($lease,['start_date'=>'2030-12-31','end_date'=>'2031-02-01']),'já possui');
 $next=create_test('applications_leases',array_replace($lease,['start_date'=>'2031-01-01','end_date'=>'2031-12-31']));
 check((bool)$next,'Períodos consecutivos permitidos');
 $args=[];$self=$lease+['selectedID'=>$id];check(habita_validate('applications_leases',$self,$args),'Contrato não conflita consigo mesmo');
 $bad=$lease+['selectedID'=>$id];$bad['rent']='-1';check(!habita_validate('applications_leases',$bad,$args),'Atualização valida aluguel negativo');
 require_once dirname(__DIR__).'/app/rental_owners_dml.php';
 check((bool)rental_owners_delete($owner),'Exclusão bloqueada enquanto há imóveis vinculados');
 check((bool)getRecord('rental_owners',$owner),'Proprietário não foi excluído');
 check((int)sqlValue("SELECT COUNT(*) FROM habita_activity WHERE table_name='applications_leases' AND record_id=$id")>0,'Atividade registrada');
 sql('ROLLBACK',$eo);
 echo "$checks verificações de integração passaram; dados de teste revertidos.\n";
} catch(Throwable $e) {sql('ROLLBACK',$eo);throw $e;}
