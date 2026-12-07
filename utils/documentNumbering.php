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

function otNumberingAdvanceFloor(int $floor, int $requestedNext): int
{
    if ($requestedNext < otNumberingNext($floor) || $requestedNext > OT_NUMBERING_MAX) {
        throw new InvalidArgumentException('Next number cannot be lower than the current next number or exceed the sequence limit.', 422);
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

/** A manual entry is a full document number, not a new numbering profile.
 * Normalize only case and surrounding whitespace. Keep the canonical series format. */
function otNumberingManualInput(mixed $input): string
{
    if (!is_string($input) || strlen($input) > 100) throw new InvalidArgumentException('Enter a valid document number.',422);
    $number = strtoupper(trim($input));
    if (!preg_match('~\A[A-Z0-9/]{1,50}\z~', $number)) throw new InvalidArgumentException('Enter a document number using letters, digits and slashes only.',422);
    return $number;
}

/** Shared by the read-only availability check and the transactional allocator.
 * The caller must hold the series lock for allocations; the preview is advisory. */
function otNumberingValidateManual(mysqli $db, mixed $input, string $type, ?string $code, int $year, int $floor, bool $locked = false): array
{
    $number = otNumberingManualInput($input);
    $suffix = $locked ? ' FOR UPDATE' : '';
    // The ledger includes retired documents, even when the business row is gone.
    if (otNumRow($db, 'SELECT document_number FROM document_numbering_history WHERE document_number=?'.$suffix, [$number])) {
        throw new RuntimeException('This document number already exists or has previously been allocated. Choose another number.',409);
    }
    // Also check the live register defensively (e.g. an incomplete historical backfill).
    $table = match($type) { 'quotation'=>'quotations', 'proforma'=>'proforma_invoices', 'invoice'=>'invoices', default=>throw new InvalidArgumentException('Unsupported document type.',422) };
    $field = $type.'_number';
    if (otNumRow($db, "SELECT id FROM $table WHERE $field=?".$suffix, [$number])) {
        throw new RuntimeException('This document number already exists. Choose another number.',409);
    }
    $prefix = otNumberingPrefix($type).'/'.($code===null?'':otNumberingCode($code).'/').$year.'/';
    if (!preg_match('~\A'.preg_quote($prefix,'~').'([0-9]{3,10})\z~', $number, $matches)) {
        throw new InvalidArgumentException('Use the configured numbering format: '.$prefix.'001 (with your desired sequence).',422);
    }
    $sequence = (int)$matches[1];
    if ($sequence < 1 || $sequence > OT_NUMBERING_MAX || otNumberingFormat($type,$code,$year,$sequence)!==$number) {
        throw new InvalidArgumentException('Invalid sequence. Use at least three digits without unnecessary leading zeros, within the sequence limit.',422);
    }
    if ($sequence <= $floor) {
        throw new RuntimeException($floor>=OT_NUMBERING_MAX?'This document series is exhausted.':'This sequence has already been allocated or reserved. The minimum next number is '.otNumberingFormat($type,$code,$year,$floor+1).'.',409);
    }
    return ['number'=>$number,'sequence'=>$sequence,'skipped'=>$sequence-$floor-1];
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
            // Keep the old counter as well as the permanent floor. Legacy routes
            // continue writing the old table during the staged deployment.
            otNumQuery($this->db,'INSERT INTO document_number_sequences (doc_type,year,last_sequence) VALUES (?,?,0) ON DUPLICATE KEY UPDATE last_sequence=last_sequence',[$type,$period]);
            $legacy = (int)otNumRow($this->db,'SELECT last_sequence FROM document_number_sequences WHERE doc_type=? AND year=? FOR UPDATE',[$type,$period])['last_sequence'];
        }
        otNumQuery($this->db,'INSERT INTO document_numbering_sequences (scope_id,doc_type,period_year,last_sequence) VALUES (?,?,?,0) ON DUPLICATE KEY UPDATE last_sequence=last_sequence',[$scope,$type,$period]);
        $floor = (int)otNumRow($this->db,'SELECT last_sequence FROM document_numbering_sequences WHERE scope_id=? AND doc_type=? AND period_year=? FOR UPDATE',[$scope,$type,$period])['last_sequence'];
        // The ledger also protects issued slots if a counter is accidentally reset.
        $last = otNumRow($this->db,'SELECT sequence_no FROM document_numbering_history WHERE scope_id=? AND doc_type=? AND period_year=? ORDER BY sequence_no DESC LIMIT 1 FOR UPDATE',[$scope,$type,$period]);
        return max($legacy,$floor,(int)($last['sequence_no'] ?? 0));
    }
    private function writeFloor(int $scope,string $type,int $period,int $floor): void
    {
        otNumQuery($this->db,'UPDATE document_numbering_sequences SET last_sequence=? WHERE scope_id=? AND doc_type=? AND period_year=?',[$floor,$scope,$type,$period]);
        if ($scope === 0) otNumQuery($this->db,'UPDATE document_number_sequences SET last_sequence=? WHERE doc_type=? AND year=?',[$floor,$type,$period]);
    }

    /** Called only by authorized document-create/conversion routes after their
     * existing module/ownership validation; no numbering-admin grant required. */
    public function allocate(int $actor,int $client,string $type,string $issueDate,mixed $manualNumber = null): string
    {
        if ($actor <= 0) throw new InvalidArgumentException('Invalid allocation actor.',401);
        $year = otNumberingYear($issueDate);
        [$scope,$code,$period] = $this->series($client,$type,$year);
        $floor = $this->lockFloor($scope,$type,$period);
        if ($manualNumber !== null) {
            $manual = otNumberingValidateManual($this->db,$manualNumber,$type,$code,$year,$floor,true);
            $next = $manual['sequence'];
            $number = $manual['number'];
        } else {
            $next = otNumberingNext($floor);
            $number = otNumberingFormat($type,$code,$year,$next);
        }
        otNumQuery($this->db,'INSERT INTO document_numbering_history (document_number,doc_type,client_id,scope_id,client_code,issue_year,period_year,sequence_no,source,allocated_by) VALUES (?,?,?,?,?,?,?,?,\'allocated\',?)',[$number,$type,$client,$scope,$code,$year,$period,$next,$actor]);
        $this->writeFloor($scope,$type,$period,$next);
        if ($manualNumber !== null) {
            $this->audit($actor,$client,'manual_allocated',['type'=>$type,'number'=>$number,'scope_id'=>$scope,'period_year'=>$period,'before_floor'=>$floor,'after_floor'=>$next,'skipped'=>$next-$floor-1]);
        }
        return $number;
    }

    /** Advance an active custom series only. Shared company advances are explicit
     * and cannot be performed accidentally while editing an ordinary client. */
    public function advanceClient(int $actor,int $client,string $type,string $issueDate,int $next,string $reason): void
    {
        $reason = otNumberingReason($reason);
        $year = otNumberingYear($issueDate);
        [$scope,$code,$period] = $this->series($client,$type,$year);
        $this->permission($actor,'advance_sequence');
        if ($scope === 0) throw new RuntimeException('This client uses the shared company sequence. Use company numbering administration.',422);
        $this->advance($actor,$scope,$type,$period,$next,$reason);
    }
    public function advanceCompany(int $actor,string $type,string $issueDate,int $next,string $reason): void
    {
        otNumberingPrefix($type);
        $reason = otNumberingReason($reason);
        $this->permission($actor,'advance_sequence');
        $this->advance($actor,0,$type,otNumberingYear($issueDate),$next,$reason);
    }
    private function advance(int $actor,int $scope,string $type,int $period,int $next,string $reason): void
    {
        $old = $this->lockFloor($scope,$type,$period);
        $floor = otNumberingAdvanceFloor($old,$next);
        if ($floor === $old) return;
        $this->writeFloor($scope,$type,$period,$floor);
        $this->audit($actor,$scope === 0 ? null : $scope,'sequence_advanced',['type'=>$type,'period_year'=>$period,'before_next'=>$old+1,'after_next'=>$next,'reason'=>$reason]);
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
