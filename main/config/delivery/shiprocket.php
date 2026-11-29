<?php
/**
 * Shiprocket Quick (apidocs.shiprocket.in › Hyperlocal) — a driver for config/delivery_providers.php.
 *
 * The talking-to-Shiprocket part of what used to be one file: logging in, the pickup address, creating
 * the order, pricing it, assigning the rider, following it and cancelling it. The login, the token, the
 * pickup address and the address-tidying helpers stay in config/quick_delivery.php, which is also the
 * orchestrator every driver is called from.
 *
 *   1. order    POST /orders/create/adhoc        → Shiprocket order_id + shipment_id
 *   2. rate     GET  /courier/serviceability/    ?is_new_hyperlocal=1 with both map pins
 *   3. rider    POST /courier/assign/awb         {shipment_id, courier_id}
 *   4. status   GET  /courier/track/shipment/{id}, falling back to GET /orders/show/{id}
 *   5. cancel   POST /orders/cancel              {ids: [order_id]}
 */
require_once __DIR__ . '/../quick_delivery.php';

if (!function_exists('srDriverQuote')) {

    /** The serviceability question for an order: both pincodes, both map pins, and whether it is COD. */
    function srQuery(PDO $conn, string $rid, array $r, array $o, float $cash): array
    {
        [, $pickupPin] = qdPickup($conn, $rid);
        $dropPin = qdPincodeIn((string)$o['customer_address']) ?: (qdReverse((float)$o['address_lat'], (float)$o['address_lng'])['pincode'] ?? '');
        if ($dropPin === '') throw new InvalidArgumentException('Could not find the drop\'s pincode from its map pin.');
        return [
            'pickup_postcode' => $pickupPin, 'delivery_postcode' => $dropPin, 'cod' => $cash > 0 ? 1 : 0, 'weight' => 1,
            'is_new_hyperlocal' => 1, 'lat_from' => (float)$r['restaurant_lat'], 'long_from' => (float)$r['restaurant_lng'],
            'lat_to' => (float)$o['address_lat'], 'long_to' => (float)$o['address_lng'],
        ];
    }

    function srDriverQuote(PDO $conn, string $rid, array $r, array $o, array $opts): array
    {
        $q = qdServiceability($conn, srQuery($conn, $rid, $r, $o, (float)($opts['cash'] ?? 0)));
        return ['rate' => $q['rate'], 'eta' => $q['eta'], 'courier_name' => $q['courier_name'], 'warnings' => []];
    }

    function srDriverBook(PDO $conn, string $rid, array $r, array $o, array $opts): array
    {
        $orderId = (int)$o['id'];
        $cash = round((float)($opts['cash'] ?? 0), 2);
        $attempt = max(0, (int)($opts['attempt'] ?? 0));
        $progress = is_callable($opts['progress'] ?? null) ? $opts['progress'] : function (array $c) { };
        [$pickupName, $pickupPin] = qdPickup($conn, $rid);
        $geo = qdReverse((float)$o['address_lat'], (float)$o['address_lng']);
        $dropPin = qdPincodeIn((string)$o['customer_address']) ?: ($geo['pincode'] ?? '');
        if ($dropPin === '') throw new InvalidArgumentException('Could not find the drop\'s pincode from its map pin.');

        $it = $conn->prepare('SELECT item_name, quantity, unit_price, total_price FROM order_items WHERE order_id = ?');
        $it->execute([$orderId]);
        $items = [];
        foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $i => $row) {
            $items[] = ['name' => mb_substr((string)$row['item_name'], 0, 100), 'sku' => 'RG' . $orderId . '-' . ($i + 1),
                'units' => max(1, (int)$row['quantity']), 'selling_price' => round((float)$row['unit_price'], 2), 'discount' => 0, 'tax' => 0, 'hsn' => ''];
        }
        if (!$items) $items[] = ['name' => 'Food order ' . $o['order_number'], 'sku' => 'RG' . $orderId, 'units' => 1, 'selling_price' => (float)$o['total'], 'discount' => 0, 'tax' => 0, 'hsn' => ''];

        $name = trim((string)$o['customer_name']) ?: 'Customer';
        $order = [
            // a cancelled Shiprocket order id can't be reused, so each try gets its own
            'order_id' => $o['order_number'] . ($attempt ? '-' . ($attempt + 1) : ''),
            'order_date' => date('Y-m-d H:i', strtotime((string)$o['created_at'])),
            'pickup_location' => $pickupName,
            'comment' => 'RestroGrow ' . $o['order_number'] . ($o['landmark'] ? ' · Landmark: ' . $o['landmark'] : ''),
            'billing_customer_name' => mb_substr($name, 0, 50),
            'billing_last_name' => '',
            'billing_address' => '',   // set below from qdAddressLines()
            'billing_address_2' => '',
            'billing_city' => (string)(($geo['city'] ?? '') ?: $r['city']),
            'billing_pincode' => $dropPin,
            'billing_state' => (string)(($geo['state'] ?? '') ?: qdSettings($conn, $rid)['pickup_state']),
            'billing_country' => 'India',
            'billing_email' => (string)($o['customer_email'] ?: ($r['email'] ?: qdCreds()['email'])),
            'billing_phone' => qdPhone((string)$o['customer_phone']),
            'shipping_is_billing' => true,
            'order_items' => $items,
            'payment_method' => $cash > 0 ? 'COD' : 'Prepaid',
            'shipping_charges' => 0, 'giftwrap_charges' => 0, 'transaction_charges' => 0, 'total_discount' => 0,
            'sub_total' => $cash > 0 ? $cash : round((float)$o['total'], 2),
            'length' => 20, 'breadth' => 20, 'height' => 10, 'weight' => 1,
        ];
        // the customer's address: as typed, then with a number in front if Shiprocket wants one
        $landmark = trim((string)($o['landmark'] ?? ''));
        $lines = qdAddressLines((string)$o['customer_address'], 'House', 150);
        $created = [];
        foreach ($lines as $i => [$line1, $line2]) {
            $order['billing_address'] = $line1;
            $order['billing_address_2'] = mb_substr(trim($line2 . ($landmark !== '' ? ($line2 !== '' ? ', ' : '') . 'Landmark: ' . $landmark : '')), 0, 100);
            try {
                $created = qdApi($conn, 'POST', '/orders/create/adhoc', $order);
                break;
            } catch (RuntimeException $e) {
                if (!qdAddressRefused($e) || $i === count($lines) - 1) throw $e;
            }
        }
        $srOrder = (int)($created['order_id'] ?? 0);
        $shipment = (int)($created['shipment_id'] ?? 0);
        if (!$shipment) throw new RuntimeException((string)($created['message'] ?? 'Shiprocket did not create the order.'));
        // saved before the rider is assigned, so a failed assign still has an order id to cancel
        $progress(['provider_order_id' => (string)$srOrder, 'sr_order_id' => $srOrder, 'shipment_id' => $shipment]);

        $quote = qdServiceability($conn, srQuery($conn, $rid, $r, $o, $cash));
        $assign = ['shipment_id' => $shipment];
        if ($quote['courier_id']) $assign['courier_id'] = $quote['courier_id'];
        try {
            $a = qdApi($conn, 'POST', '/courier/assign/awb', $assign);
        } catch (Throwable $e) {
            // no rider: don't leave an open order in Shiprocket
            try { qdApi($conn, 'POST', '/orders/cancel', ['ids' => [$srOrder]]); }
            catch (Throwable $e2) { error_log('shiprocket cancel after failed assign: ' . $e2->getMessage()); }
            throw $e;
        }
        $awb = (string)($a['response']['data']['awb_code'] ?? ($a['awb_code'] ?? ''));
        return [
            'ref' => (string)$srOrder,
            'rate' => $quote['rate'] ?: null,
            'track_url' => $awb !== '' ? 'https://shiprocket.co/tracking/' . rawurlencode($awb) : '',
            'provider_status' => 'Rider being assigned',
            'rider' => ['name' => QD_NAME . ' rider', 'phone' => ''],
            'columns' => [
                'sr_order_id' => $srOrder, 'shipment_id' => $shipment,
                'awb' => $awb !== '' ? mb_substr($awb, 0, 40) : null,
                'courier_id' => $quote['courier_id'] ?: null,
            ],
            'extra' => ['courier_name' => (string)($a['response']['data']['courier_name'] ?? $quote['courier_name'])],
        ];
    }

    function srDriverCancel(PDO $conn, array $b): array
    {
        $id = (int)($b['sr_order_id'] ?? ($b['provider_order_id'] ?? 0));
        if ($id) qdApi($conn, 'POST', '/orders/cancel', ['ids' => [$id]]);
        return ['fee' => null, 'message' => ''];
    }

    /**
     * Where the ride is. Shiprocket's tracking is empty for a while after booking, so the order's own
     * status (GET /orders/show/{id}) is the fallback — and that is also where the AWB first appears.
     */
    function srDriverFetch(PDO $conn, array $b): array
    {
        $out = ['status' => '', 'agent' => [], 'track_url' => '', 'awb' => ''];
        if (!empty($b['shipment_id'])) {
            try {
                $d = qdApi($conn, 'GET', '/courier/track/shipment/' . (int)$b['shipment_id']);
                $td = $d['tracking_data'] ?? (is_array($d) ? (array_values($d)[0]['tracking_data'] ?? []) : []);
                $tr = $td['shipment_track'][0] ?? [];
                $out['agent'] = is_array($tr['courier_agent_details'] ?? null) ? $tr['courier_agent_details'] : [];
                $out['status'] = (string)($tr['current_status'] ?? ($td['shipment_track_activities'][0]['activity'] ?? ''));
                $out['track_url'] = (string)($td['track_url'] ?? '');
            } catch (Throwable $e) {
                error_log('shiprocket track ' . ($b['id'] ?? '?') . ': ' . $e->getMessage());
            }
        }
        if ($out['status'] === '' && !empty($b['sr_order_id'])) {
            try {
                $o = qdApi($conn, 'GET', '/orders/show/' . (int)$b['sr_order_id'])['data'] ?? [];
                $out['status'] = (string)($o['status'] ?? '');
                $sh = $o['shipments'] ?? [];
                if (isset($sh[0]) && is_array($sh[0])) $sh = $sh[0];
                if (is_array($sh) && !empty($sh['awb'])) {
                    $out['awb'] = mb_substr((string)$sh['awb'], 0, 40);
                    if ($out['track_url'] === '') $out['track_url'] = 'https://shiprocket.co/tracking/' . rawurlencode((string)$sh['awb']);
                }
            } catch (Throwable $e) {
                error_log('shiprocket order show ' . ($b['id'] ?? '?') . ': ' . $e->getMessage());
            }
        }
        return $out['status'] === '' && $out['awb'] === '' ? [] : $out;
    }

    /**
     * A Shiprocket status → DP_MAP. The webhook (api/quick_delivery_hook.php) and srDriverFetch() both
     * hand over the same shape: ['status' => Shiprocket's words, 'agent' => […], 'track_url' => …].
     */
    function srMap(array $a): array
    {
        $raw = (string)($a['status'] ?? '');
        $s = strtoupper(trim($raw));
        $agent = is_array($a['agent'] ?? null) ? $a['agent'] : [];
        $rider = [
            'name' => (string)($agent['name'] ?? ($agent['agent_name'] ?? '')),
            'phone' => (string)($agent['phone'] ?? ($agent['mobile'] ?? ($agent['agent_phone'] ?? ''))),
        ];
        $url = (string)($a['track_url'] ?? '');
        $state = '';
        if ($s === '') $state = '';
        elseif (preg_match('/CANCEL|RTO|LOST|UNDELIVERED|NOT SERVICEABLE/', $s)) $state = 'cancelled';
        elseif (preg_match('/DELIVERED/', $s)) $state = 'delivered';
        elseif (preg_match('/OUT FOR DELIVERY|IN TRANSIT|REACHED.*(DROP|DESTINATION)|ON THE WAY/', $s)) $state = 'on_the_way';
        elseif (preg_match('/PICKED|SHIPPED/', $s)) $state = 'picked_up';
        return dpMap($state, $raw, $rider, $url);
    }
}

return [
    'configured' => 'qdConfigured',
    'quote' => 'srDriverQuote',
    'book' => 'srDriverBook',
    'cancel' => 'srDriverCancel',
    'fetch' => 'srDriverFetch',
    'map' => 'srMap',
];
