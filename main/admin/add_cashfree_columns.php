<?php
try {
    require_once __DIR__ . '/../db_connection.php';
    $pdo = getConnection();

    $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'cashfree_client_id'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cashfree_client_id VARCHAR(255) DEFAULT NULL AFTER opening_hours");
        echo "Column cashfree_client_id added successfully.\n";
    } else {
        echo "Column cashfree_client_id already exists.\n";
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'cashfree_secret_key'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cashfree_secret_key VARCHAR(255) DEFAULT NULL AFTER cashfree_client_id");
        echo "Column cashfree_secret_key added successfully.\n";
    } else {
        echo "Column cashfree_secret_key already exists.\n";
    }

    $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'cashfree_environment'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE users ADD COLUMN cashfree_environment VARCHAR(20) DEFAULT 'SANDBOX' AFTER cashfree_secret_key");
        echo "Column cashfree_environment added successfully.\n";
    } else {
        echo "Column cashfree_environment already exists.\n";
    }
} catch (Exception $e) {
    echo 'Error: ' . $e->getMessage() . "\n";
}
