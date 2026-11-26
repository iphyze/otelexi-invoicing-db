<?php
declare(strict_types=1);
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/roles.php';

function userPermissionRows(mysqli $conn, string $sql): array {
    $result = $conn->query($sql);
    if (!$result) throw new RuntimeException('Permission administration query failed.');
    return $result->fetch_all(MYSQLI_ASSOC);
}

function userPermissionCatalogue(mysqli $conn): array {
    $catalogue = userPermissionRows($conn, 'SELECT permission_key, module_key, module_label, action_label FROM app_permissions ORDER BY module_label, permission_key');
    if (!$catalogue) throw new RuntimeException('Permission catalogue is empty.');
    return $catalogue;
}

function userPermissionTemplates(mysqli $conn): array {
    $templates = array_fill_keys(APP_ROLES, []);
    foreach (userPermissionRows($conn, 'SELECT role, permission_key FROM app_role_permissions ORDER BY permission_key') as $row) {
        $templates[$row['role']][] = $row['permission_key'];
    }
    return $templates;
}

// All account mutations acquire the same row locks BEFORE any non-locking reads
// in their transaction. This serializes continuity checks with role/status/grant changes.
function lockPermissionAdministration(mysqli $conn): void {
    userPermissionRows($conn, 'SELECT id FROM users ORDER BY id FOR UPDATE');
}

function userPermissionState(mysqli $conn, int $id, string $role): array {
    $stmt = $conn->prepare('SELECT pp.user_id, up.permission_key FROM app_user_permission_profiles pp LEFT JOIN app_user_permissions up ON up.user_id = pp.user_id WHERE pp.user_id = ? ORDER BY up.permission_key');
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException('Permission profile lookup failed.');
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows ? ['source' => 'custom', 'permissions' => array_values(array_filter(array_column($rows, 'permission_key'), 'is_string'))]
        : ['source' => 'role_template', 'permissions' => userPermissionTemplates($conn)[$role]];
}

function userPermissionRevision(string $role, array $state): string {
    $keys = $state['permissions'];
    sort($keys, SORT_STRING);
    return hash('sha256', json_encode([$role, $state['source'], $keys], JSON_THROW_ON_ERROR));
}

// Grant/role edits must be based on the revision shown to the administrator.
// Unrelated legacy profile updates can still omit the revision.
function assertCurrentPermissionRevision(array $data, string $role, array $state, bool $required): void {
    if ($required && !isset($data['expected_permission_revision'])) {
        throw new Exception('Reopen the user editor before changing permissions or role.', 409);
    }
    if (array_key_exists('expected_permission_revision', $data)
        && (!is_string($data['expected_permission_revision'])
            || !hash_equals(userPermissionRevision($role, $state), $data['expected_permission_revision']))) {
        throw new Exception('Permissions or role have changed since this user was opened. Close and reopen the editor before saving.', 409);
    }
}

function userPermissionIsFull(array $keys, array $catalogueKeys): bool {
    return count($catalogueKeys) > 0 && !array_diff($catalogueKeys, $keys);
}

// Operation and grant-set checks replace the transitional unrestricted-role guard.
function requirePermissionAdministrator(mysqli $conn, int $actorId, string $operation): array {
    $actor = appPermissionSnapshot($conn, $actorId);
    appRequirePermission($actor, $operation);
    return $actor;
}

function assertDelegablePermissions(array $actor, array $targetKeys): void {
    if (array_diff($targetKeys, $actor['permissions'])) {
        throw new Exception('You cannot manage an account with permissions you do not hold, or grant permissions you do not hold.', 403);
    }
}

function assertManageableUser(mysqli $conn, array $actor, int $targetId): void {
    $stmt = $conn->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $targetId);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($target) assertDelegablePermissions($actor, userPermissionState($conn, $targetId, $target['role'])['permissions']);
}

function validateUserPermissionSelection(array $data, array $catalogueKeys): ?array {
    if (!array_key_exists('permission_source', $data)) {
        if (array_key_exists('permissions', $data)) throw new Exception('Permission source is required.', 400);
        return null; // Old callers leave the current profile untouched.
    }
    $source = $data['permission_source'];
    if ($source === 'role_template') {
        if (array_key_exists('permissions', $data)) throw new Exception('Role defaults cannot include explicit permissions.', 400);
        return ['source' => $source, 'permissions' => []];
    }
    if ($source !== 'custom' || !isset($data['permissions']) || !is_array($data['permissions']) || !array_is_list($data['permissions'])) {
        throw new Exception('Provide a valid custom permission list.', 400);
    }
    foreach ($data['permissions'] as $key) {
        if (!is_string($key) || !in_array($key, $catalogueKeys, true)) throw new Exception('Unknown or invalid permission key.', 400);
    }
    $keys = array_values(array_unique($data['permissions']));
    sort($keys, SORT_STRING);
    return ['source' => $source, 'permissions' => $keys];
}

function writeUserPermissionSelection(mysqli $conn, int $id, int $actorId, array $selection): void {
    if ($selection['source'] === 'role_template') {
        $stmt = $conn->prepare('DELETE FROM app_user_permission_profiles WHERE user_id = ?');
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) throw new RuntimeException('Permission reset failed.');
        $stmt->close();
        return;
    }
    $stmt = $conn->prepare('INSERT INTO app_user_permission_profiles (user_id, updated_by) VALUES (?, ?) ON DUPLICATE KEY UPDATE updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP');
    $stmt->bind_param('ii', $id, $actorId);
    if (!$stmt->execute()) throw new RuntimeException('Permission profile save failed.');
    $stmt->close();
    $stmt = $conn->prepare('DELETE FROM app_user_permissions WHERE user_id = ?');
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException('Permission replacement failed.');
    $stmt->close();
    $stmt = $conn->prepare('INSERT INTO app_user_permissions (user_id, permission_key) VALUES (?, ?)');
    foreach ($selection['permissions'] as $key) {
        $stmt->bind_param('is', $id, $key);
        if (!$stmt->execute()) throw new RuntimeException('Permission grant failed.');
    }
    $stmt->close();
}

function assertUnrestrictedSuperAdminRemains(mysqli $conn): void {
    $keys = array_column(userPermissionCatalogue($conn), 'permission_key');
    foreach (userPermissionRows($conn, "SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1") as $row) {
        if (userPermissionIsFull(appPermissionSnapshot($conn, (int)$row['id'])['permissions'], $keys)) return;
    }
    throw new Exception('This action would remove the last active unrestricted Super Admin. Create or restore another unrestricted Super Admin first.', 409);
}

function auditUserPermissionChange(mysqli $conn, int $actorId, int $id, ?array $before, array $after): void {
    if ($before === $after) return;
    $action = 'user.permissions_updated';
    $model = 'User';
    $description = 'Updated user permission assignment';
    $properties = json_encode(['before' => $before, 'after' => $after], JSON_THROW_ON_ERROR);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $stmt = $conn->prepare('INSERT INTO activity_log (user_id, action, model_type, model_id, description, properties, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('ississs', $actorId, $action, $model, $id, $description, $properties, $ip);
    if (!$stmt->execute()) throw new RuntimeException('Permission audit failed.');
    $stmt->close();
}
