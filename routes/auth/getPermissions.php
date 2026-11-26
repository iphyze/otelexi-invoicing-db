<?php
// GET /auth/permissions — passive read-only snapshot, current account only.
declare(strict_types=1);

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/permissions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        throw new Exception('Method Not Allowed.', 405);
    }
    $user = authenticateUser(false); // background polling must not extend idle expiry
    $snapshot = appPermissionSnapshot($conn, (int) $user['id']);
    jsonSuccess(['status' => 'success', 'data' => $snapshot]);
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    $clientError = in_array($code, [401, 403, 405], true);
    if (!$clientError) {
        error_log('Permission lookup failed: ' . $e->getMessage());
    }
    http_response_code($clientError ? $code : 500);
    echo json_encode([
        'status' => 'failed',
        'message' => $clientError ? $e->getMessage() : 'Permissions could not be loaded.',
    ]);
}
