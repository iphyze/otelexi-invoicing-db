<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/authMiddleware.php';
require_once __DIR__.'/../../utils/documentNumberingAdmin.php';
require_once __DIR__.'/../../utils/documentNumberOnly.php';
require_once __DIR__.'/../../utils/documentLinkedNumbers.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try {
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','PUT'],true)) throw new RuntimeException('Method not allowed.',405);
    $user=authenticateUser();$actor=(int)$user['id'];$access=appPermissionSnapshot($conn,$actor);
    $type=$_GET['type']??'';if(!is_string($type)||!in_array($type,OT_NUM_TYPES,true))throw new InvalidArgumentException('Invalid document type.',422);
    $id=otNumPositive($_GET['id']??null,'Document ID');
    if ($method==='PUT') {
        $data=json_decode(file_get_contents('php://input'),true);
        if(!is_array($data)||array_diff(array_keys($data),['number','expected_document_number','reason','confirm_issued','confirm_historical_number','linked_documents']))throw new InvalidArgumentException('Invalid number change request.',422);
        if(array_key_exists('linked_documents',$data))otLinkedSelections($data['linked_documents']);
        $result=OtNumberingTransaction::run($conn,fn($tx)=>!empty($data['linked_documents'])?otLinkedUpdate($conn,$tx,$access,$actor,$type,$id,$data):otNumberOnlyUpdate($conn,$tx,$access,$actor,$type,$id,$data));
    } else {
        $table=otNumberingTable($type);$field=$type.'_number';
        $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        try {
            $doc=otNumRow($conn,"SELECT id,$field,created_by,client_id,status FROM $table WHERE id=?",[$id]);
            if(!$doc)throw new RuntimeException('Document not found.',404);
            otNumberOnlyAccess($access,$actor,$type,$doc);
            if(($_GET['expected_document_number']??null)!==$doc[$field])throw new RuntimeException('The document number changed. Refresh before retrying.',409);
            if (($_GET['related']??null)==='1') {
                $related=[];foreach(otLinkedGraph($conn,$type,$id) as $r){
                    if($r['type']===$type)continue;
                    try{otNumberOnlyAccess($access,$actor,$r['type'],$r);}catch(Throwable $e){if($e->getCode()===403)continue;throw $e;}
                    $related[]=['type'=>$r['type'],'id'=>(int)$r['id'],'number'=>$r[$r['type'].'_number'],'status'=>$r['status']];
                }
                $result=['related'=>$related];
            } elseif (isset($_GET['linked_documents'])) {
                if(!is_string($_GET['linked_documents']))throw new InvalidArgumentException('Invalid linked documents.',422);
                $selected=json_decode($_GET['linked_documents'],true);
                if(json_last_error()!==JSON_ERROR_NONE)throw new InvalidArgumentException('Invalid linked documents.',422);
                $p=otLinkedPlan($conn,$access,$actor,$type,$id,['number'=>$_GET['number']??null,'expected_document_number'=>$_GET['expected_document_number']??null,'linked_documents'=>$selected]);
                $result=['number'=>otNumberingManualInput($_GET['number']??null),'valid'=>$p['valid'],'historical'=>$p['historical'],'issued'=>$p['issued'],'changed'=>$p['changed'],'rows'=>$p['rows'],'can_reuse_history'=>appHasPermission($access,'document_numbering.advance_sequence'),'status'=>$doc['status']];
            } else {
            $number=otNumberingManualInput($_GET['number']??null);
            $state=$number===$doc[$field]?['occupied'=>false,'historical'=>false]:otNumberingReferenceState($conn,$number);
            $result=['number'=>$number,'valid'=>!$state['occupied'],'historical'=>$state['historical'],'can_reuse_history'=>appHasPermission($access,'document_numbering.advance_sequence'),'status'=>$doc['status']];
            }
            $conn->commit();
        }catch(Throwable $e){$conn->rollback();throw $e;}
    }
    echo json_encode(['status'=>'success','data'=>$result],JSON_THROW_ON_ERROR);
}catch(Throwable $e){otNumAdminError($e,'Unable to change the document number.');}
