<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../utils/productActivation.php';

header('Content-Type: application/json');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') throw new RuntimeException('Method not allowed.', 405);
    $user = authenticateUser();
    $access = appPermissionSnapshot($conn, (int)$user['id']);
    appRequirePermission($access, 'products.activate');
    $body = json_decode(file_get_contents('php://input'), true);
    $ids = productActivationIds($body['productIds'] ?? null);
    $meta = productActivate($conn, $access, $ids, $_SERVER['REMOTE_ADDR'] ?? '');
    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'message' => $meta['activated_count'] > 0 ? $meta['activated_count'] . ' product(s) activated successfully.' . ($meta['already_active_count'] ? ' ' . $meta['already_active_count'] . ' already active; skipped.' : '') : 'Selected products are already active.',
        'meta' => $meta,
    ]);
} catch (Throwable $e) {
    $code = (int)$e->getCode();
    if (!in_array($code, [400, 401, 403, 404, 405, 422], true)) {
        error_log('Product activation: ' . $e->getMessage());
        $code = 500;
    }
    http_response_code($code);
    echo json_encode(['status' => 'failed', 'message' => $code === 500 ? 'Unable to activate products. Please try again.' : $e->getMessage()]);
}
