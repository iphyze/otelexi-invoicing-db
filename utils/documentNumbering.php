<?php
// Otelexi numbering foundation and document workflow integration.
// All writes must execute inside the transaction wrapper below.
declare(strict_types=1);
require_once __DIR__ . '/../includes/permissions.php';

const OT_NUMBERING_MAX = 2147483647;

function otNumberingPrefix(string $type): string
{
    return match ($type) {
        'quotation' => 'QUO', 'proforma' => 'PRO', 'invoice' => 'INV',
        default => throw new InvalidArgumentException('Unsupported document type.', 422),
    };
}

function otNumberingCode(string $code): string
{
    $code = strtoupper(trim($code));
    if (!preg_match('/\A[A-Z0-9]{1,12}\z/', $code)) {
        throw new InvalidArgumentException('Client code must contain 1–12 letters or digits only.', 422);
    }
    return $code;
}

function otNumberingYear(string $issueDate): int
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $issueDate);
    if (!$date || $date->format('Y-m-d') !== $issueDate) {
        throw new InvalidArgumentException('Invalid issue date.', 422);
    }
    $year = (int)$date->format('Y');
    if ($year < 1901 || $year > 2155) throw new InvalidArgumentException('Unsupported numbering year.', 422);
    return $year;
}

function otNumberingPeriod(string $rollover, int $year): int
{
    if ($year < 1901 || $year > 2155) throw new InvalidArgumentException('Unsupported numbering year.', 422);
    return match ($rollover) {
        'annual' => $year, 'continuous' => 0,
        default => throw new InvalidArgumentException('Invalid numbering rollover policy.', 422),
    };
}

function otNumberingFormat(string $type, ?string $code, int $year, int $sequence): string
{
    otNumberingPeriod('annual', $year);
    if ($sequence < 1 || $sequence > OT_NUMBERING_MAX) throw new InvalidArgumentException('Invalid document sequence.', 422);
    return otNumberingPrefix($type) . '/' . ($code === null ? '' : otNumberingCode($code) . '/')
        . $year . '/' . str_pad((string)$sequence, 3, '0', STR_PAD_LEFT);
}

function otNumberingNext(int $floor): int
{
    if ($floor < 0 || $floor >= OT_NUMBERING_MAX) throw new OverflowException('Document sequence exhausted or invalid.', 409);
    return $floor + 1;
}

// Legacy method name retained for compatibility; a cursor may now move either way.
function otNumberingAdvanceFloor(int $floor, int $requestedNext): int
{
    if ($requestedNext < 1 || $requestedNext > OT_NUMBERING_MAX) {
        throw new InvalidArgumentException('Next number must be a positive whole number within the supported range.', 422);
    }
    return $requestedNext - 1;
}

function otNumberingReason(string $reason): string
{
    $reason = trim($reason);
    if ($reason === '' || strlen($reason) > 2000) throw new InvalidArgumentException('A reason of 1–2000 bytes is required.', 422);
    return $reason;
}

// PHP >= 8.2 (mysqli::execute_query). Prepared parameters only.
function otNumQuery(mysqli $db, string $sql, array $params = []): mysqli_result|bool
{
    $result = $db->execute_query($sql, $params);
    if ($result === false) throw new RuntimeException('Numbering database operation failed.');
    return $result;
}
function otNumRow(mysqli $db, string $sql, array $params = []): ?array
{
    $result = otNumQuery($db, $sql, $params);
    if (!($result instanceof mysqli_result)) throw new RuntimeException('Numbering read failed.');
    try { return $result->fetch_assoc(); } finally { $result->free(); }
}

/** Flexible references use the existing 50-character ASCII ledger capacity.
 * The configured series is a suggestion, not a mandatory format. */
function otNumberingManualInput(mixed $input): string
{
    if (!is_string($input) || strlen($input) > 100) throw new InvalidArgumentException('Enter a valid document number.',422);
    $number = strtoupper(trim($input));
    if (!preg_match('~\A[A-Z0-9][A-Z0-9 /._-]{0,49}\z~', $number)) throw new InvalidArgumentException('Use 1–50 characters: letters, digits, spaces, slashes, dots, underscores or hyphens; start with a letter or digit.',422);
    return $number;
}
function otNumberingTable(string $type): string {
    return match($type){'quotation'=>'quotations','proforma'=>'proforma_invoices','invoice'=>'invoices',default=>throw new InvalidArgumentException('Unsupported document type.',422)};
}
/** A single existing company row serializes allocations across all three registers.
 * No new tables/columns. Use locking reads on writes, advisory reads on previews. */
function otNumberingLockReferences(mysqli $db): void {
    if (!otNumRow($db,'SELECT id FROM company_settings ORDER BY id LIMIT 1 FOR UPDATE')) throw new RuntimeException('Company settings missing; cannot safely allocate a document number.',409);
}
function otNumberingReferenceState(mysqli $db,string $number,bool $locked=false): array {
    $suffix=$locked?' FOR UPDATE':'';
    foreach (['quotation','proforma','invoice'] as $type) {
        $table=otNumberingTable($type); $field=$type.'_number';
        if (otNumRow($db,"SELECT id FROM $table WHERE $field=? LIMIT 1".$suffix,[$number])) return ['occupied'=>true,'historical'=>false];
    }
    $history=otNumRow($db,'SELECT document_number FROM document_numbering_history WHERE document_number=? LIMIT 1'.$suffix,[$number]);
    // Keep the old ledger immutable; flexible assignments need not consume a
    // unique legacy series slot. The existing audit log is their history.
    if (!$history) $history=otNumRow($db,"SELECT id FROM activity_log WHERE action IN ('document_numbering.flexible_allocated','document_numbering.number_changed') AND (BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(properties),properties,'{}'),'$.number'))=BINARY ? OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(properties),properties,'{}'),'$.before'))=BINARY ?) LIMIT 1".$suffix,[$number,$number]);
    return ['occupied'=>false,'historical'=>(bool)$history];
}
function otNumberingValidateManual(mysqli $db,mixed $input,string $type,?string $code,int $year,int $floor,bool $locked=false): array {
    $number=otNumberingManualInput($input);
    $state=otNumberingReferenceState($db,$number,$locked);
    if ($state['occupied']) throw new RuntimeException('This document number already exists. Choose another number.',409);
    $prefix=otNumberingPrefix($type).'/'.($code===null?'':otNumberingCode($code).'/').$year.'/';
    $sequence=null;
    if (preg_match('~\A'.preg_quote($prefix,'~').'([0-9]{3,10})\z~',$number,$m)) {
        $n=(int)$m[1];
        if($n>=1 && $n<=OT_NUMBERING_MAX && otNumberingFormat($type,$code,$year,$n)===$number) $sequence=$n;
    }
    return ['number'=>$number,'sequence'=>$sequence,'skipped'=>$sequence===null?0:max(0,$sequence-$floor-1),'historical'=>$state['historical']];
}
function otNumberingAvailableAutomatic(mysqli $db,string $type,?string $code,int $year,int $floor,int $scope,int $period,bool $locked=false): ?array {
    // The counters are adjustable cursors, not the permanent reservation ledger.
    // Fetch occupied ledger slots in one bounded indexed query. This also avoids
    // the unique-slot collision when an old client code or continuous year differs.
    if ($floor<0 || $floor>=OT_NUMBERING_MAX) return null;
    $end=min(OT_NUMBERING_MAX,$floor+10000);
    $slots=otNumQuery($db,'SELECT sequence_no FROM document_numbering_history WHERE scope_id=? AND doc_type=? AND period_year=? AND sequence_no>? AND sequence_no<=?'.($locked?' FOR UPDATE':''),[$scope,$type,$period,$floor,$end]);
    if (!($slots instanceof mysqli_result)) throw new RuntimeException('Numbering ledger read failed.');
    $reserved=[];
    try {while($row=$slots->fetch_assoc()) $reserved[(int)$row['sequence_no']]=true;} finally {$slots->free();}
    for ($n=$floor+1;$n<=$end;$n++) {
        if (isset($reserved[$n])) continue;
        $number=otNumberingFormat($type,$code,$year,$n);
        $state=otNumberingReferenceState($db,$number,$locked);
        if (!$state['occupied']&&!$state['historical']) return ['number'=>$number,'sequence'=>$n];
    }
    return null;
}

// The wrapper owns start/commit and prevents accidental autocommit allocations.
// Do not nest it or call it from an existing transaction; the context is valid
// only inside the callback.
final class OtNumberingTransaction
{
    private bool $active = true;
    // A second START TRANSACTION on MySQL implicitly commits the first.
    // Track numbering-owned connections before attempting any nested begin.
    private static ?WeakMap $owners = null;
    private function __construct(private mysqli $db) {}
    private function __clone() {}

    /** Callback receives a numbering context and uses the SAME connection for all
     * document header, item and audit writes. Callback MUST NOT commit or rollback.
     * No nested transactions. On any error the entire operation is rolled back. */
    public static function run(mysqli $db, callable $work): mixed
    {
        $tx = self::begin($db);
        try {
            $result = $work($tx);
            $tx->commit();
            return $result;
        } catch (Throwable $e) {
            $tx->rollback();
            throw $e;
        }
    }
    /** Explicit transaction ownership for existing route workflows. Do not nest.
     * All writes use the same connection. Catch Throwable and call rollback(). */
    public static function begin(mysqli $db): self
    {
        self::$owners ??= new WeakMap();
        if (isset(self::$owners[$db])) throw new LogicException('Nested numbering transactions are not allowed.');
        if (!$db->begin_transaction()) throw new RuntimeException('Cannot begin numbering transaction.');
        $tx = new self($db);
        self::$owners[$db] = true;
        return $tx;
    }
    public function commit(): void
    {
        $this->check();
        if (!$this->db->commit()) throw new RuntimeException('Cannot commit numbering transaction.');
        $this->release();
    }
    private function release(): void
    {
        $this->active = false;
        unset(self::$owners[$this->db]);
    }
    public function rollback(): void
    {
        if (!$this->active) return;
        try { $this->db->rollback(); } finally { $this->release(); }
    }

    private function check(): void
    {
        if (!$this->active || !isset(self::$owners[$this->db])) throw new LogicException('Numbering transaction has ended.');
    }
    private function lockClient(int $clientId): void
    {
        $this->check();
        if ($clientId <= 0 || !otNumRow($this->db, 'SELECT id FROM clients WHERE id=? FOR UPDATE', [$clientId])) {
            throw new RuntimeException('Client not found.', 404);
        }
    }
    private function permission(int $actor, string $key): void
    {
        $this->check();
        appRequirePermission(appPermissionSnapshot($this->db, $actor), 'document_numbering.' . $key);
    }
    private function audit(int $actor, ?int $client, string $action, array $data): void
    {
        otNumQuery($this->db, 'INSERT INTO activity_log (user_id,action,model_type,model_id,description,properties) VALUES (?,?,?,?,?,?)',
            [$actor, 'document_numbering.' . $action, 'DocumentNumbering', $client, 'Document numbering ' . $action, json_encode($data, JSON_THROW_ON_ERROR)]);
    }
    private function profile(int $client, string $type): ?array
    {
        return otNumRow($this->db, 'SELECT mode,rollover FROM document_numbering_profiles WHERE client_id=? AND doc_type=? FOR UPDATE', [$client,$type]);
    }
    private function currentCode(int $client): ?string
    {
        return otNumRow($this->db, 'SELECT code FROM document_numbering_codes WHERE current_client_id=? FOR UPDATE', [$client])['code'] ?? null;
    }

    /** Initial code requires configure; a later change requires change_code too.
     * Old codes remain permanently owned by the same client. */
    public function setCode(int $actor, int $client, string $code, string $reason): void
    {
        $code = otNumberingCode($code);
        $reason = otNumberingReason($reason);
        $this->lockClient($client);
        $this->permission($actor,'configure');
        $old = $this->currentCode($client);
        if ($old === $code) return;
        if ($old !== null) $this->permission($actor,'change_code');
        // Insert/reserve atomically under a unique code key; never transfer ownership.
        otNumQuery($this->db, 'INSERT INTO document_numbering_codes (code,client_id,is_current) VALUES (?,?,0) ON DUPLICATE KEY UPDATE code=code', [$code,$client]);
        $owner = otNumRow($this->db, 'SELECT client_id FROM document_numbering_codes WHERE code=? FOR UPDATE', [$code]);
        if ((int)($owner['client_id'] ?? 0) !== $client) throw new RuntimeException('Client code is already reserved.', 409);
        otNumQuery($this->db, 'UPDATE document_numbering_codes SET is_current=0 WHERE current_client_id=?', [$client]);
        otNumQuery($this->db, 'UPDATE document_numbering_codes SET is_current=1 WHERE code=? AND client_id=?', [$code,$client]);
        $this->audit($actor,$client,'code_changed',['before'=>$old,'after'=>$code,'reason'=>$reason]);
    }

    /** Switching modes never removes a counter. Rollover becomes fixed when the
     * client-specific profile is first enabled (avoid ambiguous policy resets). */
    public function configure(int $actor, int $client, string $type, string $mode, string $rollover, string $reason): void
    {
        otNumberingPrefix($type);
        if (!in_array($rollover,['annual','continuous'],true)) throw new InvalidArgumentException('Invalid numbering rollover policy.',422);
        if (!in_array($mode,['standard','custom'],true)) throw new InvalidArgumentException('Invalid numbering mode.',422);
        $reason = otNumberingReason($reason);
        $this->lockClient($client);
        $this->permission($actor,'configure');
        $old = $this->profile($client,$type);
        if ($old === null && $mode === 'standard') return;
        if ($old !== null && $old['rollover'] !== $rollover) throw new RuntimeException('Rollover policy cannot change after client-specific numbering is configured.',409);
        if ($mode === 'custom' && $this->currentCode($client) === null) throw new RuntimeException('Configure a client reference code first.',422);
        if ($old !== null && $old['mode'] === $mode) return;
        otNumQuery($this->db,'INSERT INTO document_numbering_profiles (client_id,doc_type,mode,rollover) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode)',[$client,$type,$mode,$rollover]);
        $this->audit($actor,$client,'configured',['type'=>$type,'before'=>$old,'after'=>['mode'=>$mode,'rollover'=>$rollover],'reason'=>$reason]);
    }

    /** Resolve the effective series under the client row lock. */
    private function series(int $client, string $type, int $year): array
    {
        otNumberingPrefix($type);
        $this->lockClient($client);
        $p = $this->profile($client,$type);
        if (($p['mode'] ?? 'standard') === 'standard') return [0,null,$year];
        $code = $this->currentCode($client);
        if ($code === null) throw new RuntimeException('Client-specific numbering has no valid code.');
        return [$client,$code,otNumberingPeriod($p['rollover'],$year)];
    }

    private function lockFloor(int $scope, string $type, int $period): int
    {
        $this->check();
        $legacy = 0;
        if ($scope === 0) {
            // Keep both standard cursors in sync. Historical reservations are checked separately.
            otNumQuery($this->db,'INSERT INTO document_number_sequences (doc_type,year,last_sequence) VALUES (?,?,0) ON DUPLICATE KEY UPDATE last_sequence=last_sequence',[$type,$period]);
            $legacy = (int)otNumRow($this->db,'SELECT last_sequence FROM document_number_sequences WHERE doc_type=? AND year=? FOR UPDATE',[$type,$period])['last_sequence'];
        }
        otNumQuery($this->db,'INSERT INTO document_numbering_sequences (scope_id,doc_type,period_year,last_sequence) VALUES (?,?,?,0) ON DUPLICATE KEY UPDATE last_sequence=last_sequence',[$scope,$type,$period]);
        $floor = (int)otNumRow($this->db,'SELECT last_sequence FROM document_numbering_sequences WHERE scope_id=? AND doc_type=? AND period_year=? FOR UPDATE',[$scope,$type,$period])['last_sequence'];
        return max($legacy,$floor);
    }
    private function writeFloor(int $scope,string $type,int $period,int $floor): void
    {
        otNumQuery($this->db,'UPDATE document_numbering_sequences SET last_sequence=? WHERE scope_id=? AND doc_type=? AND period_year=?',[$floor,$scope,$type,$period]);
        if ($scope === 0) otNumQuery($this->db,'UPDATE document_number_sequences SET last_sequence=? WHERE doc_type=? AND year=?',[$floor,$type,$period]);
    }

    /** Called only by authorized document-create/conversion routes after their
     * existing module/ownership validation; no numbering-admin grant required. */
    public function allocate(int $actor,int $client,string $type,string $issueDate,mixed $manualNumber = null,bool $confirmHistorical=false): string
    {
        if ($actor <= 0) throw new InvalidArgumentException('Invalid allocation actor.',401);
        $year = otNumberingYear($issueDate);
        [$scope,$code,$period] = $this->series($client,$type,$year);
        otNumberingLockReferences($this->db);
        $floor = $this->lockFloor($scope,$type,$period);
        if ($manualNumber !== null) {
            $manual = otNumberingValidateManual($this->db,$manualNumber,$type,$code,$year,$floor,true);
            if ($manual['historical']) {
                $this->permission($actor,'advance_sequence');
                if (!$confirmHistorical) throw new RuntimeException('This number has historical use. Confirm reuse before saving.',409);
            }
            $number=$manual['number'];
            $next=max($floor,$manual['sequence']??0);
            if ($next>$floor) $this->writeFloor($scope,$type,$period,$next);
            $this->audit($actor,$scope===0?null:$client,'flexible_allocated',['type'=>$type,'number'=>$number,'client_id'=>$client,'scope_id'=>$scope,'period_year'=>$period,'before_floor'=>$floor,'after_floor'=>$next,'historical_reuse'=>$manual['historical']]);
            return $number;
        }
        $candidate=otNumberingAvailableAutomatic($this->db,$type,$code,$year,$floor,$scope,$period,true);
        if (!$candidate) throw new RuntimeException('No automatic number available in the next 10,000 sequence positions. Enter a manual number or adjust the starting point.',409);
        $next=$candidate['sequence']; $number=$candidate['number'];
        otNumQuery($this->db,"INSERT INTO document_numbering_history (document_number,doc_type,client_id,scope_id,client_code,issue_year,period_year,sequence_no,source,allocated_by) VALUES (?,?,?,?,?,?,?,?,'allocated',?)",[$number,$type,$client,$scope,$code,$year,$period,$next,$actor]);
        $this->writeFloor($scope,$type,$period,$next);
        return $number;
    }

    /** Adjust an active custom series only. Shared company adjustments are explicit
     * and cannot be performed accidentally while editing an ordinary client. */
    public function advanceClient(int $actor,int $client,string $type,string $issueDate,int $next,string $reason,?int $expectedFloor=null): void
    {
        $reason = otNumberingReason($reason);
        $year = otNumberingYear($issueDate);
        [$scope,$code,$period] = $this->series($client,$type,$year);
        $this->permission($actor,'advance_sequence');
        if ($scope === 0) throw new RuntimeException('This client uses the shared company sequence. Use company numbering administration.',422);
        $this->advance($actor,$scope,$type,$period,$next,$reason,$expectedFloor);
    }
    public function advanceCompany(int $actor,string $type,string $issueDate,int $next,string $reason,?int $expectedFloor=null): void
    {
        otNumberingPrefix($type);
        $reason = otNumberingReason($reason);
        $this->permission($actor,'advance_sequence');
        $this->advance($actor,0,$type,otNumberingYear($issueDate),$next,$reason,$expectedFloor);
    }
    private function advance(int $actor,int $scope,string $type,int $period,int $next,string $reason,?int $expectedFloor): void
    {
        otNumberingLockReferences($this->db);
        $old = $this->lockFloor($scope,$type,$period);
        if ($expectedFloor!==null && $expectedFloor!==$old) throw new RuntimeException('The automatic sequence changed. Refresh numbering settings before saving.',409);
        $floor = otNumberingAdvanceFloor($old,$next);
        if ($floor === $old) return;
        $this->writeFloor($scope,$type,$period,$floor);
        $this->audit($actor,$scope === 0 ? null : $scope,$floor<$old?'sequence_repositioned':'sequence_advanced',['type'=>$type,'period_year'=>$period,'before_next'=>$old<OT_NUMBERING_MAX?$old+1:null,'after_next'=>$next,'reason'=>$reason]);
    }
}

/** Preserve the original number on draft edits, including reopened documents. */
function otNumberingGuardEdit(array $existing, array $changes, string $type): void
{
    $prefix = otNumberingPrefix($type);
    $field = $type . '_number';
    $number = (string)$existing[$field];
    if (array_key_exists($field, $changes) && $changes[$field] !== $number) {
        throw new RuntimeException('An allocated document number cannot be changed.',409);
    }
    if (preg_match('~^' . $prefix . '/[A-Z0-9]{1,12}/[0-9]{4}/[0-9]+$~D', $number)
        && array_key_exists('client_id', $changes) && (int)$changes['client_id'] !== (int)$existing['client_id']) {
        throw new RuntimeException('A client-specific document cannot change client. Create a replacement document instead.',409);
    }
    if (array_key_exists('issue_date', $changes)) {
        if (!is_string($changes['issue_date'])) throw new InvalidArgumentException('Invalid issue date.',422);
        if (otNumberingYear(trim($changes['issue_date'])) !== otNumberingYear((string)$existing['issue_date'])) {
            throw new RuntimeException('The issue year cannot change after a document number has been allocated. Create a replacement document instead.',409);
        }
    }
}
