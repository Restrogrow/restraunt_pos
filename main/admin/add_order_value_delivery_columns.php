<?php
// One-time DB maintenance script — CLI or logged-in admin only.
//
// Delivery charged on the size of the order: free above a threshold, a percentage of the order
// below it ("free over Rs.500, otherwise 10%"). The three models that existed — flat packaging
// charge, per-km, and pincode zone — could not express it.
require_once __DIR__ . '/../config/maintenance_guard.php';
enforceMaintenanceAccess();

try {
    require_once __DIR__ . '/../db_connection.php';
    $pdo = getConnection();

    $columns = [
        // the switch, matching enable_km_delivery: off leaves every existing restaurant alone
        'enable_order_value_delivery' => "TINYINT(1) NOT NULL DEFAULT 0",
        // at or above this order value delivery is free; 0 means there is no free level
        'delivery_free_above'         => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        // below that level, delivery costs this percent of the order
        'delivery_percent'            => "DECIMAL(5,2) NOT NULL DEFAULT 0.00",
    ];

    $after = 'delivery_rate_per_km';
    foreach ($columns as $name => $spec) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE " . $pdo->quote($name))->fetch()) {
            echo "Column $name already exists.\n";
            continue;
        }
        $pdo->exec("ALTER TABLE users ADD COLUMN `$name` $spec AFTER `$after`");
        echo "Column $name added.\n";
        $after = $name;
    }
} catch (Exception $e) {
    echo 'Error: ' . $e->getMessage() . "\n";
}
