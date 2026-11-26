<?php
// routes/settings/getSettings.php
// Returns company document settings to authenticated users for screen/PDF rendering.

declare(strict_types=1);

require_once __DIR__ . '/../../utils/documentBankAccounts.php';
require_once __DIR__ . '/../../utils/paymentCheckoutOptions.php';


require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/roles.php';
require_once __DIR__ . '/../../utils/uploadStorage.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        throw new Exception('Method Not Allowed', 405);
    }
    $user = authenticateUser();
    $access = appPermissionSnapshot($conn, (int) $user['id']);
    if (($_GET['payment_checkout_only'] ?? '') === '1') {
        appRequirePermission($access, 'payment_links.create');
        echo json_encode(['status'=>'success','data'=>['paystack_checkout_enabled'=>paymentCheckoutEnabled($conn)]]);
        return;
    }
    if (($_GET['bank_accounts_only'] ?? '') === '1' || ($_GET['tax_identifiers_only'] ?? '') === '1') {
        $allowed = false;
        foreach (['invoices.create','invoices.update','quotations.create','quotations.update','proformas.create','proformas.update','company_settings.view','company_settings.document_defaults'] as $permission) {
            if (appHasPermission($access, $permission)) { $allowed = true; break; }
        }
        if (!$allowed) throw new Exception('Permission denied.', 403);
        $row = $conn->query('SELECT * FROM company_settings ORDER BY id LIMIT 1')->fetch_assoc() ?: [];
        if (($_GET['tax_identifiers_only'] ?? '') === '1') {
            echo json_encode(['status'=>'success','data'=>array_intersect_key($row, array_flip(['national_tax_id','cac_id','vat_number']))]);
        } else {
            echo json_encode(['status'=>'success','data'=>companyDocumentBanks($row)]);
        }
        return;
    }
    if (!appHasPermission($access, 'company_settings.view')) appRequirePermission($access, 'company_settings.document_defaults');


    $result = $conn->query('SELECT * FROM company_settings LIMIT 1');
    $settings = $result ? $result->fetch_assoc() : null;
    if (!$settings) {
        throw new Exception('Company settings not found.', 404);
    }
    $settings['additional_bank_accounts'] = json_decode($settings['additional_bank_accounts'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    unset($settings['id']);
    $settings['logo_path'] = normalizeStoredUploadUrl($settings['logo_path'] ?? null);
    echo json_encode(['status' => 'success', 'message' => 'Company settings retrieved successfully.', 'data' => $settings]);
} catch (Throwable $e) {
    error_log('Get Settings Error: ' . $e->getMessage());
    $code = (int) $e->getCode();
    $code = ($code >= 400 && $code < 500) ? $code : 500;
    http_response_code($code);
    echo json_encode(['status' => 'failed', 'message' => $code === 500 ? 'Settings could not be loaded right now.' : $e->getMessage()]);
}
