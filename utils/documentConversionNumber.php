<?php
declare(strict_types=1);
require_once __DIR__.'/documentNumbering.php';
/** Preserve the complete reference after the source prefix, including client code/year. */
function otLinkedNumber(string $number,string $source,string $target): ?string {
    $prefix=otNumberingPrefix($source).'/';
    $number=strtoupper(trim($number));
    if (!str_starts_with($number,$prefix)||strlen($number)<=strlen($prefix)) return null;
    try {return otNumberingManualInput(otNumberingPrefix($target).'/'.substr($number,strlen($prefix)));}
    catch(InvalidArgumentException $e){return null;}
}
function otConversionNumber(OtNumberingTransaction $tx,int $actor,array $source,string $sourceType,string $target,string $date,array $data): string {
    $old=$source[$sourceType.'_number'];
    if (array_key_exists('expected_source_number',$data)&&$data['expected_source_number']!==$old) throw new RuntimeException('Source number changed. Reopen the conversion dialog.',409);
    $mode=$data['numbering_mode']??null;
    if ($mode!==null&&!in_array($mode,['automatic','manual','linked'],true)) throw new InvalidArgumentException('Invalid conversion numbering method.',422);
    $manual=$data['manual_document_number']??null;
    if ($mode==='automatic'&&$manual!==null) throw new InvalidArgumentException('Conflicting numbering options.',422);
    if ($mode==='manual'&&$manual===null) throw new InvalidArgumentException('Enter the destination document number.',422);
    if ($mode==='linked'&&$manual!==null) throw new InvalidArgumentException('Conflicting numbering options.',422);
    if ($mode!=='automatic'&&$manual===null) {
        $manual=otLinkedNumber($old,$sourceType,$target);
        if ($mode==='linked'&&$manual===null) throw new InvalidArgumentException('Source reference cannot be inherited. Enter a number or use automatic numbering.',422);
    }
    return $tx->allocate($actor,(int)$source['client_id'],$target,$date,$manual,($data['confirm_historical_number']??false)===true);
}
