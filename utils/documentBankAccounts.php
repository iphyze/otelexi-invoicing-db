<?php
declare(strict_types=1);

// Bank details are copied from trusted company settings, never from document input.
function bankAccountFields(array $row, string $id): array {
    $result = ['id' => $id];
    foreach (['bank_name'=>150, 'account_name'=>150, 'account_number'=>50, 'bank_branch'=>150] as $key=>$limit) {
        $value = $row[$key] ?? '';
        if (!is_string($value) || strlen(trim($value)) > $limit) throw new Exception('Invalid bank account field: '.$key, 422);
        $result[$key] = trim($value);
    }
    return $result;
}
function validBankAccount(array $account): bool {
    return !empty($account['bank_name']) && !empty($account['account_name']) && !empty($account['account_number']);
}
function validateAdditionalBankAccounts($rows): array {
    if (!is_array($rows) || array_values($rows) !== $rows || count($rows)>50) throw new Exception('Provide a list of up to 50 additional bank accounts.',422);
    $out=[]; $seen=[];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['id'] ?? null) || !preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/Di',$row['id']) || isset($seen[$row['id']])) throw new Exception('Invalid or duplicate bank account identifier.',422);
        $a=bankAccountFields($row,$row['id']);
        if (!validBankAccount($a)) throw new Exception('Bank name, account name and account number are required for every additional bank account.',422);
        $seen[$a['id']]=true; $out[]=$a;
    }
    return $out;
}
function companyDocumentBanks(array $settings): array {
    $primary=bankAccountFields($settings,'default');
    $extra=json_decode((string)($settings['additional_bank_accounts'] ?? '[]'),true,512,JSON_THROW_ON_ERROR);
    return array_merge(validBankAccount($primary)?[$primary]:[],validateAdditionalBankAccounts($extra));
}
// Append only; preserve existing IDs and payment details. Exact retries reuse the existing account.
function prepareQuickBankAccount(array $settings, array $input): array {
    $bank = bankAccountFields($input, bin2hex(random_bytes(16)));
    if (!validBankAccount($bank)) throw new Exception('Bank name, account name and account number are required.', 422);
    $banks = companyDocumentBanks($settings);
    foreach ($banks as $existing) {
        $fields = $existing; unset($fields['id']);
        $candidate = $bank; unset($candidate['id']);
        if ($fields === $candidate) return ['bank'=>$existing, 'banks'=>$banks, 'created'=>false];
    }
    $additional = validateAdditionalBankAccounts(array_values(array_filter($banks, fn($a) => $a['id'] !== 'default')));
    $additional[] = $bank;
    $additional = validateAdditionalBankAccounts($additional);
    $settings['additional_bank_accounts'] = json_encode($additional, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    return ['bank'=>$bank, 'banks'=>companyDocumentBanks($settings), 'additional_bank_accounts'=>$settings['additional_bank_accounts'], 'created'=>true];
}

// Compare the edited list against the version the editor actually loaded.
function assertBankListUnchanged(array $current, array $data): void {
    if (!array_key_exists('additional_bank_accounts', $data)) return;
    $actual = validateAdditionalBankAccounts(json_decode($current['additional_bank_accounts'] ?? '[]', true, 512, JSON_THROW_ON_ERROR));
    $incoming = validateAdditionalBankAccounts($data['additional_bank_accounts']);
    if ($incoming === $actual) return;
    if (!array_key_exists('expected_additional_bank_accounts', $data) || validateAdditionalBankAccounts($data['expected_additional_bank_accounts']) !== $actual) {
        throw new Exception('Bank accounts have changed or this settings page is out of date. Refresh Company Settings before editing them again.', 409);
    }
}

function readDocumentBank($raw): ?array {
    if ($raw===null) return null;
    $row=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
    return is_array($row) && validBankAccount($row) ? $row : null;
}
function resolveDocumentBank(array $data,array $banks,bool $defaultVisible): ?array {
    if (!array_key_exists('bank_account_id',$data)) return $defaultVisible ? ($banks[0] ?? null) : null;
    $id=$data['bank_account_id'];
    if ($id===null) return null;
    if (!is_string($id) || $id==='') throw new Exception('Select a valid bank account or hide bank details.',422);
    foreach ($banks as $a) if ($a['id']===$id) return $a;
    throw new Exception('The selected bank account is no longer available. Please select another account.',422);
}
function writeDocumentBank(mysqli $conn,string $table,int $id,array $data,bool $defaultVisible=false,?array $source=null): void {
    if (!in_array($table,['invoices','quotations','proforma_invoices'],true)) throw new LogicException('Invalid document table.');
    if ($source!==null && !array_key_exists('bank_account_id',$data)) {
        $bank=readDocumentBank($source['bank_details'] ?? null);
    } elseif (array_key_exists('bank_account_id',$data) && $data['bank_account_id']===null) {
        $bank=null;
    } else {
        $settings=$conn->query('SELECT * FROM company_settings ORDER BY id LIMIT 1')->fetch_assoc() ?: [];
        $bank=resolveDocumentBank($data,companyDocumentBanks($settings),$defaultVisible);
    }
    // Empty JSON object is an explicit hidden selection; no fallback at rendering time.
    $json=json_encode($bank ?? (object)[],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $stmt=$conn->prepare("UPDATE `$table` SET bank_details = ? WHERE id = ?");
    $stmt->bind_param('si',$json,$id);
    if (!$stmt->execute()) throw new Exception('Could not save document bank details.',500);
    $stmt->close();
}
