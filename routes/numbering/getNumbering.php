<?php
declare(strict_types=1);
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/authMiddleware.php';
require_once __DIR__.'/../../utils/documentNumberingAdmin.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='GET') throw new RuntimeException('Method not allowed.',405);
    $user=authenticateUser(); $access=appPermissionSnapshot($conn,(int)$user['id']);
    appRequirePermission($access,'document_numbering.view');
    $kind=$_GET['kind']??'configuration';
    $year=otNumYearInput($_GET['year']??null);
    $client=isset($_GET['client_id']) && $_GET['client_id']!=='0'?otNumPositive($_GET['client_id'],'Client ID'):0;
    $page=isset($_GET['page'])?otNumPositive($_GET['page'],'Page'):1;
    $offset=($page-1)*25;
    if ($kind==='clients') {
        $search=trim((string)($_GET['search']??''));
        if(strlen($search)>200) throw new InvalidArgumentException('Search is too long.',422);
        $like='%'.$search.'%';
        $data=otNumRows($conn,'SELECT c.id,c.company_name,c.is_active,n.code FROM clients c LEFT JOIN document_numbering_codes n ON n.current_client_id=c.id WHERE c.company_name LIKE ? OR n.code LIKE ? ORDER BY c.company_name,c.id LIMIT 26 OFFSET ?',[$like,$like,$offset]);
        $data=['items'=>array_slice($data,0,25),'has_more'=>count($data)>25,'page'=>$page];
    } elseif ($kind==='history') {
        appRequirePermission($access,'document_numbering.view_history');
        // Separate tabs/feeds for allocations and configuration events. No unrelated audit details.
        if (($_GET['feed']??'allocations')==='changes') {
            $condition=$client===0?'model_id IS NULL':"(model_id=? OR (action='document_numbering.flexible_allocated' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(properties),properties,'{}'),'$.client_id')) AS UNSIGNED)=?))";
            $params=$client===0?[$offset]:[$client,$client,$offset];
            $rows=otNumRows($conn,"SELECT a.id,a.action,a.properties,a.created_at,u.name AS actor FROM activity_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.model_type='DocumentNumbering' AND ".$condition." ORDER BY a.id DESC LIMIT 26 OFFSET ?",$params);
        } elseif (($_GET['feed']??'allocations')==='allocations') {
            $condition=$client===0?'h.scope_id=0':'h.client_id=?';
            $params=$client===0?[$offset]:[$client,$offset];
            $rows=otNumRows($conn,"SELECT h.document_number,h.doc_type,h.source,h.allocated_at,u.name AS actor FROM document_numbering_history h LEFT JOIN users u ON u.id=h.allocated_by WHERE $condition ORDER BY h.allocated_at DESC,h.document_number DESC LIMIT 26 OFFSET ?",$params);
        } else throw new InvalidArgumentException('Invalid history feed.',422);
        $data=['items'=>array_slice($rows,0,25),'has_more'=>count($rows)>25,'page'=>$page];
    } elseif ($kind==='configuration') {
        // A consistent read-only transaction; does not create counter rows or reserve numbers.
        $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        try {$data=otNumAdminSnapshot($conn,$client,$year);$conn->commit();}catch(Throwable $e){$conn->rollback();throw $e;}
    } else throw new InvalidArgumentException('Invalid numbering query.',422);
    echo json_encode(['status'=>'success','data'=>$data],JSON_THROW_ON_ERROR);
} catch(Throwable $e){otNumAdminError($e);}
