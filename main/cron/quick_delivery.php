<?php
/**
 * Quick delivery (config/quick_delivery.php), for every delivery company: books the riders that are due
 * (a restaurant that books by itself, when an order was accepted or got ready on a screen that didn't
 * book it) and follows live rides (picked up, on the way, delivered).
 *
 * It is also the backup for the companies' webhooks: every live ride is asked about directly, so a
 * callback that never arrives costs minutes rather than the delivery. Every 2 minutes:
 *   /opt/alt/php82/usr/bin/php <HOME>/main/cron/quick_delivery.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../config/quick_delivery.php';

/**
 * A run is recorded whether it worked or not, with the reason when it didn't, because the only thing
 * Super Admin could say before was "Not running" — which reads the same whether the cron was never
 * added, cannot reach the database, or died on its first line.
 */
$conn = null;
try {
    $conn = getConnection();
    $n = qdSweep($conn);
    $conn->prepare("REPLACE INTO sa_settings (k, v) VALUES ('qd_cron_at', ?)")->execute([date('Y-m-d H:i:s')]);
    $conn->exec("DELETE FROM sa_settings WHERE k = 'qd_cron_error'");
    echo date('Y-m-d H:i:s') . " quick_delivery: booked {$n['booked']}, refreshed {$n['refreshed']}\n";
} catch (Throwable $e) {
    error_log('cron quick_delivery: ' . $e->getMessage());
    try {
        if ($conn === null) $conn = getConnection();
        $conn->exec("CREATE TABLE IF NOT EXISTS sa_settings (k VARCHAR(60) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $conn->prepare("REPLACE INTO sa_settings (k, v) VALUES ('qd_cron_error', ?)")
            ->execute([date('Y-m-d H:i:s') . ' — ' . mb_substr($e->getMessage(), 0, 400)]);
    } catch (Throwable $e2) { /* the database is the thing that is broken: the log has it */ }
    echo 'quick_delivery failed: ' . $e->getMessage() . "\n";
    exit(1);
}
