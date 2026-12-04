<?php
/**
 * Razorpay, from the customer's side.
 *
 *   ?action=create  — makes the Razorpay order the Checkout window opens against
 *   ?action=verify  — checks what Checkout hands back, and marks the order paid
 *
 * The amount is never taken from the browser. It is read from the order this server already
 * saved, so a changed number in the page cannot buy a meal for a rupee.
 */
if (ob_get_level()) ob_clean();
ob_start();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(200); ob_end_clean(); exit(); }

require_once __DIR__ . '/../config/session_config.php';
require_once __DIR__ . '/../config/env_loader.php';
require_once __DIR__ . '/../config/order_state_machine.php';
require_once __DIR__ . '/../config/razorpay.php';
require_once __DIR__ . '/../db_connection.php';
startSecureSession(true);

header('Content-Type: application/json; charset=UTF-8');

function rzpOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    ob_end_clean();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
$action = $_GET['action'] ?? 'create';
$orderNumber = trim((string)($input['order_number'] ?? $_GET['order_number'] ?? ''));

if ($orderNumber === '') rzpOut(['success' => false, 'message' => 'Which order?'], 400);

$conn = getConnection();
if (!$conn) rzpOut(['success' => false, 'message' => 'Could not reach the database'], 500);

// The order as this server has it — the amount to charge comes from here, never from the request
$s = $conn->prepare("SELECT id, restaurant_id, order_number, total, payment_status, customer_name, customer_phone, customer_email
                     FROM orders WHERE order_number = ? LIMIT 1");
$s->execute([$orderNumber]);
$order = $s->fetch(PDO::FETCH_ASSOC);
if (!$order) rzpOut(['success' => false, 'message' => 'Order not found'], 404);

$creds = rzpCreds($conn, (string)$order['restaurant_id']);
if (!$creds) rzpOut(['success' => false, 'message' => 'This restaurant is not set up for Razorpay'], 400);

if ($action === 'create') {
    if (strcasecmp((string)$order['payment_status'], 'Paid') === 0) {
        rzpOut(['success' => false, 'message' => 'This order is already paid']);
    }
    $amount = (float)$order['total'];
    if ($amount <= 0) rzpOut(['success' => false, 'message' => 'Nothing to pay'], 400);

    // receipt carries the order number back in the webhook, which is how it finds the order again
    $res = rzpCreateOrder($creds, $amount, (string)$order['order_number'], [
        'order_number'  => (string)$order['order_number'],
        'restaurant_id' => (string)$order['restaurant_id'],
    ]);
    if (!$res['ok']) {
        error_log('razorpay create order: ' . $res['error']);
        rzpOut(['success' => false, 'message' => 'Could not start the payment. ' . $res['error']], 502);
    }

    // Kept so ?action=verify can sign against the id this server made, not the one the browser
    // sends back — otherwise a made-up pair of ids, signed with nothing, would be accepted.
    $_SESSION['rzp_order'][$order['order_number']] = (string)$res['body']['id'];

    rzpOut([
        'success'  => true,
        'key_id'   => $creds['key_id'],
        'order_id' => $res['body']['id'],
        'amount'   => $res['body']['amount'] ?? (int)round($amount * 100),
        'currency' => $res['body']['currency'] ?? 'INR',
        'name'     => (string)($order['customer_name'] ?? ''),
        'contact'  => (string)($order['customer_phone'] ?? ''),
        'email'    => (string)($order['customer_email'] ?? ''),
        'live'     => (bool)$creds['live'],
    ]);
}

if ($action === 'verify') {
    $paymentId = trim((string)($input['razorpay_payment_id'] ?? ''));
    $signature = trim((string)($input['razorpay_signature'] ?? ''));

    // our own copy of the order id, not the one that came with the request
    $ourOrderId = (string)($_SESSION['rzp_order'][$orderNumber] ?? '');
    if ($ourOrderId === '') rzpOut(['success' => false, 'message' => 'This payment was not started here'], 400);

    if (!rzpPaymentSignatureOk($ourOrderId, $paymentId, $signature, $creds['key_secret'])) {
        error_log('razorpay verify: signature did not match for ' . $orderNumber);
        rzpOut(['success' => false, 'message' => 'We could not confirm that payment'], 400);
    }

    // Signature only proves the ids were signed by this account. Ask Razorpay what actually
    // happened to the payment before marking a meal paid for.
    $check = rzpCall($creds, '/v1/payments/' . rawurlencode($paymentId), null, 'GET', 20);
    $status = (string)($check['body']['status'] ?? '');
    $paidPaise = (int)($check['body']['amount'] ?? 0);
    if (!$check['ok'] || !in_array($status, ['captured', 'authorized'], true)) {
        rzpOut(['success' => false, 'message' => 'That payment has not gone through (' . ($status ?: 'unknown') . ')'], 400);
    }
    if ($paidPaise < (int)round((float)$order['total'] * 100)) {
        error_log('razorpay verify: underpaid ' . $orderNumber . ' (' . $paidPaise . ' paise)');
        rzpOut(['success' => false, 'message' => 'The amount paid does not match this order'], 400);
    }

    if (strcasecmp((string)$order['payment_status'], 'Paid') === 0) {
        unset($_SESSION['rzp_order'][$orderNumber]);
        rzpOut(['success' => true, 'already' => true]);
    }

    $conn->beginTransaction();
    try {
        $res = validateAndUpdatePaymentStatus($conn, (int)$order['id'], 'Paid');
        if ($res['success']) {
            $st = validateAndUpdateOrderStatus($conn, (int)$order['id'], 'Pending');
            if (!$st['success'] && ($st['current_status'] ?? '') !== 'Pending') {
                error_log("razorpay verify: order {$order['id']} paid; status is {$st['current_status']}, left alone");
            }
            try {
                $conn->prepare("INSERT INTO payments (restaurant_id, order_id, amount, payment_method, payment_status, transaction_id)
                                VALUES (?, ?, ?, 'Razorpay', 'Success', ?)")
                     ->execute([$order['restaurant_id'], $order['id'], $paidPaise / 100, $paymentId]);
            } catch (Throwable $e) {
                error_log('razorpay verify: payment row: ' . $e->getMessage());
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        error_log('razorpay verify: ' . $e->getMessage());
        rzpOut(['success' => false, 'message' => 'Payment taken but the order could not be updated. Please tell the restaurant.'], 500);
    }

    unset($_SESSION['rzp_order'][$orderNumber]);
    rzpOut(['success' => true]);
}

rzpOut(['success' => false, 'message' => 'Unknown action'], 400);
