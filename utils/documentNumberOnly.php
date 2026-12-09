<?php
declare(strict_types=1);
require_once __DIR__.'/documentNumbering.php';
function otNumberOnlyAccess(array $access,int $actor,string $type,array $doc): void {
    $module=match($type){'invoice'=>'invoices','proforma'=>'proformas','quotation'=>'quotations'};
    foreach ([$module.'.view',$module.'.update','document_numbering.configure'] as $permission) appRequirePermission($access,$permission);
    if (!appHasPermission($access,$module.'.view_all')&&(int)$doc['created_by']!==$actor) throw new RuntimeException('You cannot renumber this document.',403);
}
function otNumberingAuditNumberChange(mysqli $db,int $actor,string $type,array $doc,string $new,string $reason): void {
    $old=(string)$doc[$type.'_number'];
    $props=json_encode(['type'=>$type,'document_id'=>(int)$doc['id'],'client_id'=>(int)$doc['client_id'],'before'=>$old,'number'=>$new,'after'=>$new,'status'=>$doc['status'],'reason'=>$reason],JSON_THROW_ON_ERROR);
    otNumQuery($db,'INSERT INTO activity_log (user_id,action,model_type,model_id,description,properties) VALUES (?,?,?,?,?,?)',[$actor,'document_numbering.number_changed','DocumentNumbering',(int)$doc['client_id'],"Document number changed from $old to $new",$props]);
    otNumQuery($db,'INSERT INTO activity_log (user_id,action,model_type,model_id,description,properties) VALUES (?,?,?,?,?,?)',[$actor,$type.'.renumbered',match($type){'quotation'=>'Quotation','proforma'=>'ProformaInvoice','invoice'=>'Invoice'},(int)$doc['id'],"Document number changed from $old to $new",$props]);
}
function otNumberOnlyUpdate(mysqli $db,OtNumberingTransaction $tx,array $access,int $actor,string $type,int $id,array $data): array {
    $table=otNumberingTable($type);$field=$type.'_number';
    $doc=otNumRow($db,"SELECT id,$field,client_id,created_by,issue_date,status FROM $table WHERE id=? FOR UPDATE",[$id]);
    if (!$doc) throw new RuntimeException('Document not found.',404);
    otNumberOnlyAccess($access,$actor,$type,$doc);
    if (($data['expected_document_number']??null)!==$doc[$field]) throw new RuntimeException('The document number changed. Refresh before retrying.',409);
    $new=otNumberingManualInput($data['number']??null);
    if ($new===$doc[$field]) return ['number'=>$new,'status'=>$doc['status'],'changed'=>false];
    if ($doc['status']!=='draft'&&($data['confirm_issued']??false)!==true) throw new RuntimeException('Confirm the change to this previously issued document.',409);
    $reason=$data['reason']??'';
    if (!is_string($reason)||strlen(trim($reason))>2000) throw new InvalidArgumentException('Reason must be at most 2000 bytes.',422);
    $new=$tx->allocate($actor,(int)$doc['client_id'],$type,$doc['issue_date'],$new,($data['confirm_historical_number']??false)===true);
    // Intentionally no financial/dependent writes; receipt/email snapshots remain historical.
    otNumQuery($db,"UPDATE $table SET $field=? WHERE id=?",[$new,$id]);
    otNumberingAuditNumberChange($db,$actor,$type,$doc,$new,trim($reason));
    return ['number'=>$new,'status'=>$doc['status'],'changed'=>true];
}
