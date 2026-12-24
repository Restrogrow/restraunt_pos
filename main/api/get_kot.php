<?php
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin(); // the companion app's dev web preview (logged-in requests)
// Suppress error display, log errors instead
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Ensure no output before headers
if (ob_get_level()) {
    ob_clean();
}

// Include secure session configuration
require_once __DIR__ . '/../config/session_config.php';
startSecureSession();

// Include authorization configuration
require_once __DIR__ . '/../config/authorization_config.php';

header('Content-Type: application/json');

// Require permission to view KOT
requirePermission(PERMISSION_VIEW_KOT);

// Include database connection
if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection file not found']);
    exit();
}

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
    // Always scope to the authenticated session's own tenant — never trust a
    // client-supplied restaurant_id, or one restaurant's staff could read another's KOT tickets.
    $restaurant_id = $_SESSION['restaurant_id'] ?? null;
    session_write_close(); // polled endpoint, read-only
    
    if (!$restaurant_id) {
        throw new Exception('Restaurant ID is required');
    }
    
    // Check if customer columns exist in kot table
    $checkCols = $conn->query("SHOW COLUMNS FROM kot LIKE 'customer_phone'");
    $hasCustomerCols = $checkCols->rowCount() > 0;
    
    // Get KOT orders (not completed) with optional filters
    $statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
    $tableFilter = is_string($_GET['table'] ?? null) ? $_GET['table'] : '';
    $kotIdFilter = is_string($_GET['kot_id'] ?? null) ? $_GET['kot_id'] : '';
    $customerFields = $hasCustomerCols ? ', k.customer_phone, k.customer_email, k.customer_address' : '';
    // add-on columns arrived with the add-ons update; a database without them still prints its tickets
    $itemCols = $conn->query("SHOW COLUMNS FROM kot_items")->fetchAll(PDO::FETCH_COLUMN);
    $addonsField = in_array('addons', $itemCols, true) ? 'ki.addons' : 'NULL AS addons';
    $addonNameField = in_array('addon_name', $itemCols, true) ? 'ki.addon_name' : 'NULL AS addon_name';
    // kitchen or bar ticket (config/prep_stations.php); ?station=bar shows the bar's screen
    require_once __DIR__ . '/../config/prep_stations.php';
    $hasStation = stationReady($conn);
    $stationField = $hasStation ? 'k.station' : "'kitchen' AS station";
    // The bill this ticket belongs to, so the KOT screen can print it (kot.order_id, added by
    // ensureKotSchema). Older tickets were saved without it and simply get no bill button.
    $kotCols = $conn->query("SHOW COLUMNS FROM kot")->fetchAll(PDO::FETCH_COLUMN);
    $orderIdField = in_array('order_id', $kotCols, true) ? 'k.order_id' : 'NULL AS order_id';
    $stationFilter = is_string($_GET['station'] ?? null) ? stationClean($_GET['station'], true) : null;
    if (isBartenderSession()) $stationFilter = 'bar';   // the bar's own screen
    // a chef sees only the kitchen's tickets once the bar has its own bartender (stationHasBartender)
    $isChef = ($_SESSION['user_type'] ?? '') === 'staff' && strcasecmp((string)($_SESSION['role'] ?? ''), ROLE_CHEF) === 0;
    $chefKitchenOnly = $isChef && $hasStation && stationHasBartender($conn, (string)$restaurant_id);
    if ($chefKitchenOnly) $stationFilter = 'kitchen';
    
    $whereClause = "k.restaurant_id = ?";
    $params = [$restaurant_id];
    
    if ($kotIdFilter) {
        $whereClause .= " AND k.id = ?";
        $params[] = (int)$kotIdFilter;
    } else {
        $whereClause .= " AND k.kot_status IN ('Pending', 'Preparing', 'Ready')";
    }
    if ($statusFilter && in_array($statusFilter, ['Pending', 'Preparing', 'Ready'])) {
        $whereClause .= " AND k.kot_status = ?";
        $params[] = $statusFilter;
    }
    if ($tableFilter) {
        $whereClause .= " AND k.table_id = ?";
        $params[] = $tableFilter;
    }
    if ($stationFilter && (!$kotIdFilter || isBartenderSession() || $chefKitchenOnly)) {
        if ($hasStation) { $whereClause .= " AND k.station = ?"; $params[] = $stationFilter; }
        elseif ($stationFilter === 'bar') $whereClause .= " AND 1 = 0";
    }
    
    $sql = "SELECT 
                k.id,
                k.kot_number,
                k.table_id,
                k.kot_status,
                k.order_type,
                k.customer_name
                $customerFields,
                k.created_at,
                k.subtotal,
                k.tax,
                k.total,
                k.notes,
                $stationField,
                $orderIdField,
                t.table_number,
                a.area_name,
                COUNT(ki.id) as item_count
            FROM kot k
            LEFT JOIN tables t ON k.table_id = t.id
            LEFT JOIN areas a ON t.area_id = a.id
            LEFT JOIN kot_items ki ON k.id = ki.kot_id
            WHERE $whereClause
            GROUP BY k.id
            ORDER BY k.created_at DESC";
    
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetchAll();
    
    // Get the items of every KOT in one query instead of one query per KOT
    $itemsByKot = [];
    if ($result) {
        $kotIds = array_column($result, 'id');
        $items_sql = "SELECT 
                        ki.kot_id,
                        ki.item_name,
                        ki.quantity,
                        ki.unit_price,
                        ki.total_price,
                        ki.notes,
                        $addonsField,
                        $addonNameField
                      FROM kot_items ki
                      WHERE ki.kot_id IN (" . implode(',', array_fill(0, count($kotIds), '?')) . ")
                      ORDER BY ki.id";
        $items_stmt = $conn->prepare($items_sql);
        $items_stmt->execute($kotIds);
        foreach ($items_stmt->fetchAll() as $it) {
            $kid = $it['kot_id'];
            unset($it['kot_id']);
            // a dish's add-ons (JSON [{id, name, price}]) as a list the screens can show
            $it['addons'] = !empty($it['addons']) ? (json_decode($it['addons'], true) ?: []) : [];
            $itemsByKot[$kid][] = $it;
        }
    }

    $kots = [];
    foreach ($result as $row) {
        $row['items'] = $itemsByKot[$row['id']] ?? [];
        $row['table_name'] = $row['table_number'] ? $row['table_number'] . ' - ' . $row['area_name'] : null;
        
        $kots[] = $row;
    }
    
    // has_bar: the screens show Kitchen / Bar tabs only for a restaurant that sends drinks to a bar
    // a kitchen-only chef gets no tabs (has_bar false): the bar has its own screen
    require_once __DIR__ . '/../config/kot_flow.php';
    // how many steps this kitchen takes a ticket through (assets/js/kot-studio.js draws to it)
    $response = ['success' => true, 'kots' => $kots, 'kot_flow' => kotFlow($conn, (string)$restaurant_id), 'has_bar' => !$chefKitchenOnly && $hasStation && (stationHasBar($conn, (string)$restaurant_id) || in_array('bar', array_column($kots, 'station'), true))];
    if ($kotIdFilter && !empty($kots)) {
        $response['kot'] = $kots[0];
    }
    echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);   // never an empty reply over one bad character
    
} catch (PDOException $e) {
    error_log("PDO Error in get_kot.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred. Please try again later.'
    ]);
    exit();
} catch (Throwable $e) {
    error_log("Error in get_kot.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'An error occurred fetching orders. Please try again.'
    ]);
    exit();
}
?>
