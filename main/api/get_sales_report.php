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
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();

// Require permission to view reports
requirePermission(PERMISSION_VIEW_REPORTS);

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
    
    // Validate restaurant_id
    if (!isset($_SESSION['restaurant_id'])) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Session expired. Please login again.'
        ]);
        exit();
    }
    
    require_once __DIR__ . '/../config/inventory_tables.php';
    ensureInventoryTables($conn);

    $restaurant_id = $_SESSION['restaurant_id'];
    session_write_close(); // read-only endpoint; the report queries below can be slow

    // "today", "this week" and the chosen dates are the restaurant's own days (CURDATE() / NOW() follow it)
    require_once __DIR__ . '/../config/timezone_utils.php';
    $tzStmt = $conn->prepare("SELECT timezone FROM users WHERE restaurant_id = ? LIMIT 1");
    $tzStmt->execute([$restaurant_id]);
    applyRestaurantTimezone($tzStmt->fetchColumn() ?: 'Asia/Kolkata', $conn);
    $period = is_string($_GET['period'] ?? null) ? $_GET['period'] : 'today';
    $type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'sales';
    $startDate = is_string($_GET['start_date'] ?? null) ? $_GET['start_date'] : '';
    $endDate = is_string($_GET['end_date'] ?? null) ? $_GET['end_date'] : '';
    $paymentMethod = is_string($_GET['payment_method'] ?? null) ? $_GET['payment_method'] : 'all';
    
    // Build payment method filter
    $paymentFilter = '';
    $paymentFilterParams = [];
    // the filter is shown on the Payment Methods report, so it applies there as well as to Sales
    if ($paymentMethod !== 'all' && $paymentMethod !== '' && ($type === 'sales' || $type === 'payment')) {
        $paymentFilter = " AND payment_method = ?";
        $paymentFilterParams[] = $paymentMethod;
    }
    
    // Calculate date range based on period
    $dateCondition = '';
    $dateConditionNoAlias = '';
    $dateParams = [];
    
    if ($period === 'custom' && !empty($startDate) && !empty($endDate)) {
        $dateCondition = "DATE(o.created_at) BETWEEN ? AND ?";
        $dateConditionNoAlias = "DATE(created_at) BETWEEN ? AND ?";
        $dateParams = [$startDate, $endDate];
    } else {
        switch ($period) {
            case 'today':
                $dateCondition = "DATE(o.created_at) = CURDATE()";
                $dateConditionNoAlias = "DATE(created_at) = CURDATE()";
                break;
            case 'week':
                $dateCondition = "o.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
                $dateConditionNoAlias = "created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
                break;
            case 'month':
                $dateCondition = "o.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
                $dateConditionNoAlias = "created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
                break;
            case 'year':
                $dateCondition = "o.created_at >= DATE_SUB(NOW(), INTERVAL 365 DAY)";
                $dateConditionNoAlias = "created_at >= DATE_SUB(NOW(), INTERVAL 365 DAY)";
                break;
            default:
                $dateCondition = "DATE(o.created_at) = CURDATE()";
                $dateConditionNoAlias = "DATE(created_at) = CURDATE()";
        }
    }

    // Exclude QR-payment orders the restaurant hasn't confirmed yet from every
    // sales/revenue figure below — money isn't counted until it's verified.
    $dateCondition .= " AND NOT (o.payment_method = 'QR Payment' AND o.payment_status != 'Paid')";
    $dateConditionNoAlias .= " AND NOT (payment_method = 'QR Payment' AND payment_status != 'Paid')";

    // Cancelled and Rejected orders never happened — no food served, no money
    // exchanged — so they must not count toward sales, order counts, items
    // sold, customers, or the payment-method breakdown. Without this filter a
    // wave of rejected spam orders would show up as revenue.
    $dateCondition .= " AND o.order_status NOT IN ('Cancelled', 'Rejected')";
    $dateConditionNoAlias .= " AND order_status NOT IN ('Cancelled', 'Rejected')";
    // A refunded order's money went back to the customer: not a sale either
    $dateCondition .= " AND o.payment_status <> 'Refunded'";
    $dateConditionNoAlias .= " AND payment_status <> 'Refunded'";

    // Soft-deleted orders are hidden from every sales figure — deleting an
    // order is how an owner removes a mistaken entry from the books. They
    // stay in the DB (visible in the app's Deleted tab) but are invisible
    // to revenue, counts, items sold, customers, payment breakdown and top
    // customers, exactly like Cancelled/Rejected.
    require_once __DIR__ . '/../config/soft_delete_helpers.php';
    ensureOrderSoftDeleteColumns($conn);
    ensureOrderNumberUnique($conn);
    $dateCondition .= " AND o.deleted_at IS NULL";
    $dateConditionNoAlias .= " AND deleted_at IS NULL";

    // Held POS orders ("Hold" button) still parked (Pending + unpaid) are not
    // sales. They become one when resumed and paid (which retires the held
    // row) or when staff complete/charge them from Orders; counting parked
    // ones double-counted every held-then-billed order.
    $dateCondition .= " AND NOT (COALESCE(o.notes, '') = 'Order on hold' AND o.order_status = 'Pending' AND o.payment_status = 'Pending')";
    $dateConditionNoAlias .= " AND NOT (COALESCE(notes, '') = 'Order on hold' AND order_status = 'Pending' AND payment_status = 'Pending')";

    // Same period, but against expenses.expense_date (a DATE column, not a
    // timestamp) for the money-out side of the report.
    $expenseDateParams = [];
    if ($period === 'custom' && !empty($startDate) && !empty($endDate)) {
        $expenseDateCondition = "expense_date BETWEEN ? AND ?";
        $expenseDateParams = [$startDate, $endDate];
    } else {
        switch ($period) {
            case 'today':
                $expenseDateCondition = "expense_date = CURDATE()";
                break;
            case 'week':
                $expenseDateCondition = "expense_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
                break;
            case 'month':
                $expenseDateCondition = "expense_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
                break;
            case 'year':
                $expenseDateCondition = "expense_date >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)";
                break;
            default:
                $expenseDateCondition = "expense_date = CURDATE()";
        }
    }

    // Get total sales
    $salesParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
    $salesStmt = $conn->prepare("SELECT COALESCE(SUM(total), 0) as total_sales FROM orders WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter);
    $salesStmt->execute($salesParams);
    $sales = $salesStmt->fetch(PDO::FETCH_ASSOC);
    $totalSales = $sales['total_sales'] ?? 0;
    
    // Of that, what has actually been taken, and what is still owed.
    //
    // Total sales counts every bill that was raised, paid or not - which is right, but on its own
    // it is the number an owner reconciles against the drawer at closing time and cannot. A
    // running tab, a bill settled "on account", a delivery not collected: all of it sits inside
    // total sales with nothing saying so. Both figures go out so the two can be told apart.
    $collectedStmt = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN payment_status = 'Paid' THEN total ELSE 0 END), 0) collected,
            COALESCE(SUM(CASE WHEN payment_status <> 'Paid' THEN total ELSE 0 END), 0) outstanding,
            COALESCE(SUM(CASE WHEN payment_status <> 'Paid' THEN 1 ELSE 0 END), 0) outstanding_count
        FROM orders WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter);
    $collectedStmt->execute(array_merge([$restaurant_id], $dateParams, $paymentFilterParams));
    $money = $collectedStmt->fetch(PDO::FETCH_ASSOC) ?: ['collected' => 0, 'outstanding' => 0, 'outstanding_count' => 0];

    // Get total orders
    $ordersParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
    $ordersStmt = $conn->prepare("SELECT COUNT(*) as total_orders FROM orders WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter);
    $ordersStmt->execute($ordersParams);
    $orders = $ordersStmt->fetch(PDO::FETCH_ASSOC);
    $totalOrders = $orders['total_orders'] ?? 0;
    
    // Get total items sold
    $itemsParams = array_merge([$restaurant_id], $dateParams);
    $itemsStmt = $conn->prepare("
        SELECT COALESCE(SUM(oi.quantity), 0) as total_items 
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        WHERE o.restaurant_id = ? AND " . $dateCondition . "
    ");
    $itemsStmt->execute($itemsParams);
    $items = $itemsStmt->fetch(PDO::FETCH_ASSOC);
    $totalItems = $items['total_items'] ?? 0;
    
    // Get total customers
    $customersParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
    $customersStmt = $conn->prepare("
        SELECT COUNT(DISTINCT customer_name) as total_customers 
        FROM orders 
        WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter . "
    ");
    $customersStmt->execute($customersParams);
    $customers = $customersStmt->fetch(PDO::FETCH_ASSOC);
    $totalCustomers = $customers['total_customers'] ?? 0;
    
    // Get sales details
    $detailsParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
    $detailsStmt = $conn->prepare("
        SELECT o.id, o.order_number, o.customer_name, o.payment_method, o.total, o.created_at,
               COUNT(oi.id) as item_count
        FROM orders o
        LEFT JOIN order_items oi ON o.id = oi.order_id
        WHERE o.restaurant_id = ? AND " . $dateCondition . $paymentFilter . "
        GROUP BY o.id
        ORDER BY o.created_at DESC
        LIMIT 100
    ");
    $detailsStmt->execute($detailsParams);
    $salesDetails = $detailsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get top items
    $topItemsParams = array_merge([$restaurant_id], $dateParams);
    $topItemsStmt = $conn->prepare("
        SELECT oi.item_name, SUM(oi.quantity) as total_quantity, SUM(oi.total_price) as total_revenue
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        WHERE o.restaurant_id = ? AND " . $dateCondition . "
        GROUP BY oi.item_name
        ORDER BY total_quantity DESC
        LIMIT 10
    ");
    $topItemsStmt->execute($topItemsParams);
    $topItems = $topItemsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Kitchen vs bar (config/prep_stations.php): what each sold, by where the dish is made now
    // (a dish no longer on the menu counts as the kitchen's). Only for a restaurant with a bar.
    $stations = null;
    require_once __DIR__ . '/../config/prep_stations.php';
    if (stationHasBar($conn, (string)$restaurant_id)) {
        $stStmt = $conn->prepare("
            SELECT COALESCE(mi.prep_station, m.prep_station, 'kitchen') AS station,
                   SUM(oi.quantity) AS qty, SUM(oi.total_price) AS sales, COUNT(DISTINCT o.id) AS orders
            FROM order_items oi
            JOIN orders o ON oi.order_id = o.id
            LEFT JOIN menu_items mi ON mi.id = oi.menu_item_id AND mi.restaurant_id = o.restaurant_id
            LEFT JOIN menu m ON m.id = mi.menu_id
            WHERE o.restaurant_id = ? AND " . $dateCondition . "
            GROUP BY station
        ");
        $stStmt->execute($topItemsParams);
        $stations = ['kitchen' => ['qty' => 0, 'sales' => 0.0, 'orders' => 0], 'bar' => ['qty' => 0, 'sales' => 0.0, 'orders' => 0]];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['station'] === 'bar' ? 'bar' : 'kitchen';
            $stations[$k]['qty'] += (int)$r['qty'];
            $stations[$k]['sales'] += (float)$r['sales'];
            $stations[$k]['orders'] += (int)$r['orders'];
        }
    }
    
    // Get payment methods breakdown
    $paymentMethodsParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
    $paymentMethodsStmt = $conn->prepare("
        SELECT payment_method, COUNT(*) as count, SUM(total) as amount
        FROM orders
        WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter . "
        GROUP BY payment_method
    ");
    $paymentMethodsStmt->execute($paymentMethodsParams);
    $paymentMethods = $paymentMethodsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get top customers (by total spending)
    $topCustomersParams = array_merge([$restaurant_id], $dateParams);
    $topCustomersStmt = $conn->prepare("
        SELECT 
            customer_name,
            customer_phone as phone,
            COUNT(*) as total_orders,
            SUM(total) as total_spent,
            MAX(created_at) as last_order_date
        FROM orders
        WHERE restaurant_id = ? 
        AND " . $dateConditionNoAlias . "
        AND customer_name IS NOT NULL
        AND customer_name != ''
        AND customer_name != 'Table Customer'
        AND customer_name != 'Takeaway'
        GROUP BY customer_name, customer_phone
        ORDER BY total_spent DESC
        LIMIT 20
    ");
    $topCustomersStmt->execute($topCustomersParams);
    $topCustomers = $topCustomersStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get hourly sales breakdown (for today only)
    $hourlySales = [];
    if ($period === 'today') {
        $hourlyStmt = $conn->prepare("
            SELECT 
                HOUR(created_at) as hour,
                COUNT(*) as order_count,
                SUM(total) as total_sales
            FROM orders
            WHERE restaurant_id = ?
            AND " . $dateConditionNoAlias . "
            GROUP BY HOUR(created_at)
            ORDER BY hour ASC
        ");
        $hourlyStmt->execute([$restaurant_id]);
        $hourlySales = $hourlyStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Sales per day and per hour across the whole period, for the app's charts — same rules
    // as the totals above (sales_details stops at 100 orders, so it can't be summed for this).
    $dailySales = [];
    $hourlyAll = [];
    try {
        $chartParams = array_merge([$restaurant_id], $dateParams, $paymentFilterParams);
        $dayStmt = $conn->prepare("SELECT DATE(created_at) AS day, COUNT(*) AS order_count, COALESCE(SUM(total), 0) AS total_sales FROM orders WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter . " GROUP BY DATE(created_at) ORDER BY day ASC");
        $dayStmt->execute($chartParams);
        $dailySales = $dayStmt->fetchAll(PDO::FETCH_ASSOC);
        $hourStmt = $conn->prepare("SELECT HOUR(created_at) AS hour, COUNT(*) AS order_count, COALESCE(SUM(total), 0) AS total_sales FROM orders WHERE restaurant_id = ? AND " . $dateConditionNoAlias . $paymentFilter . " GROUP BY HOUR(created_at) ORDER BY hour ASC");
        $hourStmt->execute($chartParams);
        $hourlyAll = $hourStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('get_sales_report chart series skipped: ' . $e->getMessage());
    }
    
    // Get staff performance (if staff_id is stored in orders)
    $staffPerformance = [];
    try {
        // Check if staff_id column exists in orders table
        $checkColumn = $conn->query("SHOW COLUMNS FROM orders LIKE 'staff_id'");
        if ($checkColumn->rowCount() > 0) {
            $staffStmt = $conn->prepare("
                SELECT 
                    COALESCE(s.member_name, 'Unknown') as staff_name,
                    COUNT(o.id) as total_orders,
                    SUM(o.total) as total_sales
                FROM orders o
                LEFT JOIN staff s ON o.staff_id = s.id AND s.restaurant_id = ?
                WHERE o.restaurant_id = ? 
                AND " . $dateCondition . "
                GROUP BY o.staff_id, s.member_name
                ORDER BY total_sales DESC
                LIMIT 20
            ");
            $staffStmt->execute(array_merge([$restaurant_id, $restaurant_id], $dateParams));
            $staffPerformance = $staffStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        // If staff_id column doesn't exist or query fails, just skip it
        error_log("Staff performance query skipped: " . $e->getMessage());
        $staffPerformance = [];
    }
    
    // Get total expenses (includes inventory purchases/wastage — see
    // controllers/inventory_operations.php)
    $expensesParams = array_merge([$restaurant_id], $expenseDateParams);
    $expensesStmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) as total_expenses FROM expenses WHERE restaurant_id = ? AND " . $expenseDateCondition);
    $expensesStmt->execute($expensesParams);
    $expensesRow = $expensesStmt->fetch(PDO::FETCH_ASSOC);
    $totalExpenses = $expensesRow['total_expenses'] ?? 0;

    // Build response based on report type
    $response = [
        'success' => true,
        'summary' => [
            'total_sales' => floatval($totalSales),
            'total_orders' => intval($totalOrders),
            'total_items' => intval($totalItems),
            'total_customers' => intval($totalCustomers),
            'total_expenses' => floatval($totalExpenses),
            'collected' => floatval($money['collected']),
            'outstanding' => floatval($money['outstanding']),
            'outstanding_count' => intval($money['outstanding_count']),
            'net_profit' => floatval($totalSales) - floatval($totalExpenses)
        ],
        'sales_details' => $salesDetails,
        'daily_sales' => $dailySales,
        'hourly_all' => $hourlyAll,
        'top_items' => $topItems,
        'stations' => $stations,   // null: no bar
        'payment_methods' => $paymentMethods,
        'top_customers' => $topCustomers,
        'hourly_sales' => $hourlySales,
        'staff_performance' => $staffPerformance,
        'report_type' => $type,
        'period' => $period
    ];
    
    echo json_encode($response);
    
} catch (PDOException $e) {
    $errorMsg = $e->getMessage();
    $errorCode = $e->getCode();
    error_log("PDO Error in get_sales_report.php: " . $errorMsg);
    error_log("PDO Error code: " . $errorCode);
    error_log("Period: " . ($period ?? 'N/A') . ", Type: " . ($type ?? 'N/A'));
    error_log("Date condition: " . ($dateCondition ?? 'N/A'));
    error_log("Date condition no alias: " . ($dateConditionNoAlias ?? 'N/A'));
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred. Please try again later.'
    ]);
    exit();
} catch (Throwable $e) {
    $errorMsg = $e->getMessage();
    error_log("Error in get_sales_report.php: " . $errorMsg);
    error_log("Period: " . ($period ?? 'N/A') . ", Type: " . ($type ?? 'N/A'));
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Something went wrong. Please try again.'
    ]);
    exit();
}
?>
