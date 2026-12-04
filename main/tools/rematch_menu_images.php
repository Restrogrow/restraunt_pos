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
 *   php main/tools/rematch_menu_images.php --rid=X --map=picks.csv      # hand-picked photos
 *
 * image_overrides/<RID>.csv is picked up on its own if it exists, so a menu whose dishes the library
 * has no photo of can be completed by hand once and re-applied whenever.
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

/**
 * Hand-picked photos, which win over anything the matcher would choose. The matcher is deliberately
 * unwilling to guess, so a menu of dishes the library has no photo of (buff anything, sephale) comes
 * out mostly blank; this is where someone says "use this one" for those.
 *
 * "name|category|photo" per line, # for a comment, blank category means any category.
 */
$mapPath = trim($val('map'));
if ($mapPath === '') {
    $byRid = __DIR__ . '/image_overrides/' . $rid . '.csv';
    if (is_file($byRid)) $mapPath = $byRid;
}
$overrides = [];
if ($mapPath !== '') {
    if (!is_file($mapPath)) {
        fwrite(STDERR, "No such map file: $mapPath\n");
        exit(1);
    }
    foreach (file($mapPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $lineNo => $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 3 || $parts[0] === '' || $parts[2] === '') {
            fwrite(STDERR, "Skipped line " . ($lineNo + 1) . " of the map: expected name|category|photo\n");
            continue;
        }
        $overrides[mb_strtolower($parts[0]) . "\0" . mb_strtolower($parts[1])] = $parts[2];
    }
    // not on --sql: that output is pasted into a SQL console and must be SQL only
    if (!$has('--sql')) echo "Using " . count($overrides) . " hand-picked photos from " . basename($mapPath) . "\n\n";
}

/** The hand-picked photo for an item, matched on name and then on name alone. */
$override = function ($name, $category) use ($overrides) {
    $n = mb_strtolower(trim((string)$name));
    $c = mb_strtolower(trim((string)$category));
    foreach ([$n . "\0" . $c, $n . "\0"] as $key) {
        if (isset($overrides[$key])) return $overrides[$key];
    }
    return '';
};

/**
 * --sql prints the hand-picked photos as UPDATE statements to paste into phpMyAdmin, for when
 * running this on the server is awkward. It needs no database of its own, so it can be generated
 * anywhere. Only the hand-picked photos come out this way; the matcher's own choices still need a
 * real run, because they depend on what is in the database.
 */
if ($has('--sql')) {
    if (!$overrides) {
        fwrite(STDERR, "--sql needs a map file (--map=…, or image_overrides/$rid.csv).\n");
        exit(1);
    }
    $q = function ($s) { return "'" . str_replace(["\\", "'"], ["\\\\", "''"], (string)$s) . "'"; };
    echo "-- $rid: " . count($overrides) . " menu photos.\n";
    echo "-- Before running these, save the current state so you can undo:\n";
    echo "--   SELECT id, item_name_en, item_image FROM menu_items WHERE restaurant_id = " . $q($rid) . ";\n\n";
    foreach ($overrides as $key => $img) {
        $name = explode("\0", $key)[0];
        echo "UPDATE menu_items SET item_image = " . $q('local:' . $img) . ", updated_at = NOW()\n";
        echo " WHERE restaurant_id = " . $q($rid) . " AND LOWER(item_name_en) = " . $q($name) . "\n";
        // a photo the restaurant uploaded itself is never overwritten
        echo "   AND (item_image IS NULL OR item_image = '' OR item_image LIKE 'local:%');\n\n";
    }
    echo "SELECT item_name_en, item_image FROM menu_items WHERE restaurant_id = " . $q($rid) . " ORDER BY item_name_en;\n";
    exit(0);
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
$missingPhoto = [];
foreach ($ask as $i => $q) {
    $before = trim((string)$items[$i]['item_image']);
    $hand = $override($q['name'], $q['category']);
    if ($hand !== '') {
        // a hand-picked photo has to exist, or the menu would end up pointing at nothing
        if (!is_file(menu_image_library_root() . '/' . $hand)) { $missingPhoto[] = $q['name'] . ' -> ' . $hand; continue; }
        $after = 'local:' . $hand;
    } else {
        $after = trim((string)($picked[$i] ?? ''));
    }
    if ($after === '' || $after === $before) continue;
    $changes[] = ['id' => $items[$i]['id'], 'name' => $q['name'], 'cat' => $q['category'],
        'before' => $before, 'after' => $after, 'hand' => $hand !== ''];
}

if ($missingPhoto) {
    fwrite(STDERR, "These hand-picked photos are not in the library, so they were skipped:\n");
    foreach ($missingPhoto as $m) fwrite(STDERR, "  $m\n");
    fwrite(STDERR, "\n");
}

$short = function ($ref) { return $ref === '' ? '(none)' : preg_replace('/^local:/', '', $ref); };

printf("%s — %d items, %d considered, %d own photo kept, %d would change\n\n",
    $rid, count($items), count($ask), $skippedOwn, count($changes));

foreach ($changes as $c) {
    printf("  [%s] %s%s\n       was: %s\n       now: %s\n", $c['cat'], $c['name'], $c['hand'] ? '  (hand-picked)' : '',
        $short($c['before']), $short($c['after']));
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
