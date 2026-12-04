<?php
if (ob_get_level()) ob_clean();
ob_start();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    http_response_code(200);
    ob_end_clean();
    exit();
}

require_once __DIR__ . '/../config/session_config.php';
require_once __DIR__ . '/../config/env_loader.php';
require_once __DIR__ . '/../config/order_state_machine.php';
startSecureSession(true);

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
}

$action = $_GET['action'] ?? 'create';

if ($action === 'status') {
    handleStatusCheck();
} else {
    handleCreatePayment();
}

function getBaseUrl() {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = dirname(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')));
    if ($basePath === '/' || $basePath === '\\') $basePath = '';
    return $scheme . '://' . $host . $basePath;
}

function getCashfreeConfig($restaurantId = null) {
    $baseUrl = getBaseUrl();

    // Try per-restaurant DB credentials first
    $dbClientId = null;
    $dbSecretKey = null;
    $dbEnvironment = null;

    if ($restaurantId) {
        try {
            $conn = getConnection();
            $stmt = $conn->prepare("SELECT cashfree_client_id, cashfree_secret_key, cashfree_environment, payment_gateway_mode FROM users WHERE restaurant_id = ? LIMIT 1");
            $stmt->execute([$restaurantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $gwMode = $row['payment_gateway_mode'] ?? 'own';
            // Only use DB credentials in 'own' mode
            if ($gwMode === 'own' && $row && !empty($row['cashfree_client_id']) && !empty($row['cashfree_secret_key'])) {
                $dbClientId = $row['cashfree_client_id'];
                $dbSecretKey = $row['cashfree_secret_key'];
                $dbEnvironment = $row['cashfree_environment'] ?? 'SANDBOX';
            }
        } catch (Exception $e) {
        }
    }

    $rawReturn = env('CASHFREE_RETURN_URL', $baseUrl . '/main/website/cart.php?restaurant_id={restaurant_id}&order_id={order_id}');
    $returnUrl = str_replace('{base_url}', $baseUrl, $rawReturn);

    return [
        'environment' => $dbEnvironment ?: env('CASHFREE_ENVIRONMENT', 'SANDBOX'),
        'client_id' => $dbClientId ?: env('CASHFREE_CLIENT_ID', 'TEST_CLIENT_ID'),
        'client_secret' => $dbSecretKey ?: env('CASHFREE_CLIENT_SECRET', 'TEST_CLIENT_SECRET'),
        'return_url' => $returnUrl,
    ];
}

function callCashfreeAPI($endpoint, $data = null, $method = 'POST', $restaurantId = null) {
    $config = getCashfreeConfig($restaurantId);
    $isSandbox = $config['environment'] === 'SANDBOX';
    $baseUrl = $isSandbox ? 'https://sandbox.cashfree.com/pg' : 'https://api.cashfree.com/pg';

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $baseUrl . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $headers = [
        'Content-Type: application/json',
        'x-api-version: 2023-08-01',
        'x-client-id: ' . $config['client_id'],
        'x-client-secret: ' . $config['client_secret'],
    ];

    if ($method === 'POST' && $data) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    } elseif ($method === 'GET') {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$isSandbox);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        return ['success' => false, 'message' => 'Cashfree API error: ' . $error];
    }

    $result = json_decode($response, true);

    if ($httpCode >= 200 && $httpCode < 300) {
        if ($method === 'POST') {
            if (isset($result['payment_session_id'])) {
                return ['success' => true, 'data' => $result];
            }
        } else {
            return ['success' => true, 'data' => $result];
        }
    }

    $errorMsg = $result['message'] ?? ($result['error_description'] ?? 'Cashfree API error (HTTP ' . $httpCode . ')');
    return ['success' => false, 'message' => $errorMsg, 'details' => $result];
}

function handleCreatePayment() {
    $input = json_decode(file_get_contents('php://input'), true);
    $orderId = $input['order_id'] ?? ($_POST['order_id'] ?? null);
    $customerPhone = $input['customer_phone'] ?? ($_POST['customer_phone'] ?? '');
    $embedMode = !empty($input['embed']);

    if (!$orderId) {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => 'Missing order_id']);
        exit();
    }

    try {
        $conn = getConnection();

        $stmt = $conn->prepare("SELECT o.* FROM orders o WHERE o.id = ?");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'Order not found']);
            exit();
        }

        $customerName = $order['customer_name'];
        $customerPhone = $customerPhone ?: $order['customer_name'];
        $customerId = 'CUST' . $order['id'] . '_' . $order['restaurant_id'];

        $config = getCashfreeConfig($order['restaurant_id']);
        if ($embedMode) {
            $config['return_url'] = str_replace('/website/cart.php', '/embed/embed.php', $config['return_url']);
        }
        $returnUrl = $config['return_url'];
        $returnUrl = str_replace('{order_id}', $order['order_number'], $returnUrl);
        $returnUrl = str_replace('{restaurant_id}', $order['restaurant_id'], $returnUrl);

        $notifyUrl = getBaseUrl() . '/main/api/cashfree_webhook.php';

        $payload = [
            'order_id' => $order['order_number'],
            'order_amount' => (float)$order['total'],
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_id' => $customerId,
                'customer_phone' => $customerPhone,
                'customer_name' => $customerName,
            ],
            'order_meta' => [
                'return_url' => $returnUrl,
                'notify_url' => $notifyUrl,
            ],
        ];

        $result = callCashfreeAPI('/orders', $payload, 'POST', $order['restaurant_id']);

        if ($result['success']) {
            $cfData = $result['data'];
            $config = getCashfreeConfig($order['restaurant_id']);

            ob_end_clean();
            echo json_encode([
                'success' => true,
                'payment_session_id' => $cfData['payment_session_id'],
                'order_id' => $cfData['order_id'],
                'cf_order_id' => $cfData['cf_order_id'] ?? null,
                'environment' => $config['environment'],
            ], JSON_UNESCAPED_UNICODE);
        } else {
            ob_end_clean();
            echo json_encode([
                'success' => false,
                'message' => $result['message'],
            ], JSON_UNESCAPED_UNICODE);
        }
    } catch (Exception $e) {
        error_log("Cashfree payment error: " . $e->getMessage());
        ob_end_clean();
        echo json_encode([
            'success' => false,
            'message' => 'An error occurred processing your payment. Please try again.',
        ], JSON_UNESCAPED_UNICODE);
    }
}

function handleStatusCheck() {
    $orderNumber = $_GET['order_id'] ?? '';

    if (!$orderNumber) {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => 'Missing order_id']);
        exit();
    }

    try {
        $conn = getConnection();

        $stmt = $conn->prepare("SELECT id, restaurant_id, order_number, payment_status, order_status FROM orders WHERE order_number = ?");
        $stmt->execute([$orderNumber]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'Order not found']);
            exit();
        }

        $cfStatus = callCashfreeAPI('/orders/' . $orderNumber, null, 'GET', $order['restaurant_id'] ?? null);

        if ($cfStatus['success']) {
            $cfData = $cfStatus['data'];
            $cfOrderStatus = $cfData['order_status'] ?? '';

            if ($cfOrderStatus === 'PAID' && $order['payment_status'] !== 'Paid') {
                $conn->beginTransaction();
                try {
                    // Use state machine for atomic payment status update
                    $payResult = validateAndUpdatePaymentStatus($conn, (int)$order['id'], 'Paid');
                    if ($payResult['success']) {
                        // Set order status to 'Pending' (only if valid transition from current state)
                        $statusResult = validateAndUpdateOrderStatus($conn, (int)$order['id'], 'Pending');

                        try {
                            $payStmt = $conn->prepare("INSERT INTO payments (restaurant_id, order_id, amount, payment_method, payment_status, transaction_id) VALUES ((SELECT restaurant_id FROM orders WHERE id = ?), ?, ?, 'Cashfree', 'Success', ?)");
                            $payStmt->execute([$order['id'], $order['id'], $cfData['order_amount'] ?? 0, $cfData['cf_order_id'] ?? $orderNumber]);
                        } catch (Exception $e) {
                        }
                    }
                    $conn->commit();
                } catch (Exception $e) {
                    $conn->rollBack();
                    error_log("Cashfree status check: transaction failed: " . $e->getMessage());
                }
            }

            ob_end_clean();
            echo json_encode([
                'success' => true,
                'payment_status' => $cfOrderStatus === 'PAID' ? 'Paid' : ($cfOrderStatus === 'ACTIVE' ? 'Pending' : 'Failed'),
                'order_status' => $cfOrderStatus,
                'order' => [
                    'id' => $order['id'],
                    'order_number' => $order['order_number'],
                ],
            ], JSON_UNESCAPED_UNICODE);
        } else {
            ob_end_clean();
            echo json_encode([
                'success' => true,
                'payment_status' => $order['payment_status'],
                'order_status' => $order['order_status'],
                'order' => [
                    'id' => $order['id'],
                    'order_number' => $order['order_number'],
                ],
            ], JSON_UNESCAPED_UNICODE);
        }
    } catch (Exception $e) {
        error_log("Cashfree payment error: " . $e->getMessage());
        ob_end_clean();
        echo json_encode([
            'success' => false,
            'message' => 'An error occurred processing your payment. Please try again.',
        ], JSON_UNESCAPED_UNICODE);
    }
}
