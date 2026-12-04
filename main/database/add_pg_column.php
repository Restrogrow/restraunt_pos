<?php
// One-time DB maintenance — CLI or a logged-in admin only. Without this, opening the URL ran
// ALTER TABLE and an UPDATE against the live database, which every other add_*_column.php here
// already guards against.
require_once __DIR__ . '/../config/maintenance_guard.php';
enforceMaintenanceAccess();

require_once __DIR__ . '/../db_connection.php';

try {
    $conn = getConnection();
    
    // Check if column exists
    $stmt = $conn->query("SHOW COLUMNS FROM users LIKE 'payment_gateway_type'");
    if ($stmt->rowCount() == 0) {
        $conn->exec("ALTER TABLE users ADD COLUMN payment_gateway_type VARCHAR(20) DEFAULT 'cash_only'");
        echo "Column payment_gateway_type created.<br>";
    } else {
        echo "Column payment_gateway_type already exists.<br>";
    }
    
    // Show test22's current value
    $stmt = $conn->query("SELECT id, username, payment_gateway_type FROM users WHERE username = 'test22'");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    echo "test22 before: "; print_r($row); echo "<br>";
    
    // Force update
    $conn->exec("UPDATE users SET payment_gateway_type = 'cash_and_gateway' WHERE username = 'test22'");
    echo "test22 updated to cash_and_gateway.<br>";
    
    // Verify
    $stmt = $conn->query("SELECT id, username, payment_gateway_type FROM users WHERE username = 'test22'");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    echo "test22 after: "; print_r($row); echo "<br>";
    
} catch (Exception $e) {
    echo 'ERROR: ' . htmlspecialchars($e->getMessage());
}