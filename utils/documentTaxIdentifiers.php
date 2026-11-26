<?php
declare(strict_types=1);
function readDocumentTaxIdentifiers($raw): ?array {
    if ($raw === null) return null;
    return json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR);
}
function resolveDocumentTaxIdentifiers(array $settings, $visibility = null): array {
    if ($visibility !== null && !is_array($visibility)) throw new Exception('Invalid tax identifier selection.', 422);
    $out = [];
    foreach (['national_tax_id','cac_id','vat_number'] as $key) {
        $visible = $visibility === null ? true : ($visibility[$key] ?? null);
        if (!is_bool($visible)) throw new Exception('Invalid tax identifier visibility.', 422);
        $out[$key] = ['visible'=>$visible, 'value'=>$visible ? trim((string)($settings[$key] ?? '')) : ''];
    }
    return $out;
}
function writeDocumentTaxIdentifiers(mysqli $conn,string $table,int $id,array $data,?array $source=null,bool $editing=false): void {
    if (!in_array($table,['invoices','quotations','proforma_invoices'],true)) throw new LogicException('Invalid document table.');
    if (!array_key_exists('tax_visibility',$data)) {
        if ($editing) {
            $stmt=$conn->prepare("SELECT tax_identifiers FROM `$table` WHERE id=? FOR UPDATE");
            $stmt->bind_param('i',$id); $stmt->execute();
            $existing=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$existing) throw new Exception('Document not found.',404);
            if ($existing['tax_identifiers'] !== null) return;
        }
        if ($source !== null && ($source['tax_identifiers'] ?? null) !== null) {
            $snapshot=readDocumentTaxIdentifiers($source['tax_identifiers']);
        } else {
            $settings=$conn->query('SELECT national_tax_id,cac_id,vat_number FROM company_settings ORDER BY id LIMIT 1')->fetch_assoc() ?: [];
            $snapshot=resolveDocumentTaxIdentifiers($settings);
        }
    } else {
        if (!is_array($data['tax_visibility'])) throw new Exception('Invalid tax identifier selection.',422);
        $settings=$conn->query('SELECT national_tax_id,cac_id,vat_number FROM company_settings ORDER BY id LIMIT 1')->fetch_assoc() ?: [];
        $snapshot=resolveDocumentTaxIdentifiers($settings,$data['tax_visibility']);
    }
    $json=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $stmt=$conn->prepare("UPDATE `$table` SET tax_identifiers=? WHERE id=?");
    $stmt->bind_param('si',$json,$id); $stmt->execute(); $stmt->close();
}
