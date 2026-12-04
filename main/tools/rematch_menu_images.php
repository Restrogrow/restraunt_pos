<?php
/**
 * Re-runs the photo matcher over menu items that already exist.
 *
 * Photos are normally chosen once, while a menu is being imported (superadmin/api.php), so a fix to
 * includes/menu_image_matcher.php only reaches menus imported afterwards. This repairs the ones
 * already in the database.
 *
 *   php main/tools/rematch_menu_images.php --rid=RESNHV566              # show what would change
 *   php main/tools/rematch_menu_images.php --rid=RESNHV566 --apply      # write the changes
 *   php main/tools/rematch_menu_images.php --rid=RESNHV566 --only-blank # only fill empty ones
 *
 * Without --apply nothing is written. --rid is required: there is deliberately no "every
 * restaurant" mode, because a wrong match written across the whole platform is not a small mistake.
 *
 * Only ever touches item_image, and only where the item is still on a photo from the built-in
 * library (a "local:…" reference). A photo the restaurant uploaded itself is never replaced.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../includes/menu_image_matcher.php';

$args = array_slice($argv, 1);
$has = function ($flag) use ($args) { return in_array($flag, $args, true); };
$val = function ($name) use ($args) {
    foreach ($args as $a) if (strpos($a, "--$name=") === 0) return substr($a, strlen("--$name="));
    return '';
};

$rid = trim($val('rid'));
$apply = $has('--apply');
$onlyBlank = $has('--only-blank');

if ($rid === '') {
    fwrite(STDERR, "--rid=RESTAURANT_ID is required. Nothing was read or written.\n");
    exit(1);
}

$conn = getConnection();
if (!$conn) {
    fwrite(STDERR, "No database connection.\n");
    exit(1);
}

$stmt = $conn->prepare(
    // item_category is what the importer matched on; menu_name is the same thing for menus that
    // predate it, and is what the customer actually sees as the heading
    "SELECT mi.id, mi.item_name_en, mi.item_type, mi.item_image,
            COALESCE(NULLIF(TRIM(mi.item_category), ''), m.menu_name, '') AS category
       FROM menu_items mi
       LEFT JOIN menu m ON m.id = mi.menu_id
      WHERE mi.restaurant_id = ?
      ORDER BY m.menu_name, mi.sort_order, mi.id"
);
$stmt->execute([$rid]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$items) {
    fwrite(STDERR, "No menu items found for $rid.\n");
    exit(1);
}

$ask = [];
$skippedOwn = 0;
foreach ($items as $i => $row) {
    $current = trim((string)$row['item_image']);
    // never touch a photo the restaurant uploaded itself
    if ($current !== '' && strpos($current, 'local:') !== 0) { $skippedOwn++; continue; }
    if ($onlyBlank && $current !== '') continue;
    $ask[$i] = ['name' => $row['item_name_en'], 'category' => (string)$row['category'], 'type' => (string)$row['item_type']];
}

if (!$ask) {
    echo "Nothing to look at for $rid.\n";
    exit(0);
}

$picked = match_menu_item_images($ask, $conn, $rid);

$changes = [];
foreach ($ask as $i => $q) {
    $before = trim((string)$items[$i]['item_image']);
    $after = trim((string)($picked[$i] ?? ''));
    if ($after === '' || $after === $before) continue;
    $changes[] = ['id' => $items[$i]['id'], 'name' => $q['name'], 'cat' => $q['category'],
        'before' => $before, 'after' => $after];
}

$short = function ($ref) { return $ref === '' ? '(none)' : preg_replace('/^local:/', '', $ref); };

printf("%s — %d items, %d considered, %d own photo kept, %d would change\n\n",
    $rid, count($items), count($ask), $skippedOwn, count($changes));

foreach ($changes as $c) {
    printf("  [%s] %s\n       was: %s\n       now: %s\n", $c['cat'], $c['name'], $short($c['before']), $short($c['after']));
}

if (!$changes) exit(0);

if (!$apply) {
    echo "\nNothing was written. Re-run with --apply to save these.\n";
    exit(0);
}

$upd = $conn->prepare("UPDATE menu_items SET item_image = ?, updated_at = NOW() WHERE id = ? AND restaurant_id = ?");
$conn->beginTransaction();
try {
    foreach ($changes as $c) $upd->execute([$c['after'], $c['id'], $rid]);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollBack();
    fwrite(STDERR, "\nFailed, nothing saved: " . $e->getMessage() . "\n");
    exit(1);
}

printf("\nSaved %d item photos for %s.\n", count($changes), $rid);
