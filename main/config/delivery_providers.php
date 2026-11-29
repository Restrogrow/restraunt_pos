<?php
/**
 * Delivery providers: one contract, more than one company behind it (Borzo, Shiprocket Quick).
 *
 * A provider is a **driver**: six callables and nothing else. Everything that happens around a ride —
 * the row in `qd_bookings`, the `delivery_tracking` row the order screens and the customer's tracking
 * page read, moving the order Picked up → On the way → Delivered, booking by itself when the order is
 * accepted or ready, retries, the fallback to the second company — is provider-agnostic and lives in
 * `config/quick_delivery.php`, which is the only code that ever calls a driver.
 *
 * Adding a third company is one new file with these six functions and one line in DP_PROVIDERS.
 *
 *   configured()                            -> bool  the keys for it are set on this server
 *   quote(PDO, rid, rest, order, opts)      -> ['rate' => float, 'eta' => string, 'courier_name' => string]
 *   book(PDO, rid, rest, order, opts)       -> ['ref' => string, 'rate' => float|null, 'track_url' => string,
 *                                               'provider_status' => string, 'rider' => […], 'extra' => array]
 *   cancel(PDO, booking)                    -> ['fee' => float|null, 'message' => string]
 *   fetch(PDO, booking)                     -> the company's own answer about the ride ([] = couldn't read)
 *   map(array answer)                       -> DP_MAP: where the ride is, in our words
 *
 * `rest` is the `users` row and `order` the `orders` row — the orchestrator already has both, so a driver
 * never queries for them. `opts`: ['prep_minutes' => int, 'cash' => float, 'note' => string, 'weight_kg' => int].
 * `ref` is the company's own id for the ride; it goes in `qd_bookings.provider_order_id`.
 *
 * DP_MAP: ['state' => one of DP_STATES or '' (nothing new), 'label' => the company's own words,
 *          'rider' => ['name' => …, 'phone' => …], 'track_url' => …, 'fee' => float|null]
 *
 * quote() and book() throw RuntimeException with the company's own words when it says no, and
 * InvalidArgumentException when something of ours is missing. Both messages reach a restaurant owner.
 *
 * Money from a provider is a string with 2 decimals (₹). Drivers hand back floats, rounded to 2.
 * Never put a token in an exception message or a log line: both are shown to restaurant owners.
 */
require_once __DIR__ . '/env_loader.php';

if (!defined('DP_STATES')) {

    // define(), not const: this whole file is inside a guard, and const is not allowed in a block

    /** The companies we can book; the key is what goes in `delivery_tracking.partner`. */
    define('DP_PROVIDERS', [
        'borzo' => 'Borzo',
        'shiprocket' => 'Shiprocket Quick',
    ]);

    /** A ride's life, in our words. 'failed' and 'booking' exist in qd_bookings but no driver returns them. */
    define('DP_STATES', ['booked', 'picked_up', 'on_the_way', 'delivered', 'cancelled']);

    /** The step on the order each state means (a state missing here doesn't move the order). */
    define('DP_STEPS', ['picked_up' => 'Picked_Up', 'on_the_way' => 'In_Transit', 'delivered' => 'Delivered']);

    function dpName(string $provider): string
    {
        return DP_PROVIDERS[$provider] ?? ($provider !== '' ? ucfirst($provider) : 'Delivery partner');
    }

    /** Is this `delivery_tracking.partner` a company we book through the API (not a copy-paste app)? */
    function dpIsManaged(?string $partner): bool
    {
        return $partner !== null && $partner !== '' && isset(DP_PROVIDERS[$partner]);
    }

    /**
     * Is there really a ride we booked for this order — a `qd_bookings` row that is still on?
     *
     * The name alone isn't enough: "borzo" was one of the apps staff opened and typed the driver into by
     * hand (api/delivery_partner.php) long before we booked Borzo through its API, so an old row from
     * that flow must stay editable where it was saved. Only a row with a booking behind it is ours to
     * cancel. Screens use this, not dpIsManaged(), before refusing to let someone change a delivery.
     */
    function dpBookedRide(PDO $conn, int $orderId, ?string $partner): bool
    {
        if (!dpIsManaged($partner) || $orderId <= 0) return false;
        try {
            $st = $conn->prepare("SELECT 1 FROM qd_bookings WHERE order_id = ? AND provider = ?
                AND status IN ('booking', 'booked', 'picked_up', 'on_the_way', 'delivered') LIMIT 1");
            $st->execute([$orderId, $partner]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;   // no qd_bookings table on this server yet: nothing was ever booked
        }
    }

    /** The driver's six callables, or [] for an unknown provider. */
    function dpDriver(string $provider): array
    {
        static $loaded = [];
        if (isset($loaded[$provider])) return $loaded[$provider];
        if (!isset(DP_PROVIDERS[$provider])) return $loaded[$provider] = [];
        $file = __DIR__ . '/delivery/' . $provider . '.php';
        if (!is_file($file)) {
            error_log("delivery_providers: no driver file for $provider");
            return $loaded[$provider] = [];
        }
        $driver = require $file;
        if (!is_array($driver)) return $loaded[$provider] = [];
        foreach (['configured', 'quote', 'book', 'cancel', 'fetch', 'map'] as $fn) {
            if (!isset($driver[$fn]) || !is_callable($driver[$fn])) {
                error_log("delivery_providers: $provider has no $fn()");
                return $loaded[$provider] = [];
            }
        }
        return $loaded[$provider] = $driver;
    }

    /** Has this server got the keys for that company? */
    function dpConfigured(string $provider): bool
    {
        $d = dpDriver($provider);
        if (!$d) return false;
        try { return (bool)$d['configured'](); } catch (Throwable $e) { return false; }
    }

    /**
     * Is this company still pointed at its own test server?
     *
     * A ride booked there does not exist: no rider comes, and the customer waits for nobody. So a
     * company in test mode is never picked by "whichever is set up" (qdChain) — Super Admin has to
     * choose it for a restaurant deliberately, which is how the one pilot restaurant gets tested.
     * Optional in the contract; a driver that says nothing is taken to be live.
     */
    function dpInTestMode(string $provider): bool
    {
        $d = dpDriver($provider);
        if (!$d || !isset($d['test_mode'])) return false;
        try { return is_callable($d['test_mode']) ? (bool)$d['test_mode']() : (bool)$d['test_mode']; }
        catch (Throwable $e) { return true; }   // cannot tell: treat it as test, which is the safe way round
    }

    /**
     * Can this company collect the customer's cash for us, and pay it back?
     *
     * Optional in the contract: a driver that says nothing is taken to be able to (which is how
     * Shiprocket Quick has always worked). Borzo answers from its account setting, because it refuses a
     * whole booking when cash collection is off rather than quietly skipping the amount — and a rider
     * sent for a cash order nobody has asked to collect is money walking out of the door.
     */
    function dpCanCollectCash(string $provider): bool
    {
        $d = dpDriver($provider);
        if (!$d || !isset($d['cod'])) return true;
        try { return is_callable($d['cod']) ? (bool)$d['cod']() : (bool)$d['cod']; }
        catch (Throwable $e) { return false; }
    }

    /** The companies this server can actually book with, in DP_PROVIDERS order. */
    function dpConfiguredProviders(): array
    {
        $out = [];
        foreach (DP_PROVIDERS as $id => $name) if (dpConfigured($id)) $out[$id] = $name;
        return $out;
    }

    /** An empty DP_MAP, so a driver only fills in what it knows. */
    function dpMap(string $state = '', string $label = '', array $rider = [], string $trackUrl = '', $fee = null): array
    {
        return [
            'state' => in_array($state, DP_STATES, true) ? $state : '',
            'label' => mb_substr(trim($label), 0, 80),
            'rider' => [
                'name' => mb_substr(trim((string)($rider['name'] ?? '')), 0, 100),
                'phone' => mb_substr(preg_replace('/[^\d+]/', '', (string)($rider['phone'] ?? '')), 0, 20),
            ],
            'track_url' => preg_match('#^https?://#i', $trackUrl) ? mb_substr($trackUrl, 0, 500) : '',
            'fee' => $fee === null ? null : round((float)$fee, 2),
        ];
    }

    /** Money a provider sends as a string with 2 decimals ("129.00"); 0.0 for anything unreadable. */
    function dpMoney($v): float
    {
        if (is_array($v) || $v === null || $v === '') return 0.0;
        return round((float)str_replace([',', ' '], '', (string)$v), 2);
    }

    /** Last 10 digits of an Indian phone number (what every provider wants). */
    function dpPhone10(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone);
        return strlen($d) >= 10 ? substr($d, -10) : $d;
    }

    // ── a provider's key at rest: AES-256-GCM with WA_KEY_SECRET (same as config/gbp_helpers.php) ──
    // Plain text when that key is missing, so a server without it still works and says so.

    function dpKey(): ?string
    {
        $k = trim((string)env('WA_KEY_SECRET', ''));
        if ($k === '') return null;
        $raw = base64_decode($k, true);
        return ($raw !== false && strlen($raw) >= 32) ? substr($raw, 0, 32) : hash('sha256', $k, true);
    }

    function dpSeal(string $plain): string
    {
        $k = dpKey();
        if ($plain === '' || $k === null) return $plain;
        $iv = random_bytes(12); $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return $ct === false ? $plain : 'enc:v1:' . base64_encode($iv . $tag . $ct);
    }

    function dpOpen(string $stored): string
    {
        if (strpos($stored, 'enc:v1:') !== 0) return $stored;
        $k = dpKey(); $raw = base64_decode(substr($stored, 7), true);
        $p = ($k !== null && $raw !== false && strlen($raw) > 28)
            ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16))
            : false;
        return $p === false ? '' : $p;
    }

    /** A key saved in Super Admin (`sa_settings`, sealed), or [] when there is none. */
    function dpSavedKeys(string $k): array
    {
        try {
            if (!function_exists('getConnection')) return [];
            $row = json_decode((string)getConnection()->query("SELECT v FROM sa_settings WHERE k = " . getConnection()->quote($k))->fetchColumn(), true);
            return is_array($row) ? $row : [];
        } catch (Throwable $e) {
            return [];   // no sa_settings table yet
        }
    }

    /**
     * One request's worth of logging, with every secret taken out. Both providers' errors are shown to
     * restaurant owners, so this is the only place a request or an answer is written down.
     */
    function dpLogHttp(string $provider, string $method, string $url, int $code, string $body, string $error = ''): void
    {
        $safe = preg_replace('/("(?:token|password|secret|api_key)"\s*:\s*")[^"]*/i', '$1***', mb_substr($body, 0, 600));
        error_log("delivery[$provider] $method " . preg_replace('#^https?://[^/]+#', '', $url) . " → " . ($code ?: 'no answer')
            . ($error !== '' ? " ($error)" : '') . ': ' . $safe);
    }
}
