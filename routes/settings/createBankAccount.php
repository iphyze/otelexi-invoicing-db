<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/roles.php';
require_once __DIR__ . '/../../utils/documentBankAccounts.php';

header('Content-Type: application/json; charset=utf-8');
$transaction = false;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new Exception('Method Not Allowed', 405);
    $user = authenticateUser();
    $access = appPermissionSnapshot($conn, (int) $user['id']);
    appRequirePermission($access, 'company_settings.update');
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) throw new Exception('Invalid or missing JSON payload.', 400);

    $conn->begin_transaction();
    $transaction = true;
    $settings = $conn->query('SELECT * FROM company_settings ORDER BY id LIMIT 1 FOR UPDATE')->fetch_assoc();
    if (!$settings) throw new Exception('Company settings not found.', 404);
    $result = prepareQuickBankAccount($settings, $data);
    if ($result['created']) {
        $id = (int) $settings['id'];
        $json = $result['additional_bank_accounts'];
        $stmt = $conn->prepare('UPDATE company_settings SET additional_bank_accounts = ? WHERE id = ?');
        $stmt->bind_param('si', $json, $id);
        $stmt->execute();
        $stmt->close();
        $action = 'settings.bank_account_created';
        $model = 'CompanySettings';
        $description = "{$user['email']} added a company bank account ({$result['bank']['id']}).";
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
        $userId = (int) $user['id'];
        $log = $conn->prepare('INSERT INTO activity_log (user_id, action, model_type, model_id, description, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
        $log->bind_param('ississ', $userId, $action, $model, $id, $description, $ip);
        $log->execute();
        $log->close();
    }
    $conn->commit();
    $transaction = false;
    http_response_code($result['created'] ? 201 : 200);
    echo json_encode(['status'=>'success', 'message'=>$result['created'] ? 'Bank account added successfully.' : 'This bank account already exists and has been selected.', 'data'=>['bank'=>$result['bank'], 'banks'=>$result['banks']]], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if ($transaction) $conn->rollback();
    error_log('Create Bank Account Error: ' . $e->getMessage());
    $code = (int) $e->getCode();
    $code = ($code >= 400 && $code < 500) ? $code : 500;
    http_response_code($code);
    echo json_encode(['status'=>'failed', 'message'=>$code === 500 ? 'Bank account could not be added right now.' : $e->getMessage()]);
}
