<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once __DIR__ . '/../config/session_config.php';
startSecureSession();

function maskSecret($val) {
    if (!$val || strlen($val) < 4) return '********';
    return str_repeat('*', max(0, strlen($val) - 4)) . substr($val, -4);
}

if (ob_get_level()) {
    ob_clean();
}

header('Content-Type: application/json');
require_once __DIR__ . '/../config/cors_helper.php';
require_once __DIR__ . '/../config/phonepe_verify.php';
allowAppOrigin();
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type');

try {
    $isAdmin = isset($_SESSION['user_id']);
    $isStaff = isset($_SESSION['staff_id']);
    $isBranchAdmin = isset($_SESSION['branch_admin_id']);

    if (!isSessionValid() || (!$isAdmin && !$isStaff && !$isBranchAdmin) || !isset($_SESSION['username']) || !isset($_SESSION['restaurant_id'])) {
        echo json_encode([
            'success' => false,
            'message' => 'Not logged in.'
        ]);
        exit();
    }

    if (file_exists(__DIR__ . '/../db_connection.php')) {
        require_once __DIR__ . '/../db_connection.php';
    } else {
        throw new Exception('Database connection file not found');
    }

    if (function_exists('getConnection')) {
        $conn = getConnection();
    } else {
        global $pdo;
        $conn = $pdo ?? null;
        if (!$conn) {
            throw new Exception('Database connection not available');
        }
    }

    require_once __DIR__ . '/../config/reservation_helpers.php';
    ensureReservationsToggleColumn($conn);
    require_once __DIR__ . '/../config/pan_helpers.php';
    ensurePanColumns($conn);
    require_once __DIR__ . '/../config/gstin_helpers.php';
    ensureGstinColumns($conn);
    require_once __DIR__ . '/../config/business_id_helpers.php';
    ensureBusinessIdColumns($conn);
    require_once __DIR__ . '/../config/restaurant_contact.php';
    rgEnsureOnce('ensureRestaurantContactColumns', $conn);

    $row = [];

    if ($isAdmin) {
        try {
            $stmt = $conn->prepare("SELECT id, subscription_status, trial_end_date, renewal_date, created_at, email, role, phone, phone_2, address, description, description_format, opening_hours, phonepe_merchant_id, phonepe_salt_key, phonepe_environment, minimum_order_value, payment_gateway_type, currency_symbol, country, timezone, restaurant_logo, business_qr_code_path, google_maps_link, owner_name, enable_gst, tax_name, tax_percent, instagram_link, facebook_link, twitter_link, youtube_link, linkedin_link, enable_delivery, enable_takeaway, enable_dinein, enable_reservations, cod_enabled, packaging_charge, delivery_radius_km, restaurant_lat, restaurant_lng, enable_km_delivery, delivery_rate_per_km, enable_order_value_delivery, delivery_free_above, delivery_percent, auto_accept_table_orders, auto_close_minutes, show_business_id, business_id_label, business_id_no FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $_SESSION['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'currency_symbol') !== false || strpos($e->getMessage(), 'timezone') !== false || strpos($e->getMessage(), 'phone') !== false || strpos($e->getMessage(), 'address') !== false || strpos($e->getMessage(), 'opening_hours') !== false || strpos($e->getMessage(), 'Unknown column') !== false) {
                try {
                    $stmt = $conn->prepare("SELECT subscription_status, trial_end_date, renewal_date, created_at, email, role, phone, address, payment_gateway_type FROM users WHERE id = :id LIMIT 1");
                    $stmt->execute([':id' => $_SESSION['user_id']]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                } catch (PDOException $e2) {
                    if (strpos($e2->getMessage(), 'phone') !== false || strpos($e2->getMessage(), 'address') !== false || strpos($e2->getMessage(), 'Unknown column') !== false) {
                        try {
                            $stmt = $conn->prepare("SELECT subscription_status, trial_end_date, renewal_date, created_at, email, role, payment_gateway_type FROM users WHERE id = :id LIMIT 1");
                            $stmt->execute([':id' => $_SESSION['user_id']]);
                            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                        } catch (PDOException $e3) {
                            if (strpos($e3->getMessage(), 'email') !== false || strpos($e3->getMessage(), 'role') !== false || strpos($e3->getMessage(), 'Unknown column') !== false) {
                                $stmt = $conn->prepare("SELECT subscription_status, trial_end_date, renewal_date, created_at, payment_gateway_type FROM users WHERE id = :id LIMIT 1");
                                $stmt->execute([':id' => $_SESSION['user_id']]);
                                $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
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
    } else if ($isStaff) {
        try {
            $stmt = $conn->prepare("SELECT id, member_name, email, role, restaurant_id FROM staff WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $_SESSION['staff_id']]);
            $staffRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            if (!empty($staffRow['restaurant_id'])) {
                // enable_gst/tax_percent/tax_name: the app's POS works its tax out from these, and
                // pos_operations.php rejects any tax that differs from the restaurant's own setting
                // `id AS owner_user_id`: the owner's row id, which is what api/image.php wants for the
                // logo. Without it the staff row's own id was sent instead, and since the two come
                // from different tables it happily matched a *different* restaurant — a client's
                // bills printed with another restaurant's logo on them.
                $restStmt = $conn->prepare("SELECT id AS owner_user_id, restaurant_name, currency_symbol, restaurant_logo, business_qr_code_path, address, phone, phone_2, country, show_business_id, business_id_label, business_id_no, enable_delivery, enable_takeaway, enable_dinein, cod_enabled, enable_gst, tax_name, tax_percent FROM users WHERE restaurant_id = :restaurant_id LIMIT 1");
                $restStmt->execute([':restaurant_id' => $staffRow['restaurant_id']]);
                $restRow = $restStmt->fetch(PDO::FETCH_ASSOC) ?: [];

                $row = array_merge($staffRow, $restRow);
            } else {
                $row = $staffRow;
            }
        } catch (PDOException $e) {
            error_log("PDO Error fetching staff data: " . $e->getMessage());
            $row = [];
        }
    } else if ($isBranchAdmin) {
        try {
            $stmt = $conn->prepare("SELECT id, restaurant_name, currency_symbol, email, phone, address, description, description_format, opening_hours, payment_gateway_type, country, timezone, restaurant_logo, business_qr_code_path, google_maps_link, owner_name, enable_gst, tax_name, tax_percent, instagram_link, facebook_link, twitter_link, youtube_link, linkedin_link, enable_delivery, enable_takeaway, enable_dinein, enable_reservations, cod_enabled, packaging_charge, delivery_radius_km, restaurant_lat, restaurant_lng, enable_km_delivery, delivery_rate_per_km, show_business_id, business_id_label, business_id_no FROM users WHERE restaurant_id = :restaurant_id LIMIT 1");
            $stmt->execute([':restaurant_id' => $_SESSION['restaurant_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            error_log("PDO Error fetching branch admin restaurant data: " . $e->getMessage());
            $row = [];
        }
    }

    if ($isAdmin && !empty($row['subscription_status']) && !empty($row['trial_end_date'])) {
        $subscriptionStatus = $row['subscription_status'];
        $trialEndDate = $row['trial_end_date'];
        $today = date('Y-m-d');

        // same rule as the sweep in db_connection.php: status only (the owner can still log in and renew),
        // and a trial Super Admin extended past trial_end_date runs until renewal_date
        if ($subscriptionStatus === 'trial' && $trialEndDate < $today && (empty($row['renewal_date']) || $row['renewal_date'] < $today)) {
            try {
                $updateStmt = $conn->prepare("UPDATE users SET subscription_status = 'expired' WHERE id = :id AND subscription_status = 'trial'");
                $updateStmt->execute([':id' => $_SESSION['user_id']]);
                $row['subscription_status'] = 'expired';
            } catch (PDOException $e) {
                error_log("Error updating trial expiry: " . $e->getMessage());
            }
        }
    }

    // The starting rating, read on its own rather than added to the big SELECT above: that one falls
    // back to a much shorter column list on any "Unknown column", so one missing column there costs
    // the settings form every other field too.
    $manualRating = null; $manualRatingCount = null;
    try {
        $mrSt = $conn->prepare('SELECT manual_rating, manual_rating_count FROM users WHERE id = :id LIMIT 1');
        $mrSt->execute([':id' => $_SESSION['user_id'] ?? 0]);
        if ($mrRow = $mrSt->fetch(PDO::FETCH_ASSOC)) {
            $manualRating = $mrRow['manual_rating'] === null ? null : (float)$mrRow['manual_rating'];
            $manualRatingCount = $mrRow['manual_rating_count'] === null ? null : (int)$mrRow['manual_rating_count'];
        }
    } catch (PDOException $e) { /* database predates the columns; the form shows the fields empty */ }

    // What the public website is showing right now, so the settings form can tell the owner whether
    // their figure is still in use or their customers' real average has taken over.
    $publicRating = null;
    try {
        require_once __DIR__ . '/../config/restaurant_rating.php';
        $publicRating = rgPublicRating($conn, (string)($_SESSION['restaurant_id'] ?? ''));
    } catch (Throwable $e) { /* never worth failing the session over */ }

    $responseData = [
        'id' => $row['id'] ?? ($_SESSION['user_id'] ?? $_SESSION['staff_id'] ?? null),
        // The owner's users.id — the one that identifies the restaurant, whoever is logged in.
        // A staff session has no user_id of its own, so this used to come back null and every
        // caller fell through to `id`, which for staff is the staff table's id instead.
        'user_id' => $_SESSION['user_id'] ?? ($row['owner_user_id'] ?? null),
        'staff_id' => $_SESSION['staff_id'] ?? null,
        'username' => $_SESSION['username'] ?? ($row['member_name'] ?? null),
        'restaurant_id' => $_SESSION['restaurant_id'],
        'restaurant_name' => $_SESSION['restaurant_name'] ?? ($row['restaurant_name'] ?? 'Restaurant'),
        'email' => $row['email'] ?? $_SESSION['email'] ?? null,
        'phone' => $row['phone'] ?? null,
        'phone_2' => $row['phone_2'] ?? null,   // the second contact number (config/restaurant_contact.php)
        // The numbers with the word that belongs in front of each on a bill - "Phone" for a
        // landline, "Mob" for a mobile (Settings > Restaurant profile > Contact). One list, so
        // the till, the Orders page and the app cannot label the same number three ways, which
        // is what they did: two screens said "Ph:" and one said "Mob:" for the very same number.
        'phone_lines' => (function () use ($conn, $row, &$rgLandline) {
            require_once __DIR__ . '/../config/restaurant_contact.php';
            try {
                $st = $conn->prepare('SELECT phone_is_landline, phone_2_is_landline, help_phone FROM users WHERE restaurant_id = ? LIMIT 1');
                $st->execute([(string)($_SESSION['restaurant_id'] ?? '')]);
                $rgLandline = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $rgLandline = []; }
            return rgPhoneLines($row['phone'] ?? '', $row['phone_2'] ?? '',
                                !empty($rgLandline['phone_is_landline']), !empty($rgLandline['phone_2_is_landline']));
        })(),
        // the marks on their own, so Settings can tick the right boxes when the page opens
        'phone_is_landline' => !empty($rgLandline['phone_is_landline']) ? 1 : 0,
        'phone_2_is_landline' => !empty($rgLandline['phone_2_is_landline']) ? 1 : 0,
        // The numbers the bill's "Need help? Contact us:" line should carry, and the help number
        // on its own so Settings can show it (config/restaurant_contact.php).
        'help_phone' => $rgLandline['help_phone'] ?? null,
        'help_lines' => rgHelpPhones($row['phone'] ?? '', $row['phone_2'] ?? '', $rgLandline['help_phone'] ?? ''),
        'manual_rating' => $manualRating,             // starting rating until customers rate (config/restaurant_rating.php)
        'manual_rating_count' => $manualRatingCount,
        'public_rating' => $publicRating,             // what the website shows, and which of the two it came from
        'address' => $row['address'] ?? null,
        'description' => $row['description'] ?? null,
        'description_format' => $row['description_format'] ?? 'paragraph',
        'opening_hours' => $row['opening_hours'] ?? null,
        'payment_gateway_type' => $row['payment_gateway_type'] ?? 'cash_only',
        'currency_symbol' => isset($row['currency_symbol']) ? (function() use ($row) {
            require_once __DIR__ . '/../config/unicode_utils.php';
            return fixCurrencySymbol($row['currency_symbol']);
        })() : ($_SESSION['currency_symbol'] ?? null),
        'country' => $row['country'] ?? null,
        'timezone' => $row['timezone'] ?? null,
        'restaurant_logo' => $row['restaurant_logo'] ?? null,
        'business_qr_code_path' => $row['business_qr_code_path'] ?? null,
        'role' => $row['role'] ?? $_SESSION['role'] ?? 'Administrator',
        'own_riders' => (function () use ($conn) {
            require_once __DIR__ . '/../config/rider_engine.php';
            return riderOwnRidersOn($conn, (string)$_SESSION['restaurant_id']);
        })(),
        // A hotel or lodge letting rooms: the apps show their Rooms screen only for those, the way
        // own_riders decides the Riders screen. roomsFeatureEnabled() is the same gate the website
        // uses (the owner's switch *and* Super Admin's access), and it swallows its own errors, so a
        // database without the rooms tables can never stop a session being read.
        'enable_rooms' => (function () use ($conn) {
            require_once __DIR__ . '/../config/rooms.php';
            return roomsFeatureEnabled($conn, (string)($_SESSION['restaurant_id'] ?? ''));
        })(),
        
        'subscription_status' => $row['subscription_status'] ?? null,
        'trial_end_date' => $row['trial_end_date'] ?? null,
        'renewal_date' => $row['renewal_date'] ?? null,
        'created_at' => $row['created_at'] ?? null,
        'google_maps_link' => $row['google_maps_link'] ?? null,
        'owner_name' => $row['owner_name'] ?? null,
        'enable_gst' => $row['enable_gst'] ?? 1,
        'tax_name' => $row['tax_name'] ?? 'GST',
        'tax_percent' => isset($row['tax_percent']) ? (float)$row['tax_percent'] : 5.00,
        // prices include tax / service charge (config/bill_rules.php)
        'prices_include_tax' => ($br = (function () use ($conn) { require_once __DIR__ . '/../config/bill_rules.php'; return $conn instanceof PDO ? billRules($conn, (string)($_SESSION['restaurant_id'] ?? '')) : ['inclusive' => false, 'service_percent' => 0]; })())['inclusive'] ? 1 : 0,
        'service_charge_percent' => $br['service_percent'],
        'enable_delivery' => $row['enable_delivery'] ?? 1,
        'enable_takeaway' => $row['enable_takeaway'] ?? 1,
        'enable_dinein' => $row['enable_dinein'] ?? 1,
        'cod_enabled' => $row['cod_enabled'] ?? 1,
        'show_business_id' => $row['show_business_id'] ?? 0,
        // Falls back to a country-based default (GSTIN in India, PAN No in
        // Nepal, PAN elsewhere) whenever the restaurant hasn't customized
        // it yet, so the settings form and the bill always show something
        // sensible even before the owner has touched this field.
        'business_id_label' => (isset($row['business_id_label']) && $row['business_id_label'] !== '')
            ? $row['business_id_label']
            : defaultBusinessIdLabel($row['country'] ?? null),
        'business_id_no' => $row['business_id_no'] ?? null,
        // What the printed bill says beyond the numbers: whether the email, the online-menu link
        // and the logo go on it, and the line at the foot (Settings > Bill). The app's receipt
        // reads this so it prints the same slip as the website, which asks the same helper.
        // Keyed by restaurant_id on purpose - for a staff login `id` is the staff row's own id
        // and belongs to a different table (see the owner_user_id note above).
        // Whether this restaurant's slips carry "Powered by RestroGrow". Super Admin only
        // (config/branding.php) - the app asks the same helper the website does, so a
        // white-label account is white-label on every till it owns.
        'show_branding' => (function () use ($conn) {
            require_once __DIR__ . '/../config/branding.php';
            return brandingShow($conn, (string)($_SESSION['restaurant_id'] ?? ''));
        })(),
        'bill' => (function () use ($conn) {
            require_once __DIR__ . '/../config/bill_display.php';
            return billDisplay($conn, (string)($_SESSION['restaurant_id'] ?? ''));
        })(),
        'minimum_order_value' => $row['minimum_order_value'] ?? 0,
        'packaging_charge' => $row['packaging_charge'] ?? 0,
        'delivery_radius_km' => $row['delivery_radius_km'] ?? 0,
        'restaurant_lat' => (isset($row['restaurant_lat']) && $row['restaurant_lat'] !== '') ? (float)$row['restaurant_lat'] : null,
        'restaurant_lng' => (isset($row['restaurant_lng']) && $row['restaurant_lng'] !== '') ? (float)$row['restaurant_lng'] : null,
        'instagram_link' => $row['instagram_link'] ?? null,
        'facebook_link' => $row['facebook_link'] ?? null,
        'twitter_link' => $row['twitter_link'] ?? null,
        'youtube_link' => $row['youtube_link'] ?? null,
        'linkedin_link' => $row['linkedin_link'] ?? null,
        'phonepe_merchant_id' => !empty($row['phonepe_merchant_id']) ? maskSecret($row['phonepe_merchant_id']) : null,
        'phonepe_salt_key' => !empty($row['phonepe_salt_key']) ? ppMask(ppSecretOpen($row['phonepe_salt_key'])) : null,
        'phonepe_environment' => $row['phonepe_environment'] ?? 'SANDBOX',
        'is_active' => $row['is_active'] ?? 1,
        'linked_restaurants' => $_SESSION['linked_restaurants'] ?? null,
        'user_type' => $_SESSION['user_type'] ?? ($isAdmin ? 'admin' : ($isStaff ? 'staff' : 'branch_admin')),
        // sections Super Admin switched off (config/access_control.php): the apps hide them; polled every 20 s
        'access_off' => ($conn instanceof PDO) ? accessOffPages($conn, (string)$_SESSION['restaurant_id']) : [],
        'session_remaining_time' => SESSION_KEEP_SECONDS,   // config/session_config.php: renewed daily while used
        'session_remaining_minutes' => intdiv(SESSION_KEEP_SECONDS, 60),
        'session_remaining_seconds' => 0,
    ];

    echo json_encode([
        'success' => true,
        'data' => $responseData
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);   // a stray bad byte in an address must not blank the whole reply (print then failed with "Unexpected end of JSON input")

} catch (PDOException $e) {
    error_log("PDO Error in get_session.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred. Please try again later.'
    ]);
    exit();
} catch (Exception $e) {
    error_log("Error in get_session.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'An error occurred. Please try again.'
    ]);
    exit();
}
