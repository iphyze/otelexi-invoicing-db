<?php
// routes/settings/updateSettings.php
// Updates company branding, bank details and document footer settings.

declare(strict_types=1);

require_once __DIR__ . '/../../utils/documentBankAccounts.php';
require_once __DIR__ . '/../../utils/paymentCheckoutOptions.php';


require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/roles.php';
require_once __DIR__ . '/../../utils/uploadStorage.php';

header('Content-Type: application/json; charset=utf-8');

$transaction = false;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'PUT') {
        throw new Exception('Method Not Allowed', 405);
    }

    $user = authenticateUser();
    $access = appPermissionSnapshot($conn, (int) $user['id']);
    appRequirePermission($access, 'company_settings.update');


    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        throw new Exception('Invalid or missing JSON payload.', 400);
    }

    $allowedFields = [
        'company_name', 'address', 'city', 'state', 'country',
        'phone', 'email', 'website', 'bank_name', 'account_name',
        'account_number', 'bank_branch', 'vat_number', 'national_tax_id', 'cac_id', 'legal_footer', 'additional_bank_accounts', 'paystack_checkout_enabled',
    ];
    $requiredIfProvided = ['company_name', 'address', 'city', 'state', 'phone', 'email'];
    $updateFields = [];
    $params = [];
    $types = '';

    foreach ($data as $key => $value) {
        if (!in_array($key, $allowedFields, true)) {
            continue;
        }
        if ($key === 'paystack_checkout_enabled') {
            $value = checkoutEnabledValue($value) ? '1' : '0';
        } elseif ($key === 'additional_bank_accounts') {
            $value = json_encode(validateAdditionalBankAccounts($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } elseif (in_array($key, ['bank_name','account_name','account_number','bank_branch'], true)) {
            $value = bankAccountFields([$key=>$value], 'default')[$key];
        }
        if (in_array($key, ['vat_number','national_tax_id','cac_id'], true) && $value !== null && (!is_string($value) || strlen($value) > 100)) throw new Exception('Invalid company identifier.', 422);
        $value = is_string($value) ? trim($value) : $value;
        if (in_array($key, $requiredIfProvided, true) && $value === '') {
            throw new Exception("The field '{$key}' cannot be empty.", 422);
        }
        if ($key === 'email' && !filter_var((string) $value, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('The company email address is invalid.', 422);
        }
        $updateFields[] = "`{$key}` = ?";
        $params[] = $value;
        $types .= 's';
    }

    if (!$updateFields) {
        throw new Exception('No valid fields provided for update.', 400);
    }

    $conn->begin_transaction();
    $transaction = true;
    $current = $conn->query('SELECT * FROM company_settings ORDER BY id LIMIT 1 FOR UPDATE')->fetch_assoc();
    if (!$current) throw new Exception('Company settings not found.', 404);
    assertBankListUnchanged($current, $data);
    if (array_key_exists('paystack_checkout_enabled', $data) && array_key_exists('expected_paystack_checkout_enabled', $data) && checkoutEnabledValue($current['paystack_checkout_enabled']) !== checkoutEnabledValue($data['expected_paystack_checkout_enabled'])) {
        throw new Exception('Paystack checkout settings changed in another session. Reload Company Settings and try again.', 409);
    }
    $settingsId = (int) $current['id'];
    $stmt = $conn->prepare('UPDATE company_settings SET ' . implode(', ', $updateFields) . ' WHERE id = ?');
    $types .= 'i';
    $params[] = $settingsId;
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $stmt->close();

    $result = $conn->query('SELECT * FROM company_settings WHERE id = ' . $settingsId);
    $updated = $result ? $result->fetch_assoc() : null;
    if (!$updated) {
        throw new Exception('Company settings could not be loaded after update.', 500);
    }
    $updated['additional_bank_accounts'] = json_decode($updated['additional_bank_accounts'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    unset($updated['id']);
    $updated['logo_path'] = normalizeStoredUploadUrl($updated['logo_path'] ?? null);

    $action = 'settings.updated';
    $model = 'CompanySettings';
    $modelId = $settingsId;
    $description = "{$user['email']} updated company document and branding settings.";
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    $log = $conn->prepare('INSERT INTO activity_log (user_id, action, model_type, model_id, description, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
    $userId = (int) $user['id'];
    $log->bind_param('ississ', $userId, $action, $model, $modelId, $description, $ip);
    $log->execute();
    $log->close();

    $conn->commit();
    $transaction = false;
    echo json_encode(['status' => 'success', 'message' => 'Company settings updated successfully.', 'data' => $updated]);
} catch (Throwable $e) {
    if ($transaction) $conn->rollback();
    error_log('Update Settings Error: ' . $e->getMessage());
    $code = (int) $e->getCode();
    $code = ($code >= 400 && $code < 500) ? $code : 500;
    http_response_code($code);
    echo json_encode([
        'status' => 'failed',
        'message' => $code === 500 ? 'Company settings could not be updated right now.' : $e->getMessage(),
    ]);
}
