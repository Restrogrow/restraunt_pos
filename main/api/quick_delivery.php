<?php
/**
 * Order details › Delivery › a rider booked for you (config/quick_delivery.php), and the restaurant's
 * own delivery settings. Owner, branch admin, manager or cashier (riderCanDispatch); the settings are
 * the owner's or a manager's.
 *
 * GET  ?order_id=…                     can it be booked, the ride (asked about again), the settings
 * GET  ?report=1&from=&to=             deliveries, cost and failures for the restaurant's reports
 * POST {action:'quote',  order_id, provider?}   what a rider costs now (nothing is booked)
 * POST {action:'book',   order_id, provider?}   book the rider ('provider' = "use the other company")
 * POST {action:'cancel', order_id}              cancel the rider (before pickup)
 * POST {action:'settings', …}                   auto_mode, provider, fallback_provider, prep_minutes,
 *                                               pass_charge, markup_pct, pickup_contact_name, pickup_phone
 */
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();
require_once __DIR__ . '/../config/session_config.php';
startSecureSession();
require_once __DIR__ . '/../config/authorization_config.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function qdOut(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

require_once __DIR__ . '/../config/quick_delivery.php';
if (!isLoggedIn() || empty($_SESSION['restaurant_id'])) qdOut(['success' => false, 'message' => 'Please log in again.'], 401);
if (!riderCanDispatch()) qdOut(['success' => false, 'message' => 'Only the owner, a manager or the cashier can book a rider.'], 403);
$rid = (string)$_SESSION['restaurant_id'];
$by = (string)($_SESSION['username'] ?? 'Owner');
$canSet = ($_SESSION['user_type'] ?? '') !== 'staff' || in_array($_SESSION['role'] ?? '', ['Manager', 'Admin'], true);
session_write_close();
require_once __DIR__ . '/../db_connection.php';

try {
    $conn = getConnection();
    qdEnsure($conn);
    $settings = qdSettings($conn, $rid);
    $available = dpConfiguredProviders();
    $chain = qdChain($conn, $rid);
    $base = [
        'enabled' => $settings['enabled'] && (bool)$available,
        'auto_mode' => $settings['auto_mode'], 'auto_modes' => QD_AUTO_MODES,
        'providers' => $available,
        'provider' => $chain[0] ?? '',
        'provider_name' => isset($chain[0]) ? dpName($chain[0]) : '',
        'provider_set' => $settings['provider'],          // '' = whatever is set up, no choice saved
        'fallback_provider' => $settings['fallback_provider'],
        'prep_minutes' => $settings['prep_minutes'], 'prep_max' => QD_PREP_MAX,
        'pass_charge' => $settings['pass_charge'], 'markup_pct' => $settings['markup_pct'],
        'pickup_contact_name' => $settings['pickup_contact_name'], 'pickup_phone' => $settings['pickup_phone'],
        'can_change' => $canSet,
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!empty($_GET['report'])) {
            $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d');
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-d', strtotime($to . ' -29 days'));
            if ($from > $to) [$from, $to] = [$to, $from];
            qdOut(['success' => true, 'report' => qdReport($conn, $rid, $from, $to), 'from' => $from, 'to' => $to] + $base);
        }
        $orderId = (int)($_GET['order_id'] ?? 0);
        if (!$base['enabled']) qdOut(['success' => true] + $base);   // not switched on: the screen shows nothing
        $b = $orderId ? qdBooking($conn, $orderId) : null;
        if ($b && $b['restaurant_id'] !== $rid) $b = null;
        if ($b) $b = qdRefresh($conn, $b);
        $blocker = '';
        if ($orderId) { $o = qdOrder($conn, $rid, $orderId); $blocker = qdBlocker($conn, $rid, $o); }
        qdOut(['success' => true, 'booking' => qdPublic($b), 'blocker' => $blocker] + $base);
    }

    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = $_POST;
    $action = (string)($in['action'] ?? '');
    $orderId = (int)($in['order_id'] ?? 0);
    // "use the other company": only one this server actually has keys for
    $provider = (string)($in['provider'] ?? '');
    if ($provider !== '' && !isset($available[$provider])) qdOut(['success' => false, 'message' => 'That delivery company is not set up on this server.'], 400);

    if ($action === 'settings') {
        if (!$canSet) qdOut(['success' => false, 'message' => 'Only the owner or a manager can change this.'], 403);
        if (!$settings['enabled']) qdOut(['success' => false, 'message' => 'Quick delivery isn\'t switched on for this restaurant.'], 400);
        $save = [];
        $said = [];
        if (array_key_exists('auto_mode', $in)) {
            $mode = (string)$in['auto_mode'];
            if (!isset(QD_AUTO_MODES[$mode])) qdOut(['success' => false, 'message' => 'Pick when the rider is booked.'], 400);
            $save['auto_mode'] = $mode;
            $said[] = 'book a rider by itself — ' . QD_AUTO_MODES[$mode];
        }
        foreach (['provider' => 'delivery company', 'fallback_provider' => 'second delivery company'] as $k => $word) {
            if (!array_key_exists($k, $in)) continue;
            $v = (string)$in[$k];
            if ($v !== '' && !isset($available[$v])) qdOut(['success' => false, 'message' => 'That delivery company is not set up on this server.'], 400);
            $save[$k] = $v;
            $said[] = $word . ' — ' . ($v === '' ? 'whichever is available' : dpName($v));
        }
        if (array_key_exists('prep_minutes', $in)) {
            $m = (int)$in['prep_minutes'];
            if ($m < 0 || $m > QD_PREP_MAX) qdOut(['success' => false, 'message' => 'Food preparation time must be between 0 and ' . QD_PREP_MAX . ' minutes.'], 400);
            $save['prep_minutes'] = $m;
            $said[] = 'food takes ' . $m . ' minutes';
        }
        if (array_key_exists('pass_charge', $in)) {
            $save['pass_charge'] = empty($in['pass_charge']) ? 0 : 1;
            $said[] = 'the customer ' . ($save['pass_charge'] ? 'pays' : 'does not pay') . ' the rider\'s fee';
        }
        if (array_key_exists('markup_pct', $in)) {
            $p = round((float)$in['markup_pct'], 2);
            if ($p < 0 || $p > 200) qdOut(['success' => false, 'message' => 'The mark-up must be between 0% and 200%.'], 400);
            $save['markup_pct'] = $p;
            $said[] = 'mark-up ' . $p . '%';
        }
        if (array_key_exists('pickup_contact_name', $in)) $save['pickup_contact_name'] = mb_substr(trim((string)$in['pickup_contact_name']), 0, 100);
        if (array_key_exists('pickup_phone', $in)) {
            $ph = preg_replace('/[^\d]/', '', (string)$in['pickup_phone']);
            if ($ph !== '' && strlen($ph) < 10) qdOut(['success' => false, 'message' => 'The pickup phone number needs 10 digits.'], 400);
            $save['pickup_phone'] = mb_substr($ph, 0, 20);
        }
        if (!$save) qdOut(['success' => false, 'message' => 'Nothing to save.'], 400);
        qdSaveSettings($conn, $rid, $save);
        if ($said) qdLog($conn, $rid, 'delivery.quick', 'Quick delivery: ' . implode(' · ', $said), $by);
        qdOut(['success' => true, 'message' => 'Saved'] + qdSettings($conn, $rid));
    }
    if (!$orderId) qdOut(['success' => false, 'message' => 'Order not found'], 400);

    if ($action === 'quote') {
        $q = qdQuote($conn, $rid, $orderId, $provider);
        $s = qdSettings($conn, $rid);
        $msg = 'A ' . $q['provider_name'] . ' rider costs ₹' . number_format($q['rate'], 2) . ' for this order'
            . ($q['eta'] !== '' ? ' (' . $q['eta'] . ')' : '') . '.';
        if ($s['pass_charge']) $msg .= ' The customer is charged ₹' . number_format(qdWithMarkup($q['rate'], $s['markup_pct']), 2) . '.';
        qdOut(['success' => true, 'quote' => $q, 'message' => $msg]);
    }
    if ($action === 'book') {
        @set_time_limit(120);
        $b = qdBook($conn, $rid, $orderId, $by, false, $provider);
        $p = qdPublic($b);
        qdOut(['success' => true, 'booking' => $p, 'message' => ($p['provider_name'] ?? 'Rider') . ' rider booked'
            . (!empty($b['rate']) ? ' for ₹' . number_format((float)$b['rate'], 2) : '') . '. The customer sees the ride on their tracking page.']);
    }
    if ($action === 'cancel') {
        $done = qdCancel($conn, $rid, $orderId, $by);
        $p = qdPublic(qdBooking($conn, $orderId));
        qdOut(['success' => $done, 'booking' => $p, 'message' => $done
            ? 'Rider cancelled.' . (!empty($p['cancel_fee']) ? ' ' . dpName((string)$p['provider']) . ' charged ₹' . number_format((float)$p['cancel_fee'], 2) . ' for cancelling this late.' : '')
            : 'There is no rider to cancel.']);
    }
    qdOut(['success' => false, 'message' => 'Unknown action'], 400);
} catch (InvalidArgumentException $e) {
    qdOut(['success' => false, 'message' => $e->getMessage()], 400);
} catch (PDOException $e) {
    error_log('quick_delivery.php: ' . $e->getMessage());
    qdOut(['success' => false, 'message' => 'Could not do that. Please try again.'], 500);
} catch (RuntimeException $e) {
    // the delivery company said no: its own message helps the restaurant (never a key in it)
    qdOut(['success' => false, 'message' => $e->getMessage()], 502);
} catch (Throwable $e) {
    error_log('quick_delivery.php: ' . $e->getMessage());
    qdOut(['success' => false, 'message' => 'Could not do that. Please try again.'], 500);
}
