<?php
// Suppress error display, log errors instead
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start output buffering to catch any unexpected output
ob_start();

// Include secure session configuration
require_once __DIR__ . '/../config/session_config.php';

function maskSecret($val) {
    if (!$val || strlen($val) < 4) return '********';
    return str_repeat('*', max(0, strlen($val) - 4)) . substr($val, -4);
}
startSecureSession();

// Clear any output that might have been generated
ob_clean();

// Set JSON headers. No CORS wildcard — this handles admin login/signup and
// session-mutating account actions, always called same-origin from the
// platform's own admin pages, never a restaurant's embedded/custom domain.
// The companion app (app/) is an exception: it's our own client, so its
// known dev origins are explicitly allow-listed (never reflected blindly).
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();

// ── Release session file lock early ──
// The session was started above for auth checks. We close it here so that
// other requests (e.g. another tab loading login.php, or parallel AJAX calls)
// don't block on the session file lock while this script does DB work.
// Handlers that need to write to $_SESSION re-acquire the lock themselves.
session_write_close();

// Include database connection
if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
    require_once __DIR__ . '/../config/countries.php';
    require_once __DIR__ . '/../config/reservation_helpers.php';
    require_once __DIR__ . '/../config/pan_helpers.php';
    require_once __DIR__ . '/../config/gstin_helpers.php';
    require_once __DIR__ . '/../config/business_id_helpers.php';
    require_once __DIR__ . '/../config/login_log_helpers.php';
    require_once __DIR__ . '/../config/repeatgrow_whatsapp.php';
    require_once __DIR__ . '/../config/device_trust_helpers.php';
} else {
    throw new Exception('Database connection file not found');
}

// ── IP blocklist gate ──
// Per restaurant (Logs › Block IP): run by handleLogin() once it knows which
// restaurant the account belongs to, before the session is written. It used to
// run here for every login, so one owner's block cut that IP off from every
// restaurant on the platform (and the public demo login could block anyone).
function authBlockedIpGate(PDO $pdo, $restaurantId, $username) {
    try {
        if (!loginLogIsBlocked($pdo, loginLogClientIp(), $restaurantId)) return;
        loginLogWrite($pdo, ['restaurant_id' => $restaurantId, 'outcome' => 'blocked_ip', 'username' => $username]);
    } catch (Exception $blockErr) {
        error_log('auth.php: blocklist gate skipped (fail-open): ' . $blockErr->getMessage());
        return;
    }
    ob_clean();
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied. Your network has been blocked. Contact support if you believe this is a mistake.'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    // Check if request method is POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Only POST method is allowed');
    }
    
    // Get the action and data from POST
    $action = isset($_POST['action']) ? trim($_POST['action']) : '';
    
    // Validate action
    if (empty($action)) {
        throw new Exception('Action is required');
    }
    
    // Load rate limiter for auth endpoints
    if (file_exists(__DIR__ . '/../config/rate_limit.php')) {
        require_once __DIR__ . '/../config/rate_limit.php';
        
        // Apply rate limiting to sensitive auth actions before handling
        switch ($action) {
            case 'login':
                // The demo's public logins get their own, roomier limit: visitors switch between the
                // demo roles (owner, manager, waiter, chef, rider…) far faster than 5 logins a minute.
                require_once __DIR__ . '/../config/demo_restaurant.php';
                if (isDemoLogin((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
                    $demoLimit = checkRateLimit('demo_login_' . getAuthRateLimitIdentifier(), 60, 60);
                    if (!$demoLimit['allowed']) {
                        http_response_code(429);
                        echo json_encode(['success' => false, 'message' => $demoLimit['message'], 'retry_after' => $demoLimit['retry_after']]);
                        exit;
                    }
                } else {
                    applyAuthRateLimit('login');
                }
                break;
            case 'signup':
                applyAuthRateLimit('signup');
                break;
            case 'forgotPassword':
            case 'forgotPasswordOtp':
                applyAuthRateLimit('forgotPwd');
                break;
            case 'resetPassword':
            case 'resetPasswordOtp':
                applyAuthRateLimit('resetPwd');
                break;
        }
    }
    
    // The public demo restaurant (login demo / demo, /demo): visitors can try everything, but not
    // lock others out, swap payment keys, upload files or rename it (the website URL comes from the
    // name). Everything else they change is undone by the next demo reset.
    require_once __DIR__ . '/../config/demo_restaurant.php';
    if (isDemoRestaurantSession()) {
        $demoBlocked = ['updateProfile', 'changePassword', 'updatePaymentGateway', 'updateSystemSettings',
                        'uploadRestaurantLogo', 'uploadBusinessQR', 'removeBusinessQR'];
        if (in_array($action, $demoBlocked, true)) {
            echo json_encode(['success' => false, 'message' => 'This is turned off in the demo restaurant.']);
            exit();
        }
        if ($action === 'updateRestaurantSettings') $_POST['restaurant_name'] = DEMO_RESTAURANT_NAME;
    }

    switch ($action) {
        case 'login':
            handleLogin();
            break;

        case 'googleLogin':
            handleGoogleAppLogin();
            break;
            
        case 'signup':
            handleSignup();
            break;

        case 'signupStep':
            // the sign-up page reports how far a visitor got (Super Admin › Sign-ups funnel)
            require_once __DIR__ . '/../config/onboarding.php';
            $stepConn = function_exists('getConnection') ? getConnection() : null;
            if ($stepConn && in_array($_POST['step'] ?? '', ['opened', 'code_sent', 'verified', 'details'], true)) {
                obFunnel($stepConn, (string)($_POST['token'] ?? ''), (string)$_POST['step'], [
                    'phone' => $_POST['phone'] ?? null, 'country' => $_POST['country'] ?? null,
                    'restaurant_name' => $_POST['restaurant_name'] ?? null, 'source' => $_POST['source'] ?? null]);
            }
            echo json_encode(['success' => true]);
            break;
            
        case 'logout':
            handleLogout();
            break;
            
        case 'updateProfile':
            handleUpdateProfile();
            break;
            
        case 'changePassword':
            handleChangePassword();
            break;
            
        case 'updateRestaurantSettings':
            handleUpdateRestaurantSettings();
            break;

        case 'toggleOrderType':
            handleToggleOrderType();
            break;

        case 'updateSystemSettings':
            handleUpdateSystemSettings();
            break;

        case 'updatePaymentGateway':
            handleUpdatePaymentGateway();
            break;
            
        case 'uploadRestaurantLogo':
            handleUploadRestaurantLogo();
            break;
            
        case 'uploadBusinessQR':
            handleUploadBusinessQR();
            break;
            
        case 'removeBusinessQR':
            handleRemoveBusinessQR();
            break;
            
        case 'forgotPassword':
            handleForgotPassword();
            break;

        case 'resetPassword':
            handleResetPassword();
            break;

        case 'forgotPasswordOtp':
            handleForgotPasswordOtp();
            break;

        case 'resetPasswordOtp':
            handleResetPasswordOtp();
            break;

        default:
            throw new Exception('Invalid action');
    }
    
} catch (PDOException $e) {
    // Database error - log full error, show generic message to user
    error_log("Database error in auth.php: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    
    // Clear any output
    ob_clean();
    
    // Return generic error message to user (don't expose server details)
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Incorrect username or password',
        'error_code' => 'DB_ERROR'
    ], JSON_UNESCAPED_UNICODE);
    exit();
    
} catch (Exception $e) {
    // General error - log full error, show user-friendly message
    error_log("Error in auth.php: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    
    // Clear any output
    ob_clean();
    
    // For login errors, show generic message. For other errors, show the message
    $userMessage = $e->getMessage();
    if (stripos($e->getMessage(), 'username') !== false || 
        stripos($e->getMessage(), 'password') !== false || 
        stripos($e->getMessage(), 'invalid') !== false ||
        stripos($e->getMessage(), 'login') !== false) {
        $userMessage = 'Incorrect username or password';
    }
    
    // Return JSON error
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $userMessage,
        'error_code' => 'GENERAL_ERROR'
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// Don't flush output buffer here - let each function handle it

function handleLogin() {
    // Re-acquire session lock so we can write $_SESSION vars
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    
    // Validate input
    if (empty($username) || empty($password)) {
        throw new Exception('Username and password are required');
    }
    
    // Check if input looks like an email
    $isEmail = filter_var($username, FILTER_VALIDATE_EMAIL);
    
    // First, try to find in users table (Admin)
    // Try username first, then email if input looks like email
    if ($isEmail) {
        // If input is email, try to find by email
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = null; // Free statement
        
        // If not found by email, try username as fallback
        if (!$user) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt = null; // Free statement
        }
    } else {
        // If not email, try username first
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = null; // Free statement
        
        // If not found by username and input contains @, try email as fallback
        if (!$user && strpos($username, '@') !== false) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt = null; // Free statement
        }
    }
    
    // an owner can also type their phone number (the new sign-up has no username to remember). Only when
    // exactly one owner account has that number; otherwise this is skipped and the staff check below runs as before.
    if (!$user && preg_match('/^\+?[\d\s\-]{7,16}$/', $username)) {
        $digits = preg_replace('/\D/', '', $username);
        $last = substr($digits, -10);
        if (strlen($last) >= 7) {
            $ph = $pdo->prepare("SELECT * FROM users WHERE phone LIKE ? AND is_active = 1 LIMIT 5");
            $ph->execute(['%' . $last]);
            $hits = array_values(array_filter($ph->fetchAll(PDO::FETCH_ASSOC), function ($r) use ($last) {
                return substr(preg_replace('/\D/', '', (string)$r['phone']), -strlen($last)) === $last;
            }));
            if (count($hits) === 1) $user = $hits[0];
        }
    }

    if ($user && password_verify($password, $user['password'])) {
        authBlockedIpGate($pdo, $user['restaurant_id'], $username);
        // Admin/User login success — clear failed attempts
        if (function_exists('clearFailedAttempts')) {
            clearFailedAttempts(getAuthRateLimitIdentifier(), $username);
        }
        
        // ── Audit: successful admin login + new-device detection ──
        try {
            $isNewDevice = loginLogIsNewDevice($pdo, $user['restaurant_id']);
            loginLogWrite($pdo, [
                'restaurant_id' => $user['restaurant_id'],
                'username' => $user['username'],
                'user_type' => 'admin',
                'actor_name' => $user['username'],
                'outcome' => 'success',
                'is_new_device' => $isNewDevice,
            ]);
            if ($isNewDevice) {
                error_log(sprintf('NEW DEVICE: admin %s (restaurant %s) logged in from a never-seen-before device/IP %s', $user['username'], $user['restaurant_id'], loginLogClientIp()));
                try {
                    require_once __DIR__ . '/../config/mail_engine.php';
                    mailNewDevice($pdo, (string)$user['restaurant_id'], (string)$user['username'], loginLogClientIp(), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
                } catch (Throwable $e) { error_log('new device email: ' . $e->getMessage()); }
            }
        } catch (Exception $logErr) {
            error_log('auth.php: login log (admin success) failed: ' . $logErr->getMessage());
        }

        // ── New-device WhatsApp OTP gate (app + web) ──
        $deviceGate = enforceDeviceTrust($pdo, 'admin', (int)$user['id'], $user['phone'] ?? '', $user['restaurant_id']);
        if ($deviceGate !== null) {
            ob_clean();
            echo json_encode($deviceGate, JSON_UNESCAPED_UNICODE);
            exit();
        }

        resetLoginIdentity();
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['restaurant_id'] = $user['restaurant_id'];
        $_SESSION['restaurant_name'] = $user['restaurant_name'];
        $_SESSION['user_type'] = 'admin';
        $_SESSION['role'] = 'Admin';
        
        // Regenerate session ID after successful login for security
        regenerateSessionAfterLogin();
        require_once __DIR__ . '/../config/activity_log.php';
        logActivity($pdo, $user['restaurant_id'], 'login.owner', 'Logged in', [], null, null, ['name' => (string)$user['username'], 'role' => 'Owner', 'staff_id' => null]);
        
        // Clear any output before JSON
        ob_clean();
        
        echo json_encode([
            'success' => true,
            'message' => 'Login successful',
            'redirect' => '../views/dashboard.php',
            'data' => [
                'username' => $user['username'],
                'restaurant_id' => $user['restaurant_id'],
                'restaurant_name' => $user['restaurant_name'],
                'user_type' => 'admin',
                'role' => 'Admin'
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }
    
    // If not found in users table, check staff table
    // Try email first, then phone as username
    // Staff emails/phones are only unique within a restaurant, so every match is
    // tried and the one whose password fits is used (LIMIT 1 used to pick an
    // arbitrary row: another restaurant could add the same email and take over
    // or block the login). Two matches with the same password: refused.
    // Only restaurants that aren't switched off (u.is_active): staff of a disabled
    // restaurant can't log in, same as its owner.
    $staffStmt = $pdo->prepare("SELECT s.*, u.restaurant_name FROM staff s JOIN users u ON s.restaurant_id = u.restaurant_id AND u.is_active = 1 WHERE (s.email = ? OR s.phone = ?) AND s.is_active = 1 ORDER BY s.id LIMIT 20");
    $staffStmt->execute([$username, $username]);
    $staffMatches = array_values(array_filter($staffStmt->fetchAll(PDO::FETCH_ASSOC), function ($row) use ($password) {
        return password_verify($password, (string)$row['password']);
    }));
    $staffStmt = null; // Free statement
    if (count($staffMatches) > 1) {
        error_log(sprintf('auth.php: staff login "%s" matches %d accounts in different restaurants — refused', $username, count($staffMatches)));
        ob_clean();
        echo json_encode(['success' => false, 'message' => 'This email or phone is used by more than one restaurant. Ask your restaurant owner to change it on your staff account.'], JSON_UNESCAPED_UNICODE);
        exit();
    }
    $staff = $staffMatches[0] ?? null;

    if ($staff) {
        authBlockedIpGate($pdo, $staff['restaurant_id'], $username);
        // Staff login success — clear failed attempts
        if (function_exists('clearFailedAttempts')) {
            clearFailedAttempts(getAuthRateLimitIdentifier(), $username);
        }
        
        // ── Audit: successful staff login + new-device detection ──
        try {
            $isNewDevice = loginLogIsNewDevice($pdo, $staff['restaurant_id']);
            loginLogWrite($pdo, [
                'restaurant_id' => $staff['restaurant_id'],
                'username' => $staff['member_name'],
                'user_type' => 'staff',
                'actor_name' => $staff['member_name'],
                'outcome' => 'success',
                'is_new_device' => $isNewDevice,
            ]);
            if ($isNewDevice) {
                error_log(sprintf('NEW DEVICE: staff %s (restaurant %s) logged in from a never-seen-before device/IP %s', $staff['member_name'], $staff['restaurant_id'], loginLogClientIp()));
                try {
                    require_once __DIR__ . '/../config/mail_engine.php';
                    mailNewDevice($pdo, (string)$staff['restaurant_id'], 'Staff member ' . $staff['member_name'], loginLogClientIp(), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
                } catch (Throwable $e) { error_log('new device email: ' . $e->getMessage()); }
            }
        } catch (Exception $logErr) {
            error_log('auth.php: login log (staff success) failed: ' . $logErr->getMessage());
        }

        // ── New-device WhatsApp OTP gate (app + web) ──
        $deviceGate = enforceDeviceTrust($pdo, 'staff', (int)$staff['id'], $staff['phone'] ?? '', $staff['restaurant_id']);
        if ($deviceGate !== null) {
            ob_clean();
            echo json_encode($deviceGate, JSON_UNESCAPED_UNICODE);
            exit();
        }

        resetLoginIdentity();
        $_SESSION['staff_id'] = $staff['id'];
        $_SESSION['username'] = $staff['member_name'];
        $_SESSION['email'] = $staff['email'];
        $_SESSION['restaurant_id'] = $staff['restaurant_id'];
        $_SESSION['restaurant_name'] = $staff['restaurant_name'] ?? 'Restaurant';
        $_SESSION['user_type'] = 'staff';
        $_SESSION['role'] = $staff['role'];

        // A Custom member's ticked screens, kept on the session.
        //
        // Every API checks its permission before it loads db_connection.php, and
        // rgCustomPermissions() cannot load that file itself — getConnection() reads globals, and a
        // require inside a function turns them into locals. So without this the check ran with no
        // database to ask, fell back to "dashboard only" and refused everything else: the browser
        // reported "Session expired. Please login again." on a session that was perfectly alive.
        //
        // The database stays the authority wherever it is already loaded: rgCustomPermissions()
        // re-reads it there and refreshes this copy. In practice that means a change the owner
        // makes lands the next time the member loads a page that opens the database — the
        // dashboard does — and not on the API call right after it. Revoking has the same lag.
        if (($staff['role'] ?? '') === 'Custom') {
            $list = json_decode((string)($staff['permissions'] ?? ''), true);
            $_SESSION['custom_permissions'] = is_array($list) ? array_values($list) : [];
        }

        // Regenerate session ID after successful login for security
        regenerateSessionAfterLogin();
        require_once __DIR__ . '/../config/activity_log.php';
        logActivity($pdo, $staff['restaurant_id'], 'login.staff', 'Logged in', [], 'staff', $staff['id'], ['name' => (string)$staff['member_name'], 'role' => (string)$staff['role'], 'staff_id' => (int)$staff['id']]);
        
        // Redirect based on role to appropriate dashboard
        $role = $staff['role'];
        switch ($role) {
            case 'Waiter':
                $redirect = '../views/waiter_dashboard.php';
                break;
            case 'Chef':
            case 'Bartender':   // the same screen, bar tickets only
                $redirect = '../views/chef_dashboard.php';
                break;
            case 'Manager':
                $redirect = '../views/manager_dashboard.php';
                break;
            case 'Delivery':
                $redirect = '../views/rider_dashboard.php';
                break;
            case 'Cashier':
                $redirect = '../views/manager_dashboard.php';
                break;
            case 'Admin':
            case 'Custom':   // the full dashboard, with the screens they were not given taken off
                             // the menu (config/page_permissions.php)
            default:
                $redirect = '../views/dashboard.php';
                break;
        }
        
        // Clear any output before JSON
        ob_clean();
        
        echo json_encode([
            'success' => true,
            'message' => 'Login successful',
            'redirect' => $redirect,
            'data' => [
                'username' => $staff['member_name'],
                'restaurant_id' => $staff['restaurant_id'],
                'restaurant_name' => $staff['restaurant_name'] ?? 'Restaurant',
                'user_type' => 'staff',
                'role' => $staff['role']
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }
    
    // If not found in users or staff, check branch_admins table
    // Auto-create tables if missing
    try { $pdo->query("SELECT id FROM branch_admins LIMIT 1"); } catch (PDOException $e) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_admins (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            display_name VARCHAR(100) DEFAULT NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_restaurant_links (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_admin_id INT NOT NULL,
            restaurant_id VARCHAR(10) NOT NULL,
            label VARCHAR(100) DEFAULT NULL,
            FOREIGN KEY (branch_admin_id) REFERENCES branch_admins(id) ON DELETE CASCADE
        )");
    }
    $branchStmt = $pdo->prepare("SELECT * FROM branch_admins WHERE username = ? AND is_active = 1 LIMIT 1");
    $branchStmt->execute([$username]);
    $branchAdmin = $branchStmt->fetch(PDO::FETCH_ASSOC);
    $branchStmt = null;

    if ($branchAdmin && password_verify($password, $branchAdmin['password_hash'])) {
        // Branch admin login success — clear failed attempts
        if (function_exists('clearFailedAttempts')) {
            clearFailedAttempts(getAuthRateLimitIdentifier(), $username);
        }

        // Get linked restaurants (switched-off restaurants left out, like their own staff logins).
        // Fetched before the audit below: it used to read $linked before this ran, so branch-admin
        // logins never reached the login log.
        $linkStmt = $pdo->prepare("
            SELECT brl.restaurant_id, brl.label, u.restaurant_name
            FROM branch_restaurant_links brl
            JOIN users u ON u.restaurant_id = brl.restaurant_id AND u.is_active = 1
            WHERE brl.branch_admin_id = ?
        ");
        $linkStmt->execute([$branchAdmin['id']]);
        $linked = $linkStmt->fetchAll(PDO::FETCH_ASSOC);
        $linkStmt = null;

        if (empty($linked)) {
            throw new Exception('No linked restaurants found for this account');
        }
        authBlockedIpGate($pdo, $linked[0]['restaurant_id'], $username);

        // ── Audit: successful branch-admin login + new-device detection ──
        try {
            $firstLinked = $linked[0]['restaurant_id'] ?? null;
            if ($firstLinked) {
                $isNewDevice = loginLogIsNewDevice($pdo, $firstLinked);
                loginLogWrite($pdo, [
                    'restaurant_id' => $firstLinked,
                    'username' => $branchAdmin['username'],
                    'user_type' => 'branch_admin',
                    'actor_name' => $branchAdmin['username'],
                    'outcome' => 'success',
                    'is_new_device' => $isNewDevice,
                ]);
            }
        } catch (Exception $logErr) {
            error_log('auth.php: login log (branch admin success) failed: ' . $logErr->getMessage());
        }

        resetLoginIdentity();
        $_SESSION['branch_admin_id'] = $branchAdmin['id'];
        $_SESSION['username'] = $branchAdmin['username'];
        $_SESSION['user_type'] = 'branch_admin';
        $_SESSION['role'] = 'Branch Admin';
        $_SESSION['linked_restaurants'] = $linked;
        $_SESSION['restaurant_id'] = $linked[0]['restaurant_id'];
        $_SESSION['restaurant_name'] = $linked[0]['restaurant_name'];
        // Act as the current branch's admin account (see api/switch_restaurant.php)
        $branchUserStmt = $pdo->prepare("SELECT id FROM users WHERE restaurant_id = ? LIMIT 1");
        $branchUserStmt->execute([$linked[0]['restaurant_id']]);
        $branchUserId = $branchUserStmt->fetchColumn();
        if ($branchUserId) {
            $_SESSION['user_id'] = (int)$branchUserId;
        }

        regenerateSessionAfterLogin();

        ob_clean();
        echo json_encode([
            'success' => true,
            'message' => 'Login successful',
            'redirect' => '../views/branches.php',
            'data' => [
                'username' => $branchAdmin['username'],
                'restaurant_id' => $linked[0]['restaurant_id'],
                'restaurant_name' => $linked[0]['restaurant_name'],
                'user_type' => 'branch_admin',
                'role' => 'Branch Admin',
                'linked_restaurants' => $linked
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Track failed login attempt for progressive lockout
    if (function_exists('trackFailedAttempt') && function_exists('getAuthRateLimitIdentifier')) {
        trackFailedAttempt(getAuthRateLimitIdentifier(), $username);
    }
    
    // ── Audit: failed login attempt ──
    // logged AFTER trackFailedAttempt so the log row can reflect whether
    // this attempt triggered a lockout (>= 10 strikes in the window).
    try {
        $conn2 = function_exists('getConnection') ? getConnection() : $pdo;
        $failedStmt = $conn2->prepare("SELECT restaurant_id FROM users WHERE username = ? OR email = ? LIMIT 1");
        $failedStmt->execute([$username, $username]);
        $failedRow = $failedStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $failedRestId = $failedRow['restaurant_id'] ?? null;
        $failedStaffRow = null;
        if (!$failedRestId) {
            $failedStaffStmt = $conn2->prepare("SELECT restaurant_id FROM staff WHERE email = ? OR phone = ? LIMIT 1");
            $failedStaffStmt->execute([$username, $username]);
            $failedStaffRow = $failedStaffStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $failedRestId = $failedStaffRow['restaurant_id'] ?? null;
        }
        
        // Was the lockout just triggered by THIS attempt? (read what
        // trackFailedAttempt wrote to disk)
        $justLocked = false;
        $rateLimitDir = __DIR__ . '/../tmp/rate_limits';
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '_', getAuthRateLimitIdentifier());
        $lockFile = $rateLimitDir . '/' . $safeId . '_lockout.json';
        if (file_exists($lockFile) && (time() - filemtime($lockFile)) < 5) {
            $justLocked = true;
        }
        
        loginLogWrite($conn2, [
            'restaurant_id' => $failedRestId,
            'username' => $username,
            'user_type' => $failedRow ? 'admin' : ($failedStaffRow ? 'staff' : 'unknown'),
            'actor_name' => null,
            'outcome' => $justLocked ? 'locked_out' : 'failed',
        ]);
    } catch (Exception $logErr) {
        error_log('auth.php: login log (failure) failed: ' . $logErr->getMessage());
    }
    
    // If neither found, throw error
    throw new Exception('Invalid username, email or password');
}

/**
 * Partner app "Continue with Google": the app opened Google in the browser and got back a
 * single-use pass (config/google_login.php); trade it for the same session a password login
 * gives. Google already verified the person, so this device is trusted from now on.
 */
function handleGoogleAppLogin() {
    require_once __DIR__ . '/../config/google_login.php';
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $pdo = getConnection();
    $p = googleLoginConsumeToken($pdo, (string)($_POST['token'] ?? ''), 'app');
    if (!$p) throw new Exception('Google sign-in expired. Please try again.');
    $account = googleLoginFindAccount($pdo, $p['email']);
    if (!$account) {
        throw new Exception('No RestroGrow account uses ' . $p['email'] . '. Ask your restaurant owner to add this email, or sign up at restrogrow.com.');
    }
    [$redirect, $data] = googleLoginStartSession($pdo, $account);
    $deviceId = trim((string)($_POST['device_id'] ?? ''));
    if ($deviceId !== '' && function_exists('trustDevice')) {
        try { trustDevice($pdo, $account['type'], (int)$account['row']['id'], $deviceId); } catch (Throwable $e) { error_log('trust device after Google login: ' . $e->getMessage()); }
    }
    ob_clean();
    echo json_encode(['success' => true, 'message' => 'Login successful', 'redirect' => $redirect, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit();
}

function handleSignup() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    // strip_tags(): restaurant_name is rendered in the superadmin panel (and
    // elsewhere) — a raw HTML/script payload here used to be able to run in
    // the superadmin's session the next time they opened their dashboard.
    // Every render site is also being escaped, but stripping markup at the
    // source closes it in depth rather than relying on every future render
    // site remembering to escape.
    $restaurantName = isset($_POST['restaurant_name']) ? trim(strip_tags($_POST['restaurant_name'])) : '';
    $country = isset($_POST['country']) ? trim($_POST['country']) : '';
    $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';
    require_once __DIR__ . '/../config/onboarding.php';
    obEnsure($pdo);
    $businessType = isset($_POST['business_type'], OB_TYPES[$_POST['business_type']]) ? $_POST['business_type'] : null;
    $city = isset($_POST['city']) ? mb_substr(trim(strip_tags((string)$_POST['city'])), 0, 80) : '';
    // the new 3-step sign-up doesn't ask for a username: one is made from the restaurant name (old pages still send one)
    if ($username === '' && $restaurantName !== '') $username = obMakeUsername($pdo, $restaurantName, $email);

    // Validate input
    if (empty($username) || empty($email) || empty($password) || empty($restaurantName) || empty($country) || empty($phone)) {
        throw new Exception('All fields are required');
    }

    // Derive default currency from the chosen country (still editable later in Settings)
    $countryInfo = getCountryByName($country);
    $currencySymbol = $countryInfo['currency_symbol'] ?? '₹';

    if (strlen($username) < 3) {
        throw new Exception('Username must be at least 3 characters long');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Please enter a valid email address');
    }

    if (strlen($password) < 6) {
        throw new Exception('Password must be at least 6 characters long');
    }

    if (strlen($restaurantName) < 2) {
        throw new Exception('Restaurant name must be at least 2 characters long');
    }

    // Validate phone against the chosen country's expected local-number
    // length so obviously wrong numbers (too short/long, wrong country
    // entirely) don't get silently accepted — this also matters because
    // password reset for staff logs in by phone number.
    if ($countryInfo) {
        $phoneDigits = preg_replace('/\D/', '', $phone);
        $dialDigits = preg_replace('/\D/', '', $countryInfo['dial_code']);
        // Tolerate the country code being typed as part of the number
        if (strlen($phoneDigits) > $countryInfo['phone_max'] && strpos($phoneDigits, $dialDigits) === 0) {
            $phoneDigits = substr($phoneDigits, strlen($dialDigits));
        }
        if (strlen($phoneDigits) < $countryInfo['phone_min'] || strlen($phoneDigits) > $countryInfo['phone_max']) {
            $expected = $countryInfo['phone_min'] === $countryInfo['phone_max']
                ? $countryInfo['phone_min'] . ' digits'
                : $countryInfo['phone_min'] . '-' . $countryInfo['phone_max'] . ' digits';
            throw new Exception("Please enter a valid phone number for {$country} ({$expected})");
        }
    }

    // Require the phone to have gone through WhatsApp OTP verification
    // (otp.php, action=verify) before an account can be created — closes
    // off signup to anyone who can't receive a WhatsApp message at that
    // number. Scoped under a fixed 'SIGNUP' restaurant_id since there's no
    // real restaurant_id yet at this point (one is only generated below).
    // Came through "Continue with Google" with this same email: Google already confirmed the
    // person, so that replaces the WhatsApp code (every other detail is still required).
    $gp = $_SESSION['google_owner_pending'] ?? null;
    $viaGoogle = is_array($gp) && (int)($gp['exp'] ?? 0) > time() && strtolower($email) === ($gp['email'] ?? '');
    // A private sign-up link from Super Admin (restrogrow.com/join/<code>, config/signup_invites.php):
    // RestroGrow already knows this client, so the link replaces the WhatsApp code too.
    $invite = null;
    $inviteCode = strtolower(trim((string)($_POST['invite_code'] ?? '')));
    if ($inviteCode !== '') {
        require_once __DIR__ . '/../config/signup_invites.php';
        $invite = inviteFind($pdo, $inviteCode);
        if (!$invite) throw new Exception('This sign-up link is not valid.');
        if (($why = inviteProblem($invite)) !== '') throw new Exception($why);
    }
    $phoneDigits = preg_replace('/\D/', '', $phone);
    if (!$viaGoogle && !$invite && !isPhoneVerifiedRecently($pdo, 'SIGNUP', $phoneDigits, 'owner_signup')) {
        throw new Exception('Please verify your phone number via WhatsApp before creating your account.');
    }

    // Check if username or email already exists
    $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
    $checkStmt->execute([$username]);
    if ($checkStmt->fetchColumn() > 0) {
        throw new Exception('Username already exists');
    }

    $checkEmailStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
    $checkEmailStmt->execute([$email]);
    if ($checkEmailStmt->fetchColumn() > 0) {
        throw new Exception('An account with this email already exists');
    }

    // Generate restaurant ID
    $restaurantId = generateRestaurantId();

    // Hash password
    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

    // one use of the sign-up link (given back if the account can't be made); its own trial length if it has one
    if ($invite && !inviteTake($pdo, (int)$invite['id'])) throw new Exception('This sign-up link has already been used.');
    // 0 = no free trial: the trial ends today, and from tomorrow the owner pays to keep going
    $trialDays = $invite && $invite['trial_days'] !== null ? max(0, min(365, (int)$invite['trial_days'])) : obTrialDays($pdo);
    $source = $viaGoogle ? 'google' : ($invite ? 'invite' : 'phone');

    // Insert new user with the free trial (Super Admin › Platform › trial days, 7 by default), currency derived from chosen country
    $insertStmt = $pdo->prepare("
        INSERT INTO users (username, email, password, restaurant_id, restaurant_name, country, phone, currency_symbol, subscription_status, trial_end_date, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'trial', DATE_ADD(CURRENT_DATE(), INTERVAL " . $trialDays . " DAY), NOW(), NOW())
    ");
    try {
        $result = $insertStmt->execute([$username, $email, $hashedPassword, $restaurantId, $restaurantName, $country, $phone, $currencySymbol]);
    } catch (Throwable $e) {
        if ($invite) inviteGiveBack($pdo, (int)$invite['id']);
        throw $e;
    }
    if ($invite) {
        if ($result) inviteRecord($pdo, (int)$invite['id'], $restaurantId);
        else inviteGiveBack($pdo, (int)$invite['id']);
    }
    // the country's own time zone and tax name/rate (Nepal: Asia/Kathmandu, VAT 13% off until they switch it on)
    if ($result) applyCountryDefaults($pdo, $restaurantId, $country);
    if ($result) {
        try {
            $pdo->prepare('UPDATE users SET business_type = ?, city = ?, signup_source = ? WHERE restaurant_id = ?')
                ->execute([$businessType, $city !== '' ? $city : null, $source, $restaurantId]);
            // set up to suit the type of place: a cloud kitchen has no dine-in (switch it on in Settings any time)
            if ($businessType === 'cloud_kitchen') $pdo->prepare('UPDATE users SET enable_dinein = 0 WHERE restaurant_id = ?')->execute([$restaurantId]);
        } catch (Throwable $e) { error_log('signup extras: ' . $e->getMessage()); }
        obFunnel($pdo, (string)($_POST['signup_token'] ?? ''), 'created', ['phone' => $phone, 'country' => $country, 'restaurant_name' => $restaurantName,
                 'restaurant_id' => $restaurantId, 'source' => $source]);
        // which website visit brought this restaurant (Instagram, Google, a campaign…), and from where
        require_once __DIR__ . '/../config/site_visitors.php';
        siteAttribute($pdo, 'signup', (string)$restaurantId);
    }

    if ($result) {
        // welcome email to the owner + "new signup" to the RestroGrow team (queued, sent after this reply)
        try {
            require_once __DIR__ . '/../config/mail_engine.php';
            mailOwnerWelcome($pdo, $restaurantId);
            obWelcomeWhatsapp($pdo, $restaurantId);   // only with an approved template (REPEATGROW_WELCOME_TEMPLATE)
        } catch (Throwable $e) { error_log('signup emails: ' . $e->getMessage()); }
    }
    if ($result && $viaGoogle) {
        // signed up with Google: straight into the new dashboard
        unset($_SESSION['google_owner_pending']);
        require_once __DIR__ . '/../config/google_login.php';
        $row = $pdo->prepare('SELECT * FROM users WHERE restaurant_id = ? LIMIT 1');
        $row->execute([$restaurantId]);
        [$redirect] = googleLoginStartSession($pdo, ['type' => 'admin', 'row' => $row->fetch(PDO::FETCH_ASSOC)]);
        echo json_encode(['success' => true, 'message' => 'Account created', 'redirect' => $redirect,
                          'data' => ['username' => $username, 'restaurant_id' => $restaurantId, 'restaurant_name' => $restaurantName]]);
        return;
    }
    if ($result) {
        // the phone was just verified by WhatsApp: open the new dashboard straight away, no second login
        $redirect = '../views/dashboard.php';
        try {
            if (session_status() !== PHP_SESSION_ACTIVE) session_start();   // auth.php closes the session early
            require_once __DIR__ . '/../config/google_login.php';
            $row = $pdo->prepare('SELECT * FROM users WHERE restaurant_id = ? LIMIT 1');
            $row->execute([$restaurantId]);
            resetLoginIdentity();
            $u = $row->fetch(PDO::FETCH_ASSOC);
            $_SESSION['user_id'] = $u['id'];
            $_SESSION['username'] = $u['username'];
            $_SESSION['restaurant_id'] = $u['restaurant_id'];
            $_SESSION['restaurant_name'] = $u['restaurant_name'];
            $_SESSION['user_type'] = 'admin';
            $_SESSION['role'] = 'Admin';
            regenerateSessionAfterLogin();
        } catch (Throwable $e) { error_log('signup auto sign-in: ' . $e->getMessage()); }
        echo json_encode([
            'success' => true,
            'signed_in' => isset($_SESSION['user_id']),
            'redirect' => $redirect,
            'message' => 'Account created successfully',
            'data' => [
                'username' => $username,
                'restaurant_id' => $restaurantId,
                'restaurant_name' => $restaurantName
            ]
        ]);
    } else {
        throw new Exception('Failed to create account');
    }
}

function handleLogout() {
    // Re-acquire session lock before destroying it
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    
    // ── Audit: logout (best-effort, before session data is gone) ──
    try {
        if (isset($_SESSION['restaurant_id'])) {
            $logoutConn = function_exists('getConnection') ? getConnection() : ($pdo ?? null);
            if ($logoutConn) {
                loginLogWrite($logoutConn, [
                    'restaurant_id' => $_SESSION['restaurant_id'],
                    'username' => $_SESSION['username'] ?? null,
                    'user_type' => $_SESSION['user_type'] ?? 'unknown',
                    'actor_name' => $_SESSION['username'] ?? null,
                    'outcome' => 'logout',
                ]);
            }
        }
    } catch (Exception $logErr) {
        error_log('auth.php: logout log failed: ' . $logErr->getMessage());
    }
    
    // Use secure session destruction
    destroySession();
    
    echo json_encode([
        'success' => true,
        'message' => 'Logged out successfully'
    ]);
}

function generateRestaurantId() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }

    // Random ID + existence check + retry, matching the scheme superadmin's
    // own restaurant-creation tool already uses. The previous "read the
    // highest existing ID, add one" approach had two real bugs: (1) it raced
    // under concurrent signups — two requests could read the same max and
    // try to insert the same ID, failing one signup outright; (2) restaurant_id
    // is a VARCHAR, so ORDER BY ... DESC sorts lexicographically, not
    // numerically — once past 999 restaurants, 'RES999' sorts above
    // 'RES1000', so "last + 1" would start regenerating already-used IDs and
    // every signup would fail on the UNIQUE constraint.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $letters = substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ'), 0, 3);
        $digits = str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT);
        $candidate = 'RES' . $letters . $digits;
        $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE restaurant_id = ?");
        $check->execute([$candidate]);
        if ($check->fetchColumn() == 0) {
            return $candidate;
        }
    }

    throw new Exception('Failed to generate a unique restaurant ID. Please try again.');
}

function handleUpdateProfile() {
    // Re-acquire session lock so we can write $_SESSION vars
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    // Check if user is logged in
    if (!isset($_SESSION['user_id'])) {
        throw new Exception('You must be logged in to update your profile');
    }
    
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    
    // Validate input
    if (empty($username)) {
        throw new Exception('Username is required');
    }
    
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Valid email address is required');
    }
    
    if (strlen($username) < 3) {
        throw new Exception('Username must be at least 3 characters long');
    }
    
    $userId = $_SESSION['user_id'];
    
    // Check if username is already taken by another user
    $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
    $checkStmt->execute([$username, $userId]);
    if ($checkStmt->fetch()) {
        throw new Exception('Username already exists');
    }
    
    // Check if email is already taken by another user
    $checkEmailStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
    $checkEmailStmt->execute([$email, $userId]);
    if ($checkEmailStmt->fetch()) {
        throw new Exception('Email already exists');
    }
    
    // Update user profile - handle email column existence
    try {
        $updateStmt = $pdo->prepare("UPDATE users SET username = ?, email = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$username, $email, $userId]);
    } catch (PDOException $e) {
        // If email column doesn't exist, update without it
        if (strpos($e->getMessage(), 'email') !== false || strpos($e->getMessage(), 'Unknown column') !== false) {
            $updateStmt = $pdo->prepare("UPDATE users SET username = ?, updated_at = NOW() WHERE id = ?");
            $result = $updateStmt->execute([$username, $userId]);
        } else {
            throw $e;
        }
    }
    
    if ($result) {
        // Update session
        $_SESSION['username'] = $username;
        
        echo json_encode([
            'success' => true,
            'message' => 'Profile updated successfully',
            'data' => [
                'username' => $username,
                'email' => $email
            ]
        ]);
    } else {
        throw new Exception('Failed to update profile');
    }
}

function handleChangePassword() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    // Check if user is logged in
    if (!isset($_SESSION['user_id'])) {
        throw new Exception('You must be logged in to change your password');
    }
    
    $currentPassword = isset($_POST['currentPassword']) ? $_POST['currentPassword'] : '';
    $newPassword = isset($_POST['newPassword']) ? $_POST['newPassword'] : '';
    
    // Validate input
    if (empty($currentPassword)) {
        throw new Exception('Current password is required');
    }
    
    if (empty($newPassword)) {
        throw new Exception('New password is required');
    }
    
    if (strlen($newPassword) < 6) {
        throw new Exception('New password must be at least 6 characters long');
    }
    
    $userId = $_SESSION['user_id'];
    
    // Get current user password - check both users and staff tables
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // If not found in users table, check staff table
    if (!$user && isset($_SESSION['staff_id'])) {
        $staffStmt = $pdo->prepare("SELECT password FROM staff WHERE id = ?");
        $staffStmt->execute([$_SESSION['staff_id']]);
        $user = $staffStmt->fetch(PDO::FETCH_ASSOC);
    }
    
    if (!$user) {
        throw new Exception('User not found');
    }
    
    // Verify current password
    if (!password_verify($currentPassword, $user['password'])) {
        throw new Exception('Current password is incorrect');
    }
    
    // Hash new password
    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
    
    // Update password in appropriate table
    if (isset($_SESSION['staff_id'])) {
        $updateStmt = $pdo->prepare("UPDATE staff SET password = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$hashedPassword, $_SESSION['staff_id']]);
    } else {
        $updateStmt = $pdo->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$hashedPassword, $userId]);
        if ($result) {
            require_once __DIR__ . '/../config/activity_log.php'; logActivity($pdo, ($_SESSION['restaurant_id'] ?? null), 'settings.password', 'Changed the owner password');
            require_once __DIR__ . '/../config/mcp_oauth.php'; mcpRevokeUser($pdo, (int)$userId);
        }
    }
    
    if ($result) {
        echo json_encode([
            'success' => true,
            'message' => 'Password changed successfully'
        ]);
    } else {
        throw new Exception('Failed to change password');
    }
}

function handleUpdateRestaurantSettings() {
    // Re-acquire session lock so we can write $_SESSION vars
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $isBranchAdmin = isset($_SESSION['branch_admin_id']);

    // Relies on staff sessions never setting $_SESSION['user_id'] (only the
    // restaurant owner login does) and never being treated as a branch
    // admin — there's no PERMISSION_MANAGE_SETTINGS/requirePermission()
    // check here the way most other admin endpoints have, so if that
    // invariant ever changes this gate needs to change with it.
    if ((!isset($_SESSION['user_id']) && !$isBranchAdmin) || !isset($_SESSION['restaurant_id'])) {
        throw new Exception('You must be logged in to update restaurant settings');
    }

    // Resolve the numeric users.id to update. Admins have it directly in the
    // session; branch admins only carry restaurant_id, so look up the owning
    // account (their linked_restaurants list was already validated at switch time).
    if ($isBranchAdmin) {
        $linkedRestaurantIds = array_column($_SESSION['linked_restaurants'] ?? [], 'restaurant_id');
        if (!in_array($_SESSION['restaurant_id'], $linkedRestaurantIds, true)) {
            throw new Exception('You are not authorized to update this restaurant');
        }
        $ownerLookupStmt = $pdo->prepare("SELECT id FROM users WHERE restaurant_id = ? LIMIT 1");
        $ownerLookupStmt->execute([$_SESSION['restaurant_id']]);
        $userId = $ownerLookupStmt->fetchColumn();
        if (!$userId) {
            throw new Exception('Restaurant not found');
        }
    } else {
        $userId = $_SESSION['user_id'];
    }

    $restaurantName = isset($_POST['restaurant_name']) ? trim(strip_tags($_POST['restaurant_name'])) : '';
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';
    $phone2 = isset($_POST['phone_2']) ? trim($_POST['phone_2']) : '';
    $address = isset($_POST['address']) ? trim($_POST['address']) : '';
    $description = isset($_POST['description']) ? trim($_POST['description']) : '';
    $descriptionFormat = isset($_POST['description_format']) ? trim($_POST['description_format']) : 'paragraph';
    $openingHours = isset($_POST['opening_hours']) ? trim($_POST['opening_hours']) : '';
    // Cashfree removed — use PhonePe only
    // Mass assignment protection: fetch existing payment credentials first
    // so they aren't accidentally wiped when saving other settings
    $existingStmt = $pdo->prepare("SELECT phonepe_merchant_id, phonepe_salt_key, phonepe_environment FROM users WHERE id = ?");
    $existingStmt->execute([$userId]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
    // PhonePe keys are changed only in Payments › Payment Gateway (owner only, saved encrypted):
    // this general settings form (branch admins can use it too) always keeps what is saved
    $phonepeMerchantId = $existing['phonepe_merchant_id'] ?? '';
    $phonepeSaltKey = $existing['phonepe_salt_key'] ?? '';
    $phonepeEnvironment = $existing['phonepe_environment'] ?? 'SANDBOX';
    $minimumOrderValue = isset($_POST['minimum_order_value']) && $_POST['minimum_order_value'] !== '' ? floatval($_POST['minimum_order_value']) : 0;
    $packagingCharge = isset($_POST['packaging_charge']) && $_POST['packaging_charge'] !== '' ? floatval($_POST['packaging_charge']) : 0;
    $deliveryRadius = isset($_POST['delivery_radius_km']) && $_POST['delivery_radius_km'] !== '' ? floatval($_POST['delivery_radius_km']) : 0;
    $enableKmDelivery = isset($_POST['enable_km_delivery']) ? (int)$_POST['enable_km_delivery'] : 0;
    $deliveryRatePerKm = isset($_POST['delivery_rate_per_km']) && $_POST['delivery_rate_per_km'] !== '' ? floatval($_POST['delivery_rate_per_km']) : 0;
    $clientLat = isset($_POST['restaurant_lat']) && $_POST['restaurant_lat'] !== '' ? floatval($_POST['restaurant_lat']) : null;
    $clientLng = isset($_POST['restaurant_lng']) && $_POST['restaurant_lng'] !== '' ? floatval($_POST['restaurant_lng']) : null;
    $googleMapsLink = isset($_POST['google_maps_link']) ? trim($_POST['google_maps_link']) : '';
    $ownerName = isset($_POST['owner_name']) ? trim($_POST['owner_name']) : '';
    $enableGst = isset($_POST['enable_gst']) ? (int)$_POST['enable_gst'] : 1;
    $taxName = isset($_POST['tax_name']) && trim($_POST['tax_name']) !== '' ? trim($_POST['tax_name']) : 'GST';
    $taxPercent = isset($_POST['tax_percent']) && $_POST['tax_percent'] !== '' ? (float)$_POST['tax_percent'] : 5.00;
    if ($taxPercent < 0) $taxPercent = 0;
    if ($taxPercent > 100) $taxPercent = 100;
    $enableDelivery = isset($_POST['enable_delivery']) ? (int)$_POST['enable_delivery'] : 1;
    $enableTakeaway = isset($_POST['enable_takeaway']) ? (int)$_POST['enable_takeaway'] : 1;
    $enableDinein = isset($_POST['enable_dinein']) ? (int)$_POST['enable_dinein'] : 1;
    // Off by default — unlike the order-type toggles above, reservations are
    // a new customer-website feature the owner has to opt into.
    $enableReservations = isset($_POST['enable_reservations']) ? (int)$_POST['enable_reservations'] : 0;
    $codEnabled = isset($_POST['cod_enabled']) ? (int)$_POST['cod_enabled'] : 1;
    $enableLanguage = isset($_POST['enable_language']) ? (int)$_POST['enable_language'] : 1;
    // Off by default — the owner opts in and provides their business
    // registration number (GSTIN in India, PAN No in Nepal, etc. — see
    // business_id_helpers.php) to have it printed on the customer bill.
    // The label is whatever the settings form sent, freely editable there —
    // same idea as tax_name/tax_percent.
    $showBusinessId = isset($_POST['show_business_id']) ? (int)$_POST['show_business_id'] : 0;
    $businessIdLabel = isset($_POST['business_id_label']) ? trim($_POST['business_id_label']) : '';
    $businessIdNo = isset($_POST['business_id_no']) ? strtoupper(trim($_POST['business_id_no'])) : '';
    $instagramLink = isset($_POST['instagram_link']) ? trim($_POST['instagram_link']) : '';
    $facebookLink = isset($_POST['facebook_link']) ? trim($_POST['facebook_link']) : '';
    $twitterLink = isset($_POST['twitter_link']) ? trim($_POST['twitter_link']) : '';
    $youtubeLink = isset($_POST['youtube_link']) ? trim($_POST['youtube_link']) : '';
    $linkedinLink = isset($_POST['linkedin_link']) ? trim($_POST['linkedin_link']) : '';
    
    if (empty($restaurantName)) {
        throw new Exception('Restaurant name is required');
    }
    
    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Valid email address is required');
    }
    
    $restaurantId = $_SESSION['restaurant_id'];

    if (!empty($email)) {
        $checkEmailStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $checkEmailStmt->execute([$email, $userId]);
        if ($checkEmailStmt->fetch()) {
            throw new Exception('Email already exists');
        }
    }
    
    
    try {
        ensureReservationsToggleColumn($pdo);
        ensurePanColumns($pdo);
        ensureGstinColumns($pdo);
        ensureBusinessIdColumns($pdo);
        require_once __DIR__ . '/../config/restaurant_contact.php';
        rgEnsureOnce('ensureRestaurantContactColumns', $pdo);
        // The second contact number is written on its own, before the big statement below and
        // whatever that one does: adding it to that statement would mean a database missing any one
        // of its thirty-odd columns loses this too, and that statement already has a fallback path
        // that writes a shorter list of fields.
        if (isset($_POST['phone_2'])) {
            try { $pdo->prepare('UPDATE users SET phone_2 = ? WHERE id = ?')->execute([$phone2 !== '' ? $phone2 : null, $userId]); }
            catch (Throwable $e) { error_log('save phone_2: ' . $e->getMessage()); }
        }
        // The help / complaints number for the bill's "Need help? Contact us:" line.
        if (isset($_POST['help_phone'])) {
            try {
                $hp = trim((string)$_POST['help_phone']);
                $pdo->prepare('UPDATE users SET help_phone = ? WHERE id = ?')->execute([$hp !== '' ? $hp : null, $userId]);
            } catch (Throwable $e) { error_log('save help_phone: ' . $e->getMessage()); }
        }
        // Which of the two is a landline, so the bill says "Phone" rather than "Mob" in front of
        // it (config/restaurant_contact.php). Written here for the same reason as the number.
        if (isset($_POST['phone_is_landline']) || isset($_POST['phone_2_is_landline'])) {
            try {
                // the columns were ensured with phone_2's, a few lines up
                if (isset($_POST['phone_is_landline'])) {
                    $pdo->prepare('UPDATE users SET phone_is_landline = ? WHERE id = ?')
                        ->execute([!empty($_POST['phone_is_landline']) && $_POST['phone_is_landline'] !== '0' ? 1 : 0, $userId]);
                }
                if (isset($_POST['phone_2_is_landline'])) {
                    $pdo->prepare('UPDATE users SET phone_2_is_landline = ? WHERE id = ?')
                        ->execute([!empty($_POST['phone_2_is_landline']) && $_POST['phone_2_is_landline'] !== '0' ? 1 : 0, $userId]);
                }
            } catch (Throwable $e) { error_log('save landline marks: ' . $e->getMessage()); }
        }
        // The starting rating, on its own for the same reason. Blank turns it off; once three customers
        // have rated an order the real average is shown instead. See config/restaurant_rating.php.
        if (isset($_POST['manual_rating']) || isset($_POST['manual_rating_count'])) {
            require_once __DIR__ . '/../config/restaurant_rating.php';
            rgEnsureOnce('ensureRestaurantRatingColumns', $pdo);
            try {
                $mr = rgNormaliseManualRating($_POST['manual_rating'] ?? '');
                $mrc = $mr === null ? null : rgNormaliseManualRatingCount($_POST['manual_rating_count'] ?? '');
                $pdo->prepare('UPDATE users SET manual_rating = ?, manual_rating_count = ? WHERE id = ?')
                    ->execute([$mr, $mrc, $userId]);
            } catch (Throwable $e) { error_log('save manual_rating: ' . $e->getMessage()); }
        }
        require_once __DIR__ . '/../config/activity_log.php'; $__before = activityUserRow($pdo, $userId);
        $updateStmt = $pdo->prepare("UPDATE users SET restaurant_name = ?, email = ?, phone = ?, address = ?, description = ?, description_format = ?, opening_hours = ?, phonepe_merchant_id = ?, phonepe_salt_key = ?, phonepe_environment = ?, minimum_order_value = ?, google_maps_link = ?, owner_name = ?, enable_gst = ?, tax_name = ?, tax_percent = ?, instagram_link = ?, facebook_link = ?, twitter_link = ?, youtube_link = ?, linkedin_link = ?, enable_delivery = ?, enable_takeaway = ?, enable_dinein = ?, enable_reservations = ?, cod_enabled = ?, enable_language = ?, packaging_charge = ?, delivery_radius_km = ?, enable_km_delivery = ?, delivery_rate_per_km = ?, show_business_id = ?, business_id_label = ?, business_id_no = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$restaurantName, $email, $phone, $address, $description, $descriptionFormat, $openingHours, $phonepeMerchantId, $phonepeSaltKey, $phonepeEnvironment, $minimumOrderValue, $googleMapsLink, $ownerName, $enableGst, $taxName, $taxPercent, $instagramLink, $facebookLink, $twitterLink, $youtubeLink, $linkedinLink, $enableDelivery, $enableTakeaway, $enableDinein, $enableReservations, $codEnabled, $enableLanguage, $packagingCharge, $deliveryRadius, $enableKmDelivery, $deliveryRatePerKm, $showBusinessId, $businessIdLabel, $businessIdNo, $userId]);
        // Accept table orders without the Accept/Reject step. Its own guarded statement, for the
        // same reason as the delivery settings below: an unknown column in the big UPDATE above
        // falls back to saving only the restaurant name.
        if ($result && isset($_POST['auto_accept_table_orders'])) {
            try {
                $pdo->prepare('UPDATE users SET auto_accept_table_orders = ? WHERE id = ?')
                    ->execute([(int)$_POST['auto_accept_table_orders'] === 1 ? 1 : 0, $userId]);
            } catch (Throwable $e) { error_log('save auto_accept_table_orders: ' . $e->getMessage()); }
        }

        // How long an unanswered order waits before it cancels itself (config/stale_orders.php).
        // Empty string means "use the default" and is stored as NULL; 0 means this restaurant has
        // switched it off. Own guarded statement, same reason as the one above.
        if ($result && isset($_POST['auto_close_minutes'])) {
            try {
                require_once __DIR__ . '/../config/stale_orders.php';
                staleOrderEnsureColumn($pdo);
                $acRaw = trim((string)$_POST['auto_close_minutes']);
                // a day and a half is as long as this is worth waiting; past that it is "Never"
                $acVal = $acRaw === '' ? null : max(0, min(2160, (int)$acRaw));
                $pdo->prepare('UPDATE users SET auto_close_minutes = ? WHERE id = ?')->execute([$acVal, $userId]);
            } catch (Throwable $e) { error_log('save auto_close_minutes: ' . $e->getMessage()); }
        }

        // Delivery priced on the size of the order. Kept out of the big UPDATE above on purpose: that
        // statement falls back, on an unknown column, to one that saves only the restaurant name — so
        // adding a column there would quietly throw away every other setting on a server that has not
        // run add_order_value_delivery_columns.php yet. Here it just logs and leaves the rest saved.
        if ($result && isset($_POST['enable_order_value_delivery'])) {
            try {
                $ovOn = (int)$_POST['enable_order_value_delivery'] === 1 ? 1 : 0;
                $ovFree = max(0, round((float)($_POST['delivery_free_above'] ?? 0), 2));
                // a percentage over 100 would charge more for the delivery than for the food
                $ovPct = max(0, min(100, round((float)($_POST['delivery_percent'] ?? 0), 2)));
                $pdo->prepare('UPDATE users SET enable_order_value_delivery = ?, delivery_free_above = ?, delivery_percent = ? WHERE id = ?')
                    ->execute([$ovOn, $ovFree, $ovPct, $userId]);
            } catch (Throwable $e) { error_log('save order-value delivery: ' . $e->getMessage()); }
        }

        // bill rule (config/bill_rules.php): only when the Settings form sends it, so other callers keep it
        if ($result && isset($_POST['prices_include_tax'])) {
            require_once __DIR__ . '/../config/bill_rules.php';
            billRulesEnsure($pdo);
            $pdo->prepare('UPDATE users SET prices_include_tax = ?, service_charge_percent = ? WHERE id = ?')
                ->execute([(int)$_POST['prices_include_tax'] === 1 ? 1 : 0, max(0, min(30, round((float)($_POST['service_charge_percent'] ?? 0), 2))), $userId]);
        }
        if ($result) { $__chg = activitySettingsChanged($__before, activityUserRow($pdo, $userId)); if ($__chg) logActivity($pdo, ($_SESSION['restaurant_id'] ?? null), 'settings.restaurant', 'Changed settings: ' . implode(', ', $__chg)); }
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'minimum_order_value') !== false || strpos($msg, 'Unknown column') !== false) {
            try {
                $updateStmt = $pdo->prepare("UPDATE users SET restaurant_name = ?, email = ?, phone = ?, address = ?, opening_hours = ?, updated_at = NOW() WHERE id = ?");
                $result = $updateStmt->execute([$restaurantName, $email, $phone, $address, $openingHours, $userId]);
            } catch (PDOException $e2) {
                $msg2 = $e2->getMessage();
                if (strpos($msg2, 'phone') !== false || strpos($msg2, 'address') !== false || strpos($msg2, 'Unknown column') !== false) {
                            try {
                        $updateStmt = $pdo->prepare("UPDATE users SET restaurant_name = ?, email = ?, updated_at = NOW() WHERE id = ?");
                        $result = $updateStmt->execute([$restaurantName, $email, $userId]);
                    } catch (PDOException $e3) {
                        $msg3 = $e3->getMessage();
                        if (strpos($msg3, 'email') !== false || strpos($msg3, 'Unknown column') !== false) {
                            $updateStmt = $pdo->prepare("UPDATE users SET restaurant_name = ?, updated_at = NOW() WHERE id = ?");
                            $result = $updateStmt->execute([$restaurantName, $userId]);
                        } else {
                            throw $e3;
                        }
                    }
                } else {
                    throw $e2;
                }
            }
        } else {
            throw $e;
        }
    }
    
    if ($result) {
        // The restaurant's web address is built from its name, so a rename moves every one of its
        // pages and leaves its Google results pointing at nothing. Write the address it is leaving
        // behind down; the router sends it on with a 301 (config/slug_history.php).
        require_once __DIR__ . '/../config/slug_history.php';
        rgSlugHistoryRemember($pdo, (string)($__before['restaurant_id'] ?? ($_SESSION['restaurant_id'] ?? '')), (string)($__before['restaurant_name'] ?? ''), $restaurantName);

        // Reset language to English if language support is disabled
        if (!$enableLanguage) {
            try {
                $pdo->prepare("UPDATE users SET language = 'en' WHERE id = ?")->execute([$userId]);
                $_SESSION['language'] = 'en';
            } catch (Exception $e) {}
        }
        
        $_SESSION['restaurant_name'] = $restaurantName;
        if (!empty($email)) {
            $_SESSION['email'] = $email;
        }
        
        // ── Store restaurant coordinates ──
        // Prefer coordinates the client already resolved (via Places Autocomplete or the
        // map picker) — they're more accurate and avoid an extra geocoding call. Only fall
        // back to server-side geocoding when the admin typed the address manually.
        if ($clientLat !== null && $clientLng !== null && $clientLat && $clientLng) {
            $updateCoords = $pdo->prepare("UPDATE users SET restaurant_lat = ?, restaurant_lng = ?, updated_at = NOW() WHERE id = ?");
            $updateCoords->execute([$clientLat, $clientLng, $userId]);
        } elseif ($deliveryRadius > 0 && !empty($address)) {
            // Load env_loader for Google Maps API key if not already loaded
            if (!function_exists('env') && file_exists(__DIR__ . '/../config/env_loader.php')) {
                require_once __DIR__ . '/../config/env_loader.php';
            }
            $geoKey = function_exists('googleMapsApiKey') ? googleMapsApiKey() : '';
            if (!empty($geoKey)) {
                $geoUrl = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . urlencode($address) . '&key=' . $geoKey;
                $ch = curl_init();
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_URL => $geoUrl,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 5,
                        CURLOPT_SSL_VERIFYPEER => true
                    ]);
                    $geoResp = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($httpCode === 200 && $geoResp) {
                        $geoData = json_decode($geoResp, true);
                        if (($geoData['status'] ?? '') === 'OK' && !empty($geoData['results'][0]['geometry']['location'])) {
                            $lat = (float)$geoData['results'][0]['geometry']['location']['lat'];
                            $lng = (float)$geoData['results'][0]['geometry']['location']['lng'];
                            if ($lat && $lng) {
                                $updateCoords = $pdo->prepare("UPDATE users SET restaurant_lat = ?, restaurant_lng = ?, updated_at = NOW() WHERE id = ?");
                                $updateCoords->execute([$lat, $lng, $userId]);
                            }
                        }
                    }
                }
            }
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'Restaurant settings updated successfully',
            'data' => [
                'restaurant_name' => $restaurantName,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'description' => $description,
                'opening_hours' => $openingHours,
                // Cashfree removed
                'phonepe_merchant_id' => maskSecret($phonepeMerchantId),
                'phonepe_salt_key' => maskSecret($phonepeSaltKey),
                'phonepe_environment' => $phonepeEnvironment,
                'minimum_order_value' => $minimumOrderValue,
                'google_maps_link' => $googleMapsLink,
                'owner_name' => $ownerName,
                'enable_gst' => $enableGst,
                'enable_delivery' => $enableDelivery,
                'enable_takeaway' => $enableTakeaway,
                'enable_dinein' => $enableDinein,
                'cod_enabled' => $codEnabled,
                'enable_language' => $enableLanguage,
                'show_business_id' => $showBusinessId,
                'business_id_label' => $businessIdLabel,
                'business_id_no' => $businessIdNo,
                'packaging_charge' => $packagingCharge,
                'instagram_link' => $instagramLink,
                'facebook_link' => $facebookLink,
                'twitter_link' => $twitterLink,
                'youtube_link' => $youtubeLink,
                'linkedin_link' => $linkedinLink
            ]
        ]);
    } else {
        throw new Exception('Failed to update restaurant settings');
    }
}

// Quick on/off toggle for a single order type (dine-in/delivery/takeaway) —
// separate from handleUpdateRestaurantSettings() on purpose: that handler
// rewrites the entire settings form from $_POST, so calling it with just one
// field would blank out everything else (name, phone, tax, links, ...). This
// touches exactly one column, so it's safe to call from a one-tap header
// toggle in the POS app or website without round-tripping the full form.
function handleToggleOrderType() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }

    $isBranchAdmin = isset($_SESSION['branch_admin_id']);

    // Same admin-only gate as handleUpdateRestaurantSettings() — staff
    // sessions never set user_id/branch_admin_id, so they can't reach this.
    if ((!isset($_SESSION['user_id']) && !$isBranchAdmin) || !isset($_SESSION['restaurant_id'])) {
        throw new Exception('You must be logged in to change order type settings');
    }

    if ($isBranchAdmin) {
        $linkedRestaurantIds = array_column($_SESSION['linked_restaurants'] ?? [], 'restaurant_id');
        if (!in_array($_SESSION['restaurant_id'], $linkedRestaurantIds, true)) {
            throw new Exception('You are not authorized to update this restaurant');
        }
        $ownerLookupStmt = $pdo->prepare("SELECT id FROM users WHERE restaurant_id = ? LIMIT 1");
        $ownerLookupStmt->execute([$_SESSION['restaurant_id']]);
        $userId = $ownerLookupStmt->fetchColumn();
        if (!$userId) {
            throw new Exception('Restaurant not found');
        }
    } else {
        $userId = $_SESSION['user_id'];
    }

    // Whitelist — $column is only ever one of these three literals, so it's
    // safe to interpolate into the UPDATE below.
    $columnMap = [
        'dinein' => 'enable_dinein',
        'delivery' => 'enable_delivery',
        'takeaway' => 'enable_takeaway',
    ];
    $type = $_POST['type'] ?? '';
    if (!isset($columnMap[$type])) {
        throw new Exception('Invalid order type');
    }
    $column = $columnMap[$type];
    $enabled = isset($_POST['enabled']) ? ((int)$_POST['enabled'] ? 1 : 0) : null;
    if ($enabled === null) {
        throw new Exception('Missing enabled value');
    }

    $currentStmt = $pdo->prepare("SELECT enable_dinein, enable_takeaway, enable_delivery FROM users WHERE id = ?");
    $currentStmt->execute([$userId]);
    $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        throw new Exception('Restaurant not found');
    }

    if ($enabled === 0) {
        $projected = $current;
        $projected[$column] = 0;
        $anyLeft = ((int)$projected['enable_dinein']) || ((int)$projected['enable_takeaway']) || ((int)$projected['enable_delivery']);
        if (!$anyLeft) {
            throw new Exception('At least one order type must stay enabled');
        }
    }

    $updateStmt = $pdo->prepare("UPDATE users SET {$column} = ?, updated_at = NOW() WHERE id = ?");
    $updateStmt->execute([$enabled, $userId]);
    require_once __DIR__ . '/../config/activity_log.php';
    logActivity($pdo, ($_SESSION['restaurant_id'] ?? null), 'settings.order_type', 'Turned ' . ($enabled ? 'on ' : 'off ') . str_replace(['enable_', '_'], ['', ' '], $column) . ' orders');

    echo json_encode([
        'success' => true,
        'message' => ucfirst($type) . ' orders ' . ($enabled ? 'enabled' : 'disabled'),
        'data' => [
            'enable_dinein' => $column === 'enable_dinein' ? $enabled : (int)$current['enable_dinein'],
            'enable_takeaway' => $column === 'enable_takeaway' ? $enabled : (int)$current['enable_takeaway'],
            'enable_delivery' => $column === 'enable_delivery' ? $enabled : (int)$current['enable_delivery'],
        ]
    ]);
}

function handleUpdatePaymentGateway() {
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }

    // user_id-only (no branch-admin path here, unlike handleUpdateRestaurantSettings)
    // — relies on staff sessions never setting it. No requirePermission()
    // check the way most other admin endpoints have; keep that invariant in
    // mind if this function is ever touched.
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['restaurant_id'])) {
        throw new Exception('You must be logged in to update payment gateway settings');
    }

    require_once __DIR__ . '/../config/phonepe_verify.php';
    $userId = $_SESSION['user_id'];
    $restaurantId = $_SESSION['restaurant_id'];
    $existingStmt = $pdo->prepare('SELECT phonepe_merchant_id, phonepe_salt_key FROM users WHERE id = ?');
    $existingStmt->execute([$userId]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $phonepeMerchantId = mb_substr(trim((string)($_POST['phonepe_merchant_id'] ?? '')), 0, 100);
    // the saved secret is never sent to the page: left blank means "keep the saved one"
    $phonepeSaltKey = trim((string)($_POST['phonepe_salt_key'] ?? ''));
    $phonepeSaltKey = $phonepeSaltKey === '' ? (string)($existing['phonepe_salt_key'] ?? '') : ppSecretSeal(mb_substr($phonepeSaltKey, 0, 200));
    $phonepeEnvironment = strtoupper(trim((string)($_POST['phonepe_environment'] ?? ''))) === 'SANDBOX' ? 'SANDBOX' : 'PRODUCTION';
    $gatewayMode = ($_POST['payment_gateway_mode'] ?? 'own') === 'platform' ? 'platform' : 'own';
    if ($gatewayMode === 'own' && ($phonepeMerchantId === '') !== ($phonepeSaltKey === '')) {
        throw new Exception('Enter both the PhonePe Client ID and the Client Secret.');
    }

    // If platform mode, clear credentials so env() fallback is used
    if ($gatewayMode === 'platform') {
        // Cashfree removed
        $phonepeMerchantId = '';
        $phonepeSaltKey = '';
        $phonepeEnvironment = 'SANDBOX';
    }

    try {
        require_once __DIR__ . '/../config/activity_log.php'; $__before = activityUserRow($pdo, $userId);
        $updateStmt = $pdo->prepare("UPDATE users SET phonepe_merchant_id = ?, phonepe_salt_key = ?, phonepe_environment = ?, payment_gateway_mode = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$phonepeMerchantId, $phonepeSaltKey, $phonepeEnvironment, $gatewayMode, $userId]);
        if ($result) { $__chg = activitySettingsChanged($__before, activityUserRow($pdo, $userId)); if ($__chg) logActivity($pdo, ($_SESSION['restaurant_id'] ?? null), 'settings.payment_gateway', 'Changed payment gateway: ' . implode(', ', $__chg)); }
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'Unknown column') !== false) {
            throw new Exception('Database columns not ready. Please try again.');
        } else {
            throw $e;
        }
    }

    // ── Razorpay ──
    // Saved by its own guarded statement rather than added to the UPDATE above: that one throws
    // "Database columns not ready" on an unknown column, which would stop a restaurant saving its
    // PhonePe keys on a server that has not run add_razorpay_columns.php yet.
    $rzpNotice = '';
    if (isset($_POST['payment_gateway_provider'])) {
        try {
            $provider = strtolower(trim((string)$_POST['payment_gateway_provider'])) === 'razorpay' ? 'razorpay' : 'phonepe';

            $prevStmt = $pdo->prepare('SELECT razorpay_key_secret, razorpay_webhook_secret, razorpay_webhook_id FROM users WHERE id = ?');
            $prevStmt->execute([$userId]);
            $prev = $prevStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $rzpKeyId = mb_substr(trim((string)($_POST['razorpay_key_id'] ?? '')), 0, 64);
            // blank means "keep the saved one", as with the PhonePe secret
            $rzpSecretIn = trim((string)($_POST['razorpay_key_secret'] ?? ''));
            $rzpSecret = $rzpSecretIn === '' ? (string)($prev['razorpay_key_secret'] ?? '') : ppSecretSeal(mb_substr($rzpSecretIn, 0, 128));
            $rzpEnv = strtoupper(trim((string)($_POST['razorpay_environment'] ?? 'TEST'))) === 'LIVE' ? 'LIVE' : 'TEST';

            if ($provider === 'razorpay' && ($rzpKeyId === '') !== ($rzpSecret === '')) {
                throw new Exception('Enter both the Razorpay Key ID and the Key Secret.');
            }
            // a live key in test mode (or the other way round) takes real money by accident, or none at all
            if ($provider === 'razorpay' && $rzpKeyId !== '') {
                $looksLive = stripos($rzpKeyId, 'rzp_live') === 0;
                if ($looksLive && $rzpEnv !== 'LIVE') throw new Exception('That is a live Razorpay key, but the mode is set to Test. Pick Live, or use your test key.');
                if (!$looksLive && stripos($rzpKeyId, 'rzp_test') === 0 && $rzpEnv === 'LIVE') throw new Exception('That is a test Razorpay key, but the mode is set to Live. Pick Test, or use your live key.');
            }

            $webhookSecret = (string)($prev['razorpay_webhook_secret'] ?? '');
            $webhookId = (string)($prev['razorpay_webhook_id'] ?? '');

            // Set the webhook up on their account, so nobody has to paste a URL into a dashboard.
            // Only when it is not already there, and never for a restaurant not using Razorpay.
            if ($provider === 'razorpay' && $rzpKeyId !== '' && $rzpSecret !== '' && $webhookId === '') {
                require_once __DIR__ . '/../config/razorpay.php';
                $hook = rzpEnsureWebhook(
                    ['key_id' => $rzpKeyId, 'key_secret' => ppSecretOpen($rzpSecret)],
                    rzpWebhookUrl(),
                    ppSecretOpen($webhookSecret)
                );
                $webhookSecret = ppSecretSeal($hook['secret']);
                if ($hook['created']) {
                    $webhookId = $hook['id'];
                    $rzpNotice = 'Webhook created on your Razorpay account.';
                } else {
                    // honest about it rather than pretending: the page shows the URL and secret
                    $rzpNotice = 'Keys saved. Razorpay would not let us add the webhook automatically'
                        . ($hook['error'] !== '' ? ' (' . $hook['error'] . ')' : '')
                        . ' — add it by hand using the URL and secret shown below. Payments work either way.';
                }
            }

            $pdo->prepare('UPDATE users SET payment_gateway_provider = ?, razorpay_key_id = ?, razorpay_key_secret = ?,
                                            razorpay_webhook_secret = ?, razorpay_webhook_id = ?, razorpay_environment = ?
                           WHERE id = ?')
                ->execute([$provider, $rzpKeyId, $rzpSecret, $webhookSecret, $webhookId, $rzpEnv, $userId]);
        } catch (PDOException $e) {
            error_log('save razorpay settings: ' . $e->getMessage());   // columns not there yet
        }
    }

    if ($result) {
        echo json_encode([
            'success' => true,
            'message' => 'Payment gateway settings updated successfully' . ($rzpNotice !== '' ? ' — ' . $rzpNotice : ''),
            'data' => [
                // Cashfree removed
                'phonepe_merchant_id' => maskSecret($phonepeMerchantId),
                'phonepe_salt_key' => ppMask(ppSecretOpen($phonepeSaltKey)),
                'phonepe_environment' => $phonepeEnvironment,
                'payment_gateway_mode' => $gatewayMode
            ]
        ]);
    } else {
        throw new Exception('Failed to update payment gateway settings');
    }
}

function handleUpdateSystemSettings() {
    // Re-acquire session lock so we can write $_SESSION vars
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    // Check if user is logged in — relies on staff sessions never setting
    // user_id (only the restaurant owner login does). No requirePermission()
    // check the way most other admin endpoints have; keep that invariant in
    // mind if this function is ever touched.
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['restaurant_id'])) {
        throw new Exception('You must be logged in to update system settings');
    }
    
    $language = isset($_POST['language']) ? trim($_POST['language']) : 'en';
    $country = isset($_POST['country']) ? trim($_POST['country']) : 'India';
    $currencySymbolRaw = isset($_POST['currency_symbol']) ? trim($_POST['currency_symbol']) : '₹';
    $timezone = isset($_POST['timezone']) ? trim($_POST['timezone']) : 'Asia/Kolkata';
    $autoSync = isset($_POST['auto_sync']) ? (int)$_POST['auto_sync'] : 0;
    $notifications = isset($_POST['notifications']) ? (int)$_POST['notifications'] : 0;
    $showInstallApp = isset($_POST['show_install_app']) ? (int)$_POST['show_install_app'] : 0;
    
    // Check if language support is enabled
    $enableLanguageStmt = $pdo->prepare("SELECT enable_language FROM users WHERE id = ?");
    $enableLanguageStmt->execute([$_SESSION['user_id']]);
    $enableLangRow = $enableLanguageStmt->fetch(PDO::FETCH_ASSOC);
    $enableLanguage = isset($enableLangRow['enable_language']) ? (int)$enableLangRow['enable_language'] : 1;
    
    // If language support is disabled, force English
    if (!$enableLanguage) {
        $language = 'en';
    }
    
    // Use centralized Unicode fix function
    require_once __DIR__ . '/../config/unicode_utils.php';
    $currencySymbol = fixCurrencySymbol($currencySymbolRaw);
    
    // Validate input
    if (empty($currencySymbol)) {
        $currencySymbol = '₹';
    }
    
    if (empty($timezone) || !in_array($timezone, timezone_identifiers_list(), true)) {
        $timezone = 'Asia/Kolkata';
    }

    if (empty($language)) {
        $language = 'en';
    }

    if (empty($country)) {
        $country = 'India';
    }

    $userId = $_SESSION['user_id'];
    $restaurantId = $_SESSION['restaurant_id'];
    
    // Ensure language column exists
    require_once __DIR__ . '/../config/translate_utils.php';
    ensureLanguageColumns($pdo, $restaurantId);
    
    // Update system settings - handle column existence gracefully
    try {
        // Try to update with all fields
        require_once __DIR__ . '/../config/activity_log.php'; $__before = activityUserRow($pdo, $userId);
        $updateStmt = $pdo->prepare("UPDATE users SET currency_symbol = ?, country = ?, timezone = ?, language = ?, show_install_app = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$currencySymbol, $country, $timezone, $language, $showInstallApp, $userId]);
        if ($result) { $__after = activityUserRow($pdo, $userId); $__chg = activitySettingsChanged($__before, $__after); if ($__chg) logActivity($pdo, ($_SESSION['restaurant_id'] ?? null), 'settings.system', 'Changed settings: ' . implode(', ', $__chg)); }
    } catch (PDOException $e) {
        // If columns don't exist, try without them
        if (strpos($e->getMessage(), 'currency_symbol') !== false ||
            strpos($e->getMessage(), 'country') !== false ||
            strpos($e->getMessage(), 'timezone') !== false ||
            strpos($e->getMessage(), 'language') !== false ||
            strpos($e->getMessage(), 'Unknown column') !== false) {
            try {
                $updateStmt = $pdo->prepare("UPDATE users SET currency_symbol = ?, timezone = ?, updated_at = NOW() WHERE id = ?");
                $result = $updateStmt->execute([$currencySymbol, $timezone, $userId]);
            } catch (PDOException $e2) {
                $updateStmt = $pdo->prepare("UPDATE users SET updated_at = NOW() WHERE id = ?");
                $result = $updateStmt->execute([$userId]);
            }
        } else {
            throw $e;
        }
    }

    if ($result) {
        // Save to session so it's immediately available
        $_SESSION['currency_symbol'] = $currencySymbol;
        $_SESSION['country'] = $country;
        $_SESSION['language'] = $language;
        
        // Auto-translate all items if language changed to non-English
        if ($language !== 'en') {
            try {
                autoTranslateMenuItems($pdo, $restaurantId, $language);
            } catch (Exception $e) {
                error_log("Auto-translate error: " . $e->getMessage());
            }
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'System settings updated successfully',
            'data' => [
                'currency_symbol' => $currencySymbol,
                'country' => $country,
                'timezone' => $timezone,
                'language' => $language
            ]
        ]);
    } else {
        throw new Exception('Failed to update system settings');
    }
}

function handleUploadRestaurantLogo() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    // Check if user is logged in
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['restaurant_id'])) {
        throw new Exception('You must be logged in to upload restaurant logo');
    }
    
    // The mobile app has no multipart upload path — it sends the picked
    // photo as a base64 data URL instead (same convention as menu item
    // images in menu_items_operations_base64.php). Accept either.
    if (isset($_POST['logoBase64']) && !empty($_POST['logoBase64'])) {
        $base64String = $_POST['logoBase64'];
        if (strpos($base64String, 'data:image/') === 0) {
            $base64String = substr($base64String, strpos($base64String, ',') + 1);
        }
        $logoData = base64_decode($base64String, true);
        if ($logoData === false) {
            throw new Exception('Invalid image data');
        }
        if (strlen($logoData) > 2 * 1024 * 1024) {
            throw new Exception('File size too large. Maximum size is 2MB.');
        }
        $imageInfo = getimagesizefromstring($logoData);
        if ($imageInfo === false) {
            throw new Exception('Invalid image format');
        }
        $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
        if (!in_array($imageInfo[2], $allowedImageTypes)) {
            throw new Exception('Invalid image type. Only JPEG, PNG, GIF, and WebP images are allowed.');
        }
        $mimeTypeMap = [
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_GIF => 'image/gif',
            IMAGETYPE_WEBP => 'image/webp',
        ];
        $mimeType = $mimeTypeMap[$imageInfo[2]];
    } elseif (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['logo'];

        // Validate file extension
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions)) {
            throw new Exception('Invalid file extension. Only JPG, JPEG, PNG, GIF, and WebP files are allowed.');
        }

        // Validate file type via content inspection
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mimeType, $allowedTypes)) {
            throw new Exception('Invalid file type. Only JPEG, PNG, GIF, and WebP images are allowed.');
        }

        // Validate file size (2MB max)
        $maxSize = 2 * 1024 * 1024; // 2MB
        if ($file['size'] > $maxSize) {
            throw new Exception('File size too large. Maximum size is 2MB.');
        }

        // Read image data for database storage
        $logoData = file_get_contents($file['tmp_name']);
        if ($logoData === false) {
            throw new Exception('Failed to read image file');
        }
    } else {
        throw new Exception('No file uploaded or upload error occurred');
    }

    $logoPath = 'db:' . uniqid(); // Reference ID for database storage
    $userId = $_SESSION['user_id'];
    
    // Delete old logo file if exists (for backward compatibility)
    try {
        $oldLogoStmt = $pdo->prepare("SELECT restaurant_logo FROM users WHERE id = ?");
        $oldLogoStmt->execute([$userId]);
        $oldLogo = $oldLogoStmt->fetchColumn();
        
        if ($oldLogo && strpos($oldLogo, 'db:') !== 0 && file_exists(__DIR__ . '/../' . $oldLogo)) {
            @unlink(__DIR__ . '/../' . $oldLogo);
        }
    } catch (PDOException $e) {
        // Ignore if column doesn't exist yet
    }
    
    
    // Try full UPDATE first (with BLOB data)
    $blobStored = false;
    try {
        $updateStmt = $pdo->prepare("UPDATE users SET restaurant_logo = ?, logo_data = ?, logo_mime_type = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$logoPath, $logoData, $mimeType, $userId]);
        $blobStored = true;
    } catch (PDOException $e) {
        error_log("Logo BLOB update failed, falling back: " . $e->getMessage());
    }
    
    if (!$blobStored) {

        // Retry full UPDATE
        try {
            $updateStmt = $pdo->prepare("UPDATE users SET restaurant_logo = ?, logo_data = ?, logo_mime_type = ?, updated_at = NOW() WHERE id = ?");
            $result = $updateStmt->execute([$logoPath, $logoData, $mimeType, $userId]);
            $blobStored = true;
        } catch (PDOException $e) {
            error_log("Logo BLOB retry also failed: " . $e->getMessage());
        }
    }
    
    if (!$blobStored) {
        // Last resort: store reference-only (no BLOB)
        try {
            $updateStmt = $pdo->prepare("UPDATE users SET restaurant_logo = ?, updated_at = NOW() WHERE id = ?");
            $result = $updateStmt->execute([$logoPath, $userId]);
            error_log("WARNING: Logo stored as db: reference only (no BLOB data) — logo_data column is missing or not writable");
        } catch (PDOException $e2) {
            throw new Exception('Failed to update restaurant logo: ' . $e2->getMessage());
        }
    }
    
    if ($result) {
        echo json_encode([
            'success' => true,
            'message' => 'Restaurant logo uploaded successfully',
            'data' => [
                'restaurant_logo' => $logoPath,
                'logo_url' => 'api/image.php?type=logo&id=' . $userId
            ]
        ]);
    } else {
        throw new Exception('Failed to update restaurant logo');
    }
}

function handleUploadBusinessQR() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    if (!isset($_FILES['business_qr']) || $_FILES['business_qr']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('No QR code file uploaded');
    }
    
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $file = $_FILES['business_qr'];
    
    // Validate file extension
    $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions)) {
        throw new Exception('Invalid file extension. Only JPG, JPEG, PNG, GIF, and WebP files are allowed.');
    }
    
    // Verify MIME type from file content (required — never trust extension alone)
    if (!function_exists('finfo_open')) {
        throw new Exception('File type detection not available. Cannot validate uploaded file.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $actualMimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    
    if (!in_array($actualMimeType, $allowedTypes)) {
        throw new Exception('Invalid QR code file type. Allowed: JPEG, PNG, GIF, WebP');
    }
    
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new Exception('QR code file too large (max 5MB)');
    }
    
    // Read image data for database storage
    $qrData = file_get_contents($file['tmp_name']);
    if ($qrData === false) {
        throw new Exception('Failed to read QR code file');
    }
    
    $qrPath = 'db:' . uniqid();
    $userId = $_SESSION['user_id'];
    
    
    // Update business QR code
    try {
        $updateStmt = $pdo->prepare("UPDATE users SET business_qr_code_path = ?, business_qr_code_data = ?, business_qr_code_mime_type = ?, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$qrPath, $qrData, $actualMimeType, $userId]);
    } catch (PDOException $e) {
        throw new Exception('Failed to update business QR code: ' . $e->getMessage());
    }
    
    if ($result) {
        echo json_encode([
            'success' => true,
            'message' => 'Business QR code uploaded successfully',
            'data' => [
                'business_qr_code_path' => $qrPath,
                'qr_code_url' => 'api/image.php?type=business_qr&id=' . $userId
            ]
        ]);
    } else {
        throw new Exception('Failed to update business QR code');
    }
}

function handleRemoveBusinessQR() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $userId = $_SESSION['user_id'];
    
    try {
        $updateStmt = $pdo->prepare("UPDATE users SET business_qr_code_path = NULL, business_qr_code_data = NULL, business_qr_code_mime_type = NULL, updated_at = NOW() WHERE id = ?");
        $result = $updateStmt->execute([$userId]);
        
        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Business QR code removed successfully'
            ]);
        } else {
            throw new Exception('Failed to remove business QR code');
        }
    } catch (PDOException $e) {
        throw new Exception('Failed to remove business QR code: ' . $e->getMessage());
    }
}

function handleForgotPassword() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    
    // Validate input
    if (empty($email)) {
        throw new Exception('Email address is required');
    }
    
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Please enter a valid email address');
    }
    
    // Create password_reset_tokens table if it doesn't exist (do this first for cooldown check)
    try {
        // Check if table exists first
        $checkTable = $pdo->query("SHOW TABLES LIKE 'password_reset_tokens'");
        if ($checkTable->rowCount() == 0) {
            // Create table without foreign key first (to avoid constraint issues)
            $createTableStmt = $pdo->prepare("
                CREATE TABLE IF NOT EXISTS password_reset_tokens (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    token VARCHAR(64) NOT NULL UNIQUE,
                    expires_at DATETIME NOT NULL,
                    used BOOLEAN DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_token (token),
                    INDEX idx_user_id (user_id),
                    INDEX idx_expires_at (expires_at),
                    INDEX idx_created_at (created_at)
                )
            ");
            $createTableStmt->execute();
        }
    } catch (PDOException $e) {
        error_log("Error creating password_reset_tokens table: " . $e->getMessage());
        // Continue anyway - table might already exist or we'll handle it in the insert
    }
    
    // Check cooldown for this email (check BEFORE checking if user exists, for security)
    $cooldownSeconds = 0;
    $requestCount = 0;
    
    try {
        // Count recent reset requests in the last hour for this email
        $cooldownStmt = $pdo->prepare("
            SELECT COUNT(*) as request_count, 
                   MAX(prt.created_at) as last_request,
                   TIMESTAMPDIFF(SECOND, MAX(prt.created_at), NOW()) as seconds_since_last
            FROM password_reset_tokens prt
            JOIN users u ON prt.user_id = u.id
            WHERE u.email = ? 
            AND prt.created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
        ");
        $cooldownStmt->execute([$email]);
        $cooldownData = $cooldownStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($cooldownData) {
            $requestCount = (int)$cooldownData['request_count'];
            $secondsSinceLast = (int)($cooldownData['seconds_since_last'] ?? 0);
            
            // Progressive cooldown:
            // 1st request: no cooldown
            // 2nd request: 60 seconds
            // 3rd request: 60 seconds
            // 4th+ requests: 30 minutes (1800 seconds)
            if ($requestCount >= 4) {
                $requiredCooldown = 1800; // 30 minutes
            } elseif ($requestCount >= 2) {
                $requiredCooldown = 60; // 60 seconds
            } else {
                $requiredCooldown = 0; // No cooldown
            }
            
            // Calculate remaining cooldown
            if ($requiredCooldown > 0 && $secondsSinceLast < $requiredCooldown) {
                $cooldownSeconds = $requiredCooldown - $secondsSinceLast;
            }
        }
    } catch (PDOException $e) {
        // If table doesn't exist yet or query fails, no cooldown (but log error)
        error_log("Error checking cooldown: " . $e->getMessage());
    }
    
    // If cooldown is active, return error (even if user doesn't exist, for security)
    if ($cooldownSeconds > 0) {
        $minutes = floor($cooldownSeconds / 60);
        $seconds = $cooldownSeconds % 60;
        $timeStr = $minutes > 0 ? "{$minutes} minute(s) and {$seconds} second(s)" : "{$seconds} second(s)";
        
        echo json_encode([
            'success' => false,
            'message' => "Please wait {$timeStr} before requesting another password reset.",
            'cooldown_seconds' => $cooldownSeconds
        ]);
        return;
    }
    
    // Check if email exists in users table
    $stmt = $pdo->prepare("SELECT id, username, restaurant_name, email FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Always return success message (security: don't reveal if email exists)
    if (!$user) {
        // Still return success to prevent email enumeration
        echo json_encode([
            'success' => true,
            'message' => 'If the email exists in our system, a password reset link has been sent.'
        ]);
        return;
    }
    
    // Create password reset token
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', strtotime('+5 minutes')); // Token expires in 5 minutes
    
    // Invalidate any existing tokens for this user
    try {
        $invalidateStmt = $pdo->prepare("UPDATE password_reset_tokens SET used = TRUE WHERE user_id = ? AND used = FALSE");
        $invalidateStmt->execute([$user['id']]);
    } catch (PDOException $e) {
        // Ignore if table doesn't exist yet
        error_log("Error invalidating tokens: " . $e->getMessage());
    }
    
    // Insert new token
    try {
        $insertStmt = $pdo->prepare("INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (?, ?, ?)");
        $insertStmt->execute([$user['id'], $token, $expiresAt]);
    } catch (PDOException $e) {
        error_log("Error creating reset token: " . $e->getMessage());
        throw new Exception('Failed to create reset token. Please try again later.');
    }
    
    // Generate reset link
    // Never from the Host header: any domain pointed at us reaches this script (restaurant own domains),
    // so a forged Host used to put the token in a link to the attacker's site. Same rule as customer_auth.php.
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if (in_array($host, ['localhost', '127.0.0.1'], true)) {
        $resetLink = 'http://' . $_SERVER['HTTP_HOST'] . dirname($_SERVER['PHP_SELF']) . '/reset_password.php?token=' . $token;
    } else {
        $resetLink = rtrim((string)(env('APP_URL', '') ?: 'https://restrogrow.com'), '/') . '/main/admin/reset_password.php?token=' . $token;
    }
    
    // Include email configuration if available
    if (file_exists(__DIR__ . '/../config/email_config.php')) {
        require_once __DIR__ . '/../config/email_config.php';
    }
    
    // Send email
    $subject = 'Password Reset Request - ' . $user['restaurant_name'];
    $message = "
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background: #151A2D; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background: #f9f9f9; }
            .button { display: inline-block; padding: 12px 24px; background: #151A2D; color: white; text-decoration: none; border-radius: 5px; margin: 20px 0; }
            .footer { padding: 20px; text-align: center; color: #666; font-size: 12px; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>Password Reset Request</h2>
            </div>
            <div class='content'>
                <p>Hello,</p>
                <p>We received a request to reset your password for your restaurant account: <strong>" . htmlspecialchars($user['restaurant_name']) . "</strong></p>
                <p>Click the button below to reset your password:</p>
                <p style='text-align: center;'>
                    <a href='" . $resetLink . "' class='button'>Reset Password</a>
                </p>
                <p>Or copy and paste this link into your browser:</p>
                <p style='word-break: break-all; color: #666;'>" . $resetLink . "</p>
                <p><strong>This link will expire in 5 minutes.</strong></p>
                <p>If you did not request a password reset, please ignore this email. Your password will remain unchanged.</p>
            </div>
            <div class='footer'>
                <p>This is an automated message. Please do not reply to this email.</p>
            </div>
        </div>
    </body>
    </html>
    ";
    
    // Try to send email using the email helper function if available
    $mailSent = false;
    $mailError = '';
    
    if (function_exists('sendEmail')) {
        // Use SMTP email function
        try {
            require_once __DIR__ . '/../config/mail_engine.php';
            $b = mailPlatformBrand();
            $emailResult = mailSendNow($pdo, 'password_reset', $email, 'Reset your RestroGrow password',
                mailResetHtml($b, 'We got a request to reset the password for <b>' . mailE((string)$user['restaurant_name']) . '</b>. Tap the button to choose a new one.', $resetLink, 5),
                ['brand' => $b, 'redact' => [$token]]);
        } catch (Throwable $e) {
            error_log('reset email (branded): ' . $e->getMessage());
            $emailResult = sendEmail($email, $subject, $message, '', 'accounts');
        }
        if (is_array($emailResult)) {
            $mailSent = $emailResult['success'] ?? false;
            $mailError = $emailResult['error'] ?? '';
        } else {
            // Legacy boolean return
            $mailSent = $emailResult;
        }
        
        if (!$mailSent) {
            if (empty($mailError)) {
                $mailError = 'SMTP email sending failed';
            }
            error_log("Failed to send password reset email via SMTP to: " . $email . " - Error: " . $mailError);
        }
    } else {
        // Fallback to PHP mail() function
        $headers = "MIME-Version: 1.0" . "\r\n";
        $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
        $headers .= "From: Restaurant POS System <noreply@" . $host . ">" . "\r\n";
        
        $mailSent = @mail($email, $subject, $message, $headers);
        
        if (!$mailSent) {
            $lastError = error_get_last();
            $mailError = $lastError ? ($lastError['message'] ?? 'Mail function failed') : 'Mail function returned false';
            error_log("Failed to send password reset email to: " . $email . " - Error: " . $mailError);
        }
    }
    
    // Check if we're in development mode (localhost or local IP)
    $isDevelopment = (
        in_array($host, ['localhost', '127.0.0.1']) || 
        strpos($host, 'localhost') !== false || 
        strpos($host, '127.0.0.1') !== false ||
        strpos($host, '192.168.') !== false ||
        strpos($host, '10.0.') !== false ||
        (isset($_SERVER['SERVER_NAME']) && $_SERVER['SERVER_NAME'] === 'localhost') ||
        (isset($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] === '127.0.0.1')
    );
    
    // Return success message (don't expose reset link in response for security)
    $responseMessage = 'If the email exists in our system, a password reset link has been sent to your email address. Please check your inbox and spam folder.';
    
    if (!$mailSent && !empty($mailError)) {
        error_log("Password reset email failed for: " . $email . " - Error: " . $mailError);
        // Still return success to prevent email enumeration, but log the error
    }
    
    echo json_encode([
        'success' => true,
        'message' => $responseMessage,
        // Don't include reset_link in response for security
        'email_sent' => $mailSent,
        'expires_in' => '5 minutes'
    ]);
}

function handleResetPassword() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        // Fallback to global $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }
    
    $token = isset($_POST['token']) ? trim($_POST['token']) : '';
    $newPassword = isset($_POST['newPassword']) ? $_POST['newPassword'] : '';
    $confirmPassword = isset($_POST['confirmPassword']) ? $_POST['confirmPassword'] : '';
    
    // Validate input
    if (empty($token)) {
        throw new Exception('Reset token is required');
    }
    
    if (empty($newPassword)) {
        throw new Exception('New password is required');
    }
    
    if (strlen($newPassword) < 6) {
        throw new Exception('Password must be at least 6 characters long');
    }
    
    if ($newPassword !== $confirmPassword) {
        throw new Exception('Passwords do not match');
    }
    
    // Ensure password_reset_tokens table exists
    try {
        $checkTable = $pdo->query("SHOW TABLES LIKE 'password_reset_tokens'");
        if ($checkTable->rowCount() == 0) {
            // Create table if it doesn't exist
            $createTableStmt = $pdo->prepare("
                CREATE TABLE IF NOT EXISTS password_reset_tokens (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    token VARCHAR(64) NOT NULL UNIQUE,
                    expires_at DATETIME NOT NULL,
                    used BOOLEAN DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_token (token),
                    INDEX idx_user_id (user_id),
                    INDEX idx_expires_at (expires_at)
                )
            ");
            $createTableStmt->execute();
        }
    } catch (PDOException $e) {
        error_log("Error checking/creating password_reset_tokens table: " . $e->getMessage());
        // Continue anyway, might be a permission issue
    }
    
    // Verify token
    try {
        // First check if token exists and get expiration info
        $stmt = $pdo->prepare("
            SELECT prt.user_id, prt.expires_at, prt.used, u.id, u.username,
                   NOW() as server_time,
                   TIMESTAMPDIFF(SECOND, NOW(), prt.expires_at) as seconds_remaining
            FROM password_reset_tokens prt
            JOIN users u ON prt.user_id = u.id
            WHERE prt.token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $tokenData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$tokenData) {
            throw new Exception('Invalid reset token. Please request a new password reset.');
        }
        
        // Check if token is already used
        if ($tokenData['used']) {
            throw new Exception('This reset token has already been used. Please request a new password reset.');
        }
        
        // Check if token is expired (using server time)
        $currentTime = new DateTime();
        $expiresAt = new DateTime($tokenData['expires_at']);
        
        if ($currentTime > $expiresAt) {
            $minutesExpired = round(($currentTime->getTimestamp() - $expiresAt->getTimestamp()) / 60);
            throw new Exception('Reset token has expired. Please request a new password reset. (Expired ' . $minutesExpired . ' minute(s) ago)');
        }
        
        // Hash new password
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        
        // Update password
        $updateStmt = $pdo->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?");
        $updateResult = $updateStmt->execute([$hashedPassword, $tokenData['user_id']]);
        if ($updateResult) { require_once __DIR__ . '/../config/mcp_oauth.php'; mcpRevokeUser($pdo, (int)$tokenData['user_id']); }
        
        if (!$updateResult) {
            throw new Exception('Failed to update password. Please try again.');
        }
        
        // Mark token as used
        $markUsedStmt = $pdo->prepare("UPDATE password_reset_tokens SET used = TRUE WHERE token = ?");
        $markUsedStmt->execute([$token]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Password has been reset successfully. You can now login with your new password.'
        ]);
        
    } catch (PDOException $e) {
        error_log("Error resetting password: " . $e->getMessage());
        // Check if it's a table doesn't exist error
        if (strpos($e->getMessage(), "doesn't exist") !== false || strpos($e->getMessage(), "Unknown table") !== false) {
            throw new Exception('Password reset system not properly initialized. Please contact support.');
        }
        // For other database errors, provide more helpful message
        throw new Exception('Database error: ' . $e->getMessage());
    }
}

// ── WhatsApp-OTP password reset (alternative to the email-link flow above) ──
// Looks the account up by email (same as handleForgotPassword()) but sends
// the code to the phone already on file and resets the password right in
// the same request, with no email round-trip. Errors are echoed directly
// rather than thrown — the top-level catch above rewrites any message
// containing "password"/"invalid"/"username"/"login" into a generic
// "Incorrect username or password", which would otherwise mangle these.

function handleForgotPasswordOtp() {
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }

    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
        return;
    }

    $stmt = $pdo->prepare("SELECT id, phone, restaurant_id FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Same anti-enumeration shape as handleForgotPassword(): always the
    // same generic message, whether or not the account (or a phone on it)
    // exists, and regardless of whether a fresh code was actually sent or
    // one was already in flight (resend cooldown).
    $generic = 'If this account has a phone number on file, a WhatsApp verification code has been sent to it.';

    if ($user && !empty($user['phone'])) {
        $phoneDigits = preg_replace('/\D/', '', $user['phone']);
        issuePurposeOtp($pdo, $user['restaurant_id'], $phoneDigits, 'password_reset', 60, 300);
    }

    echo json_encode(array_merge(['success' => true, 'message' => $generic], localOtpFields()));
}

function handleResetPasswordOtp() {
    if (function_exists('getConnection')) {
        $pdo = getConnection();
    } else {
        global $pdo;
        if (!isset($pdo) || !($pdo instanceof PDO)) {
            throw new Exception('Database connection not available');
        }
    }

    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    $code = isset($_POST['otp_code']) ? trim($_POST['otp_code']) : '';
    $newPassword = isset($_POST['newPassword']) ? $_POST['newPassword'] : '';
    $confirmPassword = isset($_POST['confirmPassword']) ? $_POST['confirmPassword'] : '';

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Please enter a valid email address']);
        return;
    }
    if (empty($code)) {
        echo json_encode(['success' => false, 'message' => 'Please enter the verification code']);
        return;
    }
    if (strlen($newPassword) < 6) {
        echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters long']);
        return;
    }
    if ($newPassword !== $confirmPassword) {
        echo json_encode(['success' => false, 'message' => 'New passwords do not match']);
        return;
    }

    $stmt = $pdo->prepare("SELECT id, phone, restaurant_id FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || empty($user['phone'])) {
        // Deliberately the same shape as an actually-wrong code — this
        // endpoint must not double as an email-existence prober.
        echo json_encode(['success' => false, 'message' => 'That code is incorrect or has expired.']);
        return;
    }

    // Account-level lockout: 5 wrong codes within 15 minutes locks this
    // account out of the OTP-reset path for 30 minutes, independent of the
    // per-code 5-attempt cap inside verifyPurposeOtpCode() (which only
    // invalidates that one code — requesting a new one resets it).
    $lockoutScope = "pwreset_otp_admin_{$user['id']}";
    $lockedFor = otpAccountLockoutRemaining($lockoutScope);
    if ($lockedFor !== null) {
        echo json_encode(['success' => false, 'message' => 'Too many incorrect codes. Please try again in ' . ceil($lockedFor / 60) . ' minute(s).']);
        return;
    }

    $phoneDigits = preg_replace('/\D/', '', $user['phone']);
    $verify = verifyPurposeOtpCode($pdo, $user['restaurant_id'], $phoneDigits, 'password_reset', $code, 5);
    if (!$verify['success']) {
        trackOtpAccountFailure($lockoutScope, 5, 900, 1800);
        echo json_encode(['success' => false, 'message' => $verify['message']]);
        return;
    }

    clearOtpAccountFailures($lockoutScope);

    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?")->execute([$hashedPassword, $user['id']]);
    require_once __DIR__ . '/../config/mcp_oauth.php';
    mcpRevokeUser($pdo, (int)$user['id']);

    // Invalidate any pending email-link reset tokens too, since the
    // password just changed via this path.
    try {
        $pdo->prepare("UPDATE password_reset_tokens SET used = TRUE WHERE user_id = ? AND used = FALSE")->execute([$user['id']]);
    } catch (Exception $e) {
        // table may not exist yet — harmless
    }

    echo json_encode(['success' => true, 'message' => 'Password reset successfully. You can now log in with your new password.']);
}
?>
