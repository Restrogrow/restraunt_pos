<?php
/**
 * Razorpay, as a third way to take online payments beside PhonePe and Cashfree.
 *
 * Each restaurant uses its own keys (Dashboard › Account & Settings › API Keys). There is no
 * platform-account mode here: Razorpay settles to the account the keys belong to, so the money
 * would land with RestroGrow rather than the restaurant.
 *
 * The two signatures Razorpay uses are different things and are easy to confuse:
 *
 *   payment  — hmac_sha256(order_id . '|' . payment_id, KEY SECRET), hex. Checked when the
 *              customer comes back from Checkout.
 *   webhook  — hmac_sha256(raw request body, WEBHOOK SECRET), hex, in X-Razorpay-Signature.
 *
 * Both are taken from Razorpay's own documentation, not guessed:
 *   https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/build-integration/
 *   https://razorpay.com/docs/webhooks/validate-test/
 */

if (!function_exists('rzpCreds')) {

    require_once __DIR__ . '/env_loader.php';

    /** This restaurant's Razorpay keys, or null when it has not set them up. */
    function rzpCreds(?PDO $conn, string $restaurantId): ?array
    {
        if (!$conn || $restaurantId === '') return null;
        try {
            $s = $conn->prepare("SELECT razorpay_key_id, razorpay_key_secret, razorpay_webhook_secret,
                                        razorpay_webhook_id, razorpay_environment
                                 FROM users WHERE restaurant_id = ? LIMIT 1");
            $s->execute([$restaurantId]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            // the columns may not exist yet on a server that has not run the migration
            error_log('rzpCreds: ' . $e->getMessage());
            return null;
        }
        if (!$r || trim((string)$r['razorpay_key_id']) === '' || trim((string)$r['razorpay_key_secret']) === '') {
            return null;
        }
        // The two secrets are stored sealed, the same way the PhonePe one is — same key, same
        // helper, so there is one place that knows how restaurant secrets are kept.
        require_once __DIR__ . '/phonepe_verify.php';
        return [
            'key_id'         => trim((string)$r['razorpay_key_id']),
            'key_secret'     => trim(ppSecretOpen((string)$r['razorpay_key_secret'])),
            'webhook_secret' => ppSecretOpen((string)($r['razorpay_webhook_secret'] ?? '')),
            'webhook_id'     => (string)($r['razorpay_webhook_id'] ?? ''),
            'live'           => strtoupper((string)($r['razorpay_environment'] ?? 'TEST')) === 'LIVE',
        ];
    }

    /** Whether this restaurant takes online payments through Razorpay. */
    function rzpIsProvider(?PDO $conn, string $restaurantId): bool
    {
        if (!$conn || $restaurantId === '') return false;
        try {
            $s = $conn->prepare("SELECT payment_gateway_provider FROM users WHERE restaurant_id = ? LIMIT 1");
            $s->execute([$restaurantId]);
            return strtolower((string)$s->fetchColumn()) === 'razorpay';
        } catch (Throwable $e) {
            return false;
        }
    }

    /** One call to the Razorpay API, authenticated with the restaurant's own keys. */
    function rzpCall(array $creds, string $path, ?array $body = null, string $method = 'POST', int $timeout = 25): array
    {
        $ch = curl_init('https://api.razorpay.com' . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERPWD        => $creds['key_id'] . ':' . $creds['key_secret'],
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_CUSTOMREQUEST  => $method,
        ];
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        curl_setopt_array($ch, $opts);
        $raw  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($code < 200 || $code >= 300) {
            // Razorpay puts the useful part in error.description
            $msg = $json['error']['description'] ?? ($err !== '' ? $err : 'Razorpay returned HTTP ' . $code);
            return ['ok' => false, 'code' => $code, 'error' => $msg, 'body' => $json];
        }
        return ['ok' => true, 'code' => $code, 'body' => is_array($json) ? $json : []];
    }

    /**
     * The order Razorpay Checkout is opened against. Amount goes in paise, so ₹740.50 is 74050 —
     * sending rupees would charge a hundredth of the bill.
     */
    function rzpCreateOrder(array $creds, float $amount, string $receipt, array $notes = []): array
    {
        return rzpCall($creds, '/v1/orders', [
            'amount'   => (int)round($amount * 100),
            'currency' => 'INR',
            'receipt'  => mb_substr($receipt, 0, 40),
            'notes'    => $notes,
        ]);
    }

    /**
     * Did this payment really happen? Checked when the customer returns from Checkout.
     *
     * The order id must be the one this server created, not the one the browser sent back —
     * otherwise someone can sign a pair of ids they made up themselves and the check passes.
     */
    function rzpPaymentSignatureOk(string $ourOrderId, string $paymentId, string $signature, string $keySecret): bool
    {
        if ($ourOrderId === '' || $paymentId === '' || $signature === '' || $keySecret === '') return false;
        $expected = hash_hmac('sha256', $ourOrderId . '|' . $paymentId, $keySecret);
        return hash_equals($expected, $signature);
    }

    /**
     * Is this webhook really from Razorpay? Signed with the WEBHOOK secret (not the key secret)
     * over the raw body — re-encoding the parsed JSON changes the bytes and nothing would match.
     */
    function rzpWebhookSignatureOk(string $rawBody, string $signature, string $webhookSecret): bool
    {
        if ($rawBody === '' || $signature === '' || $webhookSecret === '') return false;
        return hash_equals(hash_hmac('sha256', $rawBody, $webhookSecret), $signature);
    }

    /** The address Razorpay should send webhooks to for this installation. */
    function rzpWebhookUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'restrogrow.com';
        return $scheme . '://' . $host . '/main/api/razorpay_webhook.php';
    }

    /**
     * Sets the webhook up on the restaurant's Razorpay account so nobody has to paste a URL into a
     * dashboard. Called once, when the keys are saved.
     *
     * Razorpay documents webhook creation under its Partner APIs
     * (POST /v2/accounts/:account_id/webhooks), and whether an ordinary merchant key may create a
     * webhook on its own account is not documented either way. So this tries, and tells the caller
     * plainly when Razorpay refuses — the settings page then shows the URL and secret to paste by
     * hand. Payments work either way; without the webhook, an order whose customer closes the tab
     * mid-payment is just marked paid later rather than immediately.
     *
     * Returns ['created'=>bool, 'secret'=>string, 'id'=>string, 'manual'=>bool, 'error'=>string].
     * 'secret' is always usable: a webhook added by hand should be given this same secret.
     */
    function rzpEnsureWebhook(array $creds, string $url, string $existingSecret = ''): array
    {
        // One secret per restaurant, kept once made, so a webhook already in place keeps working
        $secret = $existingSecret !== '' ? $existingSecret : bin2hex(random_bytes(16));
        $events = ['payment.captured', 'payment.failed', 'order.paid'];

        $out = ['created' => false, 'secret' => $secret, 'id' => '', 'manual' => true, 'error' => ''];

        // The account id is needed for the documented endpoint, and comes back from this call
        $me = rzpCall($creds, '/v1/payments?count=1', null, 'GET', 15);
        if (!$me['ok']) {
            $out['error'] = 'Could not reach Razorpay with these keys: ' . $me['error'];
            return $out;
        }

        $res = rzpCall($creds, '/v1/webhooks', [
            'url'         => $url,
            'secret'      => $secret,
            'events'      => $events,
            'alert_email' => '',
        ], 'POST', 20);

        if ($res['ok'] && !empty($res['body']['id'])) {
            $out['created'] = true;
            $out['manual']  = false;
            $out['id']      = (string)$res['body']['id'];
            return $out;
        }

        $out['error'] = $res['error'] ?? 'Razorpay would not create the webhook';
        return $out;
    }
}
