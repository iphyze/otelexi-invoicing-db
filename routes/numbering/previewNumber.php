<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/authMiddleware.php';
require_once __DIR__.'/../../utils/documentNumberingAdmin.php';
require_once __DIR__.'/../../utils/documentRenumber.php';
require_once __DIR__.'/../../utils/documentConversionNumber.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Africa/Lagos');
try {
    if (($_SERVER['REQUEST_METHOD']??'') !== 'GET') throw new RuntimeException('Method not allowed.',405);
    $user=authenticateUser(); $actor=(int)$user['id']; $access=appPermissionSnapshot($conn,$actor);
    $type=$_GET['type']??'';
    if (!is_string($type) || !in_array($type, OT_NUM_TYPES, true)) throw new InvalidArgumentException('Invalid document type.',422);
    $module=['quotation'=>'quotations','proforma'=>'proformas','invoice'=>'invoices'][$type];
    $source=$_GET['source_type']??null;
    if ($source!==null && !is_string($source)) throw new InvalidArgumentException('Invalid source type.',422);
    $date=$_GET['issue_date']??date('Y-m-d');
    if (!is_string($date)) throw new InvalidArgumentException('Invalid issue date.',422);
    $year=otNumberingYear($date);
    $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    try {
        $editId = $_GET['edit_id'] ?? null;
        $editRecord = null;
        if ($editId !== null) {
            if ($source !== null) throw new InvalidArgumentException('Invalid preview context.',422);
            appRequirePermission($access,$module.'.update');
            $id=otNumPositive($editId,'Document ID');
            $table=match($type){'quotation'=>'quotations','proforma'=>'proforma_invoices','invoice'=>'invoices'};
            $editRecord=otNumRow($conn,"SELECT * FROM $table WHERE id=?",[$id]);
            if (!$editRecord) throw new RuntimeException('Document not found.',404);
            if (!appHasPermission($access,$module.'.view_all') && (int)$editRecord['created_by']!==$actor) throw new RuntimeException('You cannot edit this document.',403);
            if ($editRecord['status']!=='draft') throw new RuntimeException('Only draft documents can be renumbered.',409);
            $client=otNumPositive($_GET['client_id']??null,'Client ID');
            $record=otNumRow($conn,'SELECT id,is_active FROM clients WHERE id=?',[$client]);
            if (!$record || !(int)$record['is_active']) throw new RuntimeException('Active client not found.',404);
            if (($_GET['expected_document_number']??null)!==$editRecord[$type.'_number']) throw new RuntimeException('Document number has changed. Reload the page.',409);
            otNumberingGuardEdit($editRecord,['client_id'=>$client,'issue_date'=>$date],$type);
        } elseif ($source===null) {
            appRequirePermission($access,$module.'.create');
            $client=otNumPositive($_GET['client_id']??null,'Client ID');
            $record=otNumRow($conn,'SELECT id,is_active FROM clients WHERE id=?',[$client]);
            if (!$record || !(int)$record['is_active']) throw new RuntimeException('Active client not found.',404);
        } else {
            // Conversion permissions and ownership, exactly as the corresponding write routes.
            $conversion=match($source.':'.$type) {
                'quotation:proforma'=>['quotations','quotations.convert_proforma','quotations.view_all',['draft','sent','accepted']],
                'quotation:invoice'=>['quotations','quotations.convert_invoice','quotations.view_all',['draft','sent','accepted']],
                'proforma:invoice'=>['proforma_invoices','proformas.convert_invoice','proformas.view_all',['draft','sent','approved']],
                default=>throw new InvalidArgumentException('Invalid document conversion.',422),
            };
            [$table,$permission,$all,$statuses]=$conversion;
            appRequirePermission($access,$permission);
            $id=otNumPositive($_GET['source_id']??null,'Source ID');
            $record=otNumRow($conn,"SELECT client_id,created_by,status,expiry_date,{$source}_number AS source_number FROM $table WHERE id=?",[$id]);
            if (!$record) throw new RuntimeException('Source document not found.',404);
            if (!appHasPermission($access,$all) && (int)$record['created_by']!==$actor) throw new RuntimeException('You cannot convert this document.',403);
            if (!in_array($record['status'],$statuses,true) || ($record['status']==='sent' && !empty($record['expiry_date']) && $record['expiry_date']<date('Y-m-d'))) throw new RuntimeException('Source document is not eligible for conversion.',409);
            $client=(int)$record['client_id'];
        }
        $config=otNumConfiguration($conn,$client);
        $profile=$config['profiles'][$type];
        $custom=$profile['mode']==='custom';
        if ($custom && $config['code']===null) throw new RuntimeException('Client numbering code is missing.');
        $floor=otNumReadFloor($conn,$custom?$client:0,$type,$custom?otNumberingPeriod($profile['rollover'],$year):$year);
        $candidate=otNumberingAvailableAutomatic($conn,$type,$custom?$config['code']:null,$year,$floor['floor'],$custom?$client:0,$custom?otNumberingPeriod($profile['rollover'],$year):$year);
        $result=['number'=>$candidate['number']??null,'mode'=>$profile['mode'],'issue_date'=>$date];
        if ($source!==null) {
            $result['source_number']=$record['source_number'];
            $result['linked_number']=otLinkedNumber($record['source_number'],$source,$type);
        }
        if (array_key_exists('manual_document_number',$_GET)) {
            try {
                if ($editRecord !== null) otDocumentRenumberGuard($conn,$type,$editRecord,['client_id'=>$client,'issue_date'=>$date]);
                // The flexible validator takes a boolean locking flag, not scope/period.
                // This endpoint is read-only; allocation repeats validation under write locks.
                $manual=otNumberingValidateManual($conn,$_GET['manual_document_number'],$type,$custom?$config['code']:null,$year,$floor['floor'],false);
                $result['manual_validation']=['valid'=>true,'number'=>$manual['number'],'skipped'=>$manual['skipped'],'historical'=>$manual['historical'],'can_reuse_history'=>appHasPermission($access,'document_numbering.advance_sequence')];
            } catch (Throwable $e) {
                if (!in_array((int)$e->getCode(),[409,422],true)) throw $e;
                $result['manual_validation']=['valid'=>false,'message'=>$e->getMessage()];
            }
        }
        $conn->commit();
    } catch(Throwable $e) { $conn->rollback(); throw $e; }
    echo json_encode(['status'=>'success','data'=>$result],JSON_THROW_ON_ERROR);
} catch(Throwable $e) { otNumAdminError($e,'Document number preview is unavailable.'); }
