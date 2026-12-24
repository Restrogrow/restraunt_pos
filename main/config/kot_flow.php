<?php
/**
 * How many steps a kitchen ticket takes before it is done.
 *
 *   'full'   (default)  New -> Start cooking -> Mark as ready -> Complete order
 *   'simple'            New -> Complete order
 *
 * Three states earn their keep in a kitchen with a pass, where somebody needs to know what is
 * cooking and what is waiting to go out. In a small one they do not: the ticket goes in, the food
 * comes out, the order is done. Asking for three presses per ticket there is worse than asking
 * for none, because people stop pressing any of them and the board stops meaning anything.
 *
 * users.kot_flow, added on first use like the rest of this codebase.
 */

if (!function_exists('kotFlowEnsure')) {
    /** Adds users.kot_flow once per request. Never inside a transaction (DDL would commit it). */
    function kotFlowEnsure(PDO $conn): void
    {
        static $done = false;
        if ($done || $conn->inTransaction()) return;
        $done = true;
        try {
            $conn->query('SELECT kot_flow FROM users LIMIT 1');
        } catch (PDOException $e) {
            try {
                $conn->exec("ALTER TABLE users ADD COLUMN kot_flow VARCHAR(10) NOT NULL DEFAULT 'full'");
            } catch (PDOException $e2) {
                error_log('kot_flow column: ' . $e2->getMessage());
            }
        }
    }
}

if (!function_exists('kotFlow')) {
    /** 'simple' or 'full' — never anything else, whatever is in the column. */
    function kotFlow(PDO $conn, string $rid): string
    {
        kotFlowEnsure($conn);
        try {
            $st = $conn->prepare('SELECT kot_flow FROM users WHERE restaurant_id = ? LIMIT 1');
            $st->execute([$rid]);
            return $st->fetchColumn() === 'simple' ? 'simple' : 'full';
        } catch (Throwable $e) {
            return 'full';
        }
    }
}
