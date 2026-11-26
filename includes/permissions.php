<?php
// Effective permission foundation and record-scope helpers.
declare(strict_types=1);

/**
 * Resolve the effective permissions from the database for an authenticated user ID.
 * Never trust the role or permission list from a request, cookie or JWT.
 * A profile row selects explicit grants, including an empty set. No super-admin bypass.
 * Database errors are propagated, never treated as a reason to fall back to role grants.
 */
function appPermissionSnapshot(mysqli $conn, int $userId): array
{
    if ($userId <= 0) {
        throw new Exception('Authentication is required.', 401);
    }

    $stmt = $conn->prepare(
        <<<'SQL'
        SELECT u.id AS user_id, u.role,
                CASE WHEN pp.user_id IS NULL THEN 'role_template' ELSE 'custom' END AS permission_source,
                p.permission_key
         FROM users u
         LEFT JOIN app_user_permission_profiles pp ON pp.user_id = u.id
         LEFT JOIN app_role_permissions rp ON pp.user_id IS NULL AND rp.role = u.role
         LEFT JOIN app_user_permissions up ON pp.user_id IS NOT NULL AND up.user_id = u.id
         LEFT JOIN app_permissions p ON p.permission_key = COALESCE(up.permission_key, rp.permission_key)
         WHERE u.id = ? AND u.is_active = 1
         ORDER BY p.permission_key
        SQL
    );
    if (!$stmt) {
        throw new RuntimeException('Permission query could not be prepared.');
    }
    try {
        if (!$stmt->bind_param('i', $userId) || !$stmt->execute()) {
            throw new RuntimeException('Permission query failed.');
        }
        $result = $stmt->get_result();
        if (!$result) {
            throw new RuntimeException('Permission query did not return a result.');
        }
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
        return appPermissionSnapshotFromRows($rows);
    } finally {
        $stmt->close();
    }
}

/** Internal helper; rows must originate from the trusted database query above. */
function appPermissionSnapshotFromRows(array $rows): array
{
    if ($rows === []) {
        throw new Exception('Your account is unavailable.', 403);
    }
    $first = $rows[0];
    $source = $first['permission_source'] ?? '';
    if (!in_array($source, ['role_template', 'custom'], true)) {
        throw new RuntimeException('Invalid permission source.');
    }
    $keys = [];
    foreach ($rows as $row) {
        if (($row['permission_source'] ?? null) !== $source || (int) $row['user_id'] !== (int) $first['user_id']) {
            throw new RuntimeException('Inconsistent permission query result.');
        }
        if (is_string($row['permission_key'] ?? null) && $row['permission_key'] !== '') {
            $keys[] = $row['permission_key'];
        }
    }
    $keys = array_values(array_unique($keys));
    sort($keys, SORT_STRING);
    return [
        'user_id' => (int) $first['user_id'],
        'role' => (string) $first['role'],
        'source' => $source,
        'permissions' => $keys,
    ];
}

/** Pass a server-resolved snapshot only. Missing or unknown keys are denied. */
function appHasPermission(array $snapshot, string $permission): bool
{
    return $permission !== '' && is_array($snapshot['permissions'] ?? null)
        && in_array($permission, $snapshot['permissions'], true);
}

function appRequirePermission(array $snapshot, string $permission, string $message = 'You do not have permission to perform this action.'): void
{
    if (!appHasPermission($snapshot, $permission)) {
        throw new Exception($message, 403);
    }
}

/** For owned-record modules only. Operation access AND ownership/all-record access are required.
 * $ownerId must be resolved server-side using the module's existing ownership rules.
 */
function appHasRecordPermission(array $snapshot, string $operation, string $allRecordsPermission, ?int $ownerId): bool
{
    if (!appHasPermission($snapshot, $operation)) {
        return false;
    }
    return appHasPermission($snapshot, $allRecordsPermission)
        || ($ownerId !== null && $ownerId > 0 && $ownerId === (int) ($snapshot['user_id'] ?? 0));
}


/** A scope grant does not grant an operation; callers must first check the action. */
function appRequireRecordScope(array $snapshot, string $module, int ...$ownerIds): void
{
    if (appHasPermission($snapshot, $module . '.view_all')) return;
    $actorId = (int) ($snapshot['user_id'] ?? 0);
    if ($actorId > 0 && in_array($actorId, $ownerIds, true)) return;
    throw new Exception('You do not have permission to access this record.', 403);
}

/** Fixed SQL for invoice-linked records; IDs must be server-resolved or validated route IDs. */
function appRequireInvoiceScope(mysqli $conn, array $snapshot, string $module, int $invoiceId): void
{
    if (appHasPermission($snapshot, $module . '.view_all')) return;
    $stmt = $conn->prepare('SELECT created_by FROM invoices WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $invoiceId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    appRequireRecordScope($snapshot, $module, (int) ($row['created_by'] ?? 0));
}

function appRequirePaymentScope(mysqli $conn, array $snapshot, string $module, int $paymentId): void
{
    if (appHasPermission($snapshot, $module . '.view_all')) return;
    $stmt = $conn->prepare('SELECT i.created_by FROM payments p JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ? LIMIT 1');
    $stmt->bind_param('i', $paymentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    appRequireRecordScope($snapshot, $module, (int) ($row['created_by'] ?? 0));
}
