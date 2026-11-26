<?php
// Atomic document rollback. Never use a global reset or disable foreign keys.
declare(strict_types=1);

function docDeleteSpec(string $kind): array {
    return match ($kind) {
        'invoice' => ['invoices', 'invoices', 'invoice_number', 'Invoice'],
        'proforma' => ['proforma_invoices', 'proformas', 'proforma_number', 'ProformaInvoice'],
        'quotation' => ['quotations', 'quotations', 'quotation_number', 'Quotation'],
        default => throw new InvalidArgumentException('Unknown document type'),
    };
}

function docDeleteIds(mixed $value): array {
    if (!is_array($value) || !$value || count($value) > 100) throw new Exception('Select between 1 and 100 documents.', 422);
    $ids = [];
    foreach ($value as $id) {
        if ((!is_int($id) && (!is_string($id) || !ctype_digit($id))) || (int)$id < 1 || (int)$id > 2147483647) {
            throw new Exception('Invalid document ID.', 422);
        }
        $ids[(int)$id] = (int)$id;
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
}

// All identifiers in SQL are fixed by the server, never supplied by the client.
function docDeleteQuery(mysqli $db, string $sql, string $types = '', array $args = []): array|int {
    $stmt = $db->prepare($sql);
    try {
        if ($types !== '') $stmt->bind_param($types, ...$args);
        $stmt->execute();
        if ($stmt->field_count) return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        return $stmt->affected_rows;
    } finally { $stmt->close(); }
}

// Stock ledger quantities are decimal(15,2). Work in hundredths, not floats.
function docDeleteUnits(mixed $value): int {
    $text = (string)$value;
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $text, $m)) throw new Exception('Unexpected stock quantity; reconcile inventory before deleting.', 409);
    return ($m[1] === '-' ? -1 : 1) * ((int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0'));
}
function docDeleteDecimal(int $units): string {
    return ($units < 0 ? '-' : '') . intdiv(abs($units), 100) . '.' . str_pad((string)(abs($units) % 100), 2, '0', STR_PAD_LEFT);
}
function docDeleteStockDelta(array $movements): array {
    $delta = [];
    foreach ($movements as $m) {
        $qty = docDeleteUnits($m['quantity']);
        if ($qty <= 0 || !in_array($m['movement_type'], ['in', 'out'], true)) throw new Exception('Unexpected invoice stock movement; reconcile inventory before deleting.', 409);
        $pid = (int)$m['product_id'];
        $delta[$pid] = ($delta[$pid] ?? 0) + ($m['movement_type'] === 'out' ? $qty : -$qty);
    }
    ksort($delta, SORT_NUMERIC);
    return $delta;
}
function docDeletePreviousStatus(array $logs, string $sourceKind, string $sourceNumber, string $childKind, string $childNumber): ?string {
    $allowed = $sourceKind === 'quotation' ? 'draft|sent|accepted' : 'draft|sent|approved';
    $pattern = '~ converted ' . preg_quote($sourceKind . ' ' . $sourceNumber, '~') . ' from (' . $allowed . ') to ' . preg_quote($childKind . ' ' . $childNumber, '~') . ' for ~';
    foreach ($logs as $log) if (preg_match($pattern, (string)$log['description'], $matches)) return $matches[1];
    return null;
}

// Preserve the exact prior header, line items and mail history for audit before
// a destructive rollback. The snapshot does not include public link tokens.
function docDeleteDocumentSnapshot(mysqli $db, string $kind, array $row): array {
    $tables = ['invoice'=>'invoice_items','proforma'=>'proforma_items','quotation'=>'quotation_items'];
    $id = (int)$row['id'];
    return ['header'=>$row, 'items'=>docDeleteQuery($db, 'SELECT * FROM '.$tables[$kind].' WHERE '.$kind.'_id = ? ORDER BY id FOR UPDATE', 'i', [$id]),
        'email_history'=>docDeleteQuery($db, 'SELECT * FROM document_email_logs WHERE document_type = ? AND document_id = ? ORDER BY id FOR UPDATE', 'si', [$kind,$id])];
}

function docDeleteOperationalLinks(mysqli $db, string $kind, string $model, int $id): void {
    docDeleteQuery($db, 'DELETE FROM notifications WHERE model_type = ? AND model_id = ?', 'si', [$model, $id]);
    docDeleteQuery($db, 'DELETE FROM document_email_logs WHERE document_type = ? AND document_id = ?', 'si', [$kind, $id]);
}

function docDeleteRestoreSource(mysqli $db, string $kind, int $id, string $childKind, string $childNumber, array $deleting): ?array {
    if (!$id || isset($deleting[$kind . ':' . $id])) return null;
    [$table, , $numberCol, $model] = docDeleteSpec($kind);
    $source = docDeleteQuery($db, "SELECT id, status, $numberCol FROM $table WHERE id = ? FOR UPDATE", 'i', [$id])[0] ?? null;
    if (!$source || $source['status'] !== 'converted') return null;
    if ($kind === 'quotation') {
        if (docDeleteQuery($db, 'SELECT id FROM proforma_invoices WHERE quotation_id = ? FOR UPDATE', 'i', [$id]) || docDeleteQuery($db, 'SELECT id FROM invoices WHERE quotation_id = ? FOR UPDATE', 'i', [$id])) return null;
    } elseif (docDeleteQuery($db, 'SELECT id FROM invoices WHERE proforma_id = ? FOR UPDATE', 'i', [$id])) return null;
    $action = $kind . '.converted_to_' . $childKind;
    $logs = docDeleteQuery($db, 'SELECT description FROM activity_log WHERE action = ? AND model_type = ? AND model_id = ? ORDER BY id DESC', 'ssi', [$action, $model, $id]);
    $prior = docDeletePreviousStatus($logs, $kind, $source[$numberCol], $childKind, $childNumber);
    if ($prior === null) throw new Exception('The source document’s pre-conversion status is missing from its audit history. Reconcile the source document before deleting.', 409);
    docDeleteQuery($db, "UPDATE $table SET status = ? WHERE id = ? AND status = 'converted'", 'si', [$prior, $id]);
    return ['type' => $kind, 'id' => $id, 'number' => $source[$numberCol], 'status' => $prior];
}

function docDeleteInvoiceEffects(mysqli $db, array $invoice): array {
    $id = (int)$invoice['id'];
    // Lock all dependency rows while the invoice row is exclusively locked.
    $links = docDeleteQuery($db, 'SELECT id, provider, reference, status, authorization_url, provider_reference FROM payment_links WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    foreach ($links as $link) {
        // Cancelling a local Paystack link does not invalidate an externally issued checkout.
        if ($link['provider'] === 'paystack' && $link['status'] !== 'paid') {
            throw new Exception('This invoice has a Paystack checkout that may still accept payment. Reconcile or close the external checkout before requesting an invoice rollback.', 409);
        }
    }
    $payments = docDeleteQuery($db, 'SELECT * FROM payments WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $receipts = docDeleteQuery($db, 'SELECT id, receipt_number, payment_id FROM payment_receipts WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $credits = docDeleteQuery($db, 'SELECT * FROM credit_notes WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $refunds = docDeleteQuery($db, 'SELECT * FROM refunds WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $deliveries = docDeleteQuery($db, 'SELECT id, delivery_note_number, status FROM delivery_notes WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $items = docDeleteQuery($db, 'SELECT product_id, quantity FROM invoice_items WHERE invoice_id = ? FOR UPDATE', 'i', [$id]);
    $movements = docDeleteQuery($db, "SELECT id, product_id, movement_type, quantity, reference_type, reference_id FROM stock_movements WHERE reference_type IN ('invoice','invoice_reversal') AND reference_id = ? FOR UPDATE", 'i', [$id]);
    $creditMovements = [];
    foreach ($credits as $credit) {
        $creditMoves = docDeleteQuery($db, "SELECT id, product_id, movement_type, quantity, reference_type, reference_id FROM stock_movements WHERE reference_type = 'credit_note' AND reference_id = ? FOR UPDATE", 'i', [(int)$credit['id']]);
        if ($credit['stock_restored_at'] && !$creditMoves && array_filter($items, fn($i) => $i['product_id'] !== null)) throw new Exception('Missing credit-note stock history. Reconcile inventory before deleting.', 409);
        $creditMovements[(int)$credit['id']] = $creditMoves;
        $movements = array_merge($movements, $creditMoves);
    }
    $expected = [];
    foreach ($items as $item) if ($item['product_id'] !== null) {
        $pid = (int)$item['product_id'];
        $expected[$pid] = ($expected[$pid] ?? 0) + docDeleteUnits($item['quantity']);
    }
    $out = [];
    foreach ($movements as $m) if ($m['reference_type'] === 'invoice' && $m['movement_type'] === 'out') {
        $pid = (int)$m['product_id'];
        $out[$pid] = ($out[$pid] ?? 0) + docDeleteUnits($m['quantity']);
    }
    ksort($expected); ksort($out);
    if (($out || (int)$invoice['stock_deducted'] === 1 || $invoice['approved_by'] !== null || in_array($invoice['status'], ['sent','partial','paid','overdue','credited','reversed','cancelled'], true)) && $expected !== $out) {
        throw new Exception('Invoice stock deductions do not match its item history. Reconcile inventory before deleting.', 409);
    }
    // A recorded cancellation/reversal must have its corresponding return movements.
    // A full credit note that says stock was restored must also have a complete return.
    $returns = [];
    foreach ($movements as $m) if (in_array($m['reference_type'], ['invoice', 'invoice_reversal'], true) && $m['movement_type'] === 'in') {
        $pid = (int)$m['product_id'];
        $returns[$pid] = ($returns[$pid] ?? 0) + docDeleteUnits($m['quantity']);
    }
    ksort($returns);
    if (in_array($invoice['status'], ['reversed','cancelled'], true) && $returns !== $out) {
        throw new Exception('Invoice stock-return history is incomplete. Reconcile inventory before deleting.', 409);
    }
    foreach ($credits as $credit) {
        $returned = docDeleteStockDelta($creditMovements[(int)$credit['id']]);
        $expectedReturn = $credit['stock_restored_at'] ? array_map(fn($q) => -$q, $out) : [];
        if ($returned !== $expectedReturn) throw new Exception('Credit-note stock-return history is inconsistent. Reconcile inventory before deleting.', 409);
    }
    $stock = [];
    foreach (docDeleteStockDelta($movements) as $pid => $delta) {
        if (!$delta) continue;
        $product = docDeleteQuery($db, 'SELECT stock_quantity FROM products WHERE id = ? FOR UPDATE', 'i', [$pid])[0] ?? null;
        if (!$product) throw new Exception('A stock product is missing. Reconcile inventory before deleting.', 409);
        // Do not overwrite a later physical count with a speculative historical reversal.
        $first = min(array_column(array_filter($movements, fn($m) => (int)$m['product_id'] === $pid), 'id'));
        $counts = docDeleteQuery($db, "SELECT sm.id FROM stock_movements sm JOIN stock_adjustments sa ON sm.reference_type = 'stock_adjustment' AND sm.reference_id = sa.id WHERE sm.product_id = ? AND sm.id > ? AND sa.adjustment_type = 'set' LIMIT 1 FOR UPDATE", 'ii', [$pid, $first]);
        if ($counts) throw new Exception('A later absolute stock count exists for an affected product. Reconcile inventory before deleting.', 409);
        $before = docDeleteUnits($product['stock_quantity']);
        $after = $before + $delta;
        if ($after < 0 || $after > 9999999999) throw new Exception('Stock rollback would produce an invalid available balance. Reconcile inventory before deleting.', 409);
        docDeleteQuery($db, 'UPDATE products SET stock_quantity = ? WHERE id = ?', 'si', [docDeleteDecimal($after), $pid]);
        $stock[] = ['product_id' => $pid, 'before' => docDeleteDecimal($before), 'delta' => docDeleteDecimal($delta), 'after' => docDeleteDecimal($after)];
    }
    // Remove FK children before their parents. Never delete unrelated rows by numeric ID alone.
    foreach ($movements as $m) docDeleteQuery($db, 'DELETE FROM stock_movements WHERE id = ?', 'i', [(int)$m['id']]);
    foreach ($receipts as $r) docDeleteOperationalLinks($db, 'receipt', 'Receipt', (int)$r['id']);
    foreach ($credits as $r) docDeleteOperationalLinks($db, 'credit_note', 'CreditNote', (int)$r['id']);
    foreach ($deliveries as $r) docDeleteOperationalLinks($db, 'delivery_note', 'DeliveryNote', (int)$r['id']);
    foreach (['Payment' => $payments, 'Refund' => $refunds, 'PaymentLink' => $links] as $model => $rows) {
        foreach ($rows as $r) docDeleteQuery($db, 'DELETE FROM notifications WHERE model_type = ? AND model_id = ?', 'si', [$model, (int)$r['id']]);
    }
    foreach (['payment_links', 'customer_portal_links', 'payment_receipts', 'refunds', 'credit_notes', 'payments', 'delivery_notes', 'invoice_reminder_logs'] as $table) {
        docDeleteQuery($db, "DELETE FROM $table WHERE invoice_id = ?", 'i', [$id]);
    }
    // Exclude payment checkout URLs and tokens from the permanent audit snapshot.
    $safeLinks = array_map(fn($r) => array_intersect_key($r, array_flip(['id','provider','reference','status'])), $links);
    return ['stock' => $stock, 'removed_stock_movements' => $movements, 'payments' => $payments, 'receipts' => $receipts, 'credit_notes' => $credits, 'refunds' => $refunds, 'delivery_notes' => $deliveries, 'payment_links' => $safeLinks];
}

function docDeleteOne(mysqli $db, array $access, int $actor, string $kind, int $id, array &$deleting, array &$counts): void {
    [$table, $module, $numberCol, $model] = docDeleteSpec($kind);
    $key = $kind . ':' . $id;
    if (isset($deleting[$key])) return;
    appRequirePermission($access, $module . '.delete');
    $row = docDeleteQuery($db, "SELECT * FROM $table WHERE id = ? FOR UPDATE", 'i', [$id])[0] ?? null;
    if (!$row) throw new Exception('A selected document no longer exists. Refresh and try again.', 404);
    appRequireRecordScope($access, $module, (int)$row['created_by']);
    $deleting[$key] = true;
    $before = docDeleteDocumentSnapshot($db,$kind,$row);
    $effects = [];
    // A converted parent owns its downstream documents. Deleting it requires
    // deletion permission and record scope for each descendant as well.
    if ($kind === 'quotation') {
        foreach (docDeleteQuery($db, 'SELECT id FROM proforma_invoices WHERE quotation_id = ? ORDER BY id FOR UPDATE', 'i', [$id]) as $child) {
            docDeleteOne($db, $access, $actor, 'proforma', (int)$child['id'], $deleting, $counts);
        }
        foreach (docDeleteQuery($db, 'SELECT id FROM invoices WHERE quotation_id = ? ORDER BY id FOR UPDATE', 'i', [$id]) as $child) {
            docDeleteOne($db, $access, $actor, 'invoice', (int)$child['id'], $deleting, $counts);
        }
    } elseif ($kind === 'proforma') {
        foreach (docDeleteQuery($db, 'SELECT id FROM invoices WHERE proforma_id = ? ORDER BY id FOR UPDATE', 'i', [$id]) as $child) {
            docDeleteOne($db, $access, $actor, 'invoice', (int)$child['id'], $deleting, $counts);
        }
    } else {
        $effects = docDeleteInvoiceEffects($db, $row);
    }
    docDeleteOperationalLinks($db, $kind, $model, $id);
    if (docDeleteQuery($db, "DELETE FROM $table WHERE id = ?", 'i', [$id]) !== 1) throw new Exception('Document deletion failed.', 409);
    // Restore only the direct surviving source. Invoice quotation_id is lineage
    // when proforma_id exists: do not reopen the quotation in that case.
    $restored = null;
    if ($kind === 'invoice' && !empty($row['proforma_id'])) {
        $restored = docDeleteRestoreSource($db, 'proforma', (int)$row['proforma_id'], 'invoice', $row[$numberCol], $deleting);
    } elseif ($kind !== 'quotation' && !empty($row['quotation_id'])) {
        $restored = docDeleteRestoreSource($db, 'quotation', (int)$row['quotation_id'], $kind, $row[$numberCol], $deleting);
    }
    $counts[$kind] = ($counts[$kind] ?? 0) + 1;
    // Keep issued numbers and historical audit/mail/webhook records. Audit is part of this transaction.
    $properties = json_encode(['document' => array_intersect_key($row, array_flip(['id',$numberCol,'status','client_id','created_by','currency','total_amount','amount_paid','credited_amount','refunded_amount','quotation_id','proforma_id'])), 'before' => $before, 'effects' => $effects, 'restored_source' => $restored], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    $description = 'Permanently deleted ' . $row[$numberCol] . ' (was ' . $row['status'] . ') and rolled back its local dependencies. External payments, deliveries and emails are not reversed.';
    docDeleteQuery($db, 'INSERT INTO activity_log (user_id, action, model_type, model_id, description, properties, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)', 'ississs', [$actor, $kind . '.deleted', $model, $id, $description, $properties, $_SERVER['REMOTE_ADDR'] ?? null]);
}

function docDeleteRequest(mysqli $db, string $kind, string $idField): void {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'DELETE') throw new Exception('Method not allowed.', 405);
        $user = authenticateUser();
        $access = appPermissionSnapshot($db, (int)$user['id']);
        appRequirePermission($access, docDeleteSpec($kind)[1] . '.delete');
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body) || ($body['confirmRollback'] ?? false) !== true) throw new Exception('Confirm the permanent document rollback before continuing.', 422);
        $ids = docDeleteIds($body[$idField] ?? null);
        $db->begin_transaction();
        try {
            $deleting = []; $counts = [];
            foreach ($ids as $id) docDeleteOne($db, $access, (int)$user['id'], $kind, $id, $deleting, $counts);
            $db->commit();
        } catch (Throwable $e) { $db->rollback(); throw $e; }
        echo json_encode(['status' => 'success', 'message' => 'Documents deleted and local dependencies rolled back.', 'meta' => ['deleted_count' => count($ids), 'documents_deleted' => $counts]]);
    } catch (Throwable $e) {
        $code = (int)$e->getCode();
        if ($e instanceof mysqli_sql_exception && in_array($code, [1205,1213], true)) { $code = 409; $message = 'A concurrent transaction changed the document. Refresh and try again.'; }
        else { $code = in_array($code, [400,401,403,404,405,409,422,429], true) ? $code : 500; $message = $code === 500 ? 'Document rollback failed. No changes were committed.' : $e->getMessage(); }
        error_log('Document deletion: ' . $e->getMessage());
        http_response_code($code);
        echo json_encode(['status' => 'failed', 'message' => $message]);
    }
}
