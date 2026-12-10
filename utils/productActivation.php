<?php
declare(strict_types=1);

/** Validate bulk IDs without silently converting malformed input into another product ID. */
function productActivationIds($value): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) < 1 || count($value) > 500) {
        throw new InvalidArgumentException('Select between 1 and 500 products to update.', 422);
    }
    $ids = [];
    foreach ($value as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id) || (float)$id > 2147483647) {
            throw new InvalidArgumentException('Invalid product ID.', 422);
        }
        $ids[] = (int)$id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    return $ids;
}

/** Only the activity flag changes; product stock and all historical links are untouched. */
function productActivate(mysqli $conn, array $access, array $ids, string $ip): array
{
    return productSetActive($conn, $access, $ids, $ip, true);
}

function productDeactivate(mysqli $conn, array $access, array $ids, string $ip): array
{
    return productSetActive($conn, $access, $ids, $ip, false);
}

/** Both status actions share the same atomic, permission-specific operation. */
function productSetActive(mysqli $conn, array $access, array $ids, string $ip, bool $activate): array
{
    $target = $activate ? 1 : 0;
    $previous = 1 - $target;
    $verb = $activate ? 'activate' : 'deactivate';
    $past = $activate ? 'activated' : 'deactivated';
    appRequirePermission($access, 'products.' . $verb);
    $ids = productActivationIds($ids);
    $actor = (int)$access['user_id'];
    if (!$conn->begin_transaction()) throw new RuntimeException("Could not begin product $verb operation.");
    try {
        $markers = implode(',', array_fill(0, count($ids), '?'));
        $select = $conn->prepare("SELECT id, name, sku, is_active FROM products WHERE id IN ($markers) ORDER BY id FOR UPDATE");
        if (!$select || !$select->bind_param(str_repeat('i', count($ids)), ...$ids) || !$select->execute()) {
            throw new RuntimeException("Could not load products for $verb operation.");
        }
        $rows = $select->get_result()->fetch_all(MYSQLI_ASSOC);
        $select->close();
        if (count($rows) !== count($ids)) throw new RuntimeException('One or more selected products no longer exist. Refresh the list and try again.', 404);
        $pending = array_values(array_filter($rows, static fn($row) => (int)$row['is_active'] === $previous));
        $count = count($pending);
        if ($count) {
            $update = $conn->prepare("UPDATE products SET is_active = $target WHERE id = ? AND is_active = $previous");
            $audit = $conn->prepare('INSERT INTO activity_log (user_id, action, model_type, model_id, description, properties, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)');
            if (!$update || !$audit) throw new RuntimeException("Could not prepare product $verb operation.");
            $action = 'product.' . $past;
            $model = 'Product';
            foreach ($pending as $row) {
                $id = (int)$row['id'];
                if (!$update->bind_param('i', $id) || !$update->execute() || $update->affected_rows !== 1) throw new RuntimeException("Product $verb operation failed.");
                $description = ucfirst($past) . " product {$row['name']} (SKU: {$row['sku']}).";
                $properties = json_encode(['before' => ['is_active' => $previous], 'after' => ['is_active' => $target]], JSON_THROW_ON_ERROR);
                if (!$audit->bind_param('ississs', $actor, $action, $model, $id, $description, $properties, $ip) || !$audit->execute()) throw new RuntimeException("Could not record product $verb operation.");
            }
            $update->close();
            $audit->close();
        }
        if (!$conn->commit()) throw new RuntimeException("Could not commit product $verb operation.");
        return [$past . '_count' => $count, ($activate ? 'already_active_count' : 'already_inactive_count') => count($ids) - $count];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
