<?php
// One-time DB maintenance script — CLI or logged-in admin only.
//
// Lets a restaurant switch off the "Accept / Reject" step for orders placed from a table's QR
// code. Those guests are already sitting in the restaurant, so there is nothing to decide — the
// ticket should just reach the kitchen. Online delivery and takeaway orders are untouched: there
// the restaurant really does need to decide before cooking.
require_once __DIR__ . '/../config/maintenance_guard.php';
enforceMaintenanceAccess();

try {
    require_once __DIR__ . '/../db_connection.php';
    $pdo = getConnection();

    if ($pdo->query("SHOW COLUMNS FROM users LIKE 'auto_accept_table_orders'")->fetch()) {
        echo "Column auto_accept_table_orders already exists.\n";
    } else {
        // off by default: every restaurant keeps confirming orders exactly as it does today
        $after = $pdo->query("SHOW COLUMNS FROM users LIKE 'enable_dinein'")->fetch() ? " AFTER `enable_dinein`" : '';
        $pdo->exec("ALTER TABLE users ADD COLUMN `auto_accept_table_orders` TINYINT(1) NOT NULL DEFAULT 0" . $after);
        echo "Column auto_accept_table_orders added.\n";
    }
} catch (Exception $e) {
    echo 'Error: ' . $e->getMessage() . "\n";
}
