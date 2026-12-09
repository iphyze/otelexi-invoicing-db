<?php
declare(strict_types=1);
require_once __DIR__.'/documentNumbering.php';
const OT_NUM_TYPES = ['quotation','proforma','invoice'];
function otNumYearInput(mixed $year): int {
    if ($year === null) return (int)(new DateTimeImmutable('now',new DateTimeZone(config('APP_TIMEZONE','Africa/Lagos') ?? 'Africa/Lagos')))->format('Y');
    if ((!is_int($year) && !is_string($year)) || !preg_match('/^[0-9]{4}$/D',(string)$year)) throw new InvalidArgumentException('Select a valid numbering year.',422);
    return otNumberingYear($year.'-01-01');
}
function otNumPositive(mixed $value, string $label): int {
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,10}$/D',(string)$value) || (int)$value < 1 || (int)$value > OT_NUMBERING_MAX) throw new InvalidArgumentException($label.' must be a positive whole number within the supported range.',422);
    return (int)$value;
}
function otNumRows(mysqli $db,string $sql,array $params=[]): array {
    $result=otNumQuery($db,$sql,$params);
    if (!($result instanceof mysqli_result)) throw new RuntimeException('Numbering read failed.');
    try {return $result->fetch_all(MYSQLI_ASSOC);} finally {$result->free();}
}
// Configuration version intentionally excludes counters; explicitly edited counters
// are compared separately using expected_floor inside the allocation lock.
// Mutations read under the same client lock used by the allocator; stale configuration edits fail.
function otNumConfiguration(mysqli $db,int $client,bool $lock=false): array {
    $suffix=$lock?' FOR UPDATE':'';
    if (!otNumRow($db,'SELECT id FROM clients WHERE id=?'.$suffix,[$client])) throw new RuntimeException('Client not found.',404);
    $code=otNumRow($db,'SELECT code FROM document_numbering_codes WHERE current_client_id=?'.$suffix,[$client])['code']??null;
    $profiles=[];
    foreach(OT_NUM_TYPES as $type) {
        $p=otNumRow($db,'SELECT mode,rollover FROM document_numbering_profiles WHERE client_id=? AND doc_type=?'.$suffix,[$client,$type]);
        $profiles[$type]=['mode'=>$p['mode']??'standard','rollover'=>$p['rollover']??'annual','established'=>$p!==null];
    }
    return ['code'=>$code,'profiles'=>$profiles,'version'=>hash('sha256',json_encode([$client,$code,$profiles],JSON_THROW_ON_ERROR))];
}
function otNumReadFloor(mysqli $db,int $scope,string $type,int $period): array {
    $floor=(int)(otNumRow($db,'SELECT last_sequence FROM document_numbering_sequences WHERE scope_id=? AND doc_type=? AND period_year=?',[$scope,$type,$period])['last_sequence']??0);
    $last=(int)(otNumRow($db,'SELECT sequence_no FROM document_numbering_history WHERE scope_id=? AND doc_type=? AND period_year=? ORDER BY sequence_no DESC LIMIT 1',[$scope,$type,$period])['sequence_no']??0);
    $legacy=$scope===0?(int)(otNumRow($db,'SELECT last_sequence FROM document_number_sequences WHERE doc_type=? AND year=?',[$type,$period])['last_sequence']??0):0;
    $floor=max($floor,$legacy);
    return ['floor'=>$floor,'highest_recorded'=>$last,'next'=>$floor>=OT_NUMBERING_MAX?null:otNumberingNext($floor)];
}
function otNumAdminSnapshot(mysqli $db,int $client,int $year): array {
    $state=$client>0?otNumConfiguration($db,$client):['code'=>null,'profiles'=>[],'version'=>null];
    $series=[];
    foreach(OT_NUM_TYPES as $type) {
        $p=$state['profiles'][$type]??['mode'=>'standard','rollover'=>'annual','established'=>false];
        $shared=otNumReadFloor($db,0,$type,$year);
        $custom=$client>0?otNumReadFloor($db,$client,$type,otNumberingPeriod($p['rollover'],$year)):['floor'=>0,'highest_recorded'=>0,'next'=>1];
        if ($p['mode']==='custom' && $state['code']===null) throw new RuntimeException('Client-specific numbering has no valid code.');
        $sharedCandidate=otNumberingAvailableAutomatic($db,$type,null,$year,$shared['floor'],0,$year);
        $shared['available_number']=$sharedCandidate['number']??null;
        $customCandidate=$client>0 && $state['code']!==null?otNumberingAvailableAutomatic($db,$type,$state['code'],$year,$custom['floor'],$client,otNumberingPeriod($p['rollover'],$year)):null;
        $custom['available_number']=$customCandidate['number']??null;
        $candidate=$p['mode']==='custom'?$customCandidate:$sharedCandidate;
        $series[$type]=$p+['standard'=>$shared,'custom'=>$custom,'preview'=>$candidate['number']??null];
    }
    return ['client_id'=>$client,'year'=>$year,'code'=>$state['code'],'version'=>$state['version'],'series'=>$series];
}
// Strict mutation payload; no unknown document types or implicit standard-series advances.
function otNumAdminPayload(mixed $input): array {
    if (!is_array($input) || array_diff(array_keys($input),['year','code','series','reason','version'])) throw new InvalidArgumentException('Invalid numbering configuration.',422);
    if (!isset($input['reason']) || !is_string($input['reason'])) throw new InvalidArgumentException('A reason is required for numbering changes.',422);
    $out=['year'=>otNumYearInput($input['year']??null),'reason'=>otNumberingReason($input['reason']),'version'=>$input['version']??null,'series'=>[]];
    if ($out['version']!==null && (!is_string($out['version']) || !preg_match('/^[a-f0-9]{64}$/D',$out['version']))) throw new InvalidArgumentException('Invalid configuration version.',422);
    if (array_key_exists('code',$input)) {if (!is_string($input['code'])) throw new InvalidArgumentException('Invalid client code.',422); $out['code']=otNumberingCode($input['code']);}
    $series=$input['series']??[];
    if (!is_array($series) || array_diff(array_keys($series),OT_NUM_TYPES)) throw new InvalidArgumentException('Invalid document series.',422);
    foreach(OT_NUM_TYPES as $type) {
        if (!array_key_exists($type,$series)) continue;
        $p=$series[$type];
        if (!is_array($p) || !$p || array_diff(array_keys($p),['mode','rollover','next','expected_floor'])) throw new InvalidArgumentException('Invalid series changes.',422);
        if (array_key_exists('mode',$p) || array_key_exists('rollover',$p)) {
            if (!in_array($p['mode']??null,['standard','custom'],true) || !in_array($p['rollover']??null,['annual','continuous'],true)) throw new InvalidArgumentException('Invalid numbering mode or rollover.',422);
        }
        if (array_key_exists('next',$p)) $p['next']=otNumPositive($p['next'],'Next sequence');
        if (array_key_exists('expected_floor',$p)) {
            if (!isset($p['next']) || !is_int($p['expected_floor']) || $p['expected_floor']<0 || $p['expected_floor']>OT_NUMBERING_MAX) throw new InvalidArgumentException('Invalid sequence version.',422);
        }
        $out['series'][$type]=$p;
    }
    if (!isset($out['code']) && !$out['series']) throw new InvalidArgumentException('No numbering changes requested.',422);
    return $out;
}
// Must execute inside OtNumberingTransaction::run, including when called from client CRUD.
function otNumApplyClient(mysqli $db,OtNumberingTransaction $tx,int $actor,int $client,array $payload,bool $new=false): void {
    $access=appPermissionSnapshot($db,$actor);
    appRequirePermission($access,'document_numbering.view');
    $old=otNumConfiguration($db,$client,true);
    if (!$new && $payload['version']!==$old['version']) throw new RuntimeException('Numbering configuration changed. Reload it before saving.',409);
    if ($new && $payload['version']!==null) throw new InvalidArgumentException('Unexpected configuration version for new client.',422);
    if (isset($payload['code'])) $tx->setCode($actor,$client,$payload['code'],$payload['reason']);
    foreach($payload['series'] as $type=>$p) {
        if (isset($p['mode'])) $tx->configure($actor,$client,$type,$p['mode'],$p['rollover'],$payload['reason']);
        if (isset($p['next'])) $tx->advanceClient($actor,$client,$type,$payload['year'].'-01-01',$p['next'],$payload['reason'],$p['expected_floor']??null);
    }
}
function otNumApplyCompany(OtNumberingTransaction $tx,int $actor,array $payload): void {
    if (isset($payload['code']) || $payload['version']!==null) throw new InvalidArgumentException('Company numbering does not use client codes.',422);
    foreach($payload['series'] as $type=>$p) {
        if (!isset($p['next']) || array_diff(array_keys($p),['next','expected_floor'])) throw new InvalidArgumentException('Only the next shared sequence can be adjusted.',422);
        $tx->advanceCompany($actor,$type,$payload['year'].'-01-01',$p['next'],$payload['reason'],$p['expected_floor']??null);
    }
}
function otNumAdminError(Throwable $e, string $fallback='Numbering operation failed.'): void {
    $code=(int)$e->getCode();
    if (!in_array($code,[400,401,403,404,409,422,405],true)) {
        if (in_array($code,[1205,1213,1062],true)) {$code=409;$message='A concurrent update or duplicate was detected. Reload and try again.';}
        else {$code=500;$message=$fallback;error_log('Document numbering: '.$e->getMessage());}
    } else $message=$e->getMessage();
    http_response_code($code);echo json_encode(['status'=>'failed','message'=>$message]);
}
