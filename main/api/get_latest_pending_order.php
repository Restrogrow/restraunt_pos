<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

if (ob_get_level()) {
    ob_clean();
}

require_once __DIR__ . '/../config/session_config.php';
startSecureSession();

require_once __DIR__ . '/../config/authorization_config.php';

header('Content-Type: application/json; charset=UTF-8');

requirePermission(PERMISSION_MANAGE_ORDERS);

// Release the session file lock immediately - this endpoint only reads
// session data and is polled every 10s, so holding the lock for the whole
// request would block other requests (e.g. a login attempt) sharing the
// same session until this one finishes.
session_write_close();

if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection file not found'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    if (function_exists('getConnection')) {
        $conn = getConnection();
    } else {
        $conn = $pdo ?? null;
        if (!$conn) {
            throw new Exception('Database connection not available');
        }
    }

    $restaurant_id = $_SESSION['restaurant_id'] ?? null;
    if (!$restaurant_id) {
        throw new Exception('Restaurant ID is required');
    }

    // Restaurant coordinates + KM-based delivery settings, needed so the
    // "Accept" action on the new-order popup can suggest a delivery charge
    // without depending on the Online Orders list having loaded first.
    $restaurantLat = null;
    $restaurantLng = null;
    $enableKmDelivery = 0;
    $deliveryRatePerKm = 0;
    try {
        $restStmt = $conn->prepare("SELECT restaurant_lat, restaurant_lng, enable_km_delivery, delivery_rate_per_km FROM users WHERE restaurant_id = ? LIMIT 1");
        $restStmt->execute([$restaurant_id]);
        $restRow = $restStmt->fetch(PDO::FETCH_ASSOC);
        if ($restRow) {
            $restaurantLat = $restRow['restaurant_lat'];
            $restaurantLng = $restRow['restaurant_lng'];
            $enableKmDelivery = (int)($restRow['enable_km_delivery'] ?? 0);
            $deliveryRatePerKm = (float)($restRow['delivery_rate_per_km'] ?? 0);
        }
    } catch (PDOException $e) {
        // Columns not migrated yet on this database — leave defaults above
    }

    // Soft-deleted orders must never trigger the new-order alert — an admin
    // deleting a spam/mistaken order would otherwise keep hearing the ring.
    // ensureOrderSoftDeleteColumns() guarantees the column exists before the
    // (pre-migration-safe) fallback below runs.
    require_once __DIR__ . '/../config/soft_delete_helpers.php';
    ensureOrderSoftDeleteColumns($conn);

    // Get the most recent pending online order (must have at least 1 item)
    $sql = "SELECT o.id, o.order_number, o.order_status, o.payment_status, o.payment_method,
                   o.order_type, o.customer_name, o.customer_phone, o.customer_email,
                   o.customer_address, o.landmark, o.address_lat, o.address_lng, o.created_at, o.subtotal, o.tax, o.total, o.notes,
                   pp.status as payment_proof_status,
                   (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) as item_count
            FROM orders o
            LEFT JOIN payment_proofs pp ON pp.order_id = o.id
            WHERE o.restaurant_id = ? AND " . waiterOrderFilterSql('o') . " AND o.source = 'website' AND o.order_status = 'Pending'
              AND o.deleted_at IS NULL
              AND (o.payment_method NOT IN ('PhonePe', 'UPI / NetBanking') OR o.payment_status = 'Paid')
              AND (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) > 0
              -- Only something actually new. This drives a popup that rings like an incoming
              -- call, and orders nobody ever got to sit Pending for ever — some on this platform
              -- are months old. Without a limit, every page refresh set one of those ringing with
              -- no new order anywhere. They are still in Online orders and still counted in the
              -- badge; an order from last August simply does not deserve a ringtone.
              AND o.created_at > DATE_SUB(NOW(), INTERVAL 12 HOUR)
            ORDER BY o.created_at DESC
            LIMIT 1";

    try {
        $stmt = $conn->prepare($sql);
        $stmt->execute([$restaurant_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Fall back for DBs that haven't run the landmark/address_lat/
        // address_lng or payment_proofs migrations yet.
        $fallbackSql = "SELECT o.id, o.order_number, o.order_status, o.payment_status, o.payment_method,
                       o.order_type, o.customer_name, o.customer_phone, o.customer_email,
                       o.customer_address, o.created_at, o.subtotal, o.tax, o.total, o.notes,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) as item_count
                FROM orders o
                WHERE o.restaurant_id = ? AND " . waiterOrderFilterSql('o') . " AND o.source = 'website' AND o.order_status = 'Pending'
                  AND o.deleted_at IS NULL
                  AND (o.payment_method NOT IN ('PhonePe', 'UPI / NetBanking') OR o.payment_status = 'Paid')
                  AND (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) > 0
                  AND o.created_at > DATE_SUB(NOW(), INTERVAL 12 HOUR)   -- same reason as above
                ORDER BY o.created_at DESC
                LIMIT 1";
        $stmt = $conn->prepare($fallbackSql);
        $stmt->execute([$restaurant_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($order) {
        // Get order items
        // Get order items (with the dish photo, size and add-ons for the popup)
        try {
            $items_stmt = $conn->prepare("SELECT oi.item_name, oi.quantity, oi.unit_price, oi.total_price, oi.notes, oi.variation_name, oi.addons, m.item_image, m.item_type
                FROM order_items oi LEFT JOIN menu_items m ON m.id = oi.menu_item_id WHERE oi.order_id = ? ORDER BY oi.id");
            $items_stmt->execute([$order['id']]);
        } catch (PDOException $e) {
            $items_stmt = $conn->prepare("SELECT oi.item_name, oi.quantity, oi.unit_price, oi.total_price, oi.notes FROM order_items oi WHERE oi.order_id = ? ORDER BY oi.id");
            $items_stmt->execute([$order['id']]);
        }
        $order['items'] = $items_stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($order['items'] as &$it) {
            // add-ons are stored as JSON [{name, price, qty}…]; send just the names
            $names = [];
            $raw = isset($it['addons']) ? json_decode((string)$it['addons'], true) : null;
            if (is_array($raw)) foreach ($raw as $a) { $n = is_array($a) ? ($a['name'] ?? $a['addon_name'] ?? '') : (string)$a; if ($n !== '') $names[] = $n; }
            $it['addon_names'] = $names;
            unset($it['addons']);
        }
        unset($it);

        // Extras for the popup; each one is optional so an older database still gets the popup
        $extra = function (string $sql, array $args) use ($conn) { try { $st = $conn->prepare($sql); $st->execute($args); return $st->fetch(PDO::FETCH_ASSOC) ?: []; } catch (PDOException $e) { return []; } };
        $order += $extra("SELECT delivery_charge, discount_amount, coupon_code, wallet_paid, loyalty_discount_amount, vip_discount, scheduled_at, is_scheduled, table_id FROM orders WHERE id = ?", [$order['id']]);
        if (!empty($order['table_id'])) {
            $t = $extra("SELECT table_number FROM `tables` WHERE id = ?", [$order['table_id']]);
            $order['table_number'] = $t['table_number'] ?? null;
        }
        // first order from this phone, or how many before
        if (!empty($order['customer_phone'])) {
            $c = $extra("SELECT COUNT(*) n FROM orders WHERE restaurant_id = ? AND customer_phone = ? AND id <> ? AND deleted_at IS NULL AND order_status NOT IN ('Cancelled', 'Rejected')", [$restaurant_id, $order['customer_phone'], $order['id']]);
            $order['previous_orders'] = (int)($c['n'] ?? 0);
        }
        // other website orders still waiting for an answer
        $w = $extra("SELECT COUNT(*) n FROM orders WHERE restaurant_id = ? AND source = 'website' AND order_status = 'Pending' AND deleted_at IS NULL AND id <> ?
            AND (payment_method NOT IN ('PhonePe', 'UPI / NetBanking') OR payment_status = 'Paid')", [$restaurant_id, $order['id']]);
        $order['others_waiting'] = (int)($w['n'] ?? 0);

        echo json_encode([
            'success' => true,
            'order' => $order,
            'restaurant_lat' => $restaurantLat,
            'restaurant_lng' => $restaurantLng,
            'enable_km_delivery' => $enableKmDelivery,
            'delivery_rate_per_km' => $deliveryRatePerKm
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode([
            'success' => true,
            'order' => null
        ]);
    }

} catch (PDOException $e) {
    error_log("PDO Error in get_latest_pending_order.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("Error in get_latest_pending_order.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An error occurred. Please try again.'], JSON_UNESCAPED_UNICODE);
}
