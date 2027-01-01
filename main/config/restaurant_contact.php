<?php
/**
 * A restaurant's contact numbers.
 *
 * Settings › Restaurant profile › Contact takes two: the main one (users.phone, the number the
 * restaurant has always had) and a second (users.phone_2) for the other line — a landline beside a
 * mobile, the kitchen beside the counter, the owner beside the shop. Both show wherever one showed
 * before: the website's Call, Contact and About, the policy pages, and the printed bill.
 *
 * The second is optional everywhere. rgPhones() hands back whichever are filled in, in order and
 * without repeats, so every caller can write the same loop and a restaurant with one number sees no
 * change at all.
 */
require_once __DIR__ . '/schema_cache.php';

if (!function_exists('rgPhones')) {

    /** Adds users.phone_2 and the landline marks if this database predates them. Via rgEnsureOnce(). */
    function ensureRestaurantContactColumns(PDO $conn): void
    {
        try {
            if (!rgHasColumn($conn, 'users', 'phone_2')) {
                $conn->exec("ALTER TABLE users ADD COLUMN phone_2 VARCHAR(20) DEFAULT NULL AFTER phone");
            }
            // Which of the two is a landline. Not guessed from the digits: what marks a landline
            // differs by country and a wrong guess puts the wrong word on every bill a restaurant
            // prints. The restaurant ticks the box; nothing ticked means a mobile, which is what
            // every bill said before, so no restaurant sees a change it did not ask for.
            if (!rgHasColumn($conn, 'users', 'phone_is_landline')) {
                $conn->exec("ALTER TABLE users ADD COLUMN phone_is_landline TINYINT(1) NOT NULL DEFAULT 0 AFTER phone_2");
            }
            if (!rgHasColumn($conn, 'users', 'phone_2_is_landline')) {
                $conn->exec("ALTER TABLE users ADD COLUMN phone_2_is_landline TINYINT(1) NOT NULL DEFAULT 0 AFTER phone_is_landline");
            }
        } catch (Throwable $e) {
            error_log('ensureRestaurantContactColumns: ' . $e->getMessage());
        }
    }

    /**
     * The numbers with the word that goes in front of each on a bill: "Phone" for a landline,
     * "Mob" for a mobile. Same order and same de-duplication as rgPhones().
     *
     * @return list<array{number:string,label:string}>
     */
    function rgPhoneLines($phone, $phone2 = '', $isLandline = false, $is2Landline = false): array
    {
        $marks = [];
        foreach ([[$phone, $isLandline], [$phone2, $is2Landline]] as $pair) {
            $marks[trim((string)$pair[0])] = !empty($pair[1]);
        }
        $out = [];
        foreach (rgPhones($phone, $phone2) as $n) {
            $out[] = ['number' => $n, 'label' => (!empty($marks[$n]) ? 'Phone' : 'Mob')];
        }
        return $out;
    }

    /**
     * The numbers a restaurant can be reached on, best first: [] when it has none, one when it has
     * one. The same number typed into both boxes counts once.
     */
    function rgPhones($phone, $phone2 = ''): array
    {
        $out = [];
        foreach ([$phone, $phone2] as $p) {
            $p = trim((string)$p);
            if ($p === '') continue;
            $digits = preg_replace('/\D/', '', $p);
            foreach ($out as $had) {
                if (preg_replace('/\D/', '', $had) === $digits) continue 2;   // the same number twice
            }
            $out[] = $p;
        }
        return $out;
    }
}
