<?php
/**
 * Whether "Powered by RestroGrow" appears on a restaurant's bills, tickets and customer pages.
 *
 * Why it is a switch, and why only Super Admin may touch it. The mark is how RestroGrow gets
 * found: a guest reads it off a bill and looks us up. So it is on for everybody by default and
 * a restaurant cannot take it off from its own Settings - otherwise every account would.
 * But some restaurants are sold on being white-label, and a few simply refuse to hand a guest
 * a slip with another company's name on it. Losing the mark on one account beats losing the
 * account, so Super Admin can switch it off per restaurant, as a deliberate decision with a
 * person behind it.
 *
 * Column on users, added on first use like the rest of this codebase:
 *   show_branding  0/1  print and show "Powered by RestroGrow" (default 1 - unchanged for all)
 */

if (!function_exists('brandingEnsure')) {
    /** Adds the column once per request. Never inside a transaction (DDL would commit it). */
    function brandingEnsure(PDO $conn): void
    {
        static $done = false;
        if ($done || $conn->inTransaction()) return;
        $done = true;
        try {
            $conn->query('SELECT show_branding FROM users LIMIT 1');
        } catch (PDOException $e) {
            try {
                $conn->exec('ALTER TABLE users ADD COLUMN show_branding TINYINT(1) NOT NULL DEFAULT 1');
            } catch (PDOException $e2) { error_log('branding: ' . $e2->getMessage()); }
        }
    }
}

if (!function_exists('brandingShow')) {
    /**
     * Does this restaurant carry the mark? True unless Super Admin has switched it off, and true
     * whenever anything goes wrong - a database that has not caught up, a bad id, a dead query.
     * The mark staying on by accident is harmless; taking it off by accident is not ours to do.
     */
    function brandingShow(PDO $conn, string $rid): bool
    {
        if ($rid === '') return true;
        brandingEnsure($conn);
        try {
            $st = $conn->prepare('SELECT show_branding FROM users WHERE restaurant_id = ? LIMIT 1');
            $st->execute([$rid]);
            $v = $st->fetchColumn();
            return $v === false ? true : ((int)$v === 1);
        } catch (Throwable $e) {
            error_log('brandingShow: ' . $e->getMessage());
            return true;
        }
    }
}
