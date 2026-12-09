<?php
declare(strict_types=1);
require_once __DIR__.'/documentNumberingAdmin.php';
require_once __DIR__.'/documentNumberOnly.php';
require_once __DIR__.'/documentConversionNumber.php';

function otLinkedRecord(mysqli $db,string $type,int $id,bool $lock=false): ?array {
    $table=otNumberingTable($type);$field=$type.'_number';
    $links=match($type){'quotation'=>'NULL AS quotation_id,NULL AS proforma_id','proforma'=>'quotation_id,NULL AS proforma_id','invoice'=>'quotation_id,proforma_id'};
    $r=otNumRow($db,"SELECT id,$field,client_id,created_by,issue_date,status,$links FROM $table WHERE id=?".($lock?' FOR UPDATE':''),[$id]);
    return $r===null?null:$r+['type'=>$type];
}
/** Traverse only actual foreign-key lineage, not matching numbers or client names. */
function otLinkedGraph(mysqli $db,string $type,int $id,bool $lock=false): array {
    $queue=[[$type,$id]];$seen=[];$root=null;$out=[];$suffix=$lock?' FOR UPDATE':'';
    while($queue){
        [$t,$i]=array_shift($queue);$key="$t:$i";if(isset($seen[$key]))continue;$seen[$key]=true;
        if(count($seen)>100)throw new RuntimeException('Too many linked documents. Change numbers individually.',409);
        $r=otLinkedRecord($db,$t,$i,$lock);if(!$r){if($root===null)throw new RuntimeException('Document not found.',404);continue;}
        $root??=$r;if((int)$r['client_id']!==(int)$root['client_id'])continue;
        $out[$key]=$r;
        if($r['quotation_id'])$queue[]=['quotation',(int)$r['quotation_id']];
        if($r['proforma_id'])$queue[]=['proforma',(int)$r['proforma_id']];
        if($t==='quotation'){
            foreach(otNumRows($db,'SELECT id FROM proforma_invoices WHERE quotation_id=? AND client_id=? ORDER BY id LIMIT 101'.$suffix,[$i,$root['client_id']]) as $x)$queue[]=['proforma',(int)$x['id']];
            foreach(otNumRows($db,'SELECT id FROM invoices WHERE quotation_id=? AND client_id=? ORDER BY id LIMIT 101'.$suffix,[$i,$root['client_id']]) as $x)$queue[]=['invoice',(int)$x['id']];
        }elseif($t==='proforma')foreach(otNumRows($db,'SELECT id FROM invoices WHERE proforma_id=? AND client_id=? ORDER BY id LIMIT 101'.$suffix,[$i,$root['client_id']]) as $x)$queue[]=['invoice',(int)$x['id']];
    }
    return $out;
}
function otLinkedSelections(mixed $raw): array {
    if(!is_array($raw)||!array_is_list($raw)||count($raw)>2)throw new InvalidArgumentException('Choose at most one related document of each other type.',422);
    $out=[];foreach($raw as $r){
        if(!is_array($r)||array_diff(array_keys($r),['type','id','expected_document_number'])||!in_array($r['type']??null,OT_NUM_TYPES,true)||!is_string($r['expected_document_number']??null))throw new InvalidArgumentException('Invalid linked document selection.',422);
        $t=$r['type'];if(isset($out[$t]))throw new InvalidArgumentException('Choose only one related document of each type.',422);
        $out[$t]=['type'=>$t,'id'=>otNumPositive($r['id']??null,'Document ID'),'expected_document_number'=>$r['expected_document_number']];
    }return $out;
}
function otLinkedPlan(mysqli $db,array $access,int $actor,string $type,int $id,array $data,bool $lock=false): array {
    $selected=otLinkedSelections($data['linked_documents']??[]);
    if(isset($selected[$type]))throw new InvalidArgumentException('The source document is already selected.',422);
    $graph=otLinkedGraph($db,$type,$id,$lock);$root=$graph["$type:$id"];
    otNumberOnlyAccess($access,$actor,$type,$root);
    $new=otNumberingManualInput($data['number']??null);
    $plan=[['doc'=>$root,'number'=>$new,'expected'=>$data['expected_document_number']??null]];
    foreach($selected as $t=>$sel){
        $doc=$graph[$t.':'.$sel['id']]??null;if(!$doc)throw new RuntimeException('Selected document is no longer linked.',409);
        otNumberOnlyAccess($access,$actor,$t,$doc);
        $target=otLinkedNumber($new,$type,$t);if($target===null)throw new InvalidArgumentException('Use the normal document prefix and a slash to synchronize references.',422);
        $plan[]=['doc'=>$doc,'number'=>$target,'expected'=>$sel['expected_document_number']];
    }
    $valid=true;$historical=false;$issued=false;$changed=false;$rows=[];
    foreach($plan as $p){$doc=$p['doc'];$t=$doc['type'];$old=$doc[$t.'_number'];
        if($p['expected']!==$old)throw new RuntimeException('A document number changed. Reload before retrying.',409);
        $diff=$p['number']!==$old;$state=$diff?otNumberingReferenceState($db,$p['number'],$lock):['occupied'=>false,'historical'=>false];
        $valid=$valid&&!$state['occupied'];$historical=$historical||$state['historical'];$issued=$issued||($diff&&$doc['status']!=='draft');$changed=$changed||$diff;
        $rows[]=['type'=>$t,'id'=>(int)$doc['id'],'number'=>$p['number'],'old_number'=>$old,'status'=>$doc['status'],'valid'=>!$state['occupied'],'historical'=>$state['historical']];
    }
    return ['plan'=>$plan,'valid'=>$valid,'historical'=>$historical,'issued'=>$issued,'changed'=>$changed,'rows'=>$rows];
}
function otLinkedUpdate(mysqli $db,OtNumberingTransaction $tx,array $access,int $actor,string $type,int $id,array $data): array {
    // Lock the lineage and reference registry, then re-check all selections in the same transaction.
    $plan=otLinkedPlan($db,$access,$actor,$type,$id,$data,true);
    if(!$plan['valid'])throw new RuntimeException('One or more destination numbers already exist.',409);
    if(!$plan['changed'])throw new InvalidArgumentException('No document numbers changed.',422);
    $results=[];foreach($plan['plan'] as $p){$d=$p['doc'];$results[]=otNumberOnlyUpdate($db,$tx,$access,$actor,$d['type'],(int)$d['id'],array_replace($data,['number'=>$p['number'],'expected_document_number'=>$p['expected']]));}
    return ['number'=>$results[0]['number'],'status'=>$results[0]['status'],'changed'=>true,'documents'=>$results];
}
