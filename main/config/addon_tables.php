<?php
/**
 * Add-on scope: an add-on is either for the whole order (how add-ons have always
 * worked — offered on every screen and orderable on its own) or tied to specific
 * dishes, in which case it is only offered with those dishes.
 *
 *   meal_addons.addon_scope  'order' (default, the old behaviour) | 'item'
 *   meal_addon_items         which dishes an 'item' add-on belongs to
 *
 * Same "create/alter on first use" pattern as the rest of this codebase
 * (config/inventory_tables.php) — there is no formal migration system.
 * Kept in one place because five files read the add-on tables.
 */

if (!function_exists('ensureAddonScopeSchema')) {
    /** Adds addon_scope + meal_addon_items once per request. Never inside a transaction (DDL would commit it). */
    function ensureAddonScopeSchema($conn): void {
        static $done = false;
        if ($done || !$conn || $conn->inTransaction()) return;
        $done = true;
        try {
            // Every caller creates meal_addons itself; nothing to upgrade before that.
            if (!$conn->query("SHOW TABLES LIKE 'meal_addons'")->fetch()) return;

            if (!$conn->query("SHOW COLUMNS FROM meal_addons LIKE 'addon_scope'")->fetch()) {
                // VARCHAR, not ENUM: the live database and the local one disagree on
                // ENUM columns elsewhere (menu.item_type), so don't add another.
                $conn->exec("ALTER TABLE meal_addons ADD COLUMN addon_scope VARCHAR(10) NOT NULL DEFAULT 'order' AFTER addon_price");
            }

            if (!$conn->query("SHOW TABLES LIKE 'meal_addon_items'")->fetch()) {
                $conn->exec("CREATE TABLE IF NOT EXISTS meal_addon_items (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    restaurant_id VARCHAR(50) NOT NULL,
                    addon_id INT NOT NULL,
                    menu_item_id INT NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_addon_item (addon_id, menu_item_id),
                    INDEX idx_mai_restaurant (restaurant_id),
                    INDEX idx_mai_item (restaurant_id, menu_item_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
        } catch (Throwable $e) {
            error_log('ensureAddonScopeSchema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('addonScopeSelect')) {
    /**
     * What to put in a SELECT for the scope. If the ALTER above never landed
     * (an old database, a locked table) every add-on reads as 'order', i.e. the
     * behaviour from before this feature — never a broken query.
     */
    function addonScopeSelect($conn): string {
        static $has = null;
        if ($has === null) {
            try { $has = (bool)$conn->query("SHOW COLUMNS FROM meal_addons LIKE 'addon_scope'")->fetch(); }
            catch (Throwable $e) { $has = false; }
        }
        return $has ? 'addon_scope' : "'order' AS addon_scope";
    }
}

if (!function_exists('addonItemLinks')) {
    /**
     * [addon_id => [menu_item_id, ...]] for this restaurant, optionally only the
     * given add-ons. Returns [] when the table isn't there yet.
     */
    function addonItemLinks($conn, string $restaurant_id, array $addonIds = []): array {
        try {
            $sql = 'SELECT addon_id, menu_item_id FROM meal_addon_items WHERE restaurant_id = ?';
            $params = [$restaurant_id];
            $addonIds = array_values(array_unique(array_filter(array_map('intval', $addonIds))));
            if ($addonIds) {
                $sql .= ' AND addon_id IN (' . implode(',', array_fill(0, count($addonIds), '?')) . ')';
                $params = array_merge($params, $addonIds);
            }
            $st = $conn->prepare($sql);
            $st->execute($params);
            $map = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(int)$r['addon_id']][] = (int)$r['menu_item_id'];
            }
            return $map;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('addonFitsItem')) {
    /**
     * May this add-on go on this dish? Order add-ons go on anything (unchanged);
     * an item add-on only on a dish it was linked to.
     *
     * @param array $addon  row with addon_scope + id (or a ['scope','items'] shape)
     */
    function addonFitsItem(array $addon, $menuItemId, array $links): bool {
        $scope = (string)($addon['addon_scope'] ?? $addon['scope'] ?? 'order');
        if ($scope !== 'item') return true;
        $items = $addon['item_ids'] ?? ($links[(int)($addon['id'] ?? 0)] ?? []);
        return in_array((int)$menuItemId, array_map('intval', (array)$items), true);
    }
}

if (!function_exists('addonIsOrderWide')) {
    /** May this add-on be ordered on its own (the "Add-ons" section / order add-ons)? */
    function addonIsOrderWide(array $addon): bool {
        return (string)($addon['addon_scope'] ?? $addon['scope'] ?? 'order') !== 'item';
    }
}
