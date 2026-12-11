<?php
/**
 * Cancels orders nobody ever answered, once they are a day old. The rules, and
 * the long list of what this deliberately will NOT touch, live in
 * config/stale_orders.php — read that before changing anything here.
 *
 * Hourly is plenty; nothing breaks if it runs more often, since an order is
 * only ever cancelled once and the query is normally empty.
 *
 * CLI:  /opt/alt/php82/usr/bin/php /path/to/main/cron/auto_close_stale_orders.php
 *       … --dry-run            list what would be cancelled, change nothing
 *       … --hours=48           wait longer than the default 24
 *       … --limit=50           at most this many in one run
 *       … --rid=RES059         one restaurant only
 *       … --quiet-all          cancel without telling any customer (for a first
 *                              run over an old backlog)
 * URL:  https://restrogrow.com/main/cron/auto_close_stale_orders.php?key=YOUR_SECRET
 *       (&dry_run=1&hours=48&limit=50&rid=…)
 */

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    require_once __DIR__ . '/../config/env_loader.php';
    $cronKey = env('CRON_SECRET_KEY') ?: null;
    if (!$cronKey || !isset($_GET['key']) || !hash_equals($cronKey, (string)$_GET['key'])) {
        http_response_code(403);
        header('Content-Type: text/plain');
        echo "Forbidden. Set CRON_SECRET_KEY in .env and pass it as ?key=...\n";
        exit();
    }
}

require_once __DIR__ . '/../config/session_config.php';
startSecureSession(true);
require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../config/stale_orders.php';

header('Content-Type: text/plain');

// --name=value on the command line, ?name=value over HTTP. Only the = form
// counts: a bare "--hours" must not quietly read as 1 and start cancelling
// orders an hour old.
$argVal = function (string $name) use ($isCli) {
    if ($isCli) {
        foreach ($_SERVER['argv'] ?? [] as $a) {
            if (strpos($a, '--' . $name . '=') === 0) return substr($a, strlen($name) + 3);
        }
        return null;
    }
    $v = $_GET[$name] ?? $_GET[str_replace('-', '_', $name)] ?? null;
    return ($v === null || $v === '') ? null : (string)$v;
};
// --name on the command line, ?name=1 over HTTP
$argFlag = function (string $name) use ($isCli) {
    if ($isCli) {
        foreach ($_SERVER['argv'] ?? [] as $a) {
            if ($a === '--' . $name) return true;
        }
        return false;
    }
    $v = $_GET[$name] ?? $_GET[str_replace('-', '_', $name)] ?? null;
    return $v !== null && $v !== '' && $v !== '0';
};

try {
    $conn = getConnection();

    $hours  = max(1, (int)($argVal('hours') ?? STALE_ORDER_HOURS));
    $limit  = max(1, (int)($argVal('limit') ?? STALE_ORDER_RUN_LIMIT));
    $dryRun = $argFlag('dry-run');
    $rid    = $argVal('rid');
    // notify_hours = 0 means no customer is told anything at all
    $notifyHours = $argFlag('quiet-all') ? 0 : STALE_ORDER_NOTIFY_HOURS;

    $r = staleOrdersAutoClose($conn, [
        'hours'         => $hours,
        'limit'         => $limit,
        'dry_run'       => $dryRun,
        'restaurant_id' => $rid ?: null,
        'notify_hours'  => $notifyHours,
    ]);

    echo ($dryRun ? "DRY RUN — nothing was changed\n" : "")
       . 'Unanswered for over ' . $hours . "h: " . $r['candidates'] . " order(s) found"
       . ($r['candidates'] >= $limit ? ' (capped at the ' . $limit . ' oldest; run again for the rest)' : '')
       . "\n"
       . ($dryRun ? 'Would cancel: ' : 'Cancelled: ') . $r['closed']
       . ' · customer told: ' . $r['notified']
       . ' · skipped: ' . $r['skipped']
       . ' · at ' . date('Y-m-d H:i:s') . "\n";

    if ($dryRun || $isCli) {
        foreach ($r['orders'] as $o) {
            printf("  %-9s %-14s %-11s %-9s %-8s waited %4sh  %s%s\n",
                $o['action'], (string)$o['order_number'], (string)$o['restaurant_id'],
                (string)$o['order_type'], (string)$o['total'], (string)$o['waited_hours'],
                empty($o['notify']) ? 'quiet' : 'customer told',
                isset($o['why']) && $o['why'] !== '' ? ' — ' . $o['why'] : '');
        }
    }
} catch (Throwable $e) {
    error_log('auto_close_stale_orders.php: ' . $e->getMessage());
    http_response_code(500);
    echo 'Error: ' . $e->getMessage() . "\n";
}
