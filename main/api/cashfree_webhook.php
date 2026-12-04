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

/**
 * Is this really from Cashfree?
 *
 * Their documented scheme: signedPayload = timestamp . rawBody, HMAC-SHA256 with the merchant's
 * client secret, base64 encoded, sent as x-webhook-signature with x-webhook-timestamp. It has to
 * be the raw body — re-encoding the parsed JSON changes the bytes and the signature will not match.
 *
 * Until this existed the endpoint believed anyone: a POST of
 * {"data":{"order":{"order_id":"...","order_status":"PAID"}}} marked that order paid, and order
 * numbers are not secret. Nothing is written below before this passes.
 */
function cashfreeSignatureOk(string $rawBody, array $keys): bool
{
    $sig = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
    $ts  = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
    if ($sig === '' || $ts === '') return false;

    foreach ($keys as $key) {
        if (!is_string($key) || $key === '') continue;
        $expected = base64_encode(hash_hmac('sha256', $ts . $rawBody, $key, true));
        if (hash_equals($expected, $sig)) return true;   // hash_equals: not byte-by-byte comparable
    }
    return false;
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

    // The order says which restaurant, and so which secret to check against. Reading the order_id
    // out of an unverified body is only used to pick the key — a forged body cannot produce a valid
    // signature under any key, so choosing the wrong one still ends in a rejection.
    $keys = [];
    try {
        $kStmt = $conn->prepare("SELECT cashfree_secret_key, payment_gateway_mode FROM users WHERE restaurant_id = ? LIMIT 1");
        $kStmt->execute([$order['restaurant_id']]);
        $kRow = $kStmt->fetch(PDO::FETCH_ASSOC);
        if ($kRow && ($kRow['payment_gateway_mode'] ?? '') === 'own' && !empty($kRow['cashfree_secret_key'])) {
            $keys[] = (string)$kRow['cashfree_secret_key'];
        }
    } catch (Throwable $e) {
        // the column may not exist on an older server; the platform key below still applies
        error_log('Cashfree webhook: reading restaurant key: ' . $e->getMessage());
    }
    $keys[] = (string)env('CASHFREE_CLIENT_SECRET', '');

    if (!cashfreeSignatureOk($rawBody, $keys)) {
        // deliberately refuses rather than falling back to trusting the caller: an unverifiable
        // webhook that can mark orders paid is the whole problem
        error_log('Cashfree webhook: rejected, signature did not verify for order ' . $orderId);
        http_response_code(401);
        ob_end_clean();
        echo json_encode(['status' => 'error', 'message' => 'Signature verification failed']);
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
