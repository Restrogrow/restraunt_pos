<?php
/**
 * Which printers each device has, and whether they were connected the last time it said anything.
 *
 * Printer settings live in the browser (localStorage), because a USB printer belongs to the
 * machine it is plugged into and nothing about it can be shared across logins. That is right, but
 * it left nobody able to answer the question that actually gets asked: "is the kitchen printer on?"
 * The owner had to ring the shop, because the same account on another computer shows that
 * computer's printers, not theirs.
 *
 * So every device tells the server what it has and how it is doing, every minute or so and
 * whenever a printer connects or drops. Nothing here changes what prints anywhere — it is a report,
 * read-only as far as the devices are concerned. A device that stops reporting simply goes stale
 * and says when it was last heard from.
 *
 * Same "create on first use" pattern as the rest of this codebase (config/inventory_tables.php);
 * there is no formal migration system.
 */

if (!function_exists('ensureDevicePrintersSchema')) {
    /** Creates device_printers once per request. Never inside a transaction (DDL would commit it). */
    function ensureDevicePrintersSchema(PDO $conn): void
    {
        static $done = false;
        if ($done || $conn->inTransaction()) return;
        $done = true;
        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS device_printers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                restaurant_id VARCHAR(50) NOT NULL,
                device_id VARCHAR(64) NOT NULL,
                device_name VARCHAR(60) NOT NULL DEFAULT '',
                screen VARCHAR(30) NOT NULL DEFAULT '',
                printers TEXT NULL,
                last_seen DATETIME NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_device (restaurant_id, device_id),
                INDEX idx_dp_seen (restaurant_id, last_seen)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            // a report is never worth breaking a page over
            error_log('device_printers schema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('devicePrintersClean')) {
    /**
     * What a device is allowed to say about itself. Everything is clamped and re-typed here rather
     * than trusted: this is written by a browser, and it is read back into the owner's settings page.
     */
    function devicePrintersClean(array $in): array
    {
        $str = fn($v, int $n) => mb_substr(trim(strip_tags((string)$v)), 0, $n);
        $out = [];
        foreach (array_slice((array)($in['printers'] ?? []), 0, 2) as $p) {
            if (!is_array($p)) continue;
            $out[] = [
                'n'      => (int)($p['n'] ?? 0) === 2 ? 2 : 1,
                // how it is attached, and what it is called if it has a name
                'mode'   => in_array($p['mode'] ?? '', ['browser', 'network', 'bluetooth', 'serial'], true) ? $p['mode'] : 'browser',
                'name'   => $str($p['name'] ?? '', 60),
                'width'  => (int)($p['width'] ?? 80) === 58 ? 58 : 80,
                // 'ok' connected · 'off' set up but not connected · 'none' nothing set up
                // · 'net' addressed over the network · 'dialog' prints through the browser
                'state'  => in_array($p['state'] ?? '', ['ok', 'off', 'none', 'net', 'dialog'], true) ? $p['state'] : 'none',
                // what comes out of it: any of bill / kot / bot
                'jobs'   => array_values(array_intersect(['bill', 'kot', 'bot'], array_map('strval', (array)($p['jobs'] ?? [])))),
            ];
        }
        return $out;
    }
}

if (!function_exists('devicePrintersReport')) {
    /**
     * Every device heard from in the last $days, newest first, with how long ago that was.
     * Devices that have said nothing for a fortnight are dropped on the way past — a browser that
     * was opened once on somebody's phone should not sit in the list for ever.
     */
    function devicePrintersReport(PDO $conn, string $rid, int $days = 14): array
    {
        ensureDevicePrintersSchema($conn);
        try {
            $conn->prepare('DELETE FROM device_printers WHERE restaurant_id = ? AND last_seen < (NOW() - INTERVAL ? DAY)')
                 ->execute([$rid, max(1, $days)]);

            $st = $conn->prepare('SELECT device_id, device_name, screen, printers, last_seen,
                TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS ago
                FROM device_printers WHERE restaurant_id = ? ORDER BY last_seen DESC');
            $st->execute([$rid]);

            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = [
                    'device_id' => $r['device_id'],
                    'name'      => $r['device_name'],
                    'screen'    => $r['screen'],
                    'printers'  => json_decode((string)$r['printers'], true) ?: [],
                    'last_seen' => $r['last_seen'],
                    'ago'       => max(0, (int)$r['ago']),
                    // a device reports every minute; three missed in a row means it is not there
                    'live'      => (int)$r['ago'] < 200,
                ];
            }
            return $rows;
        } catch (Throwable $e) {
            error_log('device_printers report: ' . $e->getMessage());
            return [];
        }
    }
}
