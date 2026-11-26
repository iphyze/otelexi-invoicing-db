<?php
// Return a document to draft using the same net-stock rollback as deletion.
declare(strict_types=1);
require_once __DIR__ . '/documentDeletion.php';

function docRevisionRequireUnsettled(mysqli $db, array $row): void {
    $id = (int)$row['id'];
    if (in_array($row['status'], ['paid','partial','credited'], true)) throw new Exception('This invoice has financial activity. Reconcile payments and use credit notes or a replacement invoice before modification.', 409);
    foreach (['amount_paid','credited_amount','refunded_amount'] as $field) {
        if (docDeleteUnits($row[$field]) !== 0) throw new Exception('Financial balances must be reconciled before returning this invoice to draft.', 409);
    }
    foreach (['payments','payment_receipts','credit_notes','refunds'] as $table) {
        if (docDeleteQuery($db, "SELECT id FROM $table WHERE invoice_id = ? FOR UPDATE", 'i', [$id])) throw new Exception('Financial records exist. Reconcile them before modifying this invoice; issued credits and refunds must remain on record.', 409);
    }
    foreach (docDeleteQuery($db, 'SELECT id,status FROM delivery_notes WHERE invoice_id = ? FOR UPDATE', 'i', [$id]) as $note) {
        if ($note['status'] !== 'draft') throw new Exception('A non-draft delivery note exists. Reconcile the physical delivery before modifying this invoice.',409);
    }
    foreach (docDeleteQuery($db, 'SELECT id,provider,status FROM payment_links WHERE invoice_id = ? FOR UPDATE', 'i', [$id]) as $link) {
        if ($link['provider'] === 'paystack' || $link['status'] === 'paid') throw new Exception('An external or paid payment link exists. Reconcile it before modifying this invoice.',409);
    }
}

// Converted documents may be reopened only after disposing of unissued draft descendants.
// Issued descendants must be handled individually, rather than implicitly deleting them.
function docRevisionDraftChildren(mysqli $db, array $access, string $kind, int $id, array &$seen, array &$snapshots): void {
    $children = match($kind) {
        'quotation' => [['proforma','proforma_invoices','quotation_id'],['invoice','invoices','quotation_id']],
        'proforma' => [['invoice','invoices','proforma_id']],
        default => [],
    };
    foreach ($children as [$childKind,$table,$fk]) {
        foreach (docDeleteQuery($db, "SELECT * FROM $table WHERE $fk = ? ORDER BY id FOR UPDATE", 'i', [$id]) as $child) {
            $cid = (int)$child['id']; $key = $childKind.':'.$cid;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $module = docDeleteSpec($childKind)[1];
            appRequirePermission($access, $module.'.delete');
            appRequireRecordScope($access, $module, (int)$child['created_by']);
            if ($child['status'] !== 'draft') throw new Exception('A converted descendant is no longer a draft. Open that document and resolve it individually before reopening its source.', 409);
            if ($childKind === 'invoice') docRevisionRequireUnsettled($db,$child);
            $snapshot = docDeleteDocumentSnapshot($db,$childKind,$child);
            if ($snapshot['email_history'] || docDeleteQuery($db, 'SELECT id FROM activity_log WHERE model_type = ? AND model_id = ? AND action IN (?, ?, ?, ?) FOR UPDATE', 'sissss', [docDeleteSpec($childKind)[3], $cid, $childKind.'.reopened', $childKind.'.finalized', $childKind.'.sent', $childKind.'.emailed'])) throw new Exception('A converted descendant was previously issued or has email history. Resolve it individually before reopening its source.',409);
            $snapshots[$key] = $snapshot;
            docRevisionDraftChildren($db,$access,$childKind,$cid,$seen,$snapshots);
        }
    }
}

function docRevisionOne(mysqli $db, array $access, int $actor, string $kind, int $id, string $reason, bool $removeDraftChildren, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): array {
    [$table,$module,$number,$model] = docDeleteSpec($kind);
    appRequirePermission($access, $module.'.reopen');
    appRequirePermission($access, $module.'.update');
    appRequirePermission($access, $module.'.view');
    $row = docDeleteQuery($db,"SELECT * FROM $table WHERE id = ? FOR UPDATE",'i',[$id])[0] ?? null;
    if (!$row) throw new Exception('Document not found.',404);
    appRequireRecordScope($access,$module,(int)$row['created_by']);
    if (($expectedStatus !== null && $row['status'] !== $expectedStatus) || ($expectedUpdatedAt !== null && ($row['updated_at'] ?? null) !== $expectedUpdatedAt)) throw new Exception('The document has changed since it was opened. Refresh before requesting a modification.',409);
    if ($row['status'] === 'draft') throw new Exception('This document is already a draft. Refresh and edit it.',409);
    $snapshot = docDeleteDocumentSnapshot($db,$kind,$row);
    $seen = []; $children = [];
    docRevisionDraftChildren($db,$access,$kind,$id,$seen,$children);
    if ($children && !$removeDraftChildren) throw new Exception('Confirm removal of unissued converted drafts before reopening this source.',409);
    $counts = []; $effects = [];
    // Do not restore this parent from the conversion audit: we are explicitly reopening it.
    $deleting = [$kind.':'.$id=>true];
    foreach ($children as $key => $child) {
        [$childKind,$childId] = explode(':',$key);
        docDeleteOne($db,$access,$actor,$childKind,(int)$childId,$deleting,$counts);
    }
    if ($kind === 'invoice') {
        docRevisionRequireUnsettled($db,$row);
        $snapshot['reminder_history'] = docDeleteQuery($db,'SELECT * FROM invoice_reminder_logs WHERE invoice_id = ? FOR UPDATE','i',[$id]);
        $effects = docDeleteInvoiceEffects($db,$row);
        docDeleteQuery($db,"UPDATE invoices SET status = 'draft', stock_deducted = 0, approved_by = NULL, amount_paid = 0, credited_amount = 0, refunded_amount = 0, balance_due = total_amount, reminder_count = 0, last_reminder_at = NULL, next_reminder_at = NULL, reversal_reason = NULL, reversed_by = NULL, reversed_at = NULL WHERE id = ?",'i',[$id]);
    } else {
        docDeleteQuery($db,"UPDATE $table SET status = 'draft' WHERE id = ?",'i',[$id]);
    }
    // Keep the email history on the surviving document; it records what was already sent.
    docDeleteQuery($db,'DELETE FROM notifications WHERE model_type = ? AND model_id = ?','si',[$model,$id]);
    $description = 'Returned '.$row[$number].' from '.$row['status'].' to draft for modification. Reason: '.$reason.'. Prior version retained in audit history.';
    $properties = json_encode(['reason'=>$reason,'before'=>$snapshot,'effects'=>$effects,'removed_draft_documents'=>$children],JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    docDeleteQuery($db,'INSERT INTO activity_log (user_id, action, model_type, model_id, description, properties, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)','ississs',[$actor,$kind.'.reopened',$model,$id,$description,$properties,$_SERVER['REMOTE_ADDR']??null]);
    return ['id'=>$id,$number=>$row[$number],'previous_status'=>$row['status'],'new_status'=>'draft','removed_drafts'=>$counts];
}

function docRevisionRequest(mysqli $db,string $kind): void {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (($_SERVER['REQUEST_METHOD']??'') !== 'POST') throw new Exception('Method not allowed.',405);
        $user = authenticateUser();
        $access = appPermissionSnapshot($db,(int)$user['id']);
        $body = json_decode(file_get_contents('php://input'),true);
        if (!is_array($body) || ($body['confirmRollback']??false)!==true) throw new Exception('Confirm the return-to-draft rollback.',422);
        $reason = is_string($body['reason']??null) ? trim($body['reason']) : '';
        if (strlen($reason)<8 || strlen($reason)>1000) throw new Exception('Enter a reason of 8 to 1000 characters.',422);
        $id = filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id) throw new Exception('Invalid document ID.',422);
        if (!is_string($body['expectedStatus'] ?? null) || !is_string($body['expectedUpdatedAt'] ?? null)) throw new Exception('Refresh the document before confirming a modification.',422);
        $db->begin_transaction();
        try { $result = docRevisionOne($db,$access,(int)$user['id'],$kind,$id,$reason,($body['removeDraftChildren']??false)===true,$body['expectedStatus'],$body['expectedUpdatedAt']); $db->commit(); }
        catch(Throwable $e) { $db->rollback(); throw $e; }
        echo json_encode(['status'=>'success','message'=>'Document returned to draft. You can now edit it.','data'=>$result]);
    } catch(Throwable $e) {
        $code=(int)$e->getCode();
        if ($e instanceof mysqli_sql_exception && in_array($code,[1205,1213],true)) { $code=409; $message='A concurrent change occurred. Refresh and try again.'; }
        else { $code=in_array($code,[400,401,403,404,405,409,422,429],true)?$code:500; $message=$code===500?'Return to draft failed. No changes were committed.':$e->getMessage(); }
        error_log('Document revision: '.$e->getMessage());
        http_response_code($code); echo json_encode(['status'=>'failed','message'=>$message]);
    }
}
