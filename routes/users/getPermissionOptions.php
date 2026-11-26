<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/userPermissionAdmin.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new Exception('Method not allowed.', 405);
    $user = authenticateUser();
    $id = isset($_GET['id']) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    if ($id === false) throw new Exception('Invalid user ID.', 400);
    // Read-only editor options are available to the matching user-management operation.
    // Actual permission assignment and role changes remain independently enforced by mutation endpoints.
    $actor = requirePermissionAdministrator($conn, (int)$user['id'], $id === null ? 'users.create' : 'users.update');
    $target = null;
    if ($id !== null) {
        $stmt = $conn->prepare('SELECT id, name, email, role, is_active FROM users WHERE id = ?');
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) throw new RuntimeException('User lookup failed.');
        $target = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$target) throw new Exception('User not found.', 404);
        $target['permission_state'] = userPermissionState($conn, $id, $target['role']);
        assertDelegablePermissions($actor, $target['permission_state']['permissions']);
        $target['permission_revision'] = userPermissionRevision($target['role'], $target['permission_state']);
    }
    jsonSuccess(['status' => 'success', 'data' => ['catalogue' => userPermissionCatalogue($conn), 'templates' => userPermissionTemplates($conn), 'assignable_permissions' => $actor['permissions'], 'target' => $target]]);
} catch (Throwable $e) {
    $code = (int)$e->getCode();
    $code = in_array($code, [400,401,403,404,405], true) ? $code : 500;
    if ($code === 500) error_log('User permission options: ' . $e->getMessage());
    http_response_code($code);
    echo json_encode(['status' => 'failed', 'message' => $code === 500 ? 'Unable to load permission options. Check that Batch 1 migration is installed.' : $e->getMessage()]);
}
