<?php
/**
 * Quick delivery (Super Admin only): local riders booked through RestroGrow's own accounts with the
 * delivery companies (config/quick_delivery.php, drivers in config/delivery/). Every ride is paid from
 * our wallet, so a restaurant books only once it is switched on here.
 *
 *   Borzo             API token + callback secret (saved sealed) when .env has no BORZO_API_TOKEN;
 *                     Test connection prices a ride ~1.5 km from a restaurant without booking it
 *   Shiprocket Quick  the API user (saved sealed) when .env has no SHIPROCKET_EMAIL / _PASSWORD
 *   Restaurants       on / off per restaurant, which company it uses and its fallback, rides and spend
 *   Rides             the last 60 bookings of every company, with its status and any error
 * All POST + CSRF token.
 */
require_once __DIR__ . '/auth.php';
require_superadmin();
require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../config/quick_delivery.php';
require_once __DIR__ . '/../config/delivery/borzo.php';
require_once __DIR__ . '/../config/demo_restaurant.php';
require_once __DIR__ . '/../config/prg.php';

$conn = getConnection();
qdEnsure($conn);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['qd_csrf'])) $_SESSION['qd_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['qd_csrf'];

$message = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $rid = (string)($_POST['rid'] ?? '');
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new InvalidArgumentException('Your session changed. Please try again.');

        if ($action === 'save_borzo') {
            $token = trim((string)($_POST['bz_token'] ?? ''));
            $secret = trim((string)($_POST['bz_secret'] ?? ''));
            if ($token === '') throw new InvalidArgumentException('Paste the Borzo API token (Cabinet › Integration › Copy token).');
            brzSaveCreds($conn, $token, $secret);
            $message = 'Saved the Borzo token' . ($secret === '' ? '. Add the Callback Secret Key too, or the webhook stays switched off.' : ' and callback secret.')
                . ' Borzo is on the ' . (brzIsLive() ? 'production' : 'test') . ' server (BORZO_ENVIRONMENT). Now try "Test price" on a restaurant below.';
        } elseif ($action === 'clear_borzo') {
            brzSaveCreds($conn, '', '');
            $message = 'Removed the saved Borzo token.';
        } elseif ($action === 'save_login') {
            $email = trim((string)($_POST['sr_email'] ?? '')); $pass = (string)($_POST['sr_password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') throw new InvalidArgumentException('Enter the API user\'s email and password.');
            qdSaveCreds($conn, $email, $pass);
            qdToken($conn, true);
            $message = 'Saved and logged in to Shiprocket as ' . $email . '. Now try "Test price" on a restaurant below.';
        } elseif ($action === 'clear_login') {
            qdSaveCreds($conn, '', '');
            $message = 'Removed the saved Shiprocket API user.';
        } elseif ($action === 'test_login') {
            qdToken($conn, true);
            $p = qdApi($conn, 'GET', '/settings/company/pickup');
            $n = count($p['data']['shipping_address'] ?? []);
            $message = "Connected to Shiprocket. The account has $n pickup address" . ($n === 1 ? '' : 'es') . '.';
        } elseif ($action === 'set_provider') {
            $which = (string)($_POST['which'] ?? 'provider');
            if (!in_array($which, ['provider', 'fallback_provider'], true)) throw new InvalidArgumentException('Unknown setting');
            $v = (string)($_POST['value'] ?? '');
            if ($v !== '' && !isset(DP_PROVIDERS[$v])) throw new InvalidArgumentException('Unknown delivery company');
            $st = $conn->prepare('SELECT restaurant_name FROM users WHERE restaurant_id = ?');
            $st->execute([$rid]);
            $nm = $st->fetchColumn();
            if ($nm === false) throw new InvalidArgumentException('Restaurant not found');
            qdSaveSettings($conn, $rid, [$which => $v]);
            $word = $which === 'provider' ? 'delivery company' : 'second delivery company';
            qdLog($conn, $rid, 'delivery.quick', 'RestroGrow set the ' . $word . ' to ' . ($v === '' ? 'whichever is available' : dpName($v)), 'RestroGrow support');
            $message = $nm . ': ' . $word . ' is now ' . ($v === '' ? 'whichever is available' : dpName($v)) . '.';
        } elseif ($action === 'toggle' || $action === 'test_price') {
            $st = $conn->prepare('SELECT restaurant_id, restaurant_name, restaurant_lat, restaurant_lng FROM users WHERE restaurant_id = ?');
            $st->execute([$rid]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new InvalidArgumentException('Restaurant not found');
            if ($action === 'toggle') {
                if ($rid === DEMO_RESTAURANT_ID) throw new InvalidArgumentException('The demo restaurant never books real riders.');
                $on = !qdSettings($conn, $rid)['enabled'];
                qdSaveSettings($conn, $rid, ['enabled' => $on ? 1 : 0]);
                qdLog($conn, $rid, 'delivery.quick', 'RestroGrow ' . ($on ? 'switched on' : 'switched off') . ' quick delivery riders', 'RestroGrow support');
                $message = $r['restaurant_name'] . ': quick delivery ' . ($on ? 'on. Its delivery orders can book riders now.' : 'off.');
            } else {
                $message = qdTestPrice($conn, $r, (string)($_POST['provider'] ?? ''));
            }
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (PDOException $e) {
        error_log('superadmin quick_delivery: ' . $e->getMessage());
        $error = 'Database error. See the server log.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    // back to a GET, so a refresh doesn't switch a restaurant again (config/prg.php)
    // Test price: what was asked and what the company answered (to see why it says no)
    $raw = $action === 'test_price' && isset($GLOBALS['qd_last_service']) ? mb_substr(json_encode($GLOBALS['qd_last_service'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '', 0, 6000) : '';
    prgRedirect('quick_delivery', ['message' => $message, 'error' => $error, 'raw' => $raw]);
}
['message' => $message, 'error' => $error, 'raw' => $raw] = prgTake('quick_delivery', ['message' => '', 'error' => '', 'raw' => '']);

/**
 * A rider from a restaurant to a point ~1.5 km away, priced but never booked — the one check that says
 * "this restaurant can actually get a rider". Cash on delivery is asked for separately: a company can
 * serve a prepaid ride and refuse a COD one.
 */
function qdTestPrice(PDO $conn, array $r, string $provider): string
{
    $rid = (string)$r['restaurant_id'];
    $lat = (float)$r['restaurant_lat']; $lng = (float)$r['restaurant_lng'];
    if (!$lat || !$lng) throw new InvalidArgumentException('That restaurant has no map pin yet (Settings › Location).');
    $available = dpConfiguredProviders();
    $provider = isset($available[$provider]) ? $provider : (qdChain($conn, $rid)[0] ?? '');
    $driver = dpDriver($provider);
    if (!$driver) throw new InvalidArgumentException('No delivery company is set up on this server yet.');
    $drop = ['lat' => $lat + 0.012, 'lng' => $lng + 0.008];
    $fake = [
        'id' => 0, 'order_number' => 'TESTPRICE', 'customer_name' => 'Test drop', 'customer_phone' => (string)($r['phone'] ?? '9999999999'),
        'customer_email' => '', 'customer_address' => 'Test drop about 1.5 km away', 'delivery_address' => '', 'landmark' => '',
        'address_lat' => $drop['lat'], 'address_lng' => $drop['lng'], 'total' => 500, 'wallet_paid' => 0,
        'payment_status' => 'Pending', 'created_at' => date('Y-m-d H:i:s'), 'city' => '',
    ];
    $rest = qdPickupDetails($conn, $rid);
    $cod = '';
    try {
        $c = $driver['quote']($conn, $rid, $rest, $fake, ['cash' => 500.0, 'prep_minutes' => 20]);
        $cod = 'cash on delivery ₹' . number_format($c['rate'], 2);
    } catch (Throwable $e) {
        $cod = 'cash on delivery: ' . $e->getMessage();
    }
    $codSeen = $GLOBALS['qd_last_service'] ?? null;
    $q = $driver['quote']($conn, $rid, $rest, $fake, ['cash' => 0.0, 'prep_minutes' => 20]);
    $GLOBALS['qd_last_service'] = ['provider' => $provider, 'prepaid' => $GLOBALS['qd_last_service'] ?? null, 'cod' => $codSeen];
    return $r['restaurant_name'] . ' → ~1.5 km away with ' . dpName($provider) . ': prepaid ₹' . number_format($q['rate'], 2)
        . (($q['eta'] ?? '') !== '' ? ' (' . $q['eta'] . ')' : '') . '; ' . $cod . '. Nothing was booked.';
}

$available = dpConfiguredProviders();
// restaurants that could use it: India (or no country), not deleted; the ones with a map pin first
$restaurants = $conn->query("SELECT u.restaurant_id, u.restaurant_name, u.city, u.restaurant_lat, u.restaurant_lng, u.address,
        COALESCE(q.enabled, 0) AS enabled, COALESCE(q.auto_mode, 'accept') AS auto_mode, q.pickup_name,
        COALESCE(q.provider, '') AS provider, COALESCE(q.fallback_provider, '') AS fallback_provider,
        COALESCE(q.prep_minutes, 0) AS prep_minutes, COALESCE(q.pass_charge, 0) AS pass_charge,
        (SELECT COUNT(*) FROM qd_bookings b WHERE b.restaurant_id = u.restaurant_id AND b.status IN ('booked','picked_up','on_the_way','delivered') AND b.created_at > NOW() - INTERVAL 30 DAY) AS rides,
        (SELECT COALESCE(SUM(b.rate), 0) FROM qd_bookings b WHERE b.restaurant_id = u.restaurant_id AND b.status IN ('booked','picked_up','on_the_way','delivered') AND b.created_at > NOW() - INTERVAL 30 DAY) AS spend
    FROM users u LEFT JOIN qd_restaurants q ON q.restaurant_id = u.restaurant_id
    WHERE (u.country IS NULL OR u.country = '' OR u.country = 'India') AND u.restaurant_id IS NOT NULL AND u.restaurant_id <> ''
    ORDER BY COALESCE(q.enabled, 0) DESC, (u.restaurant_lat IS NOT NULL AND u.restaurant_lat <> 0) DESC, u.restaurant_name
    LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$rides = $conn->query("SELECT b.*, o.order_number, u.restaurant_name FROM qd_bookings b
    LEFT JOIN orders o ON o.id = b.order_id LEFT JOIN users u ON u.restaurant_id = b.restaurant_id
    ORDER BY b.id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
$cronAt = (string)$conn->query("SELECT v FROM sa_settings WHERE k = 'qd_cron_at'")->fetchColumn();
$cronError = (string)$conn->query("SELECT v FROM sa_settings WHERE k = 'qd_cron_error'")->fetchColumn();
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
// /main — where the API files live
$appRoot = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/');
// the site itself ('' on a domain of its own, /menuwebsite on a developer's XAMPP). /webhooks/borzo is
// a .htaccess address at the **site** root, not under /main: pasting /main/webhooks/borzo into Borzo
// would have every callback 404 and no status would ever arrive.
$siteRoot = rtrim(str_replace('\\', '/', dirname($appRoot)), '/');
$srHook = $scheme . '://' . $_SERVER['HTTP_HOST'] . $appRoot . '/api/quick_delivery_hook.php';
$bzHook = $scheme . '://' . $_SERVER['HTTP_HOST'] . $siteRoot . '/webhooks/borzo';
$srHookToken = trim((string)env('QUICK_DELIVERY_WEBHOOK_TOKEN', '')) !== '';
$bz = brzCreds();
$sr = qdCreds();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>Quick delivery · Super Admin</title>
<style>
  body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; background: #f3f4f6; color: #111827; margin: 0; padding: 24px 16px; }
  .box { max-width: 1040px; margin: 0 auto; background: #fff; border-radius: 14px; padding: 24px; box-shadow: 0 2px 12px rgba(0,0,0,.06); }
  h1 { font-size: 20px; margin: 0 0 6px; }
  h2 { font-size: 15px; margin: 26px 0 8px; }
  h3 { font-size: 14px; margin: 18px 0 6px; }
  p, li, td, th { font-size: 14px; line-height: 1.5; color: #374151; }
  .msg { padding: 12px 14px; border-radius: 10px; margin: 14px 0; font-size: 14px; }
  .ok { background: #ecfdf5; color: #065f46; } .err { background: #fef2f2; color: #991b1b; }
  .warn { background: #fffbeb; border: 1px solid #fcd34d; color: #78350f; }
  code { background: #f3f4f6; padding: 2px 6px; border-radius: 5px; font-size: 13px; word-break: break-all; }
  .tbl { overflow-x: auto; }
  table { border-collapse: collapse; width: 100%; }
  th { text-align: left; color: #6b7280; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
  td { padding: 7px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
  .kv td:first-child { width: 190px; color: #6b7280; padding-left: 0; }
  .btn { display: inline-block; border: 0; border-radius: 9px; padding: 8px 14px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
  .primary { background: #7c3aed; color: #fff; } .plain { background: #f3f4f6; color: #111827; } .off { background: #fff; color: #b91c1c; border: 1.5px solid #fca5a5; }
  .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .pill { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; }
  .p-on { background: #ede9fe; color: #5b21b6; } .p-ok { background: #dcfce7; color: #166534; } .p-bad { background: #fee2e2; color: #991b1b; } .p-mute { background: #f3f4f6; color: #6b7280; }
  .p-borzo { background: #fce7f3; color: #9d174d; } .p-shiprocket { background: #e0e7ff; color: #3730a3; }
  form { margin: 0; display: inline; }
  small { color: #6b7280; }
  input[type=text], input[type=email], input[type=password], select { padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 13px; }
  .card { border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px 16px; margin: 10px 0; }
</style>
</head>
<body>
<div class="box">
  <h1>Quick delivery</h1>
  <p>Local riders for delivery orders, booked through RestroGrow's own accounts with the delivery companies.
     Every ride is paid from our wallet, so a restaurant can book only after you switch it on below, and we
     bill it on. The owner then picks in Order details › Delivery whether riders are booked by themselves
     (when the order is accepted, or when the food is ready) or by hand.</p>

  <?php if (!$available): ?><div class="msg warn">No delivery company is set up on this server yet, so nothing can be booked. Add the Borzo token below.</div><?php endif; ?>
  <?php $testOnes = array_filter(array_keys($available), 'dpInTestMode'); if ($testOnes): ?>
  <div class="msg warn"><b><?php echo $h(implode(' and ', array_map('dpName', $testOnes))); ?></b>
    <?php echo count($testOnes) === 1 ? 'is' : 'are'; ?> still on the test server. A ride booked there does not exist — no rider comes.
    So <?php echo count($testOnes) === 1 ? 'it is' : 'they are'; ?> left out of "Whichever is set up": a restaurant only uses
    <?php echo count($testOnes) === 1 ? 'it' : 'them'; ?> if you pick <?php echo count($testOnes) === 1 ? 'it' : 'them'; ?> below by hand, which is how you try one restaurant.</div>
  <?php endif; ?>
  <?php if ($message): ?><div class="msg ok"><?php echo $h($message); ?></div><?php endif; ?>
  <?php if ($error): ?><div class="msg err"><?php echo $h($error); ?></div><?php endif; ?>
  <?php if ($raw): ?><details<?php echo $error ? ' open' : ''; ?>><summary style="cursor:pointer;font-size:13px;color:#4b5563">What was asked and what came back</summary>
    <pre style="white-space:pre-wrap;word-break:break-all;background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:10px;font-size:12px;max-height:340px;overflow:auto"><?php echo $h($raw); ?></pre></details><?php endif; ?>

  <h2>Delivery companies</h2>

  <div class="card">
    <h3 style="margin-top:0">Borzo <?php echo brzConfigured() ? '<span class="pill p-ok">Set</span>' : '<span class="pill p-bad">Missing</span>'; ?>
      <span class="pill <?php echo brzIsLive() ? 'p-bad' : 'p-mute'; ?>"><?php echo brzIsLive() ? 'PRODUCTION' : 'test server'; ?></span></h3>
    <table class="kv">
      <tr><td>API token</td><td><?php echo brzConfigured() ? 'In place <small>' . ($bz['from'] === 'env' ? 'from .env (BORZO_API_TOKEN)' : 'saved here, encrypted') . '</small>' : 'Cabinet → Integration → "Copy token"'; ?>
        <?php if ($bz['from'] !== 'env'): ?>
        <form method="post" autocomplete="off" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="save_borzo">
          <input type="password" name="bz_token" placeholder="API token" autocomplete="new-password" required style="min-width:240px">
          <input type="password" name="bz_secret" placeholder="Callback Secret Key" autocomplete="new-password" style="min-width:220px">
          <button class="btn primary" type="submit">Save</button></form>
        <?php if ($bz['from'] === 'saved'): ?><form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="clear_borzo"><button class="btn off" type="submit" style="margin-top:6px">Remove saved token</button></form><?php endif; ?>
        <br><small>The token is never shown again once saved.<?php echo dpKey() ? ' It is stored encrypted.' : ' <b>WA_KEY_SECRET is missing, so it is stored as plain text.</b>'; ?></small>
        <?php endif; ?></td></tr>
      <tr><td>Server</td><td><code><?php echo $h(brzBase()); ?></code>
        <br><small>Set by <code>BORZO_ENVIRONMENT</code> in .env: <code>test</code> (now) or <code>production</code>. Switch it only once Borzo send the production token, and put that token in as well.</small></td></tr>
      <tr><td>Callback URL</td><td><?php echo $bz['secret'] !== '' ? '<span class="pill p-ok">Secret set</span>' : '<span class="pill p-bad">No secret</span> the webhook refuses everything until the Callback Secret Key is in'; ?>
        <br><code><?php echo $h($bzHook); ?></code>
        <br><small>Borzo → Cabinet → Integration → "Callback URL for statuses receiving". The secret on that page goes in the box above (or <code>BORZO_CALLBACK_SECRET</code> in .env); Borzo signs each callback with it as <code>X-DV-Signature</code>.</small></td></tr>
      <tr><td>Vehicle</td><td>Type <?php echo brzVehicleTypeId(); ?><?php echo brzVehicleTypeId() === 8 ? ' — motorbike, up to 20 kg' : ''; ?> <small>(<code>BORZO_VEHICLE_TYPE_ID</code>)</small></td></tr>
    </table>
  </div>

  <div class="card">
    <h3 style="margin-top:0">Shiprocket Quick <?php echo qdConfigured() ? '<span class="pill p-ok">Set</span>' : '<span class="pill p-mute">Not set up</span>'; ?></h3>
    <table class="kv">
      <tr><td>API user</td><td><?php echo qdConfigured() ? '<code>' . $h($sr['email']) . '</code> <small>' . ($sr['from'] === 'env' ? 'from .env' : 'saved here') . '</small>' : 'Shiprocket › Settings › API › Configure › Create API User'; ?>
        <?php if ($sr['from'] !== 'env'): ?>
        <form method="post" autocomplete="off" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="save_login">
          <input type="email" name="sr_email" placeholder="API user email" value="<?php echo $h($sr['email']); ?>" required style="min-width:220px">
          <input type="password" name="sr_password" placeholder="API user password" autocomplete="new-password" required style="min-width:200px">
          <button class="btn primary" type="submit">Save &amp; test login</button></form>
        <?php if ($sr['from'] === 'saved'): ?><form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="clear_login"><button class="btn off" type="submit" style="margin-top:6px">Remove saved login</button></form><?php endif; ?>
        <br><small>Its email must differ from your main Shiprocket login.</small>
        <?php endif; ?></td></tr>
      <tr><td>Webhook</td><td><?php echo $srHookToken ? '<span class="pill p-ok">Token set</span>' : '<span class="pill p-mute">Optional</span> set <code>QUICK_DELIVERY_WEBHOOK_TOKEN</code> in .env'; ?>
        <br><small>Shiprocket › Settings › API › Webhooks: URL <code><?php echo $h($srHook); ?></code>, security token = that value.</small></td></tr>
      <tr><td></td><td><form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="test_login">
        <button class="btn plain" type="submit"<?php echo qdConfigured() ? '' : ' disabled'; ?>>Test connection</button></form></td></tr>
    </table>
  </div>

  <table class="kv">
    <tr><td>Map pins → pincodes</td><td><?php echo trim((string)env('GEOAPIFY_API_KEY', '')) !== '' ? '<span class="pill p-ok">Geoapify key set</span>' : '<span class="pill p-bad">Missing</span> <code>GEOAPIFY_API_KEY</code> (Shiprocket needs a pincode; Borzo works from the map pin alone)'; ?></td></tr>
    <tr><td>Status updates (cron)</td><td><?php echo $cronAt !== '' ? 'Last ran ' . $h(date('j M, g:i A', strtotime($cronAt))) : '<span class="pill p-bad">Not running</span>'; ?>
      <?php if ($cronError !== ''): ?><br><small style="color:#991b1b">Last failure: <?php echo $h($cronError); ?></small><?php endif; ?>
      <?php if ($cronAt === '' && $cronError === ''): ?><br><small>Nothing has run yet — the job has not fired once. Check it is in hPanel › Cron Jobs and that the path matches the other jobs there.</small><?php endif; ?>
      <br><small>hPanel › Cron Jobs, every 2 minutes: <code>/opt/alt/php82/usr/bin/php &lt;HOME&gt;/main/cron/quick_delivery.php</code>. It books what is due and re-checks every live ride, so a missed webhook costs minutes, not the delivery.</small></td></tr>
  </table>
  <div class="row" style="margin-top:12px"><a class="btn plain" href="dashboard.php">Back to dashboard</a></div>

  <h2>Restaurants</h2>
  <p><small>India only. A restaurant needs its address, phone and map pin (Settings › Location) for the rider to find it.
     "Test price" asks for a ride ~1.5 km away; nothing is booked. The second company is tried only when the first finds no rider.</small></p>
  <div class="tbl"><table>
    <tr><th>Restaurant</th><th>Map pin</th><th>Riders</th><th>Company</th><th>If it fails</th><th>Books by itself</th><th>Last 30 days</th><th></th></tr>
    <?php foreach ($restaurants as $r): $pin = (float)$r['restaurant_lat'] && (float)$r['restaurant_lng']; $demo = $r['restaurant_id'] === DEMO_RESTAURANT_ID; ?>
    <tr>
      <td><b><?php echo $h($r['restaurant_name']); ?></b><br><small><?php echo $h($r['restaurant_id'] . ($r['city'] ? ' · ' . $r['city'] : '')); ?></small>
        <?php if ((int)$r['pass_charge']): ?><br><small>the customer pays the rider's fee</small><?php endif; ?></td>
      <td><?php echo $pin ? '<span class="pill p-ok">Yes</span>' : '<span class="pill p-bad">No pin</span>'; ?></td>
      <td><?php echo $demo ? '<span class="pill p-mute">Demo</span>' : ($r['enabled'] ? '<span class="pill p-on">On</span>' : '<span class="pill p-mute">Off</span>'); ?></td>
      <?php foreach (['provider' => 'Whichever is set up', 'fallback_provider' => 'None'] as $field => $none): ?>
      <td><form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="set_provider">
          <input type="hidden" name="which" value="<?php echo $field; ?>"><input type="hidden" name="rid" value="<?php echo $h($r['restaurant_id']); ?>">
          <select name="value" onchange="this.form.submit()">
            <option value=""><?php echo $h($none); ?></option>
            <?php foreach (DP_PROVIDERS as $pid => $pname): ?>
            <option value="<?php echo $h($pid); ?>"<?php echo $r[$field] === $pid ? ' selected' : ''; ?>><?php echo $h($pname . (!isset($available[$pid]) ? ' (no keys)' : (dpInTestMode($pid) ? ' (TEST server)' : ''))); ?></option>
            <?php endforeach; ?>
          </select></form></td>
      <?php endforeach; ?>
      <td><?php echo $r['enabled'] ? $h(QD_AUTO_MODES[$r['auto_mode']] ?? $r['auto_mode']) . ((int)$r['prep_minutes'] ? '<br><small>food takes ' . (int)$r['prep_minutes'] . ' min</small>' : '') : '—'; ?></td>
      <td><?php echo (int)$r['rides'] ? (int)$r['rides'] . ' rides · ₹' . number_format((float)$r['spend'], 2) : '—'; ?></td>
      <td><div class="row">
        <?php if (!$demo): ?>
        <form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="rid" value="<?php echo $h($r['restaurant_id']); ?>">
          <button class="btn <?php echo $r['enabled'] ? 'off' : 'primary'; ?>" type="submit"><?php echo $r['enabled'] ? 'Switch off' : 'Switch on'; ?></button></form>
        <?php endif; ?>
        <?php if ($pin && $available): ?>
        <form method="post"><input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>"><input type="hidden" name="action" value="test_price"><input type="hidden" name="rid" value="<?php echo $h($r['restaurant_id']); ?>">
          <select name="provider" style="font-size:12px;padding:4px 6px"><?php foreach ($available as $pid => $pname): ?><option value="<?php echo $h($pid); ?>"<?php echo ($r['provider'] ?: (qdChain($conn, (string)$r['restaurant_id'])[0] ?? '')) === $pid ? ' selected' : ''; ?>><?php echo $h($pname); ?></option><?php endforeach; ?></select>
          <button class="btn plain" type="submit">Test price</button></form>
        <?php endif; ?>
      </div></td>
    </tr>
    <?php endforeach; ?>
  </table></div>

  <h2>Rides</h2>
  <?php if (!$rides): ?><p>No rides yet.</p><?php else: ?>
  <div class="tbl"><table>
    <tr><th>When</th><th>Company</th><th>Restaurant · order</th><th>Status</th><th>Cost</th><th>Rider</th><th>Booked by</th></tr>
    <?php foreach ($rides as $b): $p = qdPublic($b); ?>
    <tr>
      <td><small><?php echo $h(date('j M, g:i A', strtotime($b['created_at']))); ?></small></td>
      <td><span class="pill p-<?php echo $h($p['provider']); ?>"><?php echo $h($p['provider_name']); ?></span></td>
      <td><?php echo $h($b['restaurant_name'] ?: $b['restaurant_id']); ?><br><small><?php echo $h($b['order_number'] ?: '#' . $b['order_id']); ?><?php echo $p['ref'] !== '' ? ' · ' . $h($p['ref']) : ($b['awb'] ? ' · AWB ' . $h($b['awb']) : ''); ?></small></td>
      <td><span class="pill <?php echo in_array($b['status'], ['failed', 'cancelled'], true) ? 'p-bad' : ($b['status'] === 'delivered' ? 'p-ok' : 'p-on'); ?>"><?php echo $h($p['label']); ?></span>
        <?php if ($p['provider_status']): ?><br><small><?php echo $h($p['provider_status']); ?></small><?php endif; ?>
        <?php if ($b['error']): ?><br><small style="color:#991b1b"><?php echo $h($b['error']); ?></small><?php endif; ?></td>
      <td><?php echo $p['rate'] !== null ? '₹' . number_format($p['rate'], 2) : '—'; ?>
        <?php if (!empty($p['cancel_fee'])): ?><br><small style="color:#991b1b">+₹<?php echo number_format($p['cancel_fee'], 2); ?> to cancel</small><?php endif; ?></td>
      <td><?php echo $h($b['rider_name'] ?: '—'); ?><?php echo $b['rider_phone'] ? '<br><small>' . $h($b['rider_phone']) . '</small>' : ''; ?></td>
      <td><small><?php echo $h(($b['auto'] ? 'Automatic' : '') . ($b['booked_by'] && $b['booked_by'] !== 'Automatic' ? ($b['auto'] ? ' · ' : '') . $b['booked_by'] : '')); ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>
</body>
</html>
