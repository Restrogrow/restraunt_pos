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

header('Content-Type: application/json; charset=UTF-8');

// Require permission to manage customers
requirePermission(PERMISSION_MANAGE_CUSTOMERS);

// Include database connection
if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection file not found'], JSON_UNESCAPED_UNICODE);
    exit();
}

$restaurant_id = $_SESSION['restaurant_id'];
$action = $_POST['action'] ?? '';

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
    
    switch ($action) {
        case 'add':
            handleAddCustomer($conn, $restaurant_id);
            break;
            
        case 'update':
            handleUpdateCustomer($conn, $restaurant_id);
            break;
            
        case 'delete':
            handleDeleteCustomer($conn, $restaurant_id);
            break;
            
        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid action'], JSON_UNESCAPED_UNICODE);
    }
} catch (PDOException $e) {
    error_log("PDO Error in customer_operations.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error occurred. Please try again later.'], JSON_UNESCAPED_UNICODE);
    exit();
} catch (Exception $e) {
    error_log("Error in customer_operations.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An error occurred. Please try again.'], JSON_UNESCAPED_UNICODE);
    exit();
}

function handleAddCustomer($conn, $restaurant_id) {
    $customerName = trim($_POST['customerName'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    
    // Validation
    if (empty($customerName)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Customer name is required'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    if (empty($phone)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Phone number is required'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    // Check if customer already exists
    $checkStmt = $conn->prepare("SELECT id FROM customers WHERE restaurant_id = ? AND phone = ?");
    $checkStmt->execute([$restaurant_id, $phone]);
    
    if ($checkStmt->fetch()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Customer with this phone number already exists'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    // Insert customer
    $stmt = $conn->prepare("INSERT INTO customers (restaurant_id, customer_name, phone, email) VALUES (?, ?, ?, ?)");
    $stmt->execute([$restaurant_id, $customerName, $phone, $email]);

    // Somebody deleted earlier and now added back is wanted again — drop the marker, or they would
    // be added and still not appear (config/customer_hidden.php).
    require_once __DIR__ . '/../config/customer_hidden.php';
    custUnhide($conn, (string)$restaurant_id, $customerName, $phone);

    echo json_encode(['success' => true, 'message' => 'Customer added successfully'], JSON_UNESCAPED_UNICODE);
}

function handleUpdateCustomer($conn, $restaurant_id) {
    $customerId = $_POST['customerId'] ?? '';
    $customerName = trim($_POST['customerName'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    
    // Validation
    if (empty($customerName)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Customer name is required'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    if (empty($phone)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Phone number is required'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    // Check if customer exists and belongs to restaurant
    // Name and phone come back too: a rename changes the key this person is remembered by, so the
    // old one is needed to clear any deletion marker left under it.
    $checkStmt = $conn->prepare("SELECT id, customer_name, phone FROM customers WHERE id = ? AND restaurant_id = ?");
    $checkStmt->execute([$customerId, $restaurant_id]);

    $existingCustomer = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingCustomer) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Customer not found'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    // Check if phone number already exists for another customer
    $phoneCheckStmt = $conn->prepare("SELECT id FROM customers WHERE restaurant_id = ? AND phone = ? AND id != ?");
    $phoneCheckStmt->execute([$restaurant_id, $phone, $customerId]);
    
    if ($phoneCheckStmt->fetch()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Phone number already exists for another customer'], JSON_UNESCAPED_UNICODE);
        return;
    }
    
    // Update customer
    $stmt = $conn->prepare("UPDATE customers SET customer_name = ?, phone = ?, email = ? WHERE id = ? AND restaurant_id = ?");
    $stmt->execute([$customerName, $phone, $email, $customerId, $restaurant_id]);

    // Editing someone is wanting them, so the same goes here — and a rename changes their key, so
    // clear the marker under both the old name and the new one.
    require_once __DIR__ . '/../config/customer_hidden.php';
    custUnhide($conn, (string)$restaurant_id, $customerName, $phone);
    if (!empty($existingCustomer['customer_name']) || !empty($existingCustomer['phone'])) {
        custUnhide($conn, (string)$restaurant_id, $existingCustomer['customer_name'] ?? '', $existingCustomer['phone'] ?? '');
    }

    echo json_encode(['success' => true, 'message' => 'Customer updated successfully'], JSON_UNESCAPED_UNICODE);
}

function handleDeleteCustomer($conn, $restaurant_id) {
    $customerId = $_POST['customerId'] ?? '';
    // Most of the Customers list has no `customers` row at all — those entries are built from order
    // history and arrive with id null (api/get_customers.php). Deleting one of them used to answer
    // "Customer ID is required", so the only people who could be deleted were the ones somebody had
    // saved by hand. Name and phone identify the rest.
    $postedName  = trim((string)($_POST['customerName'] ?? ''));
    $postedPhone = trim((string)($_POST['phone'] ?? ''));
    $hasId = $customerId !== '' && $customerId !== null && $customerId !== 'null' && $customerId !== '0';

    if (!$hasId && $postedName === '' && $postedPhone === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Customer ID is required'], JSON_UNESCAPED_UNICODE);
        return;
    }

    $delCust = null;
    if ($hasId) {
        $checkStmt = $conn->prepare("SELECT id, customer_name, phone FROM customers WHERE id = ? AND restaurant_id = ?");
        $checkStmt->execute([$customerId, $restaurant_id]);
        $delCust = $checkStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$delCust && $postedName === '' && $postedPhone === '') {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Customer not found'], JSON_UNESCAPED_UNICODE);
            return;
        }
    }

    // Who this is: from the saved row where there is one, otherwise from what the list sent
    $name  = $delCust['customer_name'] ?? $postedName;
    $phone = $delCust['phone'] ?? $postedPhone;

    if ($delCust) {
        $conn->prepare("DELETE FROM customers WHERE id = ? AND restaurant_id = ?")->execute([$customerId, $restaurant_id]);
    }

    // And the marker that keeps them off the list. Without it their orders rebuild them on the very
    // next load, which is why deleting a customer used to look like it did nothing at all while
    // quietly destroying their saved record (config/customer_hidden.php).
    require_once __DIR__ . '/../config/customer_hidden.php';
    custHide($conn, (string)$restaurant_id, $name, $phone);

    require_once __DIR__ . '/../config/activity_log.php';
    $ph = (string)$phone;
    logActivity($conn, $restaurant_id, 'customer.delete', 'Deleted customer ' . ($name ?: 'without a name') . ($ph !== '' ? ' (…' . substr($ph, -4) . ')' : ''), [], 'customer', $hasId ? $customerId : null);
    echo json_encode(['success' => true, 'message' => 'Customer deleted successfully'], JSON_UNESCAPED_UNICODE);
}
?>

