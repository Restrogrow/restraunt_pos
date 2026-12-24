<?php
/**
 * What the till does with the cart once a ticket has gone to the kitchen.
 *
 *   'keep'   (default)  The dishes stay on screen, marked "In kitchen". Pay, Bill and a second
 *                       KOT all work off that same cart, so one person at one counter can run a
 *                       table from the first order through to the payment without leaving the
 *                       screen. A cashier's till.
 *   'clear'             The cart empties the moment the ticket goes. The bill is not lost: it is
 *                       open and unpaid in Open bills, where it can be added to, printed and
 *                       settled. The screen is free for the next table straight away. A waiter
 *                       walking the floor wants this - order, send, next table.
 *
 * Neither is right everywhere, which is why this is a setting and not a decision. It is kept on
 * the account rather than the device so the counter and the floor behave the same way.
 *
 * users.pos_after_kot, added on first use like the rest of this codebase.
 */

if (!function_exists('posAfterKotEnsure')) {
    /** Adds users.pos_after_kot once per request. Never inside a transaction (DDL would commit it). */
    function posAfterKotEnsure(PDO $conn): void
    {
        static $done = false;
        if ($done || $conn->inTransaction()) return;
        $done = true;
        try {
            $conn->query('SELECT pos_after_kot FROM users LIMIT 1');
        } catch (PDOException $e) {
            try {
                $conn->exec("ALTER TABLE users ADD COLUMN pos_after_kot VARCHAR(10) NOT NULL DEFAULT 'keep'");
            } catch (PDOException $e2) {
                error_log('pos_after_kot column: ' . $e2->getMessage());
            }
        }
    }
}

if (!function_exists('posAfterKot')) {
    /** 'clear' or 'keep' — never anything else, whatever is in the column. */
    function posAfterKot(PDO $conn, string $rid): string
    {
        posAfterKotEnsure($conn);
        try {
            $st = $conn->prepare('SELECT pos_after_kot FROM users WHERE restaurant_id = ? LIMIT 1');
            $st->execute([$rid]);
            return $st->fetchColumn() === 'clear' ? 'clear' : 'keep';
        } catch (Throwable $e) {
            return 'keep';
        }
    }
}
