<?php
declare(strict_types=1);

function checkoutEnabledValue(mixed $value): bool
{
    if (in_array($value, [true, 1, '1'], true)) return true;
    if (in_array($value, [false, 0, '0'], true)) return false;
    throw new InvalidArgumentException('Invalid Paystack checkout setting.', 422);
}

// Read the authoritative setting. In creation, serialize with the settings update.
function paymentCheckoutEnabled(mysqli $conn, bool $lock = false): bool
{
    $row = $conn->query('SELECT paystack_checkout_enabled FROM company_settings ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''))->fetch_assoc();
    return $row !== null && checkoutEnabledValue($row['paystack_checkout_enabled']);
}

function paymentRecipientEmail(array $data, string $clientEmail): string
{
    $mode = $data['email_mode'] ?? 'client';
    if (!in_array($mode, ['client', 'custom'], true)) throw new InvalidArgumentException('Invalid email recipient option.', 422);
    $raw = $mode === 'custom' ? ($data['recipient_email'] ?? '') : $clientEmail;
    if (!is_string($raw) || strlen($raw) > 254 || preg_match('/[\r\n]/', $raw)) throw new InvalidArgumentException('Enter a valid recipient email address.', 422);
    $email = trim($raw);
    if (!isDeliverableEmail($email)) throw new InvalidArgumentException('Enter a valid recipient email address.', 422);
    return $email;
}
