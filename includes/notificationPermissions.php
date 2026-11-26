<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions.php';

/** SQL predicate for the notifications table. Only server-derived grants and IDs are used. */
function appNotificationVisibility(array $snapshot): string
{
    $id = (int) ($snapshot['user_id'] ?? 0);
    if ($id <= 0) return '0=1';
    $clauses = [];
    $models = [
        'Invoice' => ['invoices', "EXISTS (SELECT 1 FROM invoices n_i WHERE n_i.id = notifications.model_id AND n_i.created_by = {$id})"],
        'Quotation' => ['quotations', "EXISTS (SELECT 1 FROM quotations n_q WHERE n_q.id = notifications.model_id AND n_q.created_by = {$id})"],
        'ProformaInvoice' => ['proformas', "EXISTS (SELECT 1 FROM proforma_invoices n_p WHERE n_p.id = notifications.model_id AND n_p.created_by = {$id})"],
        'DeliveryNote' => ['delivery_notes', "EXISTS (SELECT 1 FROM delivery_notes n_d JOIN invoices n_di ON n_di.id = n_d.invoice_id WHERE n_d.id = notifications.model_id AND (n_d.created_by = {$id} OR n_di.created_by = {$id}))"],
    ];
    foreach ($models as $model => [$module, $owned]) {
        if (!appHasPermission($snapshot, $module . '.view')) continue;
        $scope = appHasPermission($snapshot, $module . '.view_all') ? '1=1' : $owned;
        if ($model === 'Invoice') {
            $special = ['payment.%'=>'payments', 'payment_link.%'=>'payment_links', 'credit_note.%'=>'credit_notes', 'refund.%'=>'credit_notes', 'receipt.%'=>'receipts'];
            foreach ($special as $pattern => $child) {
                if (!appHasPermission($snapshot, $child . '.view')) continue;
                $childScope = appHasPermission($snapshot, $child . '.view_all') ? '1=1' : $owned;
                $clauses[] = "(notifications.model_type = 'Invoice' AND notifications.type LIKE '{$pattern}' AND {$scope} AND {$childScope})";
            }
            $nonSpecial = implode(' AND ', array_map(static fn($pattern) => "notifications.type NOT LIKE '{$pattern}'", array_keys($special)));
            $clauses[] = "(notifications.model_type = 'Invoice' AND {$scope} AND {$nonSpecial})";
        } else {
            $clauses[] = "(notifications.model_type = '{$model}' AND {$scope})";
        }
    }
    if (appHasPermission($snapshot, 'products.view')) {
        $clauses[] = "(notifications.model_type = 'Product' AND notifications.type NOT LIKE 'stock.%' AND notifications.type <> 'product.bulk_imported')";
        if (appHasPermission($snapshot, 'products.view_low_stock')) $clauses[] = "(notifications.model_type = 'Product' AND notifications.type = 'stock.low')";
        if (appHasPermission($snapshot, 'inventory.view_movements')) $clauses[] = "(notifications.model_type = 'Product' AND notifications.type = 'stock.adjusted')";
        if (appHasPermission($snapshot, 'products.import')) $clauses[] = "(notifications.model_type = 'Product' AND notifications.type = 'product.bulk_imported')";
    }
    if (appHasPermission($snapshot, 'products.import')) $clauses[] = "(notifications.model_type IS NULL AND notifications.type = 'product.bulk_imported')";
    return $clauses ? '(' . implode(' OR ', $clauses) . ')' : '0=1';
}

/** Permission-driven fan-out: preserves the intent of legacy department broadcasts. */
function appNotificationBroadcastPermission(?string $model, string $type): ?array
{
    return match ($model) {
        'Invoice' => ['invoices.view', 'invoices.view_all'],
        'Quotation' => ['quotations.view', 'quotations.view_all'],
        'ProformaInvoice' => ['proformas.view', 'proformas.view_all'],
        'DeliveryNote' => ['delivery_notes.view', 'delivery_notes.view_all', 'delivery_notes.update_status'],
        'Product' => ['products.view', $type === 'product.bulk_imported' ? 'products.import' : ($type === 'stock.low' ? 'products.view_low_stock' : 'inventory.adjust_stock')],
        null => $type === 'product.bulk_imported' ? ['products.import'] : null,
        default => null,
    };
}

/** Check direct recipient access. Reuse the same model ownership rules as the API. */
function appNotificationRecipientCanView(mysqli $conn, array $access, ?string $model, ?int $modelId, string $type): bool
{
    if ($model === 'Product') {
        if (!appHasPermission($access, 'products.view')) return false;
        return match ($type) {
            'stock.low' => appHasPermission($access, 'products.view_low_stock'),
            'stock.adjusted' => appHasPermission($access, 'inventory.view_movements'),
            'product.bulk_imported' => appHasPermission($access, 'products.import'),
            default => !str_starts_with($type, 'stock.'),
        };
    }
    if ($model === null) return $type === 'product.bulk_imported' && appHasPermission($access, 'products.import');
    $map = [
        'Invoice' => ['invoices', 'SELECT created_by AS owner_id FROM invoices WHERE id = ?'],
        'Quotation' => ['quotations', 'SELECT created_by AS owner_id FROM quotations WHERE id = ?'],
        'ProformaInvoice' => ['proformas', 'SELECT created_by AS owner_id FROM proforma_invoices WHERE id = ?'],
        'DeliveryNote' => ['delivery_notes', 'SELECT d.created_by AS owner_id, i.created_by AS invoice_owner FROM delivery_notes d JOIN invoices i ON i.id = d.invoice_id WHERE d.id = ?'],
    ];
    if (!isset($map[$model])) return false;
    [$module, $sql] = $map[$model];
    if (!appHasPermission($access, $module . '.view')) return false;
    $child = null;
    if ($model === 'Invoice') {
        foreach (['payment.'=>'payments','payment_link.'=>'payment_links','credit_note.'=>'credit_notes','refund.'=>'credit_notes','receipt.'=>'receipts'] as $prefix => $candidate) {
            if (str_starts_with($type, $prefix)) { $child = $candidate; break; }
        }
        if ($child !== null && !appHasPermission($access, $child . '.view')) return false;
    }
    if (appHasPermission($access, $module . '.view_all') && ($child === null || appHasPermission($access, $child . '.view_all'))) return true;
    if (!$modelId) return false;
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $modelId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row && in_array((int) $access['user_id'], [(int) ($row['owner_id'] ?? 0), (int) ($row['invoice_owner'] ?? 0)], true);
}
