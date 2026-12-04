<?php
/**
 * Razorpay tells us here when a payment succeeds or fails.
 *
 * This is what keeps an order correct when the customer pays and then closes the tab before
 * Checkout hands them back — without it that order sits unpaid until someone notices.
 *
 * Nothing is written before the signature checks out. The endpoint is public, order numbers are
 * not secret, and "this order is paid" is exactly the message an attacker would like to send.
 */
if (ob_get_level()) ob_clean();
ob_start();

require_once __DIR__ . '/../config/env_loader.php';
require_once __DIR__ . '/../config/order_state_machine.php';
require_once __DIR__ . '/../config/razorpay.php';
require_once __DIR__ . '/../db_connection.php';

header('Content-Type: application/json; charset=UTF-8');

/** Answer and stop. Razorpay retries on anything that is not a 2xx. */
function rzpHookOut(int $code, string $status, string $message = ''): void
{
    http_response_code($code);
    ob_end_clean();
    echo json_encode($message === '' ? ['status' => $status] : ['status' => $status, 'message' => $message]);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rzpHookOut(405, 'error', 'POST only');

$rawBody = file_get_contents('php://input');
$data = json_decode((string)$rawBody, true);
if (!is_array($data)) rzpHookOut(400, 'error', 'Invalid payload');

// The order number we put in the Razorpay order's receipt when it was created, so the right
// restaurant — and so the right webhook secret — can be found before anything is trusted.
$payment = $data['payload']['payment']['entity'] ?? [];
$orderEnt = $data['payload']['order']['entity'] ?? [];
$receipt = (string)($orderEnt['receipt'] ?? ($payment['notes']['order_number'] ?? ''));
$rzpPaymentId = (string)($payment['id'] ?? '');
$event = (string)($data['event'] ?? '');

if ($receipt === '') rzpHookOut(400, 'error', 'No order reference');

try {
    $conn = getConnection();
    if (!$conn) rzpHookOut(500, 'error', 'No database');

    $s = $conn->prepare("SELECT id, restaurant_id, payment_status FROM orders WHERE order_number = ? LIMIT 1");
    $s->execute([$receipt]);
    $order = $s->fetch(PDO::FETCH_ASSOC);
    if (!$order) rzpHookOut(404, 'error', 'Order not found');

    $creds = rzpCreds($conn, (string)$order['restaurant_id']);
    if (!$creds || $creds['webhook_secret'] === '') {
        error_log('razorpay_webhook: no webhook secret for ' . $order['restaurant_id']);
        rzpHookOut(401, 'error', 'Signature verification failed');
    }

    $sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
    if (!rzpWebhookSignatureOk((string)$rawBody, (string)$sig, $creds['webhook_secret'])) {
        error_log('razorpay_webhook: rejected, signature did not verify for ' . $receipt);
        rzpHookOut(401, 'error', 'Signature verification failed');
    }

    // ── verified from here ──

    $paidEvent = in_array($event, ['payment.captured', 'order.paid'], true);
    if (!$paidEvent) rzpHookOut(200, 'ok');          // failures are recorded by the return journey

    // Already paid: Razorpay retries, and both payment.captured and order.paid can arrive for the
    // same payment. Answering 200 stops it retrying something that is already done.
    if (strcasecmp((string)$order['payment_status'], 'Paid') === 0) rzpHookOut(200, 'ok');

    $conn->beginTransaction();
    try {
        $res = validateAndUpdatePaymentStatus($conn, (int)$order['id'], 'Paid');
        if ($res['success']) {
            $st = validateAndUpdateOrderStatus($conn, (int)$order['id'], 'Pending');
            if (!$st['success'] && ($st['current_status'] ?? '') !== 'Pending') {
                error_log("razorpay_webhook: order {$order['id']} paid; status is {$st['current_status']}, left alone");
            }
            try {
                $amount = isset($payment['amount']) ? ((float)$payment['amount']) / 100 : 0.0;
                $conn->prepare("INSERT INTO payments (restaurant_id, order_id, amount, payment_method, payment_status, transaction_id)
                                VALUES (?, ?, ?, 'Razorpay', 'Success', ?)")
                     ->execute([$order['restaurant_id'], $order['id'], $amount, $rzpPaymentId !== '' ? $rzpPaymentId : $receipt]);
            } catch (Throwable $e) {
                error_log('razorpay_webhook: payment row: ' . $e->getMessage());
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        throw $e;
    }

    rzpHookOut(200, 'ok');
} catch (Throwable $e) {
    error_log('razorpay_webhook: ' . $e->getMessage());
    rzpHookOut(500, 'error', 'Could not process the webhook');
}
