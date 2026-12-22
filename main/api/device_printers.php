<?php
/**
 * What printers each device has, and whether they are connected (config/device_printers.php).
 *
 *   GET                         every device heard from lately, newest first
 *   POST {device_id, name?, screen?, printers[]}   this device reporting itself
 *
 * The POST is a heartbeat a device sends about once a minute and whenever a printer connects or
 * drops. It only ever describes the device that sent it, so any logged-in screen may send one —
 * a chef's display reporting the kitchen printer is the whole point. Nothing here makes anything
 * print; it is a report.
 */
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();
require_once __DIR__ . '/../config/session_config.php';
startSecureSession();
require_once __DIR__ . '/../config/authorization_config.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (!isLoggedIn() || empty($_SESSION['restaurant_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please log in again.']);
    exit;
}
$rid = (string)$_SESSION['restaurant_id'];
session_write_close();

require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../config/device_printers.php';

function dpOut(array $d, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $conn = getConnection();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        dpOut(['success' => true, 'devices' => devicePrintersReport($conn, $rid)]);
    }

    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];

    // the id a device makes for itself once and keeps (localStorage); anything else is ignored
    $deviceId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($in['device_id'] ?? ''));
    if ($deviceId === '' || strlen($deviceId) > 64) {
        dpOut(['success' => false, 'message' => 'A device id is needed'], 400);
    }

    $clean = fn($v, int $n) => mb_substr(trim(strip_tags((string)$v)), 0, $n);
    $name = $clean($in['name'] ?? '', 60);
    $screen = $clean($in['screen'] ?? '', 30);
    $printers = devicePrintersClean($in);

    ensureDevicePrintersSchema($conn);
    // a device that has been named keeps its name when a later report leaves it out
    $sql = 'INSERT INTO device_printers (restaurant_id, device_id, device_name, screen, printers, last_seen)
            VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                device_name = IF(VALUES(device_name) = \'\', device_name, VALUES(device_name)),
                screen = VALUES(screen),
                printers = VALUES(printers),
                last_seen = NOW()';
    $conn->prepare($sql)->execute([$rid, $deviceId, $name, $screen, json_encode($printers, JSON_UNESCAPED_UNICODE)]);

    dpOut(['success' => true]);
} catch (Throwable $e) {
    error_log('device_printers: ' . $e->getMessage());
    dpOut(['success' => false, 'message' => 'Could not save the printer status'], 500);
}
