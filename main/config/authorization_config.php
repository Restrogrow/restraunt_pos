<?php
/**
 * Authorization Configuration with Role-Based Access Control (RBAC)
 * 
 * This file provides authorization functions for:
 * - Role-based access control (Admin, Manager, Waiter, Chef, Staff)
 * - Consistent authorization checks across all endpoints
 * - Permission-based access control
 */

// Prevent multiple includes
if (defined('AUTHORIZATION_CONFIG_LOADED')) {
    return;
}
define('AUTHORIZATION_CONFIG_LOADED', true);

// Include session configuration for session validation
require_once __DIR__ . '/session_config.php';

/**
 * User Roles
 */
define('ROLE_ADMIN', 'Admin');
define('ROLE_MANAGER', 'Manager');
define('ROLE_WAITER', 'Waiter');
define('ROLE_CHEF', 'Chef');
define('ROLE_STAFF', 'Staff');
define('ROLE_DELIVERY', 'Delivery');
define('ROLE_BARTENDER', 'Bartender'); // the bar: the kitchen display with only bar tickets (BOT); get_kot.php / kot_operations.php keep it to them
define('ROLE_CASHIER', 'Cashier');     // billing counter: POS, payments, orders (incl. online), customers, tables; no reports, menu, staff or settings   // delivery rider: only their own deliveries (config/rider_engine.php, api/rider_app.php)
define('ROLE_CUSTOM', 'Custom');       // the owner ticks this person's screens by hand; their list lives in staff.permissions

/**
 * Permission definitions
 */
define('PERMISSION_VIEW_DASHBOARD', 'view_dashboard');
define('PERMISSION_MANAGE_ORDERS', 'manage_orders');
define('PERMISSION_MANAGE_MENU', 'manage_menu');
define('PERMISSION_MANAGE_STAFF', 'manage_staff');
define('PERMISSION_MANAGE_TABLES', 'manage_tables');
define('PERMISSION_MANAGE_CUSTOMERS', 'manage_customers');
define('PERMISSION_MANAGE_RESERVATIONS', 'manage_reservations');
define('PERMISSION_VIEW_REPORTS', 'view_reports');
define('PERMISSION_MANAGE_PAYMENTS', 'manage_payments');
define('PERMISSION_MANAGE_SETTINGS', 'manage_settings');
define('PERMISSION_VIEW_KOT', 'view_kot');
define('PERMISSION_MANAGE_AREAS', 'manage_areas');
define('PERMISSION_MANAGE_COUPONS', 'manage_coupons');
define('PERMISSION_MANAGE_INVENTORY', 'manage_inventory');
define('PERMISSION_MANAGE_LOYALTY', 'manage_loyalty');
define('PERMISSION_MANAGE_CASH', 'manage_cash');             // the drawer: open a shift, move cash, count and close (config/cash_session.php)
define('PERMISSION_MANAGE_CREDIT', 'manage_credit');         // credit (udhaar): put a bill on an account and take payments against it (config/credit_ledger.php)
define('PERMISSION_APPROVE_DISCOUNT', 'approve_discount');   // a discount over the role's cap; also who may see the discount report (config/staff_discount.php)
define('PERMISSION_MANAGE_ATTENDANCE', 'manage_attendance'); // mark attendance, set salaries, run the payroll report (config/attendance.php)

/**
 * ── The Custom role ──────────────────────────────────────────────────────────
 *
 * The fixed roles cover the usual jobs. "Custom" is for the ones they don't: the owner ticks
 * exactly which screens this person gets, and the list is kept on their own staff row.
 *
 * What one screen needs from another
 * ----------------------------------
 * Several of these only make sense on top of something else, and handing out the top without the
 * bottom gives somebody a screen that loads and then can't do its job. Payments are taken against
 * an order; the cash drawer holds what the payments brought in; a reservation books a table; a
 * recipe is attached to a dish; loyalty points belong to a customer. So a tick here pulls in what
 * it stands on, all the way down — tick the cash drawer and you have also granted payments and
 * orders, because there is no drawer without them.
 *
 * Everyone gets PERMISSION_VIEW_DASHBOARD: without it they cannot open the dashboard at all, and
 * an empty list would be an account that can log in and see nothing.
 */
if (!defined('RG_PERMISSION_DEPENDS')) {
    define('RG_PERMISSION_DEPENDS', serialize([
        PERMISSION_MANAGE_ORDERS       => [],
        PERMISSION_VIEW_KOT            => [PERMISSION_MANAGE_ORDERS],      // a ticket is an order
        PERMISSION_MANAGE_PAYMENTS     => [PERMISSION_MANAGE_ORDERS],      // you take payment for a bill
        PERMISSION_MANAGE_CASH         => [PERMISSION_MANAGE_PAYMENTS],    // the drawer holds what was taken
        PERMISSION_APPROVE_DISCOUNT    => [PERMISSION_MANAGE_ORDERS],      // a discount comes off a bill
        PERMISSION_MANAGE_CREDIT       => [PERMISSION_MANAGE_ORDERS, PERMISSION_MANAGE_CUSTOMERS], // a customer's account
        PERMISSION_MANAGE_TABLES       => [],
        PERMISSION_MANAGE_AREAS        => [PERMISSION_MANAGE_TABLES],      // an area is a group of tables
        PERMISSION_MANAGE_RESERVATIONS => [PERMISSION_MANAGE_TABLES],      // a booking holds a table
        PERMISSION_MANAGE_MENU         => [],
        PERMISSION_MANAGE_INVENTORY    => [PERMISSION_MANAGE_MENU],        // a recipe belongs to a dish
        PERMISSION_MANAGE_CUSTOMERS    => [],
        PERMISSION_MANAGE_LOYALTY      => [PERMISSION_MANAGE_CUSTOMERS],   // points belong to a customer
        PERMISSION_MANAGE_COUPONS      => [],
        PERMISSION_VIEW_REPORTS        => [],
        PERMISSION_MANAGE_ATTENDANCE   => [],
        PERMISSION_MANAGE_SETTINGS     => [],
    ]));
}

/**
 * What the owner may tick, and what to call it on screen.
 *
 * PERMISSION_MANAGE_STAFF is deliberately not here. Staff screens are guarded by requireAdmin()
 * in controllers/staff_operations.php and api/get_staff.php, so ticking it would show a page that
 * refuses every action — a promise the rest of the code does not keep. It also keeps the obvious
 * hole shut: nobody but the owner can hand out permissions, including to themselves.
 */
if (!function_exists('rgAssignablePermissions')) {
    function rgAssignablePermissions(): array
    {
        return [
            'Orders & billing' => [
                PERMISSION_MANAGE_ORDERS    => ['Orders', 'See and move orders, POS billing'],
                PERMISSION_VIEW_KOT         => ['Kitchen tickets (KOT)', 'The kitchen and bar screens'],
                PERMISSION_MANAGE_PAYMENTS  => ['Payments', 'Mark paid, payment methods, the payments list'],
                PERMISSION_MANAGE_CASH      => ['Cash drawer', 'Open a shift, move cash, count and close'],
                PERMISSION_MANAGE_CREDIT    => ['Credit (udhaar)', 'Put a bill on an account and take payments'],
                PERMISSION_APPROVE_DISCOUNT => ['Approve discounts', 'Allow a discount over the usual cap'],
            ],
            'Floor' => [
                PERMISSION_MANAGE_TABLES       => ['Tables', 'Tables, QR codes, the table map'],
                PERMISSION_MANAGE_AREAS        => ['Areas', 'Floors and sections'],
                PERMISSION_MANAGE_RESERVATIONS => ['Reservations', 'Bookings'],
            ],
            'Menu' => [
                PERMISSION_MANAGE_MENU      => ['Menu', 'Categories, dishes, prices, add-ons'],
                PERMISSION_MANAGE_INVENTORY => ['Inventory', 'Stock, recipes, suppliers'],
            ],
            'Customers' => [
                PERMISSION_MANAGE_CUSTOMERS => ['Customers', 'The customer list'],
                PERMISSION_MANAGE_LOYALTY   => ['Loyalty & offers', 'Points, rewards, referrals'],
                PERMISSION_MANAGE_COUPONS   => ['Coupons', 'Discount codes'],
            ],
            'Business' => [
                PERMISSION_VIEW_REPORTS      => ['Reports', 'Sales, analytics, bestsellers'],
                PERMISSION_MANAGE_ATTENDANCE => ['Attendance & payroll', 'Mark attendance, salaries'],
                PERMISSION_MANAGE_SETTINGS   => ['Settings', 'Restaurant details, website, integrations'],
            ],
        ];
    }

    /** Flat list of every permission the owner may hand out. */
    function rgAssignablePermissionKeys(): array
    {
        $out = [];
        foreach (rgAssignablePermissions() as $group) foreach ($group as $k => $_) $out[] = $k;
        return $out;
    }
}

if (!function_exists('rgExpandPermissions')) {
    /**
     * Add everything the chosen permissions stand on, all the way down, and drop anything that is
     * not the owner's to give. Always leaves the dashboard itself in.
     *
     * Used on save AND on read, so a list stored before a dependency changed still resolves to
     * something coherent rather than a screen that half works.
     */
    function rgExpandPermissions(array $wanted): array
    {
        $depends = unserialize(RG_PERMISSION_DEPENDS);
        $allowed = array_flip(rgAssignablePermissionKeys());
        $out = [];
        $queue = array_values(array_unique(array_filter($wanted, 'is_string')));

        $guard = 0;
        while ($queue) {
            if (++$guard > 500) break;   // a cycle in the map must never hang a login
            $p = array_shift($queue);
            if (!isset($allowed[$p]) || isset($out[$p])) continue;
            $out[$p] = true;
            foreach ($depends[$p] ?? [] as $need) {
                if (!isset($out[$need])) $queue[] = $need;
            }
        }
        $out[PERMISSION_VIEW_DASHBOARD] = true;   // or they cannot open anything at all
        return array_keys($out);
    }
}

if (!function_exists('rgCustomPermissions')) {
    /**
     * This staff member's own list, read fresh from their row.
     *
     * Read from the database rather than kept in the session, so taking a screen away from someone
     * takes effect on their next click instead of whenever they next log in. Cached for the life of
     * the request, so the dozens of permission checks on one page cost one query.
     */
    function rgCustomPermissions(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;

        $staffId = (int)($_SESSION['staff_id'] ?? 0);
        if ($staffId <= 0) return $cache = [];
        // Never require db_connection.php from in here. Included inside a function, its top-level
        // variables ($max_retries, $dsn, …) become that function's locals instead of globals, and
        // createDatabaseConnection() then finds nothing to work with — the connection fails with
        // "after  attempts" and no attempt is ever made. Every page that checks a permission has
        // already loaded it at the top of the file, so use it only if it is there.
        //
        // The list the login put on the session (admin/auth.php). Almost every API checks its
        // permission *before* it loads db_connection.php, so most of the time there is no database
        // here to ask — and answering "dashboard only" then refused everything and showed the
        // member "Session expired" on a live session. Neither of these fallbacks is cached, so the
        // first caller that does have a database still gets the real answer.
        $fromSession = isset($_SESSION['custom_permissions']) && is_array($_SESSION['custom_permissions'])
            ? rgExpandPermissions($_SESSION['custom_permissions'])
            : null;

        if (!function_exists('getConnection')) return $fromSession ?? [PERMISSION_VIEW_DASHBOARD];
        try {
            $conn = getConnection();
            $st = $conn->prepare('SELECT permissions FROM staff WHERE id = ? AND restaurant_id = ? LIMIT 1');
            $st->execute([$staffId, $_SESSION['restaurant_id'] ?? '']);
            $raw = $st->fetchColumn();
            $list = $raw ? json_decode((string)$raw, true) : [];
            $list = is_array($list) ? $list : [];
            // The database is the authority wherever it is loaded; keep the session copy in step.
            // A change the owner makes therefore reaches the member on their next page load that
            // opens the database (the dashboard does), not on the API call right after it.
            $_SESSION['custom_permissions'] = array_values($list);
            return $cache = rgExpandPermissions($list);
        } catch (Throwable $e) {
            error_log('rgCustomPermissions: ' . $e->getMessage());
            // Can't read the list: fall back to what the login recorded, and failing that the
            // dashboard shell and nothing else. A failure here must never hand out more than the
            // owner chose, and must not be cached — one hiccup should not lock them out of a page.
            return $fromSession ?? [PERMISSION_VIEW_DASHBOARD];
        }
    }
}

if (!function_exists('rgStaffPermissionsEnsure')) {
    /** staff.permissions — the ticked list for a Custom member, JSON. Lazy ALTER, cheap after the first call. */
    function rgStaffPermissionsEnsure(PDO $conn): bool
    {
        static $done = null;
        if ($done !== null) return $done;
        try {
            if ($conn->query("SHOW COLUMNS FROM staff LIKE 'permissions'")->rowCount() === 0) {
                if ($conn->inTransaction()) return false;   // DDL would commit it
                $conn->exec('ALTER TABLE staff ADD COLUMN permissions TEXT NULL DEFAULT NULL');
            }
            return $done = true;
        } catch (PDOException $e) {
            error_log('rgStaffPermissionsEnsure: ' . $e->getMessage());
            return $done = false;
        }
    }
}

/**
 * Role to permissions mapping
 */
function getRolePermissions($role) {
    $permissions = [
        ROLE_ADMIN => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_MANAGE_ORDERS,
            PERMISSION_MANAGE_MENU,
            PERMISSION_MANAGE_STAFF,
            PERMISSION_MANAGE_TABLES,
            PERMISSION_MANAGE_CUSTOMERS,
            PERMISSION_MANAGE_RESERVATIONS,
            PERMISSION_VIEW_REPORTS,
            PERMISSION_MANAGE_PAYMENTS,
            PERMISSION_MANAGE_SETTINGS,
            PERMISSION_VIEW_KOT,
            PERMISSION_MANAGE_AREAS,
            PERMISSION_MANAGE_COUPONS,
            PERMISSION_MANAGE_INVENTORY,
            PERMISSION_MANAGE_LOYALTY,
            PERMISSION_MANAGE_CASH,
            PERMISSION_MANAGE_CREDIT,
            PERMISSION_APPROVE_DISCOUNT,
            PERMISSION_MANAGE_ATTENDANCE,
        ],
        ROLE_MANAGER => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_MANAGE_ORDERS,
            PERMISSION_MANAGE_MENU,
            PERMISSION_MANAGE_TABLES,
            PERMISSION_MANAGE_CUSTOMERS,
            PERMISSION_MANAGE_RESERVATIONS,
            PERMISSION_VIEW_REPORTS,
            PERMISSION_MANAGE_PAYMENTS,
            PERMISSION_VIEW_KOT,
            PERMISSION_MANAGE_AREAS,
            PERMISSION_MANAGE_INVENTORY,
            PERMISSION_MANAGE_LOYALTY,
            PERMISSION_MANAGE_CASH,
            PERMISSION_MANAGE_CREDIT,
            PERMISSION_APPROVE_DISCOUNT,
            PERMISSION_MANAGE_ATTENDANCE,
        ],
        ROLE_WAITER => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_MANAGE_ORDERS,
            PERMISSION_MANAGE_TABLES,
            PERMISSION_MANAGE_CUSTOMERS,
            PERMISSION_MANAGE_RESERVATIONS,
            PERMISSION_VIEW_KOT,
        ],
        ROLE_CASHIER => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_MANAGE_ORDERS,
            PERMISSION_MANAGE_PAYMENTS,
            PERMISSION_MANAGE_CUSTOMERS,
            PERMISSION_MANAGE_TABLES,
            PERMISSION_VIEW_KOT,
            // the counter runs the drawer and the credit accounts, but a discount over the cap still
            // needs a manager (no PERMISSION_APPROVE_DISCOUNT), and attendance / salaries are not theirs
            PERMISSION_MANAGE_CASH,
            PERMISSION_MANAGE_CREDIT,
        ],
        ROLE_CHEF => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_VIEW_KOT,
            PERMISSION_MANAGE_ORDERS, // Can update order status
        ],
        ROLE_BARTENDER => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_VIEW_KOT,
            PERMISSION_MANAGE_ORDERS,
        ],
        ROLE_STAFF => [
            PERMISSION_VIEW_DASHBOARD,
            PERMISSION_VIEW_KOT,
        ],
    ];

    // Custom has no fixed list — it is whatever the owner ticked on this person's row.
    if ($role === ROLE_CUSTOM) {
        return rgCustomPermissions();
    }

    return $permissions[$role] ?? [];
}

/**
 * Check if user has a specific permission
 * 
 * @param string $permission Permission to check
 * @return bool True if user has permission
 */
/**
 * Waiters run the floor. Online delivery and takeaway orders (the website, WhatsApp) are the owner's and
 * managers' to accept, reject and track, so a waiter's order lists, counts, order details and status
 * changes leave them out. Orders placed from a table's QR code (website + Dine-in) stay: that's their table.
 */
function isWaiterSession(): bool
{
    return ($_SESSION['user_type'] ?? '') === 'staff' && strcasecmp((string)($_SESSION['role'] ?? ''), ROLE_WAITER) === 0;
}
function isOnlineOrderRow(array $o): bool
{
    return ($o['source'] ?? '') === 'website' && in_array($o['order_type'] ?? '', ['Delivery', 'Takeaway'], true);
}
/** A bartender sees and moves only bar tickets (BOT). */
function isBartenderSession(): bool
{
    return ($_SESSION['user_type'] ?? '') === 'staff' && strcasecmp((string)($_SESSION['role'] ?? ''), ROLE_BARTENDER) === 0;
}
function isDeliverySession(): bool
{
    return ($_SESSION['user_type'] ?? '') === 'staff' && strcasecmp((string)($_SESSION['role'] ?? ''), ROLE_DELIVERY) === 0;
}
/**
 * SQL condition to add to an orders query: a waiter doesn't get online delivery / takeaway orders,
 * a delivery rider gets only the orders assigned to them.
 */
function waiterOrderFilterSql(string $alias = 'o'): string
{
    $p = $alias !== '' ? $alias . '.' : '';
    if (isDeliverySession()) {
        return "{$p}id IN (SELECT order_id FROM delivery_tracking WHERE rider_staff_id = " . (int)($_SESSION['staff_id'] ?? 0) . ')';
    }
    return isWaiterSession() ? "NOT ({$p}source = 'website' AND {$p}order_type IN ('Delivery', 'Takeaway'))" : '1 = 1';
}

function hasPermission($permission) {
    // Ensure session is valid
    if (!isSessionValid()) {
        return false;
    }
    
    // Get user role
    $role = getUserRole();
    
    if (!$role) {
        return false;
    }
    
    // Admin has all permissions
    if ($role === ROLE_ADMIN) {
        return true;
    }
    
    // Check if role has the permission
    $permissions = getRolePermissions($role);
    return in_array($permission, $permissions);
}

/**
 * Get current user's role
 * 
 * @return string|null User role or null if not logged in
 */
function getUserRole() {
    if (!isSessionValid()) {
        return null;
    }
    
    // Check if admin
    if (isset($_SESSION['user_id']) && isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'admin') {
        return ROLE_ADMIN;
    }
    
    // Branch admin inherits admin role
    if (isset($_SESSION['branch_admin_id'])) {
        return ROLE_ADMIN;
    }
    
    // Check if staff
    if (isset($_SESSION['staff_id']) && isset($_SESSION['role'])) {
        return $_SESSION['role'];
    }
    
    // Fallback to role in session
    if (isset($_SESSION['role'])) {
        return $_SESSION['role'];
    }
    
    return null;
}

/**
 * Check if user is admin
 * 
 * @return bool True if user is admin
 */
function isAdmin() {
    if (!isSessionValid()) {
        return false;
    }
    
    // Branch admins act as the admin of whichever linked branch they've
    // switched into (same rule as getUserRole()).
    if (isset($_SESSION['branch_admin_id'])) {
        return true;
    }

    return isset($_SESSION['user_id']) &&
           isset($_SESSION['user_type']) &&
           $_SESSION['user_type'] === 'admin';
}

/**
 * Check if user is staff
 * 
 * @return bool True if user is staff
 */
function isStaff() {
    if (!isSessionValid()) {
        return false;
    }
    
    return isset($_SESSION['staff_id']) || 
           (isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'staff');
}

/**
 * Check if user is logged in (admin or staff)
 * 
 * @return bool True if user is logged in
 */
function isLoggedIn() {
    if (!isSessionValid()) {
        return false;
    }
    
    return (isset($_SESSION['user_id']) || isset($_SESSION['staff_id']) || isset($_SESSION['branch_admin_id'])) &&
           isset($_SESSION['restaurant_id']);
}

/**
 * Require user to be logged in
 * Throws exception or returns 401 if not logged in
 * 
 * @param bool $returnJson If true, returns JSON response; if false, throws exception
 * @return void
 * @throws Exception If not logged in and $returnJson is false
 */
function requireLogin($returnJson = true) {
    if (!isLoggedIn()) {
        if ($returnJson) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Session expired. Please login again.'
            ]);
            exit();
        } else {
            throw new Exception('You must be logged in to access this resource');
        }
    }
}

/**
 * Require specific permission
 * Throws exception or returns 403 if permission denied
 * 
 * @param string $permission Permission required
 * @param bool $returnJson If true, returns JSON response; if false, throws exception
 * @return void
 * @throws Exception If permission denied and $returnJson is false
 */
function requirePermission($permission, $returnJson = true) {
    requireLogin($returnJson);
    
    if (!hasPermission($permission)) {
        if ($returnJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Access denied. You do not have permission to perform this action.'
            ]);
            exit();
        } else {
            throw new Exception('Access denied. You do not have permission to perform this action.');
        }
    }
}

/**
 * Require admin access
 * Throws exception or returns 403 if not admin
 * 
 * @param bool $returnJson If true, returns JSON response; if false, throws exception
 * @return void
 * @throws Exception If not admin and $returnJson is false
 */
function requireAdmin($returnJson = true) {
    requireLogin($returnJson);
    
    if (!isAdmin()) {
        if ($returnJson) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Access denied. Admin access required.'
            ]);
            exit();
        } else {
            throw new Exception('Access denied. Admin access required.');
        }
    }
}



/**
 * Get current user's restaurant ID
 * 
 * @return string|null Restaurant ID or null if not logged in
 */
function getRestaurantId() {
    if (!isLoggedIn()) {
        return null;
    }
    
    return $_SESSION['restaurant_id'] ?? null;
}



/**
 * Check if user belongs to a specific restaurant
 * 
 * @param string $restaurantId Restaurant ID to check
 * @return bool True if user belongs to the restaurant
 */
function belongsToRestaurant($restaurantId) {
    if (!isLoggedIn()) {
        return false;
    }

    return getRestaurantId() === $restaurantId;
}

