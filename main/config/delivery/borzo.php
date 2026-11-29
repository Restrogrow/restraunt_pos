<?php
/**
 * Borzo (borzodelivery.com/in/business-api/doc) — a driver for config/delivery_providers.php.
 *
 * One RestroGrow Borzo account pays for every ride from its wallet, so Super Admin switches Borzo on
 * per restaurant (superadmin/quick_delivery.php) and the orchestrator (config/quick_delivery.php) does
 * the rest. Nothing here touches our tables except to read the token: it only talks to Borzo.
 *
 *   price      POST /calculate-order   both map pins → the fee, and whether the addresses are servable
 *   book       POST /create-order      point 1 = restaurant (pickup), point 2 = customer (drop)
 *   cancel     POST /cancel-order      {order_id}
 *   follow     GET  /orders?order_id=  (the cron and the order screen) and the callback,
 *              api/borzo_hook.php, which runs the same map() over what Borzo posts
 *
 * Auth: `X-DV-Auth-Token` on every request, HTTPS only, JSON bodies in UTF-8, GET parameters in the
 * query string. Money comes back as a string with 2 decimals.
 *
 * .env: BORZO_API_TOKEN (or typed into Super Admin › Quick delivery, saved sealed with WA_KEY_SECRET;
 * .env wins when both are there), BORZO_ENVIRONMENT=test|production (test until Borzo send the
 * production token), BORZO_CALLBACK_SECRET (the Callback Secret Key from Cabinet › Integration — without
 * it the webhook is refused), and the optional BORZO_API_URL / BORZO_VEHICLE_TYPE_ID /
 * BORZO_PAYMENT_METHOD / BORZO_THERMOBOX / BORZO_NOTIFY_CUSTOMER.
 */
require_once __DIR__ . '/../delivery_providers.php';

if (!function_exists('brzBase')) {

    // define(), not const: this file is inside a guard, and const is not allowed in a block
    define('BRZ_TEST_API', 'https://robotapitest-in.borzodelivery.com/api/business/1.8');
    define('BRZ_LIVE_API', 'https://robot-in.borzodelivery.com/api/business/1.8');
    /** Words Borzo uses for "this leg is done", on a point's nested delivery and in its callback. */
    define('BRZ_POINT_DONE', ['finished', 'completed', 'complete', 'done', 'delivered']);
    /** How many of the newest orders to look through for a ride whose create-order answer was lost. */
    define('BRZ_RECENT_SCAN', 50);
    /** Fields that would name a cancellation charge. Nothing else is read as one (brzDriverCancel). */
    define('BRZ_CANCEL_FEE_FIELDS', ['cancel_fee_amount', 'cancellation_fee_amount', 'cancel_fee', 'penalty_amount']);
    /** Plain words for the refusals that need an action from us, not from the restaurant. */
    define('BRZ_HINTS', [
        'taking_amount' => 'Borzo is not set up to collect cash for us, so a cash-on-delivery order cannot be sent to a Borzo rider. Ask Borzo support to switch cash collection on for our account.',
    ]);

    /**
     * The base URL. Test until BORZO_ENVIRONMENT says production, so a half-finished setup can never
     * book a real rider with real money; BORZO_API_URL overrides both (a stand-in on a developer's PC).
     */
    function brzBase(): string
    {
        $own = trim((string)env('BORZO_API_URL', ''));
        if ($own !== '') return rtrim($own, '/');
        return brzIsLive() ? BRZ_LIVE_API : BRZ_TEST_API;
    }

    function brzIsLive(): bool
    {
        return strtolower(trim((string)env('BORZO_ENVIRONMENT', 'test'))) === 'production';
    }

    /** The other way round, for the provider contract (dpInTestMode). */
    function brzIsTestMode(): bool
    {
        return !brzIsLive();
    }

    /**
     * Can Borzo collect the customer's cash for us (`taking_amount`)?
     *
     * It is a per-account feature and it is **off by default here**, because the account we were given
     * answers "taking_amount: not_allowed" — Borzo refuses the whole booking rather than just ignoring
     * the amount. Off, the orchestrator keeps cash-on-delivery orders away from Borzo altogether instead
     * of sending a rider nobody has asked to collect the money (qdBlocker). Set BORZO_COD=1 once Borzo
     * confirm cash collection is on for our account.
     */
    function brzCodEnabled(): bool
    {
        return (int)env('BORZO_COD', 0) === 1;
    }

    /**
     * The API token and the callback secret: .env when set, else what Super Admin saved (sealed).
     * Never logged, never sent to a browser.
     */
    function brzCreds(bool $reload = false): array
    {
        static $c = null;
        if ($c !== null && !$reload) return $c;
        $token = trim((string)env('BORZO_API_TOKEN', ''));
        $secret = trim((string)env('BORZO_CALLBACK_SECRET', ''));
        $from = $token !== '' ? 'env' : '';
        if ($token === '' || $secret === '') {
            $saved = dpSavedKeys('borzo_login');
            if ($token === '' && !empty($saved['token'])) { $token = dpOpen((string)$saved['token']); $from = 'saved'; }
            if ($secret === '' && !empty($saved['secret'])) $secret = dpOpen((string)$saved['secret']);
        }
        return $c = ['token' => $token, 'secret' => $secret, 'from' => $from];
    }

    /** Save (or with '' clear) the token and callback secret typed into Super Admin. */
    function brzSaveCreds(PDO $conn, string $token, string $secret): void
    {
        $conn->exec("CREATE TABLE IF NOT EXISTS sa_settings (k VARCHAR(60) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if ($token === '' && $secret === '') $conn->exec("DELETE FROM sa_settings WHERE k = 'borzo_login'");
        else $conn->prepare("REPLACE INTO sa_settings (k, v) VALUES ('borzo_login', ?)")
            ->execute([json_encode(['token' => dpSeal($token), 'secret' => dpSeal($secret)])]);
        brzCreds(true);
    }

    function brzConfigured(): bool
    {
        return brzCreds()['token'] !== '';
    }

    // ── HTTP ──

    /**
     * One call to Borzo. Returns [http code, decoded body, raw body, curl error].
     * The token goes in the header only, so it can never end up in a log line or a URL.
     */
    function brzHttp(string $method, string $url, ?array $body = null, int $timeout = 30): array
    {
        $c = curl_init($url);
        $headers = ['Accept: application/json', 'X-DV-Auth-Token: ' . brzCreds()['token']];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(5, $timeout),
            CURLOPT_CONNECTTIMEOUT => min(10, max(3, $timeout)),
            CURLOPT_CUSTOMREQUEST => $method,
            // HTTPS only, as the docs require. A stand-in on a developer's own machine (BORZO_API_URL
            // pointing at localhost) may be plain HTTP; a misconfigured URL anywhere else cannot be,
            // so a token can never go out over the wire unencrypted.
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:|/|$)#i', $url) ? CURLPROTO_HTTP : 0),
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json; charset=utf-8';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $ca = trim((string)env('AI_CAINFO', ''));
        if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($c, $opts);
        $raw = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err = curl_error($c);
        curl_close($c);
        if ($raw === false) return [0, [], '', $err !== '' ? $err : 'no answer'];
        $d = json_decode((string)$raw, true);
        return [$code, is_array($d) ? $d : [], (string)$raw, ''];
    }

    /**
     * Borzo's own words for a refusal, in one line a restaurant owner can act on.
     *
     * Borzo nests the field it is complaining about, with a null for each point that was fine:
     *   {"errors":["invalid_parameters"],
     *    "parameter_errors":{"points":[null,{"taking_amount":["not_allowed"]}]}}
     * so the path has to be rebuilt (points.1.taking_amount) before it can be put into words —
     * flattening it any-old-how gives "points: not_allowed", which tells nobody anything.
     */
    function brzError(int $code, array $d, string $curlError): string
    {
        if ($curlError !== '') return 'Could not reach Borzo (' . $curlError . ').';
        $fields = [];
        foreach (['parameter_errors', 'parameter_warnings'] as $k) {
            if (!empty($d[$k]) && is_array($d[$k])) $fields += brzFlattenErrors($d[$k]);
        }
        $parts = [];
        $hints = [];
        foreach ($fields as $path => $msgs) {
            $parts[] = brzFieldName($path) . ': ' . implode(' ', $msgs);
            foreach (BRZ_HINTS as $needle => $hint) {
                if (strpos($path, $needle) !== false) $hints[$hint] = true;
            }
        }
        // the bare codes ("invalid_parameters") only when nothing better was said
        if (!$parts) {
            foreach (['errors', 'error_messages', 'warnings'] as $k) {
                if (empty($d[$k]) || !is_array($d[$k])) continue;
                $node = $d[$k];
                array_walk_recursive($node, function ($v) use (&$parts) { if ($v !== null && (string)$v !== '') $parts[] = (string)$v; });
            }
        }
        if (!$parts && !empty($d['message'])) $parts[] = (string)$d['message'];
        $msg = trim(implode(' · ', array_unique(array_filter($parts))));
        if ($hints) $msg = trim($msg . ' ' . implode(' ', array_keys($hints)));
        if ($msg !== '') return $msg;
        if ($code === 401 || $code === 403) return 'Borzo refused the API token (HTTP ' . $code . '). Check it in Super Admin › Quick delivery.';
        if ($code === 429) return 'Borzo is rate-limiting us right now. Try again in a minute.';
        return 'Borzo answered HTTP ' . $code . '.';
    }

    /** Borzo's nested complaints → ['points.1.taking_amount' => ['not_allowed'], …]. */
    function brzFlattenErrors($node, string $prefix = ''): array
    {
        if (!is_array($node)) {
            return ($node === null || (string)$node === '') ? [] : [$prefix => [(string)$node]];
        }
        $real = array_filter($node, function ($v) { return $v !== null; });
        if (!$real) return [];
        // a list of plain strings is the message list for this path
        $plain = array_filter($real, function ($v) { return !is_array($v); });
        if (count($plain) === count($real)) return [$prefix => array_values(array_map('strval', $plain))];
        $out = [];
        foreach ($node as $k => $v) {
            if ($v === null) continue;
            foreach (brzFlattenErrors($v, $prefix === '' ? (string)$k : $prefix . '.' . $k) as $p => $m) $out[$p] = $m;
        }
        return $out;
    }

    /** "points.1.taking_amount" → "The customer's taking amount", so an owner can act on it. */
    function brzFieldName(string $field): string
    {
        $f = strtolower($field);
        if (preg_match('#^points\.(\d+)(?:\.(.*))?$#', $f, $m)) {
            $who = (int)$m[1] === 0 ? 'The restaurant\'s' : 'The customer\'s';
            $leaf = trim(str_replace(['contact_person.', '_', '.'], ['', ' ', ' '], (string)($m[2] ?? '')));
            if ($leaf === 'phone') $leaf = 'phone number';
            return $who . ' ' . ($leaf !== '' ? $leaf : 'details');
        }
        return trim(str_replace(['_', '.'], [' ', ' '], $field));
    }

    /**
     * A call to Borzo with its answer checked. $tries: how many times it may be sent — only ever
     * more than 1 for a request that changes nothing (a price, a status), never for /create-order.
     * Throws RuntimeException with Borzo's own words.
     */
    function brzApi(string $method, string $path, ?array $body = null, int $tries = 3, int $timeout = 30): array
    {
        if (!brzConfigured()) throw new RuntimeException('Borzo is not set up on this server yet: add the API token in Super Admin › Quick delivery (or BORZO_API_TOKEN in .env).');
        $url = brzBase() . $path;
        $wait = [400000, 1200000];   // microseconds between tries
        for ($i = 0; ; $i++) {
            [$code, $d, $raw, $err] = brzHttp($method, $url, $body, $timeout);
            $retryable = $code === 0 || $code === 429 || $code >= 500;
            if (!$retryable || $i >= $tries - 1) {
                if ($code < 200 || $code >= 300 || ($d && array_key_exists('is_successful', $d) && !$d['is_successful'])) {
                    dpLogHttp('borzo', $method, $url, $code, $raw, $err);
                    throw new RuntimeException(brzError($code, $d, $err));
                }
                return $d;
            }
            dpLogHttp('borzo', $method, $url, $code, $raw, $err . ' — trying again');
            usleep($wait[min($i, count($wait) - 1)]);
        }
    }

    // ── what we send ──

    function brzVehicleTypeId(): int
    {
        $v = (int)env('BORZO_VEHICLE_TYPE_ID', 0);
        return $v > 0 ? $v : 8;   // 8 = motorbike, up to 20 kg: the default for a food order
    }

    /**
     * ISO 8601 with the offset, e.g. 2026-11-28T21:17:25+05:30 (the format Borzo wants).
     * Always IST, written out rather than taken from PHP's default: Borzo India serves India only, and
     * a cron or a webhook that never loaded db_connection.php would otherwise send the server's zone.
     */
    function brzWhen(int $ts): string
    {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('c');
    }

    /**
     * The two points of a food delivery: the restaurant, then the customer.
     * $r: the users row. $o: the orders row. $opts: prep_minutes, note, cash.
     */
    function brzPoints(array $r, array $o, array $opts): array
    {
        $ref = (string)($o['order_number'] ?? ('RG' . ($o['id'] ?? '')));
        $prep = max(0, (int)($opts['prep_minutes'] ?? 0));
        $cash = round((float)($opts['cash'] ?? 0), 2);
        $note = trim((string)($opts['note'] ?? ''));

        $pickup = [
            'address' => mb_substr(trim((string)$r['address']), 0, 350),
            'contact_person' => [
                'phone' => dpPhone10((string)$r['phone']),
                'name' => mb_substr(trim((string)($r['pickup_contact_name'] ?? '')) ?: trim((string)$r['restaurant_name']), 0, 100),
            ],
            // the RestroGrow order id travels with the ride, so a Borzo order can always be matched back
            'client_order_id' => mb_substr($ref, 0, 32),
            'note' => mb_substr('RestroGrow ' . $ref . ' — collect the food order from the counter.' . ($note !== '' ? ' ' . $note : ''), 0, 350),
        ];
        if ((float)$r['restaurant_lat'] && (float)$r['restaurant_lng']) {
            $pickup['latitude'] = (float)$r['restaurant_lat'];
            $pickup['longitude'] = (float)$r['restaurant_lng'];
        }
        // the food is ready in `prep` minutes: the rider is asked for then, not now
        if ($prep > 0) $pickup['required_start_datetime'] = brzWhen(time() + $prep * 60);

        $drop = [
            'address' => mb_substr(trim((string)($o['delivery_address'] ?: $o['customer_address'])), 0, 350),
            'contact_person' => [
                'phone' => dpPhone10((string)$o['customer_phone']),
                'name' => mb_substr(trim((string)$o['customer_name']) ?: 'Customer', 0, 100),
            ],
            'client_order_id' => mb_substr($ref, 0, 32),
            'note' => mb_substr(implode(' · ', array_filter([
                'RestroGrow ' . $ref,
                trim((string)($o['landmark'] ?? '')) !== '' ? 'Landmark: ' . trim((string)$o['landmark']) : '',
                $cash > 0 ? 'Collect ₹' . number_format($cash, 2) . ' in cash' : 'Already paid online — collect nothing',
            ])), 0, 350),
        ];
        if ((float)($o['address_lat'] ?? 0) && (float)($o['address_lng'] ?? 0)) {
            $drop['latitude'] = (float)$o['address_lat'];
            $drop['longitude'] = (float)$o['address_lng'];
        }
        // Cash on delivery: the rider collects it and the money comes back to our account. Only when
        // Borzo have switched cash collection on for our account — without it they answer
        // "taking_amount: not_allowed" and the whole booking is refused (brzCodEnabled).
        if ($cash > 0 && brzCodEnabled()) $drop['taking_amount'] = number_format($cash, 2, '.', '');

        return [$pickup, $drop];
    }

    /** The whole order body, for /calculate-order and /create-order alike. */
    function brzOrderBody(array $r, array $o, array $opts): array
    {
        $body = [
            'type' => 'standard',
            'matter' => mb_substr('Food order #' . (string)($o['order_number'] ?? $o['id']) . ' — ' . trim((string)$r['restaurant_name']), 0, 5000),
            'vehicle_type_id' => brzVehicleTypeId(),
            'total_weight_kg' => max(1, (int)ceil((float)($opts['weight_kg'] ?? 1))),
            'points' => brzPoints($r, $o, $opts),
            'is_client_notification_enabled' => false,   // we tell the restaurant ourselves
            'is_contact_person_notification_enabled' => (bool)(int)env('BORZO_NOTIFY_CUSTOMER', 0),
            'is_motobox_required' => true,               // a food order travels in the box, not a hand
        ];
        if ((int)env('BORZO_THERMOBOX', 0)) $body['is_thermobox_required'] = true;
        $pay = trim((string)env('BORZO_PAYMENT_METHOD', ''));
        if ($pay !== '') $body['payment_method'] = $pay;   // unset = the account's own default (our wallet)
        return $body;
    }

    /** What a ride costs, out of a /calculate-order or /create-order answer. */
    function brzFee(array $order): float
    {
        $fee = dpMoney($order['payment_amount'] ?? null);
        return $fee > 0 ? $fee : dpMoney($order['delivery_fee_amount'] ?? null);
    }

    /** The customer's tracking link: the drop point's, else any point's. */
    function brzTrackUrl(array $order): string
    {
        $points = is_array($order['points'] ?? null) ? $order['points'] : [];
        $urls = [];
        foreach ($points as $p) if (is_array($p) && !empty($p['tracking_url'])) $urls[] = (string)$p['tracking_url'];
        $url = $urls ? end($urls) : (string)($order['tracking_url'] ?? '');
        return preg_match('#^https?://#i', $url) ? $url : '';
    }

    /** The rider, when Borzo has found one. */
    function brzCourier(array $order): array
    {
        $c = is_array($order['courier'] ?? null) ? $order['courier'] : [];
        $name = trim(implode(' ', array_filter([(string)($c['name'] ?? ''), (string)($c['surname'] ?? '')])));
        return ['name' => $name, 'phone' => (string)($c['phone'] ?? '')];
    }

    // ── where the ride is, in our words ──

    /**
     * Has the courier been to this point?
     *
     * `courier_visit_datetime` filling in is the signal, checked against a live order on the test
     * server: a point carries no `status` of its own (point keys are point_type, delivery_id,
     * courier_visit_datetime, …, delivery), so the first version of this read a field that never
     * existed and the ride would have jumped from "rider booked" straight to "delivered". The nested
     * `delivery` object ({"status":"planned"}) and the older guesses stay as fallbacks.
     */
    function brzPointVisited(array $p): bool
    {
        if (trim((string)($p['courier_visit_datetime'] ?? '')) !== '') return true;
        $s = brzDeliveryStatus($p);
        if ($s !== '' && in_array($s, BRZ_POINT_DONE, true)) return true;
        $own = strtolower(trim((string)($p['status'] ?? '')));
        if ($own !== '' && in_array($own, BRZ_POINT_DONE, true)) return true;
        return !empty($p['is_completed']) || !empty($p['is_finished']);
    }

    /** The status of the delivery leg hanging off a point ('planned', 'active', 'canceled', …), or ''. */
    function brzDeliveryStatus(array $p): string
    {
        $d = $p['delivery'] ?? null;
        return is_array($d) ? strtolower(trim((string)($d['status'] ?? ''))) : '';
    }

    /**
     * Borzo's answer (an order, or the `delivery` object from a delivery callback) → DP_MAP.
     *
     * Our five words come from the order's status and, while it is under way, from which point the rider
     * has finished: point 1 done = the food is picked up, point 2 done = it is delivered. A rider has
     * been found as soon as `courier` is there. The label is always Borzo's own words, so the restaurant
     * sees "Courier is at the pickup point" and not a word we invented.
     */
    function brzMap(array $a): array
    {
        // a delivery callback is about **one point** of the ride, and which point it is isn't something
        // this shape tells us — a finished pickup would read as "delivered" and complete the order with
        // the food still on the counter. So a delivery only ever updates the rider and the label, and
        // api/borzo_hook.php asks Borzo for the whole order to find out where the ride really is.
        $isDelivery = is_array($a['delivery'] ?? null) || (isset($a['delivery_id']) && !isset($a['order']));
        $subject = is_array($a['order'] ?? null) ? $a['order'] : (is_array($a['delivery'] ?? null) ? $a['delivery'] : $a);
        $status = strtolower(trim((string)($subject['status'] ?? '')));
        $label = trim((string)($subject['status_description'] ?? '')) ?: ($status !== '' ? ucfirst(str_replace('_', ' ', $status)) : '');
        $rider = brzCourier($subject);
        $url = brzTrackUrl($subject);
        $fee = brzFee($subject);

        if ($isDelivery) return dpMap('booked', $label, $rider, $url, null);

        if ($status === 'canceled' || $status === 'cancelled') return dpMap('cancelled', $label ?: 'Cancelled', $rider, $url, $fee ?: null);
        if ($status === 'completed') return dpMap('delivered', $label ?: 'Delivered', $rider, $url, $fee ?: null);

        // Under way (new / available = looking for a rider, active, delayed). Which points the courier
        // has been to is what tells picked up from on the way; point 1 is always the restaurant and the
        // last one the customer, because `point_type` is "plain" on both and never says which is which.
        $points = is_array($subject['points'] ?? null) ? array_values(array_filter($subject['points'], 'is_array')) : [];
        if (count($points) >= 2) {
            $drop = end($points); $pickup = $points[0];
            if (brzPointVisited($drop)) return dpMap('delivered', $label ?: 'Delivered', $rider, $url, $fee ?: null);
            if (brzPointVisited($pickup)) {
                // the food is with the rider; the drop's own leg says whether they have set off
                $heading = brzDeliveryStatus($drop) === 'active';
                return dpMap($heading ? 'on_the_way' : 'picked_up',
                    $label ?: ($heading ? 'On the way to the customer' : 'Picked up from the restaurant'), $rider, $url, $fee ?: null);
            }
        }
        return dpMap('booked', $label ?: 'Looking for a rider', $rider, $url, $fee ?: null);
    }

    // ── the callback (api/borzo_hook.php) ──

    /**
     * Is this really Borzo? `X-DV-Signature` is an HMAC-SHA256 of the **raw** body with the Callback
     * Secret Key from Cabinet › Integration (the same key for order and delivery callbacks).
     * No secret set = nothing is accepted: a made-up status could otherwise mark an order delivered.
     */
    function brzVerifyCallback(string $rawBody, string $signature): bool
    {
        $secret = brzCreds()['secret'];
        if ($secret === '' || $signature === '') return false;
        $want = hash_hmac('sha256', $rawBody, $secret);
        $got = strtolower(trim($signature));
        return strlen($got) === strlen($want) && hash_equals($want, $got);
    }

    /** The Borzo order id a callback is about, whichever of the two shapes it has. */
    function brzCallbackOrderId(array $ev): int
    {
        foreach ([$ev['order']['order_id'] ?? null, $ev['delivery']['order_id'] ?? null, $ev['order_id'] ?? null] as $v) {
            if ($v !== null && (int)$v > 0) return (int)$v;
        }
        return 0;
    }

    /** The part of a callback that describes the ride: the order object, else the delivery object. */
    function brzCallbackSubject(array $ev): array
    {
        if (is_array($ev['order'] ?? null)) return $ev['order'];
        if (is_array($ev['delivery'] ?? null)) return $ev['delivery'];
        return $ev;
    }

    // ── the driver ──

    /**
     * An order Borzo already has for this RestroGrow order, so a create-order whose answer we never saw
     * cannot become two riders for one order.
     *
     * `GET /orders` only filters on `order_id`, `status` and `count` — `client_order_id` and `order_name`
     * both come back "unknown" (checked against the test server), so the newest orders are fetched and
     * matched on the `client_order_id` we put on every point. One extra call, and only on the path where
     * an answer was lost.
     */
    function brzFindExisting(string $clientOrderId): ?array
    {
        if ($clientOrderId === '') return null;
        try {
            $d = brzApi('GET', '/orders?' . http_build_query(['count' => BRZ_RECENT_SCAN]), null, 2);
        } catch (Throwable $e) {
            error_log('borzo find existing ' . $clientOrderId . ': ' . $e->getMessage());
            return null;
        }
        foreach (is_array($d['orders'] ?? null) ? $d['orders'] : [] as $o) {
            if (!is_array($o) || empty($o['order_id'])) continue;
            if (in_array(strtolower((string)($o['status'] ?? '')), ['canceled', 'cancelled', 'completed'], true)) continue;
            foreach ($o['points'] ?? [] as $p) {
                if (is_array($p) && (string)($p['client_order_id'] ?? '') === $clientOrderId) return $o;
            }
        }
        return null;
    }

    /** What a rider would cost for this order right now. Nothing is booked. */
    function brzDriverQuote(PDO $conn, string $rid, array $r, array $o, array $opts): array
    {
        $ask = brzOrderBody($r, $o, $opts);
        // Super Admin › Test price shows this, so a "no rider" can be read against what Borzo said
        $GLOBALS['qd_last_service'] = ['query' => $ask];
        // 'fast': a customer is waiting at checkout, so one try and a short timeout — the restaurant's
        // own delivery charge takes over rather than the page hanging on Borzo
        $fast = !empty($opts['fast']);
        try {
            $d = brzApi('POST', '/calculate-order', $ask, $fast ? 1 : 3, $fast ? 8 : 30);
        } catch (Throwable $e) {
            $GLOBALS['qd_last_service'] = ['query' => $ask, 'error' => $e->getMessage()];
            throw $e;
        }
        $GLOBALS['qd_last_service'] = ['query' => $ask, 'answer' => $d];
        $order = is_array($d['order'] ?? null) ? $d['order'] : [];
        $fee = brzFee($order);
        // Borzo answers 200 with warnings for an address it can't serve: for us that is a refusal
        $warn = [];
        $said = [$d['warnings'] ?? [], $d['parameter_warnings'] ?? []];   // by reference: must be a variable
        array_walk_recursive($said, function ($v) use (&$warn) { $warn[] = (string)$v; });
        $warn = array_values(array_filter(array_unique($warn)));
        if ($fee <= 0) throw new RuntimeException($warn ? implode(' · ', $warn) : 'Borzo did not price this delivery. Check the restaurant and customer addresses.');
        return ['rate' => $fee, 'eta' => (string)($order['delivery_interval'] ?? ''), 'courier_name' => 'Borzo', 'warnings' => $warn];
    }

    /** Book the rider. One /create-order only; a lost answer is looked up, never sent again. */
    function brzDriverBook(PDO $conn, string $rid, array $r, array $o, array $opts): array
    {
        $ref = (string)($o['order_number'] ?? ('RG' . $o['id']));
        // a ride for this order may already exist (a create-order whose answer we never saw)
        $order = brzFindExisting($ref);
        if ($order === null) {
            try {
                $d = brzApi('POST', '/create-order', brzOrderBody($r, $o, $opts), 1);
                $order = is_array($d['order'] ?? null) ? $d['order'] : [];
            } catch (RuntimeException $e) {
                $found = brzFindExisting($ref);
                if ($found === null) throw $e;
                error_log('borzo create-order answer lost for ' . $ref . ', found order ' . (int)$found['order_id']);
                $order = $found;
            }
        }
        if (empty($order['order_id'])) throw new RuntimeException('Borzo did not create the delivery order.');
        $map = brzMap($order);
        return [
            'ref' => (string)$order['order_id'],
            'rate' => brzFee($order) ?: null,
            'track_url' => $map['track_url'],
            'provider_status' => $map['label'],
            'rider' => $map['rider'],
            'extra' => ['order_name' => (string)($order['order_name'] ?? '')],
        ];
    }

    /**
     * Cancel the ride.
     *
     * 'fee' is a **cancellation charge**, and only a field that says so counts as one. The order's
     * `payment_amount` is not it: that is what the ride was priced at, and reading it as a charge would
     * invent a ₹56 penalty for a ride called off before the rider even moved. When Borzo names no such
     * field, 'fee' stays null and 'message' carries what Borzo still shows as payable, so the
     * cancellation is logged with a figure that is a fact rather than a guess.
     *
     * TODO once Borzo give us the production token: confirm against a real late cancellation which
     * field carries the charge, and add it to BRZ_CANCEL_FEE_FIELDS.
     */
    function brzDriverCancel(PDO $conn, array $b): array
    {
        $id = (int)($b['provider_order_id'] ?? 0);
        if (!$id) return ['fee' => null, 'message' => ''];
        $d = brzApi('POST', '/cancel-order', ['order_id' => $id], 1);
        $order = is_array($d['order'] ?? null) ? $d['order'] : [];
        $fee = null;
        foreach (BRZ_CANCEL_FEE_FIELDS as $f) {
            if (isset($order[$f]) && dpMoney($order[$f]) > 0) { $fee = dpMoney($order[$f]); break; }
        }
        $payable = brzFee($order);
        $msg = trim((string)($order['status_description'] ?? ''));
        if ($fee === null && $payable > 0) $msg = trim($msg . ' · Borzo still shows ₹' . number_format($payable, 2) . ' payable');
        return ['fee' => $fee, 'message' => $msg];
    }

    /** Ask Borzo where the ride is (the cron and the order screen); [] when it could not be read. */
    function brzDriverFetch(PDO $conn, array $b): array
    {
        $id = (int)($b['provider_order_id'] ?? 0);
        if (!$id) return [];
        try {
            $d = brzApi('GET', '/orders?' . http_build_query(['order_id' => $id]), null, 2);
        } catch (Throwable $e) {
            error_log('borzo fetch order ' . $id . ': ' . $e->getMessage());
            return [];
        }
        $orders = is_array($d['orders'] ?? null) ? $d['orders'] : [];
        foreach ($orders as $o) if (is_array($o) && (int)($o['order_id'] ?? 0) === $id) return $o;
        return is_array($orders[0] ?? null) ? $orders[0] : [];
    }
}

return [
    'configured' => 'brzConfigured',
    'quote' => 'brzDriverQuote',
    'book' => 'brzDriverBook',
    'cancel' => 'brzDriverCancel',
    'fetch' => 'brzDriverFetch',
    'map' => 'brzMap',
    'cod' => 'brzCodEnabled',
    'test_mode' => 'brzIsTestMode',
];
