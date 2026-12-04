<?php
if (ob_get_level()) ob_clean();
ob_start();

require_once __DIR__ . '/../config/session_config.php';
require_once __DIR__ . '/../config/env_loader.php';
require_once __DIR__ . '/../config/order_state_machine.php';
startSecureSession(true);

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody, true);

if (!$data) {
    http_response_code(400);
    ob_end_clean();
    echo json_encode(['status' => 'error', 'message' => 'Invalid payload']);
    exit();
}

$orderId = $data['data']['order']['order_id'] ?? null;
$orderStatus = $data['data']['order']['order_status'] ?? null;
$cfOrderId = $data['data']['order']['cf_order_id'] ?? null;
$paymentAmount = $data['data']['order']['order_amount'] ?? 0;

if (!$orderId || !$orderStatus) {
    http_response_code(400);
    ob_end_clean();
    echo json_encode(['status' => 'error', 'message' => 'Missing order details']);
    exit();
}

try {
    if (file_exists(__DIR__ . '/../db_connection.php')) {
        require_once __DIR__ . '/../db_connection.php';
    }
    $conn = getConnection();

    $stmt = $conn->prepare("SELECT id, restaurant_id, payment_status FROM orders WHERE order_number = ?");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        http_response_code(404);
        ob_end_clean();
        echo json_encode(['status' => 'error', 'message' => 'Order not found']);
        exit();
    }

    if ($orderStatus === 'PAID') {
        $conn->beginTransaction();
        try {
            // Atomically update payment_status using state machine
            $result = validateAndUpdatePaymentStatus($conn, (int)$order['id'], 'Paid');
            if ($result['success']) {
                // Also set order_status to 'Pending' (only if currently 'Pending')
                $statusResult = validateAndUpdateOrderStatus($conn, (int)$order['id'], 'Pending');
                if (!$statusResult['success'] && $statusResult['current_status'] !== 'Pending') {
                    // Not 'Pending' anymore (might already be Preparing/Ready/etc.) — that's fine, just log
                    error_log("Cashfree webhook: order {$order['id']} payment marked Paid but order is {$statusResult['current_status']} (no status change needed)");
                }

                try {
                    $payStmt = $conn->prepare("INSERT INTO payments (restaurant_id, order_id, amount, payment_method, payment_status, transaction_id) VALUES (?, ?, ?, 'Cashfree', 'Success', ?)");
                    $payStmt->execute([$order['restaurant_id'], $order['id'], $paymentAmount, $cfOrderId ?? $orderId]);
                } catch (Exception $e) {
                    error_log("Cashfree webhook: payment insert error: " . $e->getMessage());
                }
            }
            $conn->commit();
        } catch (Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    http_response_code(200);
    ob_end_clean();
    echo json_encode(['status' => 'ok']);
} catch (Exception $e) {
    error_log("Error in cashfree_webhook.php: " . $e->getMessage());
    http_response_code(500);
    ob_end_clean();
    echo json_encode(['status' => 'error', 'message' => 'An error occurred processing the webhook']);
}
