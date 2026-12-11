<?php
/**
 * Cancels orders nobody ever answered, once they are a day old. The rules, and
 * the long list of what this deliberately will NOT touch, live in
 * config/stale_orders.php — read that before changing anything here.
 *
 * Hourly is plenty; nothing breaks if it runs more often, since an order is
 * only ever cancelled once and the query is normally empty.
 *
 * Normally there is nothing to schedule: cron/owner_brief.php already calls this work every time
 * it runs. This file is for looking before you leap, and for a one-off over a backlog.
 *
 * CLI:  /opt/alt/php82/usr/bin/php /path/to/main/cron/auto_close_stale_orders.php
 *       … --dry-run            list what would be cancelled, change nothing
 *       … --minutes=120        one window for every restaurant, ignoring what each has set
 *       … --hours=2            the same thing in hours
 *       … --limit=50           at most this many in one run
 *       … --rid=RES059         one restaurant only
 *       … --quiet-all          cancel without telling any customer (for a first
 *                              run over an old backlog)
 * URL:  https://restrogrow.com/main/cron/auto_close_stale_orders.php?key=YOUR_SECRET
 *       (&dry_run=1&minutes=120&limit=50&rid=…)
 *
 * With no --minutes/--hours each restaurant's own setting applies (users.auto_close_minutes,
 * Settings › Orders), falling back to STALE_ORDER_MINUTES. A restaurant set to 0 is skipped.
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

    // --minutes wins; --hours is the same thing said differently; neither means "each
    // restaurant's own setting"
    $minutes = $argVal('minutes') !== null ? max(1, (int)$argVal('minutes'))
             : ($argVal('hours') !== null ? max(1, (int)round((float)$argVal('hours') * 60)) : null);
    $limit  = max(1, (int)($argVal('limit') ?? STALE_ORDER_RUN_LIMIT));
    $dryRun = $argFlag('dry-run');
    $rid    = $argVal('rid');
    // notify_hours = 0 means no customer is told anything at all
    $notifyHours = $argFlag('quiet-all') ? 0 : STALE_ORDER_NOTIFY_HOURS;

    $r = staleOrdersAutoClose($conn, [
        'minutes'       => $minutes,
        'limit'         => $limit,
        'dry_run'       => $dryRun,
        'restaurant_id' => $rid ?: null,
        'notify_hours'  => $notifyHours,
    ]);

    echo ($dryRun ? "DRY RUN — nothing was changed\n" : "")
       . 'Unanswered past ' . ($minutes !== null ? $minutes . ' minutes (forced for every restaurant)'
                                                : "each restaurant's own window")
       . ': ' . $r['candidates'] . " order(s) found"
       . ($r['candidates'] >= $limit ? ' (capped at the ' . $limit . ' oldest; run again for the rest)' : '')
       . "\n"
       . ($dryRun ? 'Would cancel: ' : 'Cancelled: ') . $r['closed']
       . ' · customer told: ' . $r['notified']
       . ' · skipped: ' . $r['skipped']
       . ' · at ' . date('Y-m-d H:i:s') . "\n";

    if ($dryRun || $isCli) {
        foreach ($r['orders'] as $o) {
            printf("  %-9s %-14s %-11s %-9s %-8s waited %6s  %s%s\n",
                $o['action'], (string)$o['order_number'], (string)$o['restaurant_id'],
                (string)$o['order_type'], (string)$o['total'],
                (int)$o['waited_minutes'] < 120 ? $o['waited_minutes'] . 'm' : round($o['waited_minutes'] / 60) . 'h',
                empty($o['notify']) ? 'quiet' : 'customer told',
                isset($o['why']) && $o['why'] !== '' ? ' — ' . $o['why'] : '');
        }
    }
} catch (Throwable $e) {
    error_log('auto_close_stale_orders.php: ' . $e->getMessage());
    http_response_code(500);
    echo 'Error: ' . $e->getMessage() . "\n";
}
