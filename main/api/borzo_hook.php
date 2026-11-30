<?php
/**
 * Borzo → RestroGrow: status updates for the rides we booked (config/delivery/borzo.php).
 *
 * Set in Borzo's Cabinet → Integration → "Callback URL for statuses receiving":
 *   https://restrogrow.com/webhooks/borzo
 * and copy the Callback Secret Key from the same page into BORZO_CALLBACK_SECRET (or Super Admin ›
 * Quick delivery). Without that secret nothing is accepted — anyone could otherwise post "delivered"
 * and have an order marked paid and completed.
 *
 * Borzo sends two shapes (docs › "Notification about order changes" and "Notification about delivery
 * changes"); the driver's map() reads either, so both are handled the same here.
 *
 * **The signature scheme below is an assumption.** The public docs page truncates before those two
 * sections, so we have never actually read how Borzo signs a callback — `X-DV-Signature` as an
 * HMAC-SHA256 of the raw body is the common Borzo pattern, not something confirmed for this account.
 * Borzo support have been asked. This endpoint fails closed, so a wrong guess costs us webhook updates
 * and never lets a forged "delivered" through; main/cron/quick_delivery.php asks Borzo for every live
 * ride every 2 minutes, which is what carries the statuses in the meantime. If it turns out Borzo do
 * not sign callbacks at all, do not just drop the check — move the secret into the URL path instead.
 *
 * Answers 200 as soon as the signature is right — even for a ride that isn't ours — so Borzo stops
 * retrying it. A bad signature gets 401 and is logged. The cron (main/cron/quick_delivery.php) asks
 * Borzo directly every couple of minutes anyway, so a callback we drop is caught within minutes.
 */
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/quick_delivery.php';
require_once __DIR__ . '/../config/delivery/borzo.php';

function brzHookOut(int $code, string $msg): void
{
    http_response_code($code);
    // Borzo wants a 200 with a body it can parse; the wording is ours
    echo json_encode(['is_successful' => $code === 200, 'message' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') brzHookOut(405, 'POST only');

$raw = (string)file_get_contents('php://input');
$sig = (string)($_SERVER['HTTP_X_DV_SIGNATURE'] ?? '');
if (!brzVerifyCallback($raw, $sig)) {
    error_log('borzo_hook: bad or missing X-DV-Signature' . (brzCreds()['secret'] === '' ? ' (BORZO_CALLBACK_SECRET is not set)' : '') . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    brzHookOut(401, 'Bad signature');
}

$ev = json_decode($raw, true);
if (!is_array($ev)) brzHookOut(200, 'Ignored');
$orderId = brzCallbackOrderId($ev);
if (!$orderId) brzHookOut(200, 'Ignored');

require_once __DIR__ . '/../db_connection.php';
try {
    $conn = getConnection();
    $b = qdBookingByRef($conn, 'borzo', (string)$orderId);
    if (!$b) brzHookOut(200, 'Not ours');
    // An order callback carries the whole order, both points included, so it can be read as it stands.
    // A delivery callback is about one point of the ride and never says which, so it is only a nudge:
    // qdRefresh asks Borzo for the order and maps that instead.
    if (is_array($ev['order'] ?? null)) {
        qdApplyStatus($conn, $b, brzMap(brzCallbackSubject($ev)));
    } else {
        qdApplyStatus($conn, $b, brzMap(brzCallbackSubject($ev)));   // the rider's name and phone, if it has them
        qdRefresh($conn, qdBookingByRef($conn, 'borzo', (string)$orderId) ?? $b);
    }
    brzHookOut(200, 'OK');
} catch (Throwable $e) {
    error_log('borzo_hook order ' . $orderId . ': ' . $e->getMessage());
    brzHookOut(200, 'Saved for later');   // the cron reads the status from Borzo anyway
}
