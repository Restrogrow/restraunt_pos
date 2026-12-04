<?php
// One-time DB maintenance script — CLI or logged-in admin only.
//
// Razorpay as a third way to take online payments, beside PhonePe and Cashfree. Each restaurant
// keeps its own keys, the same shape the other two already use.
require_once __DIR__ . '/../config/maintenance_guard.php';
enforceMaintenanceAccess();

try {
    require_once __DIR__ . '/../db_connection.php';
    $pdo = getConnection();

    $columns = [
        // which gateway this restaurant uses. Empty means PhonePe, so every existing restaurant
        // carries on exactly as before without being migrated.
        'payment_gateway_provider' => "VARCHAR(20) NOT NULL DEFAULT ''",
        'razorpay_key_id'          => "VARCHAR(64) DEFAULT NULL",
        'razorpay_key_secret'      => "VARCHAR(128) DEFAULT NULL",
        // set when the webhook is created, and used to check that a webhook really came from
        // Razorpay. Separate from the key secret: Razorpay signs webhooks with this one.
        'razorpay_webhook_secret'  => "VARCHAR(128) DEFAULT NULL",
        // the id Razorpay gives the webhook, so it can be found again rather than made twice
        'razorpay_webhook_id'      => "VARCHAR(64) DEFAULT NULL",
        'razorpay_environment'     => "VARCHAR(20) NOT NULL DEFAULT 'TEST'",
    ];

    $after = 'payment_gateway_mode';
    $haveAfter = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'payment_gateway_mode'")->fetch();

    foreach ($columns as $name => $spec) {
        if ($pdo->query("SHOW COLUMNS FROM users LIKE " . $pdo->quote($name))->fetch()) {
            echo "Column $name already exists.\n";
            $after = $name;
            $haveAfter = true;
            continue;
        }
        $pdo->exec("ALTER TABLE users ADD COLUMN `$name` $spec" . ($haveAfter ? " AFTER `$after`" : ''));
        echo "Column $name added.\n";
        $after = $name;
        $haveAfter = true;
    }
} catch (Exception $e) {
    echo 'Error: ' . $e->getMessage() . "\n";
}
