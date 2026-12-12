<?php
// Suppress error display, log errors instead
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Include secure session configuration
require_once __DIR__ . '/../config/session_config.php';
startSecureSession();

// Include authorization configuration
require_once __DIR__ . '/../config/authorization_config.php';

// Ensure no output before headers
if (ob_get_level()) {
    ob_clean();
}

header('Content-Type: application/json');

// Require admin permission to view/manage staff
requireAdmin();

// Include database connection
if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection file not found']);
    exit();
}

$restaurant_id = $_SESSION['restaurant_id'];
session_write_close(); // read-only endpoint

try {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $conn = getConnection();
    } else {
        // Fallback to $pdo if getConnection() doesn't exist (backward compatibility)
        $conn = $pdo ?? null;
        if (!$conn) {
            throw new Exception('Database connection not available');
        }
    }
    
    // permissions: the ticked screens for a Custom member, so Edit opens with their boxes already
    // checked. Asked for separately, so a database that has not grown the column yet still lists staff.
    require_once __DIR__ . '/../config/authorization_config.php';
    $hasPerms = rgStaffPermissionsEnsure($conn);
    $cols = 'id, restaurant_id, member_name, email, phone, role, is_active, created_at' . ($hasPerms ? ', permissions' : '');
    $stmt = $conn->prepare("SELECT $cols FROM staff WHERE restaurant_id = ? ORDER BY role, member_name ASC");
    $stmt->execute([$restaurant_id]);
    $staff = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'data' => $staff]);
} catch (PDOException $e) {
    error_log("PDO Error in get_staff.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred. Please try again later.'
    ]);
    exit();
} catch (Throwable $e) {
    error_log("Error in get_staff.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Something went wrong. Please try again.'
    ]);
    exit();
}
?>
