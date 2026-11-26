<?php
/** Domain rules independent of HTTP and the generated AppGini controllers. */
namespace Habita;

final class Rules {
    public static function passwordError(string $password): ?string {
        if (strlen($password)<8 || strlen($password)>200 || trim($password)!==$password || str_contains($password,"\0"))
            return 'Use uma senha de 8 a 200 caracteres, sem espaços nas extremidades.';
        return null;
    }

    public static function errors(string $table, array $data): array {
        $errors = [];
        $required = [
            'rental_owners' => ['first_name' => 'Nome', 'last_name' => 'Sobrenome'],
            'applicants_and_tenants' => ['first_name' => 'Nome', 'last_name' => 'Sobrenome'],
            'properties' => ['property_name' => 'Nome do imóvel', 'owner' => 'Proprietário'],
            'units' => ['property' => 'Imóvel', 'unit_number' => 'Identificação da unidade'],
            'applications_leases' => ['tenants' => 'Inquilino', 'property' => 'Imóvel', 'unit' => 'Unidade'],
            'property_photos' => ['property' => 'Imóvel'], 'unit_photos' => ['unit' => 'Unidade'],
            'references' => ['tenant' => 'Inquilino', 'reference_name' => 'Nome da referência'],
            'residence_and_rental_history' => ['tenant' => 'Inquilino'],
            'employment_and_income_history' => ['tenant' => 'Inquilino'],
        ];
        foreach ($required[$table] ?? [] as $field => $label) {
            if (trim((string) ($data[$field] ?? '')) === '') $errors[] = "$label é obrigatório.";
        }
        foreach (['email', 'primary_email', 'alternate_email'] as $field) {
            if (!empty($data[$field]) && !filter_var($data[$field], FILTER_VALIDATE_EMAIL))
                $errors[] = 'Informe um endereço de e-mail válido.';
        }
        foreach (['rent', 'security_deposit', 'rental_amount', 'deposit_amount', 'market_rent',
                  'monthly_gross_pay', 'additional_income', 'assets', 'monthly_rent', 'property_reserve'] as $field) {
            if (isset($data[$field]) && $data[$field] !== '' && (!is_numeric($data[$field]) || (float)$data[$field] < 0))
                $errors[] = 'Os valores monetários devem ser números maiores ou iguais a zero (use ponto para os centavos).';
        }
        foreach (['birth_date', 'date_of_birth', 'start_date', 'end_date', 'next_due_date',
                  'security_deposit_date', 'employed_from', 'employed_till', 'duration_of_residency_from', 'to'] as $field) {
            if (empty($data[$field])) continue;
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$data[$field]);
            if (!$date || $date->format('Y-m-d') !== $data[$field]) $errors[] = 'Informe uma data válida.';
        }
        foreach (['birth_date', 'date_of_birth'] as $field) {
            if (!empty($data[$field]) && $data[$field] > date('Y-m-d')) $errors[] = 'A data de nascimento não pode estar no futuro.';
        }
        foreach ([['start_date', 'end_date'], ['employed_from', 'employed_till'], ['duration_of_residency_from', 'to']] as [$from, $to]) {
            if (!empty($data[$from]) && !empty($data[$to]) && $data[$to] < $data[$from])
                $errors[] = 'A data final deve ser igual ou posterior à data inicial.';
        }
        $enums = [
            'applicants_and_tenants' => ['status' => ['Applicant', 'Tenant', 'Previous tenant']],
            'applications_leases' => [
                'status' => ['Application', 'Lease', 'Historical lease'],
                'type' => ['Fixed', 'Fixed with rollover', 'At-will'],
                'recurring_charges_frequency' => ['Daily', 'Weekly', 'Every two weeks', 'Monthly', 'Every two months', 'Quarterly', 'Every six months', 'Yearly', 'One time'],
            ],
            'units' => ['status' => ['Occupied', 'Listed', 'Unlisted']],
        ];
        foreach ($enums[$table] ?? [] as $field => $allowed) {
            if (!in_array($data[$field] ?? '', $allowed, true)) $errors[] = 'Selecione uma opção válida para o status, tipo ou frequência.';
        }
        if ($table === 'applications_leases' && ($data['status'] ?? '') === 'Lease') {
            if (empty($data['start_date'])) $errors[] = 'Informe a data inicial do contrato.';
            if (($data['type'] ?? '') !== 'At-will' && empty($data['end_date'])) $errors[] = 'Informe a data final do contrato com prazo definido.';
            if (!is_numeric($data['rent'] ?? null) || (float)$data['rent'] <= 0) $errors[] = 'O aluguel de um contrato deve ser maior que zero.';
        }
        if (isset($data['total_number_of_occupants']) && $data['total_number_of_occupants'] !== '' &&
            (!ctype_digit((string)$data['total_number_of_occupants']) || (int)$data['total_number_of_occupants'] < 1))
            $errors[] = 'Informe um número inteiro de moradores maior que zero.';
        return array_values(array_unique($errors));
    }

    public static function monthlyRent(float $rent, string $frequency): float {
        return $rent * ([
            'Daily' => 365 / 12, 'Weekly' => 52 / 12, 'Every two weeks' => 26 / 12,
            'Monthly' => 1, 'Every two months' => 0.5, 'Quarterly' => 1 / 3,
            'Every six months' => 1 / 6, 'Yearly' => 1 / 12, 'One time' => 0,
        ][$frequency] ?? 0);
    }
}
