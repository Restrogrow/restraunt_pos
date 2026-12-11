<?php
/**
 * Customers the owner has deleted.
 *
 * The Customers list is not a table — it is the `customers` table merged with everyone who appears
 * in `orders` (api/get_customers.php). So deleting the `customers` row did exactly nothing visible:
 * a customer with even one order was rebuilt from their order history on the very next load, while
 * their saved record — address, e-mail, whatever had been typed in — was quietly gone. The owner
 * saw "Deleted customer" and a list that had not changed.
 *
 * Order history cannot be thrown away to make this work: those are sales. So a deletion leaves a
 * marker instead, and the list skips anyone it matches.
 *
 * Deliberately not permanent. The marker carries the moment of the deletion, and only orders placed
 * before it are hidden — so a customer who comes back and orders again is a customer again, and
 * shows up with that new order. Deleting someone is not a ban.
 *
 * Its own small table rather than a column on `customers`, because the row being deleted may never
 * have existed there: most of this list has no `customers` row at all.
 */

if (!function_exists('custHiddenKey')) {
    /**
     * The same name+phone key api/get_customers.php groups by, so the two always agree about who is
     * who. Phone down to its digits — the same person is written 98765 43210 and +91-98765-43210.
     */
    function custHiddenKey(?string $name, ?string $phone): string
    {
        return mb_strtolower(trim((string)$name)) . '|' . preg_replace('/[^0-9]/', '', (string)$phone);
    }
}

if (!function_exists('custHiddenEnsure')) {
    function custHiddenEnsure(PDO $conn): bool
    {
        static $done = null;
        if ($done !== null) return $done;
        try {
            if ($conn->inTransaction()) return false;   // CREATE TABLE would commit it
            $conn->exec("CREATE TABLE IF NOT EXISTS customer_hidden (
                restaurant_id VARCHAR(50) NOT NULL,
                ckey VARCHAR(190) NOT NULL,
                customer_name VARCHAR(190) NULL,
                phone VARCHAR(40) NULL,
                hidden_at DATETIME NOT NULL,
                PRIMARY KEY (restaurant_id, ckey)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return $done = true;
        } catch (PDOException $e) {
            error_log('custHiddenEnsure: ' . $e->getMessage());
            return $done = false;
        }
    }
}

if (!function_exists('custHide')) {
    /** Mark this person as deleted, from now. */
    function custHide(PDO $conn, string $restaurantId, ?string $name, ?string $phone): bool
    {
        if (!custHiddenEnsure($conn)) return false;
        try {
            $conn->prepare('REPLACE INTO customer_hidden (restaurant_id, ckey, customer_name, phone, hidden_at) VALUES (?, ?, ?, ?, NOW())')
                 ->execute([$restaurantId, custHiddenKey($name, $phone), $name, $phone]);
            return true;
        } catch (PDOException $e) {
            error_log('custHide: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('custUnhide')) {
    /**
     * Drop the marker. Called when the owner adds or edits this person again — asking for someone
     * by name and then not seeing them would be its own bug.
     */
    function custUnhide(PDO $conn, string $restaurantId, ?string $name, ?string $phone): void
    {
        if (!custHiddenEnsure($conn)) return;
        try {
            $conn->prepare('DELETE FROM customer_hidden WHERE restaurant_id = ? AND ckey = ?')
                 ->execute([$restaurantId, custHiddenKey($name, $phone)]);
        } catch (PDOException $e) {
            error_log('custUnhide: ' . $e->getMessage());
        }
    }
}

if (!function_exists('custHiddenMap')) {
    /**
     * ckey => hidden_at for this restaurant. Read once per listing.
     * Empty array on an older database with no such table, so the list still loads.
     */
    function custHiddenMap(PDO $conn, string $restaurantId): array
    {
        try {
            if (!$conn->query("SHOW TABLES LIKE 'customer_hidden'")->fetchColumn()) return [];
            $st = $conn->prepare('SELECT ckey, hidden_at FROM customer_hidden WHERE restaurant_id = ?');
            $st->execute([$restaurantId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['ckey']] = $r['hidden_at'];
            return $out;
        } catch (PDOException $e) {
            error_log('custHiddenMap: ' . $e->getMessage());
            return [];
        }
    }
}
