<?php
require dirname(__DIR__) . '/app/habita/domain.php';
$checks = 0;
function check($value, $message) { global $checks; $checks++; if (!$value) throw new RuntimeException($message); }
check(Habita\Rules::errors('rental_owners',['first_name'=>'Ana','last_name'=>'Costa','primary_email'=>'ana@habita.test'])===[], 'Proprietário válido');
check(count(Habita\Rules::errors('rental_owners',[]))===2, 'Nome obrigatório');
check(count(Habita\Rules::errors('applicants_and_tenants',['first_name'=>'Ana','last_name'=>'Costa','status'=>'Tenant','email'=>'invalid']))===1, 'E-mail inválido');
$lease=['tenants'=>1,'property'=>1,'unit'=>1,'status'=>'Lease','type'=>'Fixed','recurring_charges_frequency'=>'Monthly','start_date'=>'2026-01-01','end_date'=>'2026-12-31','rent'=>'1500.25'];
check(Habita\Rules::errors('applications_leases',$lease)===[], 'Contrato válido');
foreach ([['rent'=>-1],['rent'=>'1.500,25'],['rent'=>0],['end_date'=>'2025-01-01'],['start_date'=>'2026-02-30'],['type'=>'invalid'],['status'=>'invalid'],['end_date'=>''],['total_number_of_occupants'=>'0']] as $change) {
 check((bool)Habita\Rules::errors('applications_leases',array_replace($lease,$change)), 'Contrato inválido: '.json_encode($change));
}
check(!Habita\Rules::errors('applications_leases',array_replace($lease,['end_date'=>'','type'=>'At-will'])), 'Prazo indeterminado não precisa de fim');
check(abs(Habita\Rules::monthlyRent(3600,'Quarterly')-1200)<.001,'Conversão trimestral');
check(abs(Habita\Rules::monthlyRent(12000,'Yearly')-1000)<.001,'Conversão anual');
check(Habita\Rules::monthlyRent(500,'One time')===0.0,'Parcela única não integra recorrência');
check(Habita\Rules::passwordError('SenhaValida123')===null,'Senha válida');
foreach (['curta',' senha123','senha123 ',"senha\0invalida"] as $password) check(Habita\Rules::passwordError($password)!==null,'Senha inválida rejeitada em todos os fluxos');
echo "$checks verificações de regras de negócio passaram.\n";
