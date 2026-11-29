<?php
/**
 * The delivery fee to show a customer at checkout, for a restaurant that passes the rider's fee on
 * (config/quick_delivery.php › qdCustomerCharge). The cart asks once the customer has picked their
 * place on the map; api/process_website_order.php works the same figure out again when the order is
 * placed, so a changed answer here can never change what is charged.
 *
 *   GET ?restaurant_id=…&lat=&lng=&total=
 *   → {success, pass_charge, charge, provider_name}  charge null = no rider priced this address, so the
 *     restaurant's own delivery charge applies and the cart shows that instead
 *
 * Public, so it is rationed per IP before the delivery company is ever called — and the answer for a
 * drop is remembered for ten minutes (qd_quotes), which is what makes typing an address cheap.
 */
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/rate_limit.php';

function dqOut(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

$who = trim((string)($_GET['restaurant_id'] ?? ''));
$lat = isset($_GET['lat']) && $_GET['lat'] !== '' ? (float)$_GET['lat'] : 0.0;
$lng = isset($_GET['lng']) && $_GET['lng'] !== '' ? (float)$_GET['lng'] : 0.0;
$total = round(max(0.0, (float)($_GET['total'] ?? 0)), 2);
if ($who === '' || abs($lat) < 0.0001 || abs($lng) < 0.0001 || abs($lat) > 90 || abs($lng) > 180) {
    dqOut(['success' => false, 'message' => 'Pick your delivery location on the map first.'], 400);
}

// rationed before anything leaves this server: a cached answer still costs a query, a fresh one costs a
// call to the delivery company
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
foreach ([['dq_ip_m_' . $ip, 20, 60], ['dq_ip_h_' . $ip, 120, 3600]] as [$key, $max, $win]) {
    if (!checkRateLimit($key, $max, $win)['allowed']) dqOut(['success' => false, 'message' => 'Too many tries. Please wait a minute.'], 429);
}

require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../config/quick_delivery.php';
try {
    $conn = getConnection();
    // the id the cart already has in window.websiteRestaurantId (the same as api/check_pincode.php)
    $st = $conn->prepare('SELECT restaurant_id FROM users WHERE restaurant_id = ? LIMIT 1');
    $st->execute([$who]);
    $rid = (string)($st->fetchColumn() ?: '');
    if ($rid === '') dqOut(['success' => false, 'message' => 'Restaurant not found'], 404);

    // One cheap read before anything else: this runs on a public page for every restaurant, and almost
    // none of them pass the rider's fee on. qdSettings() would check the schema on every hit.
    try {
        $on = $conn->prepare('SELECT enabled, pass_charge FROM qd_restaurants WHERE restaurant_id = ?');
        $on->execute([$rid]);
        $row = $on->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) {
        $row = [];   // the table isn't there yet: nobody has it switched on
    }
    if (empty($row['enabled']) || empty($row['pass_charge'])) dqOut(['success' => true, 'pass_charge' => false, 'charge' => null]);

    @set_time_limit(30);
    $q = qdCustomerCharge($conn, $rid, ['lat' => $lat, 'lng' => $lng, 'total' => $total, 'address' => '', 'phone' => '', 'name' => 'Customer']);
    dqOut([
        'success' => true,
        'pass_charge' => true,
        'charge' => $q ? round((float)$q['charge'], 2) : null,
        'provider_name' => $q['provider_name'] ?? '',
        'message' => $q ? '' : 'No rider could be found for this address, so our usual delivery charge applies.',
    ]);
} catch (Throwable $e) {
    error_log('delivery_quote.php: ' . $e->getMessage());
    // never a hard failure: the cart falls back to the restaurant's own delivery charge
    dqOut(['success' => true, 'pass_charge' => false, 'charge' => null]);
}
