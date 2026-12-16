<?php
/**
 * Restaurant web addresses that changed.
 *
 * A restaurant's address is built from its name — /<the-name-as-a-slug> — so renaming it moves
 * every one of its pages. "Aarogya Kitchen Pvt Ltd" became "Aarogya Kitchen" and "The Hill View"
 * became "Hill View"; both old addresses, and the Google results pointing at them, started
 * answering 404. One of those had already cost 42 Google clicks before it was patched by hand in
 * .htaccess (Pin Point, Oct 2026).
 *
 * Every rename is written down here instead. An address nobody owns any more is looked up in this
 * table and sent on to the restaurant's current one with a 301, so the search ranking follows the
 * restaurant rather than dying with the old name.
 */

/** The address a restaurant's name gives it. Must match sitemap.php and findRestaurantBySlug. */
function rgRestaurantSlug($name)
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$name)), '-');
}

function rgSlugHistoryEnsure(PDO $conn)
{
    // utf8mb4_unicode_ci to match users.restaurant_id. Left to the server default, MariaDB 11 makes
    // it utf8mb4_uca1400_ai_ci, and joining the two ids then fails outright ("Illegal mix of
    // collations"). The lookup below avoids that join anyway, so an older table stays fine.
    $conn->exec("CREATE TABLE IF NOT EXISTS restaurant_slug_history (
        slug VARCHAR(191) NOT NULL,
        restaurant_id VARCHAR(50) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (slug),
        KEY idx_restaurant (restaurant_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Called when a restaurant is saved. Writes down the address it is leaving behind.
 * Safe to call on every save: it returns at once unless the name's slug actually changed.
 */
function rgSlugHistoryRemember(PDO $conn, $restaurantId, $oldName, $newName)
{
    $old = rgRestaurantSlug($oldName);
    $new = rgRestaurantSlug($newName);
    if ($old === '' || $new === '' || $old === $new || $restaurantId === '') return;
    try {
        require_once __DIR__ . '/schema_cache.php';
        rgEnsureOnce('rgSlugHistoryEnsure', $conn);
        // This restaurant holds the new address now. A leftover row claiming it — from an earlier
        // rename, or from whoever used the name before — would send the live page to itself.
        $conn->prepare('DELETE FROM restaurant_slug_history WHERE slug = ?')->execute([$new]);
        // REPLACE, not INSERT: a name used before by someone else now belongs to this restaurant.
        $conn->prepare('REPLACE INTO restaurant_slug_history (slug, restaurant_id) VALUES (?, ?)')
            ->execute([$old, $restaurantId]);
    } catch (Throwable $e) {
        error_log('slug history: ' . $e->getMessage());
    }
}

/**
 * An address nobody answers to: where did that restaurant go?
 * Returns its current slug, or '' when this address was never one of ours.
 */
function rgSlugHistoryLookup(PDO $conn, $slug)
{
    $slug = rgRestaurantSlug($slug);
    if ($slug === '') return '';
    try {
        require_once __DIR__ . '/schema_cache.php';
        rgEnsureOnce('rgSlugHistoryEnsure', $conn);
        // Two queries rather than a join: the two tables can carry different collations, and
        // comparing the ids across them is a hard error. A bound value is compared in the column's
        // own collation, so this works whatever the table was created with.
        $st = $conn->prepare('SELECT restaurant_id FROM restaurant_slug_history WHERE slug = ? LIMIT 1');
        $st->execute([$slug]);
        $id = (string)$st->fetchColumn();
        if ($id === '') return '';
        $st = $conn->prepare("SELECT restaurant_name FROM users WHERE restaurant_id = ? AND restaurant_name <> '' LIMIT 1");
        $st->execute([$id]);
        $now = rgRestaurantSlug((string)$st->fetchColumn());
        // same slug back = the rename was undone; anything else is a real move
        return $now === $slug ? '' : $now;
    } catch (Throwable $e) {
        return '';
    }
}
