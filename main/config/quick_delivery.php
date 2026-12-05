<?php
/**
 * Quick delivery: a local rider booked for a delivery order through a delivery company's API.
 *
 * This file is the **orchestrator** — the provider-agnostic half. Which company is on the other end
 * (Borzo, Shiprocket Quick) is a driver: six functions, the contract in config/delivery_providers.php,
 * the files in config/delivery/. Nothing here knows one company's field names from another's.
 *
 * One RestroGrow account per company pays for every ride from its wallet, so Super Admin switches quick
 * delivery on per restaurant and picks which company it uses (superadmin/quick_delivery.php). The owner
 * then chooses in the Partner app whether riders are booked by themselves (when the order is accepted,
 * or when the food is ready) or by hand, and how long the food takes to cook.
 *
 *   price     the driver's quote()   — nothing is booked; also the customer's delivery charge, when the
 *                                     restaurant passes the rider's fee on (qdCustomerCharge)
 *   book      the driver's book()    — one ride at a time per order; the second company is tried when
 *                                     the first says no (qdChain)
 *   follow    the driver's fetch() + map(), from the order screen, the cron and each company's webhook
 *   cancel    the driver's cancel()  — by hand, or because the order was cancelled
 *
 * A ride is saved in `qd_bookings` (one row per try) and in `delivery_tracking` (`partner` = the
 * provider key, config/rider_engine.php), so the order screens and the customer's tracking page show
 * it; picked up / on the way / delivered move the order exactly like one of the restaurant's own riders.
 *
 * The Shiprocket login, token, pickup address and the address-tidying helpers still live here, because
 * Super Admin's setup page and the Shiprocket driver both use them.
 *
 * .env: see config/delivery/borzo.php and config/delivery/shiprocket.php for each company's keys, plus
 * GEOAPIFY_API_KEY (a map pin's pincode and state). Never for the demo restaurant, only in India.
 */
require_once __DIR__ . '/env_loader.php';
require_once __DIR__ . '/rider_engine.php';
require_once __DIR__ . '/delivery_providers.php';

// SHIPROCKET_API_URL: only to test against a stand-in on a developer's PC
define('QD_API', rtrim((string)(env('SHIPROCKET_API_URL', '') ?: 'https://apiv2.shiprocket.in/v1/external'), '/'));
const QD_PARTNER = 'shiprocket';
const QD_NAME = 'Shiprocket Quick';
// when the rider is booked by itself: never, when the order is accepted, or when the food is ready
const QD_AUTO_MODES = ['off' => 'No, I book each rider', 'accept' => 'When I accept the order', 'ready' => 'When the food is ready'];
// a booking that is still on (not finished or cancelled)
const QD_LIVE = ['booked', 'picked_up', 'on_the_way'];
// how long the food takes to cook, so the rider is asked for when it is ready rather than now
const QD_PREP_MAX = 120;
// how long a delivery price is remembered for one drop (the cart asks, then the order asks again)
const QD_QUOTE_TTL = 600;
// columns a driver may fill in on its own booking row (its own ids; everything else is written here)
const QD_DRIVER_COLUMNS = ['provider_order_id', 'sr_order_id', 'shipment_id', 'awb', 'courier_id'];

/** Are the Shiprocket login details set (.env, or saved in Super Admin)? */
function qdConfigured(): bool
{
    return qdCreds()['email'] !== '' && qdCreds()['password'] !== '';
}

/** The API user: .env when both are there, else the one saved in Super Admin (sa_settings 'qd_login', password sealed). */
function qdCreds(bool $reload = false): array
{
    static $c = null;
    if ($c !== null && !$reload) return $c;
    $email = trim((string)env('SHIPROCKET_EMAIL', '')); $pass = (string)env('SHIPROCKET_PASSWORD', '');
    if ($email !== '' && trim($pass) !== '') return $c = ['email' => $email, 'password' => $pass, 'from' => 'env'];
    $c = ['email' => '', 'password' => '', 'from' => ''];
    $saved = dpSavedKeys('qd_login');
    if (!empty($saved['email'])) $c = ['email' => (string)$saved['email'], 'password' => dpOpen((string)($saved['password'] ?? '')), 'from' => 'saved'];
    return $c;
}

/** Save (or with '' clear) the Shiprocket API user typed into Super Admin; the old token goes too. */
function qdSaveCreds(PDO $conn, string $email, string $password): void
{
    qdEnsure($conn);
    if ($email === '') $conn->exec("DELETE FROM sa_settings WHERE k = 'qd_login'");
    else $conn->prepare("REPLACE INTO sa_settings (k, v) VALUES ('qd_login', ?)")->execute([json_encode(['email' => $email, 'password' => dpSeal($password)])]);
    $conn->exec("DELETE FROM sa_settings WHERE k = 'qd_token'");
    qdCreds(true);
}

// a provider's key at rest: config/delivery_providers.php owns this now, for every company
function qdKey(): ?string { return dpKey(); }
function qdSeal(string $plain): string { return dpSeal($plain); }
function qdOpen(string $stored): string { return dpOpen($stored); }

/** Tables and columns (safe to call often; not inside a transaction). */
function qdEnsure(PDO $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    // MySQL commits the open transaction the moment it sees CREATE TABLE — even "IF NOT EXISTS"
    // against a table that is already there. The website's order API calls this from inside its
    // transaction (qdCustomerCharge → qdSettings → here), so the commit at the end of placing an
    // order then failed with "There is no active transaction" and the customer was told the order
    // could not be placed. Forty-one per cent of delivery orders on 5 Dec 2026.
    //
    // Skip and stay un-done, so the tables are still made the next time this is called with no
    // transaction open — the same guard ensureCombosTables() in config/combo_helpers.php uses.
    if ($conn->inTransaction()) { $done = false; return; }
    riderEnsure($conn);
    $conn->exec("CREATE TABLE IF NOT EXISTS sa_settings (k VARCHAR(60) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->exec("CREATE TABLE IF NOT EXISTS qd_restaurants (
        restaurant_id VARCHAR(10) PRIMARY KEY,
        enabled TINYINT NOT NULL DEFAULT 0,
        auto_mode VARCHAR(10) NOT NULL DEFAULT 'accept',
        pickup_name VARCHAR(36) NULL,
        pickup_sig VARCHAR(64) NULL,
        pickup_pincode VARCHAR(10) NULL,
        pickup_state VARCHAR(60) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->exec("CREATE TABLE IF NOT EXISTS qd_bookings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        restaurant_id VARCHAR(10) NOT NULL,
        order_id INT NOT NULL,
        sr_order_id BIGINT NULL,
        shipment_id BIGINT NULL,
        awb VARCHAR(40) NULL,
        courier_id INT NULL,
        rate DECIMAL(10,2) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'booking',
        sr_status VARCHAR(80) NULL,
        rider_name VARCHAR(100) NULL,
        rider_phone VARCHAR(20) NULL,
        track_url VARCHAR(500) NULL,
        error VARCHAR(255) NULL,
        auto TINYINT NOT NULL DEFAULT 0,
        booked_by VARCHAR(100) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_order (order_id), INDEX idx_rest (restaurant_id, created_at), INDEX idx_status (status), INDEX idx_awb (awb)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // more than one delivery company (the live database has never run local_schema_upgrade.sql, so
    // every new column is added here; AGENTS.md › DB migrations)
    $add = function (string $table, array $cols) use ($conn) {
        $have = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($cols as $c => $def) {
            if (in_array($c, $have, true)) continue;
            try { $conn->exec("ALTER TABLE $table ADD COLUMN $c $def"); }
            catch (PDOException $e) { error_log("qdEnsure $table.$c: " . $e->getMessage()); }
        }
    };
    $add('qd_bookings', [
        // which company this ride is with; every row made before Borzo existed is a Shiprocket one
        'provider' => "VARCHAR(20) NOT NULL DEFAULT 'shiprocket'",
        'provider_order_id' => 'VARCHAR(40) NULL',      // the company's own id for the ride (cancel, status)
        'provider_status' => 'VARCHAR(80) NULL',        // the company's own words (sr_status, for any company)
        'cancel_fee' => 'DECIMAL(10,2) NULL',           // what a late cancellation cost
        'charged' => 'DECIMAL(10,2) NULL',              // what the customer paid for delivery, when passed on
    ]);
    $add('qd_restaurants', [
        'provider' => 'VARCHAR(20) NULL',               // null = whichever company is set up (qdChain)
        'fallback_provider' => 'VARCHAR(20) NULL',      // tried when the first one finds no rider
        'prep_minutes' => 'INT NOT NULL DEFAULT 0',     // how long the food takes, so the rider arrives then
        'pass_charge' => 'TINYINT NOT NULL DEFAULT 0',  // show the rider's fee to the customer at checkout
        'markup_pct' => 'DECIMAL(5,2) NOT NULL DEFAULT 0',
        'pickup_contact_name' => 'VARCHAR(100) NULL',   // who the rider asks for at the counter
        'pickup_phone' => 'VARCHAR(20) NULL',
    ]);
    try { $conn->exec('ALTER TABLE qd_bookings ADD INDEX idx_provider_ref (provider, provider_order_id)'); }
    catch (PDOException $e) { /* already there */ }

    // what a drop was priced at, so the cart and then the order it places don't each pay for a round
    // trip to the delivery company (qdCustomerCharge). charge NULL = "no rider priced this address".
    $conn->exec("CREATE TABLE IF NOT EXISTS qd_quotes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        restaurant_id VARCHAR(10) NOT NULL,
        cache_key CHAR(32) NOT NULL,
        provider VARCHAR(20) NULL,
        cost DECIMAL(10,2) NULL,
        charge DECIMAL(10,2) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_quote (restaurant_id, cache_key),
        INDEX idx_made (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** The restaurant's switch (Super Admin) and the owner's own choices. */
function qdSettings(PDO $conn, string $rid): array
{
    qdEnsure($conn);
    $st = $conn->prepare('SELECT * FROM qd_restaurants WHERE restaurant_id = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $mode = (string)($r['auto_mode'] ?? 'accept');
    $prov = (string)($r['provider'] ?? '');
    $back = (string)($r['fallback_provider'] ?? '');
    return [
        'enabled' => !empty($r['enabled']),
        'auto_mode' => isset(QD_AUTO_MODES[$mode]) ? $mode : 'accept',
        'provider' => isset(DP_PROVIDERS[$prov]) ? $prov : '',
        'fallback_provider' => isset(DP_PROVIDERS[$back]) ? $back : '',
        'prep_minutes' => min(QD_PREP_MAX, max(0, (int)($r['prep_minutes'] ?? 0))),
        'pass_charge' => !empty($r['pass_charge']),
        'markup_pct' => round((float)($r['markup_pct'] ?? 0), 2),
        'pickup_contact_name' => (string)($r['pickup_contact_name'] ?? ''),
        'pickup_phone' => (string)($r['pickup_phone'] ?? ''),
        'pickup_name' => (string)($r['pickup_name'] ?? ''),
        'pickup_sig' => (string)($r['pickup_sig'] ?? ''),
        'pickup_pincode' => (string)($r['pickup_pincode'] ?? ''),
        'pickup_state' => (string)($r['pickup_state'] ?? ''),
    ];
}

function qdSaveSettings(PDO $conn, string $rid, array $set): void
{
    qdEnsure($conn);
    $allowed = ['enabled', 'auto_mode', 'provider', 'fallback_provider', 'prep_minutes', 'pass_charge', 'markup_pct',
        'pickup_contact_name', 'pickup_phone', 'pickup_name', 'pickup_sig', 'pickup_pincode', 'pickup_state'];
    $cols = array_intersect_key($set, array_flip($allowed));
    if (!$cols) return;
    $names = array_keys($cols);
    $sql = 'INSERT INTO qd_restaurants (restaurant_id, ' . implode(', ', $names) . ') VALUES (?' . str_repeat(', ?', count($names)) . ')
            ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(function ($c) { return "$c = VALUES($c)"; }, $names));
    $conn->prepare($sql)->execute(array_merge([$rid], array_values($cols)));
}

/**
 * The companies to try for this restaurant, in order: the one it is set to, then its fallback.
 * A restaurant with no choice saved gets whatever this server has keys for (DP_PROVIDERS order).
 */
function qdChain(PDO $conn, string $rid): array
{
    $s = qdSettings($conn, $rid);
    $chain = [];
    foreach ([$s['provider'], $s['fallback_provider']] as $p) {
        if ($p !== '' && dpConfigured($p) && !in_array($p, $chain, true)) $chain[] = $p;
    }
    if ($chain) return $chain;
    // Nothing chosen for this restaurant: every company that is set up — except one still pointed at
    // its own test server. A ride booked there does not exist, so a real customer would be told a rider
    // was coming and nobody would ever arrive. Super Admin picks a test company for a restaurant by
    // hand when it wants to try one.
    foreach (dpConfiguredProviders() as $p => $name) {
        if (!dpInTestMode($p)) $chain[] = $p;
    }
    return $chain;
}

/** The company a restaurant books with now ('' when none is set up). */
function qdProvider(PDO $conn, string $rid): string
{
    $chain = qdChain($conn, $rid);
    return $chain ? $chain[0] : '';
}

// ── Shiprocket's own calls (its driver and Super Admin's setup page use these) ──

/** One HTTP call. Returns [http code, decoded body (array), raw body]. */
function qdHttp(string $method, string $url, ?array $body = null, string $token = ''): array
{
    $c = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    $ca = trim((string)env('AI_CAINFO', ''));
    if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
    curl_setopt_array($c, $opts);
    $raw = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $err = curl_error($c);
    curl_close($c);
    if ($raw === false) return [0, ['message' => 'Could not reach Shiprocket: ' . $err], ''];
    $data = json_decode((string)$raw, true);
    return [$code, is_array($data) ? $data : [], (string)$raw];
}

/** The API token: kept in sa_settings for 9 days (Shiprocket gives 10). */
function qdToken(PDO $conn, bool $fresh = false): string
{
    qdEnsure($conn);
    if (!$fresh) {
        $saved = json_decode((string)$conn->query("SELECT v FROM sa_settings WHERE k = 'qd_token'")->fetchColumn(), true);
        if (is_array($saved) && !empty($saved['token']) && (int)($saved['exp'] ?? 0) > time()) return (string)$saved['token'];
    }
    if (!qdConfigured()) throw new RuntimeException('Shiprocket is not set up yet: add the API user in Super Admin › Quick delivery (or SHIPROCKET_EMAIL / SHIPROCKET_PASSWORD in .env).');
    $cr = qdCreds();
    [$code, $d] = qdHttp('POST', QD_API . '/auth/login', ['email' => $cr['email'], 'password' => $cr['password']]);
    if ($code !== 200 || empty($d['token'])) {
        throw new RuntimeException('Shiprocket login failed' . (!empty($d['message']) ? ': ' . $d['message'] : ' (HTTP ' . $code . ')') . '. Check the API user ' . ($cr['from'] === 'env' ? 'in .env.' : 'saved in Super Admin.'));
    }
    $conn->prepare("REPLACE INTO sa_settings (k, v) VALUES ('qd_token', ?)")->execute([json_encode(['token' => $d['token'], 'exp' => time() + 9 * 86400])]);
    return (string)$d['token'];
}

/** A logged-in Shiprocket call; logs in again once if the token was refused. Throws with Shiprocket's message. */
function qdApi(PDO $conn, string $method, string $path, ?array $body = null): array
{
    [$code, $d, $raw] = qdHttp($method, QD_API . $path, $body, qdToken($conn));
    if ($code === 401) [$code, $d, $raw] = qdHttp($method, QD_API . $path, $body, qdToken($conn, true));
    if ($code < 200 || $code >= 300) {
        $msg = $d['message'] ?? '';
        // Shiprocket sometimes sends {"address":["…"]} as the message: keep only the words
        if (is_string($msg) && is_array($j = json_decode($msg, true))) $msg = $j;
        if (is_array($msg)) { $flat = []; array_walk_recursive($msg, function ($v) use (&$flat) { $flat[] = (string)$v; }); $msg = implode(' ', $flat); }
        $msg = (string)$msg;
        if (!empty($d['errors']) && is_array($d['errors'])) {
            $first = array_values($d['errors'])[0];
            $msg .= ' ' . (is_array($first) ? implode(' ', $first) : (string)$first);
        }
        dpLogHttp('shiprocket', $method, QD_API . $path, $code, $raw);
        throw new RuntimeException(trim($msg) !== '' ? trim($msg) : 'Shiprocket answered HTTP ' . $code);
    }
    return $d;
}

// ── addresses (every company needs these) ──

/** Pincode, state and city of a map pin: Geoapify (GEOAPIFY_API_KEY), else OpenStreetMap; [] when unknown. */
function qdReverse(float $lat, float $lng): array
{
    static $cache = [];
    $key = round($lat, 5) . ',' . round($lng, 5);
    if (isset($cache[$key])) return $cache[$key];
    if (!$lat || !$lng) return $cache[$key] = [];
    $get = function (string $url) {
        $c = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => 'RestroGrow/1.0 (restrogrow.com)'];
        $ca = trim((string)env('AI_CAINFO', ''));
        if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($c, $opts);
        $raw = curl_exec($c);
        curl_close($c);
        return json_decode((string)$raw, true) ?: [];
    };
    $pin = function ($v) { $v = str_replace(' ', '', (string)$v); return preg_match('/^\d{6}$/', $v) ? $v : ''; };
    $api = trim((string)env('GEOAPIFY_API_KEY', ''));
    if ($api !== '') {
        $r = $get('https://api.geoapify.com/v1/geocode/reverse?' . http_build_query(['lat' => $lat, 'lon' => $lng, 'format' => 'json', 'apiKey' => $api]))['results'][0] ?? [];
        if ($pin($r['postcode'] ?? '') !== '') {
            // Geoapify leaves state out for Delhi (Shiprocket refuses a pickup without one): from the pincode then
            $p = $pin($r['postcode']);
            return $cache[$key] = ['pincode' => $p, 'state' => (string)($r['state'] ?? '') ?: qdStateOfPin($p), 'city' => (string)($r['city'] ?? ($r['county'] ?? ''))];
        }
    }
    // OpenStreetMap's Nominatim (free; a few calls a minute is well inside its limit)
    $a = $get('https://nominatim.openstreetmap.org/reverse?' . http_build_query(['lat' => $lat, 'lon' => $lng, 'format' => 'jsonv2', 'zoom' => 18, 'addressdetails' => 1]))['address'] ?? [];
    return $cache[$key] = [
        'pincode' => $pin($a['postcode'] ?? ''),
        'state' => (string)($a['state'] ?? '') ?: qdStateOfPin($pin($a['postcode'] ?? '')),
        'city' => (string)($a['city'] ?? ($a['town'] ?? ($a['county'] ?? ($a['state_district'] ?? '')))),
    ];
}

/** The state an Indian pincode belongs to, from its first digits (India Post's postal circles); '' when unsure. */
function qdStateOfPin(string $pin): string
{
    if (!preg_match('/^[1-9]\d{5}$/', $pin)) return '';
    // 3-digit prefixes that break off from their 2-digit circle
    $three = ['160' => 'Chandigarh', '194' => 'Ladakh', '246' => 'Uttarakhand', '247' => 'Uttarakhand', '248' => 'Uttarakhand', '249' => 'Uttarakhand',
        '262' => 'Uttarakhand', '263' => 'Uttarakhand', '403' => 'Goa', '605' => 'Puducherry', '737' => 'Sikkim', '744' => 'Andaman and Nicobar Islands',
        '790' => 'Arunachal Pradesh', '791' => 'Arunachal Pradesh', '792' => 'Arunachal Pradesh', '793' => 'Meghalaya', '794' => 'Meghalaya',
        '795' => 'Manipur', '796' => 'Mizoram', '797' => 'Nagaland', '798' => 'Nagaland', '799' => 'Tripura',
        '813' => 'Jharkhand', '814' => 'Jharkhand', '815' => 'Jharkhand', '816' => 'Jharkhand', '825' => 'Jharkhand', '826' => 'Jharkhand',
        '827' => 'Jharkhand', '828' => 'Jharkhand', '829' => 'Jharkhand', '831' => 'Jharkhand', '832' => 'Jharkhand', '833' => 'Jharkhand',
        '834' => 'Jharkhand', '835' => 'Jharkhand'];
    if (isset($three[substr($pin, 0, 3)])) return $three[substr($pin, 0, 3)];
    $two = ['11' => 'Delhi', '12' => 'Haryana', '13' => 'Haryana', '14' => 'Punjab', '15' => 'Punjab', '16' => 'Punjab', '17' => 'Himachal Pradesh',
        '18' => 'Jammu and Kashmir', '19' => 'Jammu and Kashmir', '20' => 'Uttar Pradesh', '21' => 'Uttar Pradesh', '22' => 'Uttar Pradesh',
        '23' => 'Uttar Pradesh', '24' => 'Uttar Pradesh', '25' => 'Uttar Pradesh', '26' => 'Uttar Pradesh', '27' => 'Uttar Pradesh', '28' => 'Uttar Pradesh',
        '30' => 'Rajasthan', '31' => 'Rajasthan', '32' => 'Rajasthan', '33' => 'Rajasthan', '34' => 'Rajasthan', '36' => 'Gujarat', '37' => 'Gujarat',
        '38' => 'Gujarat', '39' => 'Gujarat', '40' => 'Maharashtra', '41' => 'Maharashtra', '42' => 'Maharashtra', '43' => 'Maharashtra', '44' => 'Maharashtra',
        '45' => 'Madhya Pradesh', '46' => 'Madhya Pradesh', '47' => 'Madhya Pradesh', '48' => 'Madhya Pradesh', '49' => 'Chhattisgarh', '50' => 'Telangana',
        '51' => 'Andhra Pradesh', '52' => 'Andhra Pradesh', '53' => 'Andhra Pradesh', '56' => 'Karnataka', '57' => 'Karnataka', '58' => 'Karnataka',
        '59' => 'Karnataka', '60' => 'Tamil Nadu', '61' => 'Tamil Nadu', '62' => 'Tamil Nadu', '63' => 'Tamil Nadu', '64' => 'Tamil Nadu', '67' => 'Kerala',
        '68' => 'Kerala', '69' => 'Kerala', '70' => 'West Bengal', '71' => 'West Bengal', '72' => 'West Bengal', '73' => 'West Bengal', '74' => 'West Bengal',
        '75' => 'Odisha', '76' => 'Odisha', '77' => 'Odisha', '78' => 'Assam', '80' => 'Bihar', '81' => 'Bihar', '82' => 'Bihar', '83' => 'Bihar',
        '84' => 'Bihar', '85' => 'Bihar'];
    return $two[substr($pin, 0, 2)] ?? '';
}

/**
 * Address line 1 / line 2 to try, in order, for Shiprocket ("Address line 1 should have House no /
 * Flat no / Road no"): the address as written (pincode, state and "India" taken off line 1, since they
 * have their own fields), then with its own first number in front ("No. 12, …"), then, only when it
 * has no number at all, "<$kind> No. 1, …". The rider finds the place by the map pin and the phone.
 */
function qdAddressLines(string $address, string $kind, int $max): array
{
    $a = preg_replace('/(?<!\d)[1-9]\d{2}\s?\d{3}(?!\d)/', '', $address);   // the pincode
    $a = preg_replace('/,?\s*\bIndia\b\.?\s*$/i', '', (string)$a);
    $a = trim(preg_replace(['/\s*,\s*(,\s*)+/', '/\s{2,}/'], [', ', ' '], (string)$a), " ,-");
    if ($a === '') $a = trim($address);
    $split = function (string $line1) use ($max) {
        if (mb_strlen($line1) <= $max) return [$line1, ''];
        $cut = mb_strrpos(mb_substr($line1, 0, $max), ',') ?: $max;   // break at a comma when possible
        return [trim(mb_substr($line1, 0, $cut), ' ,'), trim(mb_substr(mb_substr($line1, $cut), 0, 100), ' ,')];
    };
    $out = [$split($a)];
    if (preg_match('/(?<![\w-])[A-Za-z]{0,3}-?\d+[A-Za-z]?(?:[\/-]\d+[A-Za-z]?)?(?![\w-])/', $a, $m)) {
        $no = $m[0];
        // "B-12, Barakhamba Road" → "No. B-12, Barakhamba Road"; "Near X, Shop 4B, Y" → "No. 4B, Near X, Shop 4B, Y"
        if (stripos($a, $no) === 0) $out[] = $split('No. ' . $a);
        elseif (!preg_match('/^\s*(no\.?|#)\s*/i', $a)) $out[] = $split('No. ' . $no . ', ' . $a);
    } else {
        $out[] = $split($kind . ' No. 1, ' . $a);
    }
    return $out;
}

/** Did Shiprocket refuse the address for having no house / flat / road number? */
function qdAddressRefused(Throwable $e): bool
{
    return (bool)preg_match('/house\s*no|flat\s*no|road\s*no/i', $e->getMessage());
}

/** A 6-digit Indian pincode written in an address, or ''. */
function qdPincodeIn(string $text): string
{
    return preg_match('/(?<!\d)([1-9]\d{2}\s?\d{3})(?!\d)/', $text, $m) ? str_replace(' ', '', $m[1]) : '';
}

/** Last 10 digits of an Indian phone number. */
function qdPhone(string $phone): string
{
    return dpPhone10($phone);
}

function qdRestaurant(PDO $conn, string $rid): array
{
    $st = $conn->prepare('SELECT restaurant_id, restaurant_name, email, phone, address, city, country, restaurant_lat, restaurant_lng FROM users WHERE restaurant_id = ? LIMIT 1');
    $st->execute([$rid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

/**
 * The pickup the rider is sent to: the restaurant's row, with the owner's own contact name and phone
 * for the counter laid over it. The address and the map pin always come from Settings › Location, which
 * is the one place they live.
 */
function qdPickupDetails(PDO $conn, string $rid): array
{
    $r = qdRestaurant($conn, $rid);
    if (!$r) throw new InvalidArgumentException('Restaurant not found');
    $s = qdSettings($conn, $rid);
    $r['pickup_contact_name'] = $s['pickup_contact_name'];
    if ($s['pickup_phone'] !== '') $r['phone'] = $s['pickup_phone'];
    if (trim((string)$r['address']) === '') throw new InvalidArgumentException('Add the restaurant\'s address first (Settings › Location).');
    if (!(float)$r['restaurant_lat'] || !(float)$r['restaurant_lng']) throw new InvalidArgumentException('Set the restaurant\'s map pin first (Settings › Location): the rider needs it to find you.');
    if (strlen(dpPhone10((string)$r['phone'])) !== 10) throw new InvalidArgumentException('Add a 10-digit phone number for the rider to call (Settings, or the pickup phone in Delivery settings).');
    return $r;
}

/**
 * The restaurant's pickup address in Shiprocket, added the first time (and again when the address or
 * map pin changes). Returns [pickup_location name, pincode]. Shiprocket only.
 */
function qdPickup(PDO $conn, string $rid): array
{
    $r = qdPickupDetails($conn, $rid);
    $lat = (float)$r['restaurant_lat'];
    $lng = (float)$r['restaurant_lng'];
    $s = qdSettings($conn, $rid);
    $sig = hash('sha256', implode('|', [$r['restaurant_name'], $r['address'], $r['city'], $r['phone'], round($lat, 5), round($lng, 5)]));
    if ($s['pickup_name'] !== '' && $s['pickup_sig'] === $sig && $s['pickup_pincode'] !== '') return [$s['pickup_name'], $s['pickup_pincode']];

    $geo = qdReverse($lat, $lng);
    $pin = qdPincodeIn((string)$r['address']) ?: ($geo['pincode'] ?? '');
    if ($pin === '') throw new InvalidArgumentException('Could not find the restaurant\'s pincode. Add it to the address in Settings › Location.');
    $name = 'RG-' . $rid . '-' . substr($sig, 0, 6);   // Shiprocket's nickname: unique, max 36 characters
    $body = [
        'pickup_location' => $name,
        'name' => mb_substr((string)$r['restaurant_name'], 0, 60),
        'email' => (string)($r['email'] ?: qdCreds()['email']),
        'phone' => dpPhone10((string)$r['phone']),
        'address' => '',   // set below from qdAddressLines()
        'address_2' => '',
        'city' => (string)($r['city'] ?: ($geo['city'] ?? '')),
        'state' => (string)($geo['state'] ?? ''),
        'country' => 'India',
        'pin_code' => $pin,
        'lat' => $lat,
        'long' => $lng,
    ];
    // Shiprocket wants a house / shop number in address line 1: try the address as written, then
    // with a number in front (qdAddressLines), until it takes one
    $lines = qdAddressLines((string)$r['address'], 'Shop', 80);
    foreach ($lines as $i => [$line1, $line2]) {
        $body['address'] = $line1;
        $body['address_2'] = $line2;
        try {
            qdApi($conn, 'POST', '/settings/company/addpickup', $body);
            if ($i > 0) error_log("quick_delivery pickup $rid: Shiprocket wanted a shop number, sent \"$line1\"");
            break;
        } catch (RuntimeException $e) {
            if (preg_match('/already|exist/i', $e->getMessage())) break;   // already there (a second server, or saved before a failure): use it
            if (qdAddressRefused($e) && $i < count($lines) - 1) continue;
            throw new RuntimeException('Could not add the pickup address: ' . $e->getMessage() . (qdAddressRefused($e) ? ' Add your shop or building number to the address in Settings › Location.' : ''));
        }
    }
    qdSaveSettings($conn, $rid, ['pickup_name' => $name, 'pickup_sig' => $sig, 'pickup_pincode' => $pin, 'pickup_state' => (string)($geo['state'] ?? '')]);
    return [$name, $pin];
}

/** The serviceability query for both map pins; returns the Shiprocket Quick option or throws. */
function qdServiceability(PDO $conn, array $q): array
{
    try {
        $d = qdApi($conn, 'GET', '/courier/serviceability/?' . http_build_query($q));
    } catch (RuntimeException $e) {
        $GLOBALS['qd_last_service'] = ['query' => $q, 'error' => $e->getMessage()];
        throw $e;
    }
    // Super Admin › Test price shows this, so a "no rider" can be checked against what Shiprocket said
    $GLOBALS['qd_last_service'] = ['query' => $q, 'answer' => $d];
    $list = $d['data']['available_courier_companies'] ?? ($d['data'] ?? []);
    if (!is_array($list) || !$list) {
        // Shiprocket's own reason, when it gives one
        $why = trim((string)(is_string($d['message'] ?? null) ? $d['message'] : ''));
        throw new RuntimeException('No Shiprocket Quick rider serves this address right now' . ($why !== '' ? ' (Shiprocket: ' . $why . ')' : '') . '.');
    }
    $pick = null;
    foreach ($list as $c) {
        if (!is_array($c)) continue;
        if (stripos((string)($c['courier_name'] ?? ''), 'quick') !== false) { $pick = $c; break; }
        if ($pick === null) $pick = $c;
    }
    if (!$pick) throw new RuntimeException('No Shiprocket Quick rider serves this address right now.');
    return [
        'courier_id' => (int)($pick['courier_company_id'] ?? ($pick['courier_id'] ?? ($pick['id'] ?? 0))),
        'courier_name' => (string)($pick['courier_name'] ?? QD_NAME),
        'rate' => round((float)($pick['rate'] ?? ($pick['rates'] ?? ($pick['freight_charge'] ?? 0))), 2),
        'eta' => (string)($pick['etd'] ?? ($pick['estimated_delivery_days'] ?? '')),
    ];
}

// ── orders ──

function qdOrder(PDO $conn, string $rid, int $orderId): array
{
    $st = $conn->prepare('SELECT * FROM orders WHERE id = ? AND restaurant_id = ? AND deleted_at IS NULL');
    $st->execute([$orderId, $rid]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) throw new InvalidArgumentException('Order not found');
    return $o;
}

/** What the rider collects in cash (0 when paid online). */
function qdCashDue(array $o): float
{
    return ($o['payment_status'] ?? '') === 'Paid' ? 0.0 : max(0.0, round((float)$o['total'] - (float)($o['wallet_paid'] ?? 0), 2));
}

/** The order's latest booking, or null. */
function qdBooking(PDO $conn, int $orderId): ?array
{
    qdEnsure($conn);
    $st = $conn->prepare('SELECT * FROM qd_bookings WHERE order_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$orderId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Write the columns a driver reported on its booking row (only ones it is allowed to fill in). */
function qdBookingSet(PDO $conn, int $bid, array $cols): void
{
    $cols = array_intersect_key($cols, array_flip(QD_DRIVER_COLUMNS));
    if (!$cols) return;
    $sql = 'UPDATE qd_bookings SET ' . implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($cols))) . ' WHERE id = ?';
    try { $conn->prepare($sql)->execute(array_merge(array_values($cols), [$bid])); }
    catch (PDOException $e) { error_log('qdBookingSet ' . $bid . ': ' . $e->getMessage()); }
}

/** Why this order can't get a rider now, or '' when it can. */
function qdBlocker(PDO $conn, string $rid, array $o): string
{
    require_once __DIR__ . '/demo_restaurant.php';
    require_once __DIR__ . '/countries.php';
    if ($rid === DEMO_RESTAURANT_ID) return 'The demo restaurant never books real riders.';
    if (!dpConfiguredProviders()) return 'No delivery company is set up on this server yet.';
    if (!qdSettings($conn, $rid)['enabled']) return 'Quick delivery isn\'t switched on for this restaurant. Ask RestroGrow support.';
    if (!qdChain($conn, $rid)) {
        return qdSettings($conn, $rid)['provider'] !== ''
            ? 'The delivery company chosen for this restaurant isn\'t set up on this server.'
            // every company here is still pointed at its own test server, so a booking would be a rider
            // that does not exist; Super Admin has to pick one deliberately to try it
            : 'No delivery company is ready for real orders yet. Ask RestroGrow support.';
    }
    $r = qdRestaurant($conn, $rid);
    if (!restaurantIsIndia((string)($r['country'] ?? ''))) return 'Quick delivery works only in India.';
    if (($o['order_type'] ?? '') !== 'Delivery') return 'Only delivery orders get a rider.';
    if (in_array($o['order_status'], ['Cancelled', 'Rejected', 'Completed', 'Served'], true)) return 'This order is ' . strtolower($o['order_status']) . '.';
    if (!(float)($o['address_lat'] ?? 0) || !(float)($o['address_lng'] ?? 0)) return 'This order has no map pin for the drop, so a rider can\'t be booked. Use a delivery app below.';
    // cash to collect, and not one company on the chain can collect it: a rider who has not been asked
    // to take the money would leave the restaurant out of pocket, so the order is kept away from them
    if (qdCashDue($o) > 0) {
        $canCollect = array_filter(qdChain($conn, $rid), 'dpCanCollectCash');
        if (!$canCollect) {
            return 'This order is ' . number_format(qdCashDue($o), 2) . ' to collect in cash, and our delivery company is not set up to collect it. '
                . 'Take the payment online first, or use one of your own riders or a delivery app below.';
        }
    }
    $t = $conn->prepare('SELECT partner, rider_staff_id, delivery_status FROM delivery_tracking WHERE order_id = ? LIMIT 1');
    $t->execute([(int)$o['id']]);
    $tr = $t->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!empty($tr['rider_staff_id'])) return 'One of your own riders has this order.';
    $partner = (string)($tr['partner'] ?? '');
    if ($partner !== '' && !dpIsManaged($partner)) return 'This order is already with another delivery app.';
    if (($tr['delivery_status'] ?? '') === 'Delivered') return 'This order is already delivered.';
    $b = qdBooking($conn, (int)$o['id']);
    if ($b && in_array($b['status'], QD_LIVE, true)) return 'A ' . dpName((string)$b['provider']) . ' rider is already booked.';
    if ($b && $b['status'] === 'booking' && strtotime($b['created_at']) > time() - 120) return 'Booking is in progress.';
    return '';
}

/** What a rider costs for this order right now (nothing is booked). */
function qdQuote(PDO $conn, string $rid, int $orderId, string $provider = ''): array
{
    $o = qdOrder($conn, $rid, $orderId);
    $why = qdBlocker($conn, $rid, $o);
    if ($why !== '' && !preg_match('/already booked|in progress/', $why)) throw new InvalidArgumentException($why);
    $chain = qdChain($conn, $rid);
    $provider = $provider !== '' && dpConfigured($provider) ? $provider : ($chain[0] ?? '');
    $driver = dpDriver($provider);
    if (!$driver) throw new InvalidArgumentException('No delivery company is set up on this server yet.');
    $s = qdSettings($conn, $rid);
    $q = $driver['quote']($conn, $rid, qdPickupDetails($conn, $rid), $o, ['cash' => qdCashDue($o), 'prep_minutes' => $s['prep_minutes']]);
    $q['provider'] = $provider;
    $q['provider_name'] = dpName($provider);
    return $q;
}

/**
 * Book a rider for a delivery order. $auto: booked by itself (accept / ready). The restaurant's company
 * is tried first; if it can't find a rider, the fallback company is tried once.
 * Returns the booking row. Throws InvalidArgumentException (nothing to do here) or RuntimeException
 * (the company said no — its own words, which the restaurant is shown).
 */
function qdBook(PDO $conn, string $rid, int $orderId, string $by = '', bool $auto = false, string $only = ''): array
{
    qdEnsure($conn);
    $o = qdOrder($conn, $rid, $orderId);
    $why = qdBlocker($conn, $rid, $o);
    if ($why !== '') throw new InvalidArgumentException($why);
    $chain = $only !== '' && dpConfigured($only) ? [$only] : qdChain($conn, $rid);
    // cash to collect: only companies that can collect it, so the first try isn't one that will refuse
    if (qdCashDue($o) > 0) {
        $able = array_values(array_filter($chain, 'dpCanCollectCash'));
        if ($able) $chain = $able;
    }
    if (!$chain) throw new RuntimeException('No delivery company is set up on this server yet.');

    $last = null;
    foreach ($chain as $i => $provider) {
        try {
            return qdBookWith($conn, $rid, $o, $provider, $by, $auto);
        } catch (InvalidArgumentException $e) {
            throw $e;   // something of ours is missing (no map pin, no phone): another company won't help
        } catch (Throwable $e) {
            $last = $e;
            if (isset($chain[$i + 1])) {
                qdLog($conn, $rid, 'delivery.quick', $o['order_number'] . ' — ' . dpName($provider) . ' found no rider (' . mb_substr($e->getMessage(), 0, 120) . '), trying ' . dpName($chain[$i + 1]), $by);
            }
        }
    }
    throw $last ?? new RuntimeException('Could not book a rider.');
}

/** One try with one company. Makes the booking row (which is also the per-order lock) and fills it in. */
function qdBookWith(PDO $conn, string $rid, array $o, string $provider, string $by, bool $auto): array
{
    $orderId = (int)$o['id'];
    $driver = dpDriver($provider);
    if (!$driver || !dpConfigured($provider)) throw new RuntimeException(dpName($provider) . ' is not set up on this server yet.');
    $s = qdSettings($conn, $rid);

    $tries = $conn->prepare('SELECT COUNT(*) FROM qd_bookings WHERE order_id = ? AND provider = ?');
    $tries->execute([$orderId, $provider]);
    $attempt = (int)$tries->fetchColumn();
    $conn->prepare('INSERT INTO qd_bookings (restaurant_id, order_id, provider, status, auto, booked_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$rid, $orderId, $provider, 'booking', $auto ? 1 : 0, mb_substr($by, 0, 100)]);
    $bid = (int)$conn->lastInsertId();

    try {
        $r = qdPickupDetails($conn, $rid);
        $res = $driver['book']($conn, $rid, $r, $o, [
            'cash' => qdCashDue($o),
            'prep_minutes' => $s['prep_minutes'],
            'attempt' => $attempt,
            'weight_kg' => 1,
            'progress' => function (array $cols) use ($conn, $bid) { qdBookingSet($conn, $bid, $cols); },
        ]);
        $ref = trim((string)($res['ref'] ?? ''));
        if ($ref === '') throw new RuntimeException(dpName($provider) . ' did not give the ride an id.');
        qdBookingSet($conn, $bid, ['provider_order_id' => mb_substr($ref, 0, 40)] + (is_array($res['columns'] ?? null) ? $res['columns'] : []));

        $rate = $res['rate'] === null ? null : round((float)$res['rate'], 2);
        $track = (string)($res['track_url'] ?? '');
        $riderName = trim((string)($res['rider']['name'] ?? '')) ?: dpName($provider) . ' rider';
        $riderPhone = trim((string)($res['rider']['phone'] ?? ''));
        $conn->prepare("UPDATE qd_bookings SET status = 'booked', rate = ?, provider_status = ?, rider_name = ?, rider_phone = ?, track_url = ?, charged = ?, error = NULL WHERE id = ?")
            ->execute([$rate, mb_substr((string)($res['provider_status'] ?? 'Rider being assigned'), 0, 80), mb_substr($riderName, 0, 100),
                $riderPhone !== '' ? mb_substr($riderPhone, 0, 20) : null, $track !== '' ? $track : null,
                $rate !== null ? qdWithMarkup($rate, $s['markup_pct']) : null, $bid]);

        // the order screens and the customer's tracking page
        $conn->beginTransaction();
        try {
            $t = riderTrackingRow($conn, $rid, $orderId);
            $status = in_array($t['delivery_status'], ['Pending', 'Preparing'], true) ? 'Assigned' : $t['delivery_status'];
            $conn->prepare('UPDATE delivery_tracking SET partner = ?, partner_track_url = ?, rider_name = ?, rider_phone = ?, delivery_status = ?, assigned_at = COALESCE(assigned_at, NOW()) WHERE id = ?')
                ->execute([$provider, $track !== '' ? $track : null, mb_substr($riderName, 0, 100), $riderPhone !== '' ? mb_substr($riderPhone, 0, 20) : null, $status, $t['id']]);
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            error_log('quick_delivery tracking row: ' . $e->getMessage());
        }
        qdLog($conn, $rid, 'delivery.quick', $o['order_number'] . ' — ' . dpName($provider) . ' rider booked' . ($rate ? ' (₹' . number_format($rate, 2) . ')' : '') . ($auto ? ' automatically' : ''), $by);
        // the customer gets the tracking link on WhatsApp (never from a developer's computer)
        qdTellCustomer($conn, $rid, $o, $provider, $track);
    } catch (Throwable $e) {
        // the restaurant sees this: the company's own words, never a database error
        $shown = $e instanceof PDOException || !($e instanceof RuntimeException || $e instanceof InvalidArgumentException)
            ? 'Something went wrong. Please try again.' : $e->getMessage();
        if ($shown !== $e->getMessage()) error_log('quick_delivery book order ' . $orderId . ' with ' . $provider . ': ' . $e->getMessage());
        $conn->prepare("UPDATE qd_bookings SET status = 'failed', error = ? WHERE id = ?")->execute([mb_substr($shown, 0, 255), $bid]);
        if ($auto) qdLog($conn, $rid, 'delivery.quick', $o['order_number'] . ' — could not book a ' . dpName($provider) . ' rider: ' . $shown, $by);
        throw $e;
    }
    return qdBooking($conn, $orderId) ?? [];
}

/** The rider's fee plus the restaurant's mark-up, rounded to the rupee (what a customer is shown). */
function qdWithMarkup(float $rate, float $pct): float
{
    return round($rate * (1 + max(0.0, $pct) / 100), 2);
}

/** Cancel the order's live booking (the restaurant's choice, or the order was cancelled). */
function qdCancel(PDO $conn, string $rid, int $orderId, string $by = '', string $why = ''): bool
{
    $b = qdBooking($conn, $orderId);
    if (!$b || (int)$b['order_id'] !== $orderId || $b['restaurant_id'] !== $rid || !in_array($b['status'], array_merge(QD_LIVE, ['booking']), true)) return false;
    $provider = (string)($b['provider'] ?: QD_PARTNER);
    if ($b['status'] !== 'booked' && $b['status'] !== 'booking') {
        throw new InvalidArgumentException('The rider has the food already, so it can\'t be cancelled here. Call ' . dpName($provider) . ' support.');
    }
    $driver = dpDriver($provider);
    $fee = null;
    if ($driver && !empty($b['provider_order_id'])) {
        $res = $driver['cancel']($conn, $b);
        $fee = $res['fee'] ?? null;
    }
    $conn->prepare("UPDATE qd_bookings SET status = 'cancelled', provider_status = ?, cancel_fee = ?, error = NULL WHERE id = ?")
        ->execute([mb_substr($why !== '' ? $why : 'Cancelled by the restaurant', 0, 80), $fee, $b['id']]);
    $conn->prepare("UPDATE delivery_tracking SET partner = NULL, partner_track_url = NULL, rider_name = NULL, rider_phone = NULL,
        delivery_status = IF(delivery_status = 'Assigned', 'Pending', delivery_status) WHERE order_id = ? AND partner = ?")->execute([$orderId, $provider]);
    $on = $conn->prepare('SELECT order_number FROM orders WHERE id = ?'); $on->execute([$orderId]);
    qdLog($conn, $rid, 'delivery.quick', ($on->fetchColumn() ?: '#' . $orderId) . ' — ' . dpName($provider) . ' rider cancelled'
        . ($why !== '' ? ': ' . $why : '') . ($fee ? ' · cancellation charge ₹' . number_format((float)$fee, 2) : ''), $by);
    return true;
}

/**
 * A status from a company (its webhook, or asked for) on a booking: the rider's details, and
 * Picked up / On the way / Delivered on the order (riderAdvance, like the restaurant's own riders).
 * $m is a DP_MAP from the driver's map().
 */
function qdApplyStatus(PDO $conn, array $b, array $m): void
{
    $state = (string)($m['state'] ?? '');
    if ($state === '' || !in_array($b['status'], array_merge(QD_LIVE, ['booking']), true)) return;
    $provider = (string)($b['provider'] ?: QD_PARTNER);
    $name = (string)($m['rider']['name'] ?? '');
    $phone = (string)($m['rider']['phone'] ?? '');
    $track = (string)($m['track_url'] ?? '');
    $label = (string)($m['label'] ?? '');

    $conn->prepare('UPDATE qd_bookings SET status = ?, provider_status = COALESCE(?, provider_status), rider_name = COALESCE(?, rider_name),
            rider_phone = COALESCE(?, rider_phone), track_url = COALESCE(?, track_url) WHERE id = ?')
        ->execute([$state === 'booked' ? $b['status'] : $state, $label !== '' ? $label : null, $name !== '' ? $name : null,
            $phone !== '' ? $phone : null, $track !== '' ? $track : null, $b['id']]);
    if ($name !== '' || $phone !== '' || $track !== '') {
        $conn->prepare('UPDATE delivery_tracking SET rider_name = COALESCE(?, rider_name), rider_phone = COALESCE(?, rider_phone), partner_track_url = COALESCE(?, partner_track_url) WHERE order_id = ? AND partner = ?')
            ->execute([$name !== '' ? $name : null, $phone !== '' ? $phone : null, $track !== '' ? $track : null, (int)$b['order_id'], $provider]);
    }
    if ($state === 'cancelled') {
        // the ride fell through: the order is free for another rider (the restaurant is told on its screen)
        $conn->prepare("UPDATE delivery_tracking SET partner = NULL, partner_track_url = NULL, rider_name = NULL, rider_phone = NULL,
            delivery_status = IF(delivery_status IN ('Assigned'), 'Pending', delivery_status) WHERE order_id = ? AND partner = ?")->execute([(int)$b['order_id'], $provider]);
        $conn->prepare('UPDATE qd_bookings SET error = ? WHERE id = ?')
            ->execute([dpName($provider) . ' cancelled the ride' . ($label !== '' ? ' (' . mb_substr($label, 0, 60) . ')' : '') . '. Book again or use another app.', $b['id']]);
        return;
    }
    $step = DP_STEPS[$state] ?? null;
    if (!$step) return;
    // walk the steps in order (a webhook can skip one), each like the rider tapped it
    foreach (['Picked_Up', 'In_Transit', 'Delivered'] as $want) {
        $t = $conn->prepare('SELECT * FROM delivery_tracking WHERE order_id = ? LIMIT 1');
        $t->execute([(int)$b['order_id']]);
        $row = $t->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $order = ['Pending' => 0, 'Preparing' => 0, 'Assigned' => 0, 'Picked_Up' => 1, 'In_Transit' => 2, 'Delivered' => 3];
        $rank = ['Picked_Up' => 1, 'In_Transit' => 2, 'Delivered' => 3];
        if (($order[$row['delivery_status']] ?? 0) >= $rank[$want]) { if ($want === $step) return; continue; }
        try { riderAdvance($conn, $row, $want, true); }   // cash on delivery: the company's rider collects it
        catch (Throwable $e) { error_log('quick_delivery advance ' . $want . ' order ' . $b['order_id'] . ': ' . $e->getMessage()); return; }
        if ($want === $step) return;
    }
}

/** Ask the company where the ride is (order screen, cron). */
function qdRefresh(PDO $conn, array $b): array
{
    if (!in_array($b['status'], QD_LIVE, true)) return $b;
    $driver = dpDriver((string)($b['provider'] ?: QD_PARTNER));
    if (!$driver) return $b;
    try {
        $answer = $driver['fetch']($conn, $b);
        if ($answer) {
            // the AWB (Shiprocket) first appears here: keep it, so tracking links work
            if (!empty($answer['awb']) && empty($b['awb'])) qdBookingSet($conn, (int)$b['id'], ['awb' => (string)$answer['awb']]);
            qdApplyStatus($conn, $b, $driver['map']($answer));
        }
    } catch (Throwable $e) {
        error_log('quick_delivery refresh ' . $b['id'] . ': ' . $e->getMessage());
    }
    return qdBooking($conn, (int)$b['order_id']) ?? $b;
}

/** The booking a company's webhook is about, found by its own id for the ride. */
function qdBookingByRef(PDO $conn, string $provider, string $ref): ?array
{
    if ($ref === '') return null;
    qdEnsure($conn);
    $st = $conn->prepare('SELECT * FROM qd_bookings WHERE provider = ? AND provider_order_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$provider, $ref]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * After an order's status changed (api/update_order_status.php, the kitchen's Ready): book the rider
 * when the restaurant books by itself, or cancel the ride when the order was cancelled. Never throws.
 */
function qdAfterStatus(PDO $conn, string $rid, int $orderId, string $status, string $by = ''): void
{
    // runs on every status change of every restaurant: one cheap lookup before anything else
    try {
        $on = $conn->prepare('SELECT enabled FROM qd_restaurants WHERE restaurant_id = ?');
        $on->execute([$rid]);
        if (!(int)$on->fetchColumn()) return;
    } catch (PDOException $e) { return; }   // table not made yet: nobody has it switched on
    try {
        qdEnsure($conn);
        $s = qdSettings($conn, $rid);
        if (!$s['enabled']) return;
        if ($status === 'Cancelled' || $status === 'Rejected') { qdCancel($conn, $rid, $orderId, $by, 'Order ' . strtolower($status)); return; }
        $due = $s['auto_mode'] === 'accept' ? ['Accepted', 'Preparing', 'Ready'] : ($s['auto_mode'] === 'ready' ? ['Ready'] : []);
        if (!in_array($status, $due, true)) return;
        $o = qdOrder($conn, $rid, $orderId);
        if (!empty($o['is_scheduled']) && !empty($o['scheduled_at']) && strtotime((string)$o['scheduled_at']) > time() + 3600) return;   // later: the cron
        $b = qdBooking($conn, $orderId);
        if ($b && $b['status'] !== 'failed') return;   // booked, or cancelled by hand: leave it
        // three failed tries of its own is enough: the restaurant is asked on its screen what to do
        if ($b && $b['status'] === 'failed') {
            $n = $conn->prepare("SELECT COUNT(*) FROM qd_bookings WHERE order_id = ? AND status = 'failed' AND auto = 1");
            $n->execute([$orderId]);
            if ((int)$n->fetchColumn() >= 3) return;
        }
        if (qdBlocker($conn, $rid, $o) !== '') return;
        qdBook($conn, $rid, $orderId, $by !== '' ? $by : 'Automatic', true);
    } catch (Throwable $e) {
        error_log('quick_delivery after status ' . $status . ' order ' . $orderId . ': ' . $e->getMessage());
    }
}

/** qdAfterStatus with the order's status now (the kitchen moved it: controllers/kot_operations.php). Never throws. */
function qdAfterOrderChange(PDO $conn, string $rid, int $orderId): void
{
    try {
        $st = $conn->prepare("SELECT order_status FROM orders WHERE id = ? AND restaurant_id = ? AND order_type = 'Delivery'");
        $st->execute([$orderId, $rid]);
        $status = $st->fetchColumn();
        if ($status !== false) qdAfterStatus($conn, $rid, $orderId, (string)$status);
    } catch (Throwable $e) {
        error_log('quick_delivery after change order ' . $orderId . ': ' . $e->getMessage());
    }
}

/**
 * The customer's live tracking link on WhatsApp, once a rider is booked.
 *
 * A message the business starts needs an approved template, so this only sends when one is named in
 * .env as QUICK_DELIVERY_TRACK_TEMPLATE (the same rule as config/onboarding.php's owner messages);
 * without it nothing happens and the customer's own tracking page carries the link instead. The
 * restaurant's WhatsApp rules — the demo restaurant, a developer's computer — are waSend's own.
 * Never allowed to break a booking.
 */
function qdTellCustomer(PDO $conn, string $rid, array $o, string $provider, string $track): void
{
    $tpl = trim((string)env('QUICK_DELIVERY_TRACK_TEMPLATE', ''));
    if ($tpl === '' || $track === '' || preg_replace('/\D/', '', (string)($o['customer_phone'] ?? '')) === '') return;
    try {
        require_once __DIR__ . '/whatsapp_engine.php';
        if (!function_exists('waSend')) return;
        $text = 'Your order ' . $o['order_number'] . ' is on its way with a ' . dpName($provider) . ' rider. Track it live: ' . $track;
        [$ok, , $err] = waSend(waSettings($conn, $rid), (string)$o['customer_phone'], $tpl,
            (string)env('QUICK_DELIVERY_TRACK_TEMPLATE_LANG', 'en'), [(string)$o['order_number'], dpName($provider), $track], $text);
        if (!$ok) error_log('quick_delivery tracking WhatsApp for ' . $o['order_number'] . ': ' . (string)$err);
    } catch (Throwable $e) {
        error_log('quick_delivery tell customer order ' . ($o['id'] ?? '?') . ': ' . $e->getMessage());
    }
}

/** The cron (main/cron/quick_delivery.php): books what is due and follows live rides, for every company. */
function qdSweep(PDO $conn): array
{
    qdEnsure($conn);
    $n = ['booked' => 0, 'refreshed' => 0];
    if (!dpConfiguredProviders()) return $n;
    $due = $conn->query("SELECT o.id, o.restaurant_id, o.order_status FROM orders o JOIN qd_restaurants q ON q.restaurant_id = o.restaurant_id COLLATE utf8mb4_unicode_ci AND q.enabled = 1 AND q.auto_mode <> 'off'
        WHERE o.order_type = 'Delivery' AND o.deleted_at IS NULL AND o.created_at > NOW() - INTERVAL 6 HOUR
          AND ((q.auto_mode = 'accept' AND o.order_status IN ('Accepted','Preparing','Ready')) OR (q.auto_mode = 'ready' AND o.order_status = 'Ready'))
          AND NOT EXISTS (SELECT 1 FROM qd_bookings b WHERE b.order_id = o.id AND b.status <> 'failed')
        LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($due as $o) {
        $before = qdBooking($conn, (int)$o['id']);
        qdAfterStatus($conn, (string)$o['restaurant_id'], (int)$o['id'], (string)$o['order_status'], 'Automatic');
        $after = qdBooking($conn, (int)$o['id']);
        if ($after && in_array($after['status'], QD_LIVE, true) && (!$before || $before['id'] !== $after['id'])) $n['booked']++;
    }
    // a backup for a webhook that never arrived: every live ride is asked about once a minute
    $live = $conn->query("SELECT * FROM qd_bookings WHERE status IN ('booked','picked_up','on_the_way') AND updated_at < NOW() - INTERVAL 1 MINUTE AND created_at > NOW() - INTERVAL 1 DAY LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($live as $b) { qdRefresh($conn, $b); $n['refreshed']++; }
    return $n;
}

/** What the order screens show about a booking. */
function qdPublic(?array $b): ?array
{
    if (!$b) return null;
    $label = ['booking' => 'Booking…', 'booked' => 'Rider booked', 'picked_up' => 'Picked up', 'on_the_way' => 'On the way',
        'delivered' => 'Delivered', 'cancelled' => 'Cancelled', 'failed' => 'Could not book'][$b['status']] ?? $b['status'];
    $provider = (string)($b['provider'] ?: QD_PARTNER);
    return [
        'provider' => $provider, 'provider_name' => dpName($provider),
        'status' => $b['status'], 'label' => $label,
        // the company's own words about the ride ('sr_status' on rows made before there was a second company)
        'provider_status' => (string)($b['provider_status'] ?? '') ?: (string)($b['sr_status'] ?? ''),
        'rate' => $b['rate'] !== null ? (float)$b['rate'] : null,
        'charged' => $b['charged'] !== null ? (float)$b['charged'] : null,
        'cancel_fee' => isset($b['cancel_fee']) && $b['cancel_fee'] !== null ? (float)$b['cancel_fee'] : null,
        'awb' => (string)($b['awb'] ?? ''), 'ref' => (string)($b['provider_order_id'] ?? ''),
        'rider_name' => (string)($b['rider_name'] ?? ''), 'rider_phone' => (string)($b['rider_phone'] ?? ''),
        'track_url' => (string)($b['track_url'] ?? ''), 'error' => (string)($b['error'] ?? ''),
        'auto' => !empty($b['auto']), 'booked_by' => (string)($b['booked_by'] ?? ''), 'at' => (string)$b['created_at'],
        'can_cancel' => in_array($b['status'], ['booked'], true),
    ];
}

/**
 * Deliveries booked through a company, for the restaurant's reports: how many, what they cost, what
 * the customer was charged, and the ones that failed or were cancelled.
 */
function qdReport(PDO $conn, string $rid, string $from, string $to): array
{
    qdEnsure($conn);
    $done = ['booked', 'picked_up', 'on_the_way', 'delivered'];
    $st = $conn->prepare("SELECT provider, status, COUNT(*) AS n, COALESCE(SUM(rate), 0) AS cost,
            COALESCE(SUM(charged), 0) AS charged, COALESCE(SUM(cancel_fee), 0) AS cancel_fees
        FROM qd_bookings WHERE restaurant_id = ? AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
        GROUP BY provider, status");
    $st->execute([$rid, $from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $out = ['deliveries' => 0, 'spend' => 0.0, 'charged' => 0.0, 'cancel_fees' => 0.0, 'failed' => 0, 'cancelled' => 0,
        'delivered' => 0, 'avg_cost' => 0.0, 'by_provider' => []];
    foreach ($rows as $r) {
        $p = (string)($r['provider'] ?: QD_PARTNER);
        if (!isset($out['by_provider'][$p])) $out['by_provider'][$p] = ['name' => dpName($p), 'deliveries' => 0, 'spend' => 0.0, 'failed' => 0, 'cancelled' => 0];
        $n = (int)$r['n'];
        $out['cancel_fees'] += (float)$r['cancel_fees'];
        if ($r['status'] === 'failed') { $out['failed'] += $n; $out['by_provider'][$p]['failed'] += $n; continue; }
        if ($r['status'] === 'cancelled') { $out['cancelled'] += $n; $out['by_provider'][$p]['cancelled'] += $n; continue; }
        if (!in_array($r['status'], $done, true)) continue;   // 'booking': a try that never finished
        $out['deliveries'] += $n;
        $out['spend'] += (float)$r['cost'];
        $out['charged'] += (float)$r['charged'];
        $out['by_provider'][$p]['deliveries'] += $n;
        $out['by_provider'][$p]['spend'] += (float)$r['cost'];
        if ($r['status'] === 'delivered') $out['delivered'] += $n;
    }
    foreach (['spend', 'charged', 'cancel_fees'] as $k) $out[$k] = round($out[$k], 2);
    $out['avg_cost'] = $out['deliveries'] ? round($out['spend'] / $out['deliveries'], 2) : 0.0;
    $out['by_provider'] = array_values(array_map(function ($p) { $p['spend'] = round($p['spend'], 2); return $p; }, $out['by_provider']));
    return $out;
}

/**
 * The delivery charge to show a customer at checkout, when the restaurant passes the rider's fee on
 * (Order details › Delivery › Delivery settings). null = it doesn't, or no rider could be priced — the
 * caller then falls back to the restaurant's own delivery charge, so an order is never lost over this.
 * $drop: ['address', 'lat', 'lng', 'phone', 'name', 'total']. Never throws.
 *
 * The answer is remembered for QD_QUOTE_TTL against the drop's map pin, because the cart asks to show
 * the fee and then the order it places asks again to be sure of it: one round trip, not two. A drop the
 * company wouldn't price is remembered too, so typing in the address doesn't ask over and over.
 */
function qdCustomerCharge(PDO $conn, string $rid, array $drop, bool $fresh = false): ?array
{
    try {
        require_once __DIR__ . '/demo_restaurant.php';
        if ($rid === DEMO_RESTAURANT_ID) return null;
        $s = qdSettings($conn, $rid);
        if (!$s['enabled'] || !$s['pass_charge']) return null;
        $provider = qdProvider($conn, $rid);
        $driver = dpDriver($provider);
        if (!$driver) return null;
        $lat = (float)($drop['lat'] ?? 0); $lng = (float)($drop['lng'] ?? 0);
        if (!$lat || !$lng) return null;   // no map pin: there is nothing to price

        // ~11 m of map pin, and the mark-up, so a changed setting isn't served from the old answer
        $key = md5(implode('|', [$provider, round($lat, 4), round($lng, 4), $s['markup_pct'], $s['prep_minutes']]));
        if (!$fresh) {
            $hit = qdQuoteCached($conn, $rid, $key);
            if ($hit !== false) return $hit;
        }

        // a stand-in order, so a driver sees exactly the shape it sees for a real one
        $fake = [
            'id' => 0, 'order_number' => 'QUOTE-' . substr($key, 0, 8),
            'customer_name' => (string)($drop['name'] ?? 'Customer'), 'customer_phone' => (string)($drop['phone'] ?? ''),
            'customer_email' => '', 'customer_address' => (string)($drop['address'] ?? ''), 'delivery_address' => '',
            'landmark' => '', 'address_lat' => $lat, 'address_lng' => $lng,
            'total' => round((float)($drop['total'] ?? 0), 2), 'wallet_paid' => 0, 'payment_status' => 'Pending',
            'created_at' => date('Y-m-d H:i:s'), 'city' => '',
        ];
        $out = null;
        try {
            $q = $driver['quote']($conn, $rid, qdPickupDetails($conn, $rid), $fake,
                ['cash' => (float)$fake['total'], 'prep_minutes' => $s['prep_minutes'], 'fast' => true]);
            $rate = round((float)($q['rate'] ?? 0), 2);
            if ($rate > 0) $out = ['charge' => qdWithMarkup($rate, $s['markup_pct']), 'cost' => $rate, 'provider' => $provider, 'provider_name' => dpName($provider)];
        } catch (Throwable $e) {
            // out of the service area, no keys, the company is down: remembered as "no price"
            error_log('quick_delivery customer charge ' . $rid . ': ' . $e->getMessage());
        }
        qdQuoteRemember($conn, $rid, $key, $out, $provider);
        return $out;
    } catch (Throwable $e) {
        error_log('quick_delivery customer charge ' . $rid . ': ' . $e->getMessage());
        return null;
    }
}

/** A remembered quote: the array, null for "no price", or false when there is nothing remembered. */
function qdQuoteCached(PDO $conn, string $rid, string $key)
{
    try {
        $st = $conn->prepare('SELECT provider, cost, charge FROM qd_quotes WHERE restaurant_id = ? AND cache_key = ? AND created_at > NOW() - INTERVAL ' . QD_QUOTE_TTL . ' SECOND');
        $st->execute([$rid, $key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;
        if ($r['charge'] === null) return null;
        return ['charge' => (float)$r['charge'], 'cost' => (float)$r['cost'], 'provider' => (string)$r['provider'], 'provider_name' => dpName((string)$r['provider'])];
    } catch (Throwable $e) {
        return false;
    }
}

function qdQuoteRemember(PDO $conn, string $rid, string $key, ?array $out, string $provider): void
{
    try {
        $conn->prepare('REPLACE INTO qd_quotes (restaurant_id, cache_key, provider, cost, charge) VALUES (?, ?, ?, ?, ?)')
            ->execute([$rid, $key, $provider, $out['cost'] ?? null, $out['charge'] ?? null]);
        // one row per drop per restaurant, and nothing older than a day is worth keeping
        if (random_int(1, 50) === 1) $conn->exec('DELETE FROM qd_quotes WHERE created_at < NOW() - INTERVAL 1 DAY');
    } catch (Throwable $e) {
        error_log('quick_delivery remember quote: ' . $e->getMessage());
    }
}

function qdLog(PDO $conn, string $rid, string $action, string $summary, string $by = ''): void
{
    try {
        require_once __DIR__ . '/activity_log.php';
        // who did it: the logged-in person, or (cron, webhook) "Automatic"
        $actor = activityActor();
        if (empty($_SESSION['username']) && empty($_SESSION['superadmin_id'])) $actor = ['name' => $by !== '' ? $by : 'System', 'role' => 'Automatic', 'staff_id' => null];
        logActivity($conn, $rid, $action, $summary, [], 'order', null, $actor);
    } catch (Throwable $e) { /* the log is optional */ }
}
