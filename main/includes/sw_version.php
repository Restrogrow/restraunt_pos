<?php
/**
 * One version number for the service worker, worked out from the files themselves.
 *
 * It used to be a counter someone had to remember to raise by hand, with a changelog beside it
 * (dashboard.php: "18: printed bills show only the combo's name", and so on up to 19). Forget it
 * once and every browser that already has the old bundle keeps serving it — the shop sees none of
 * the fix and there is nothing on screen to say why. That is exactly what happened to the printer
 * work: three deploys went out while clients stayed on the cached copy.
 *
 * Worse, the two halves of the admin side disagreed: the dashboard registered sw.php?v=19 and the
 * staff screens sw.php?v=11. Same scope, two different script URLs, so a counter and a kitchen
 * display on one machine kept replacing each other's registration.
 *
 * Now both ask for the same URL and the number is the newest mtime of anything the worker's
 * caching depends on, so any deploy that changes a script changes the version by itself.
 */

if (!function_exists('rgServiceWorkerVersion')) {
    function rgServiceWorkerVersion(): int
    {
        static $v = null;
        if ($v !== null) return $v;

        $files = glob(__DIR__ . '/../assets/js/*.js') ?: [];
        $files[] = __DIR__ . '/../website/sw.js';

        $newest = 0;
        foreach ($files as $f) {
            $m = @filemtime($f);
            if ($m && $m > $newest) $newest = $m;
        }
        // no readable files (odd permissions): fall back to something that at least never goes
        // backwards, rather than to 0, which would look like a downgrade to every browser
        return $v = $newest ?: 19;
    }
}
