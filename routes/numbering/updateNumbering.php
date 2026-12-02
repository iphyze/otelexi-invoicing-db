<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/authMiddleware.php';
require_once __DIR__.'/../../utils/documentNumberingAdmin.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='PUT') throw new RuntimeException('Method not allowed.',405);
    $user=authenticateUser();$actor=(int)$user['id'];
    $access=appPermissionSnapshot($conn,$actor);appRequirePermission($access,'document_numbering.view');
    $data=json_decode(file_get_contents('php://input'),true);
    if(!is_array($data) || !array_key_exists('client_id',$data) || !array_key_exists('configuration',$data)) throw new InvalidArgumentException('Invalid numbering request.',422);
    $client=$data['client_id']===0?0:otNumPositive($data['client_id'],'Client ID');
    $payload=otNumAdminPayload($data['configuration']);
    OtNumberingTransaction::run($conn,function($tx)use($conn,$actor,$client,$payload){
        if($client===0) otNumApplyCompany($tx,$actor,$payload);
        else otNumApplyClient($conn,$tx,$actor,$client,$payload);
    });
    echo json_encode(['status'=>'success','message'=>'Numbering configuration saved.']);
} catch(Throwable $e){otNumAdminError($e);}
