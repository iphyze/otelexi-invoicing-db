<?php
require_once __DIR__.'/documentNumbering.php';
/** Only drafts with no outstanding dependent records may be renumbered.
 * Original numbers and historical email/audit records are never rewritten. */
function otDocumentRenumberGuard(mysqli $db, string $type, array $existing, array $changes, bool $locked = false): void {
    otNumberingGuardEdit($existing, $changes, $type);
    if ($existing['status'] !== 'draft') throw new RuntimeException('Return this document to Draft before changing its number.',409);
    $id=(int)$existing['id'];
    $suffix=$locked?' FOR UPDATE':'';
    $dependencies=match($type) {
        'quotation'=>[['invoices','quotation_id'],['proforma_invoices','quotation_id']],
        'proforma'=>[['invoices','proforma_id']],
        'invoice'=>array_map(fn($t)=>[$t,'invoice_id'],['payments','payment_receipts','credit_notes','refunds','delivery_notes','payment_links','customer_portal_links','invoice_reminder_logs']),
    };
    if ($type==='invoice') {
        foreach (['stock_deducted','amount_paid','credited_amount','refunded_amount'] as $f) {
            if ((float)$existing[$f]!==0.0) throw new RuntimeException('Undo outstanding financial or stock effects before changing the invoice number.',409);
        }
    }
    foreach ($dependencies as [$table,$field]) {
        if (otNumRow($db,"SELECT id FROM $table WHERE $field=? LIMIT 1".$suffix,[$id])) throw new RuntimeException('This document has linked records. Resolve them before changing its number.',409);
    }
}
/** Called inside the same numbering transaction as the authorized draft update.
 * No reuse of original or retired numbers, no counter rollback on renumbering. */
function otDocumentRenumber(mysqli $db, OtNumberingTransaction $tx, int $actor, string $type, array $existing, array $changes): string {
    $field=$type.'_number'; $old=(string)$existing[$field];
    otNumberingGuardEdit($existing,$changes,$type);
    if (!array_key_exists('manual_document_number',$changes)) return $old;
    $requested=otNumberingManualInput($changes['manual_document_number']);
    if (($changes['expected_document_number']??null)!==$old) throw new RuntimeException('The document number changed since you opened it. Reload and try again.',409);
    if ($requested===$old) return $old;
    if (!is_string($changes['number_change_reason']??null)) throw new InvalidArgumentException('Enter a reason for changing the document number.',422);
    $reason=otNumberingReason($changes['number_change_reason']);
    otDocumentRenumberGuard($db,$type,$existing,$changes,true);
    $client=(int)($changes['client_id']??$existing['client_id']);
    $date=trim($changes['issue_date']??$existing['issue_date']);
    // The original number must already be reserved (migration completed).
    $reservation=otNumRow($db,'SELECT document_number FROM document_numbering_history WHERE document_number=?',[$old]);
    if (!$reservation) throw new RuntimeException('Original number is missing from numbering history. Contact an administrator before renumbering.',409);
    $new=$tx->allocate($actor,$client,$type,$date,$requested);
    otNumQuery($db,'INSERT INTO activity_log (user_id,action,model_type,model_id,description,properties) VALUES (?,?,?,?,?,?)',[$actor,$type.'.renumbered',match($type){'quotation'=>'Quotation','proforma'=>'Proforma','invoice'=>'Invoice'},(int)$existing['id'],"Document number changed from $old to $new",json_encode(['before'=>$old,'after'=>$new,'reason'=>$reason,'client_id'=>$client],JSON_THROW_ON_ERROR)]);
    return $new;
}
