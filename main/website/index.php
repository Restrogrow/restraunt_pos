<?php require_once __DIR__ . '/header.php';
// Preview links (layout gallery): ?preview_home=<style> shows that look without saving it
if (isset($_GET['preview_home']) && in_array($_GET['preview_home'], THEME_HOME_CARD_STYLES, true)) { $home_card_style = $_GET['preview_home']; }

// ── Header card styles (Glass / Full cover / Photo + card / Brand colour / Poster) ──
$hx_style = in_array($header_style ?? 'hero', THEME_HEADER_CARD_STYLES, true) ? $header_style : '';
$hx_meta_html = '';
// Story header: its own photos (Website Appearance > Header Style > Story photos), played like stories
$hx_story_photos = [];
if (($hx_style ?? '') === 'story') {
    try {
        $sp = $conn->prepare("SELECT id, banner_path FROM website_banners WHERE restaurant_id = ? AND placement = 'story' ORDER BY display_order ASC, id ASC LIMIT " . STORY_PHOTOS_MAX);
        $sp->execute([$restaurant_id]);
        foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $path = (string)$p['banner_path'];
            if (preg_match('#^https?://#', $path)) $hx_story_photos[] = $path;
            elseif (strpos($path, 'db:') === 0) $hx_story_photos[] = 'image.php?type=banner&id=' . (int)$p['id'] . '&p=' . rawurlencode(substr($path, 3));
            else $hx_story_photos[] = '../' . $path;
        }
    } catch (Exception $e) {}
}
if ($hx_style) {
    $hxTime = function ($t) { return trim(preg_replace('/:00(?=\s*[AaPp][Mm])/', '', (string)$t)); };
    // Today's hours line: "Open now · Closes 11 PM" / "Closed · Opens 9 AM" / "Closed today"
    $hxHours = '';
    $hxHoursClosed = !$restaurant_open;
    $hxDays = !empty($opening_hours) ? json_decode($opening_hours, true) : null;
    if (is_array($hxDays)) {
        $hxNow = new DateTime('now', $restaurant_tz);
        $hxToday = $hxDays[strtolower($hxNow->format('l'))] ?? null;
        if (!$hxToday || empty($hxToday['open'])) {
            $hxHours = 'Closed today';
        } elseif ($restaurant_open) {
            $hxHours = 'Open now · Closes ' . $hxTime($hxToday['closing'] ?? '');
        } else {
            $hxOpenAt = new DateTime($hxNow->format('Y-m-d') . ' ' . ($hxToday['opening'] ?? '09:00 AM'), $restaurant_tz);
            $hxHours = $hxNow < $hxOpenAt ? 'Closed · Opens ' . $hxTime($hxToday['opening'] ?? '') : 'Closed now';
        }
    } else {
        $hxHours = $restaurant_open ? 'Open now' : 'Closed now';
    }
    // Customers' order feedback from 3 ratings up; below that, the starting rating the owner set in
    // Settings › Restaurant profile. See config/restaurant_rating.php.
    require_once __DIR__ . '/../config/restaurant_rating.php';
    $hxRating = rgPublicRating($conn, (string)$restaurant_id);
    $hx_meta_html = '<div class="hx-meta">' .
        '<span class="hx-chip' . ($hxHoursClosed ? ' closed' : '') . '"><i class="fa-regular fa-clock"></i>' . htmlspecialchars($hxHours, ENT_QUOTES, 'UTF-8') . '</span>' .
        ($hxRating ? '<span class="hx-chip rate">' . $hxRating['avg'] . ' <i class="fa-solid fa-star"></i></span>' .
            ($hxRating['n'] > 0 ? '<span class="hx-chip soft">' . $hxRating['n'] . ' reviews</span>' : '') : '') .
    '</div>';
}
// If table parameter is present (from QR code), redirect to menu
if (isset($_GET['table']) && trim($_GET['table']) !== '') {
    $menuUrl = restaurantPageUrl('menu');
    $tableRedirect = $menuUrl . (strpos($menuUrl, '?') !== false ? '&' : '?') . 'table=' . urlencode(trim($_GET['table']));
    header('Location: ' . $tableRedirect);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<base href="<?php echo $website_base_href; ?>">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<meta name="restaurant-id" content="<?php echo htmlspecialchars($restaurant_id ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<?php include __DIR__ . '/cart_scope.php'; ?>
<meta name="restaurant-slug" content="<?php echo htmlspecialchars($restaurant_slug ?? '', ENT_QUOTES, 'UTF-8'); ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?php echo htmlspecialchars($restaurant_name ?? 'Restaurant', ENT_QUOTES, 'UTF-8'); ?>">
<link rel="manifest" href="manifest.php<?php echo $restaurant_id ? '?restaurant_id=' . urlencode($restaurant_id) : ''; ?>">
<link rel="apple-touch-icon" href="<?php echo htmlspecialchars($restaurant_logo ?? $local_placeholder_svg, ENT_QUOTES, 'UTF-8'); ?>">
<link rel="icon" href="<?php echo htmlspecialchars($favicon_href ?? $local_favicon_svg, ENT_QUOTES, 'UTF-8'); ?>">
<?php require_once __DIR__ . '/../config/seo_helpers.php'; ?>
<title><?php echo htmlspecialchars(seoTitle('home', (string)($restaurant_name ?? '')), ENT_QUOTES, 'UTF-8'); ?></title>
<?php echo seoHeadTags('home'); ?>
<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
<?php
// Fonts and icons are served from our own server (see font_links.php): they
// arrive with the page and are cached for a year, so the page never shows
// unstyled text or missing icons while waiting on third-party CDNs.
require_once __DIR__ . '/font_links.php';
// the header photo is the biggest thing on screen: start it now, not after the CSS below is read
if ($header_style !== 'minimal' && !in_array($hx_style, THEME_HEADER_NO_PHOTO_STYLES, true) && !empty($background_theme)) {
    echo '<link rel="preload" as="image" href="' . htmlspecialchars($background_theme, ENT_QUOTES, 'UTF-8') . '" fetchpriority="high">' . "\n";
}
echo websiteFontLinks(['poppins', 'fontawesome']);
?>
<?php if (!empty($font_family_google_param)) echo websiteThemeFontLink($font_family_google_param); ?>
<style>
:root {
  --primary-red: <?php echo htmlspecialchars($primary_red, ENT_QUOTES, 'UTF-8'); ?>;
  --dark-red: <?php echo htmlspecialchars($dark_red, ENT_QUOTES, 'UTF-8'); ?>;
  --primary-yellow: <?php echo htmlspecialchars($primary_yellow, ENT_QUOTES, 'UTF-8'); ?>;
  --site-font: <?php echo $font_family_css; ?>;
  --card-radius: <?php echo htmlspecialchars($card_radius_css, ENT_QUOTES, 'UTF-8'); ?>;
  --btn-radius: <?php echo htmlspecialchars($btn_radius_css, ENT_QUOTES, 'UTF-8'); ?>;
  --checkout-color: <?php echo htmlspecialchars($checkout_color, ENT_QUOTES, 'UTF-8'); ?>;
  --checkout-color-dark: <?php echo htmlspecialchars($checkout_color_dark, ENT_QUOTES, 'UTF-8'); ?>;
  /* Website Appearance > Bestsellers (validated hex colours) */
  --bsl-title: <?php echo htmlspecialchars($bestseller_style['title_color'], ENT_QUOTES, 'UTF-8'); ?>;
  --bsl-badge: <?php echo htmlspecialchars($bestseller_style['badge_color'], ENT_QUOTES, 'UTF-8'); ?>;
  --bsl-add: <?php echo htmlspecialchars($bestseller_style['add_color'], ENT_QUOTES, 'UTF-8'); ?>;
  /* add_label is whitelisted to letters/digits/space/+&!.- in getBestsellerStyle() */
  --bsl-add-label: "<?php echo $bestseller_style['add_label']; ?>";
  --bsl-add-radius: <?php echo ['pill' => '999px', 'square' => '4px'][$bestseller_style['add_shape']] ?? '10px'; ?>;
  --bsl-price: <?php echo htmlspecialchars($bestseller_style['price_color'], ENT_QUOTES, 'UTF-8'); ?>;
<?php if (!empty($category_heading_bg)): ?>  --cat-heading-bg: <?php echo htmlspecialchars($category_heading_bg, ENT_QUOTES, 'UTF-8'); ?>;
<?php endif; ?>}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body {
  font-family: var(--site-font);
  background: #e8ecf2;
  color: #1a1b1f;
  min-height: 100vh;
  overflow-x: hidden;
}
.phone-frame {
  max-width: 425px;
  margin: 0 auto;
  min-height: 100vh;
  background: #fff;
  position: relative;
  box-shadow: 0 0 40px rgba(0,0,0,0.08);
}
@media (min-width: 768px) {
  .phone-frame { margin: 20px auto; min-height: calc(100vh - 40px); border-radius: 28px; overflow: hidden; }
}

.theme-bg {
  background-size: cover;
  background-position: center;
  background-color: #2d3436;
  color: #fff;
  min-height: 280px;
  position: relative;
  padding-bottom: 20px;
}

/* ── Header card styles (Website Appearance > Header Style): the logo, name,
   tagline, today's hours and rating sit together in .hero-card. For Hero and
   Minimal the wrapper is invisible (display: contents) so they look as before. */
.hero-card { display: contents; }
.hx-meta { display: none; }
.theme-bg.hx { min-height: 0; padding: 0; display: flex; flex-direction: column; overflow: hidden; background-size: cover; background-position: center; }
.theme-bg.hx .top-bar { position: absolute; top: 0; right: 0; z-index: 5; }
.theme-bg.hx::before { content: ""; position: absolute; inset: 0; z-index: 0; pointer-events: none; }
.hx .hero-card { position: relative; z-index: 2; display: flex; flex-direction: column; align-items: center; text-align: center; }
.hx .profile-section { order: 1; }
.hx .rest-name { order: 2; white-space: normal; padding: 0 8px; flex-wrap: wrap; row-gap: 0; }
.hx .rest-name .rest-name-text { font-size: 22px !important; font-weight: 800; white-space: normal; line-height: 1.15; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.hx .rest-name .open-icon { display: none; }
.hx .bio-container { order: 3; margin: 6px 8px 0; padding: 0; background: none; backdrop-filter: none; border-radius: 0; }
.hx .bio-web { font-size: 13.5px; line-height: 1.45; opacity: .88; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.hx .hx-meta { order: 4; display: flex; flex-wrap: wrap; justify-content: center; gap: 6px; margin-top: 12px; }
.hx .loc-container { order: 5; margin: 10px 8px 0; padding: 0; background: none; backdrop-filter: none; }
.hx .location-txt { font-size: 12px; font-weight: 500; opacity: .8; }
.hx .location-txt i { font-size: 12px; }
.hx-chip { display: inline-flex; align-items: center; gap: 5px; padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 700; line-height: 1; white-space: nowrap; background: rgba(255,255,255,.16); color: #fff; }
.hx-chip i { font-size: 11px; }
.hx-chip.rate { background: #16a34a; color: #fff; }
.hx-chip.closed { background: rgba(220,38,38,.9); color: #fff; }
.hx-chip.soft { background: transparent; padding-left: 2px; padding-right: 2px; opacity: .85; font-weight: 600; }
.hx .profile-img-wrap { background: #fff; box-shadow: 0 8px 22px rgba(0,0,0,.25); margin-bottom: 0; }

/* Glass card — photo with a frosted card (logo half outside the card) */
.theme-bg.hx-glass { min-height: 430px; justify-content: flex-end; padding: 80px 14px 16px !important; }
.hx-glass::before { background: linear-gradient(180deg, rgba(0,0,0,0) 35%, rgba(0,0,0,.35)); }
.hx-glass .hero-card { margin-top: 46px; padding: 52px 16px 18px; border-radius: 24px; background: rgba(18,18,24,.52); -webkit-backdrop-filter: blur(16px) saturate(150%); backdrop-filter: blur(16px) saturate(150%); border: 1px solid rgba(255,255,255,.18); box-shadow: 0 18px 40px rgba(0,0,0,.28); }
.hx-glass .profile-section { position: absolute; top: -44px; left: 50%; transform: translateX(-50%); }
.hx-glass .profile-img-wrap { width: 88px !important; height: 88px !important; border: 3px solid rgba(255,255,255,.9); }

/* Full cover — big photo, dark fade, logo + name bottom-left */
.theme-bg.hx-cover { min-height: 360px; justify-content: flex-end; padding: 70px 16px 18px !important; }
.hx-cover::before { background: linear-gradient(180deg, rgba(0,0,0,0) 20%, rgba(0,0,0,.55) 55%, rgba(0,0,0,.85)); }
.hx-cover .hero-card { display: grid; grid-template-columns: auto 1fr; column-gap: 12px; align-items: center; text-align: left; }
.hx-cover .profile-section { grid-column: 1; }
.hx-cover .rest-name { grid-column: 2; justify-content: flex-start; padding: 0; }
.hx-cover .rest-name .rest-name-text { font-size: 24px !important; }
.hx-cover .bio-container, .hx-cover .hx-meta, .hx-cover .loc-container { grid-column: 1 / -1; margin-left: 0; margin-right: 0; }
.hx-cover .hx-meta { justify-content: flex-start; }
.hx-cover .bio-web, .hx-cover .location-txt { text-align: left; }
.hx-cover .profile-img-wrap { width: 60px !important; height: 60px !important; border: 2px solid rgba(255,255,255,.85); }

/* Photo + card — photo strip on top, white card overlapping it */
.hx-card { padding: 128px 14px 4px !important; background-color: #fff !important; background-size: 100% 200px !important; background-repeat: no-repeat !important; background-position: top center !important; color: #111827; }
.hx-card::before { height: 200px; bottom: auto; background: linear-gradient(180deg, rgba(0,0,0,.05), rgba(0,0,0,.25)); }
.hx-card .hero-card { padding: 54px 16px 18px; border-radius: 24px; background: #fff; box-shadow: 0 12px 32px rgba(17,24,39,.10); border: 1px solid #f1f1f4; }
.hx-card .profile-section { position: absolute; top: -46px; left: 50%; transform: translateX(-50%); }
.hx-card .profile-img-wrap { width: 92px !important; height: 92px !important; border: 4px solid #fff; }
.hx-card .rest-name { color: #111827; }
.hx-card .bio-web { color: #4b5563; opacity: 1; }
.hx-card .location-txt { color: #6b7280; opacity: 1; }
.hx-card .location-txt i { color: var(--primary-red, #e11d48); }
.hx-card .hx-chip { background: #f3f4f6; color: #111827; }
.hx-card .hx-chip.rate { background: #16a34a; color: #fff; }
.hx-card .hx-chip.closed { background: #fee2e2; color: #b91c1c; }
.hx-card .hx-chip.soft { background: transparent; color: #4b5563; }

/* Brand colour — no photo: brand gradient with a soft dot pattern */
.hx-brand { padding: 54px 16px 24px !important; background: radial-gradient(circle, rgba(255,255,255,.16) 1.5px, transparent 2px) 0 0 / 20px 20px, linear-gradient(140deg, var(--primary-red, #e11d48), var(--dark-red, #9f1239)) !important; }
.hx-brand::before { inset: auto -60px -90px auto; width: 240px; height: 240px; border-radius: 50%; background: rgba(255,255,255,.10); }
.hx-brand::after { content: ""; position: absolute; top: -70px; left: -50px; width: 180px; height: 180px; border-radius: 50%; background: rgba(0,0,0,.08); pointer-events: none; }
.hx-brand .profile-img-wrap { width: 96px !important; height: 96px !important; border: 4px solid rgba(255,255,255,.9); }
.hx-brand .rest-name { margin-top: 12px; }
.hx-brand .rest-name .rest-name-text { font-size: 25px !important; }
.hx-brand .hx-chip.closed { background: #fff; color: #b91c1c; }
.hx-brand .more-btn { background: rgba(255,255,255,.22); box-shadow: inset 0 0 0 1px rgba(255,255,255,.35); }
/* Big two-line names: the verified tick would sit alone on a line */
.hx-cover .rest-name .verify-icon, .hx-poster .rest-name .verify-icon { display: none; }

/* Poster — tall photo, big bold name with a brand-colour underline */
.theme-bg.hx-poster { min-height: 460px; justify-content: flex-end; padding: 84px 18px 22px !important; }
.hx-poster::before { background: linear-gradient(180deg, rgba(0,0,0,.25) 0, rgba(0,0,0,0) 25%, rgba(0,0,0,.35) 50%, rgba(0,0,0,.9)); }
.hx-poster .hero-card { position: static; align-items: flex-start; text-align: left; }
.hx-poster .profile-section { position: absolute; top: 12px; left: 16px; z-index: 3; }
.hx-poster .profile-img-wrap { width: 50px !important; height: 50px !important; border: 2px solid rgba(255,255,255,.9); }
.hx-poster .rest-name { justify-content: flex-start; padding: 0; }
.hx-poster .rest-name .rest-name-text { font-size: 34px !important; line-height: 1.02; text-transform: uppercase; letter-spacing: -.01em; }
.hx-poster .bio-container { margin: 0; }
.hx-poster .bio-container::before { content: ""; display: block; width: 54px; height: 5px; border-radius: 3px; margin: 12px 0 10px; background: var(--primary-yellow, #fbbf24); }
.hx-poster .bio-web { text-align: left; font-size: 14px; }
.hx-poster .hx-meta { justify-content: flex-start; }
.hx-poster .loc-container { margin-left: 0; margin-right: 0; }
.hx-poster .location-txt { text-align: left; }

/* Light card headers: dark text on white / cream */
.hx-light { color: #111827; }
.hx-light .rest-name { color: #111827; }
.hx-light .bio-web { color: #4b5563; opacity: 1; }
.hx-light .location-txt { color: #6b7280; opacity: 1; }
.hx-light .location-txt i { color: var(--primary-red, #e11d48); }
.hx-light .hx-chip { background: #f3f4f6; color: #111827; }
.hx-light .hx-chip.rate { background: #16a34a; color: #fff; }
.hx-light .hx-chip.closed { background: #fee2e2; color: #b91c1c; }
.hx-light .hx-chip.soft { background: transparent; color: #4b5563; }
/* The photo inside a shape (Split, Arch, Stack): drawn by ::after from --hx-photo */
.hx-split, .hx-arch, .hx-stack { background-image: none !important; }

/* Story photos playing (Story header with its own photos) */
.hx-story.has-slides { background-image: none !important; }
.hx-story.has-slides::after { display: none; }
.hx-story.has-slides::before { z-index: 1; }
.hx-story-slides { position: absolute; inset: 0; z-index: 0; }
.hx-story-slides img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transform: scale(1.04); transition: opacity .6s ease, transform 6s ease; }
.hx-story-slides img.on { opacity: 1; transform: scale(1); }
.hx-story-bars { position: absolute; top: 14px; left: 14px; right: 64px; z-index: 4; display: flex; gap: 4px; }
.hx-story-bars i { flex: 1; height: 3px; border-radius: 2px; background: rgba(255,255,255,.35); overflow: hidden; }
.hx-story-bars i b { display: block; height: 100%; width: 0; background: #fff; }
.hx-story-bars i.done b { width: 100%; }
.hx-story-bars i.on b { animation: hxStoryFill var(--hx-story-ms, 5000ms) linear forwards; }
.hx-story.paused .hx-story-bars i.on b { animation-play-state: paused; }
@keyframes hxStoryFill { from { width: 0; } to { width: 100%; } }

/* Split — photo on the left, details on the right */
.theme-bg.hx-split { flex-direction: row; align-items: stretch; min-height: 270px; padding: 0 !important; background-color: #fff !important; }
.hx-split::after { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 42%; border-radius: 0 30px 30px 0; background: var(--hx-photo, linear-gradient(135deg, #94a3b8, #475569)) center / cover; box-shadow: 6px 0 24px rgba(0,0,0,.12); }
.hx-split .hero-card { margin-left: 42%; width: 58%; padding: 58px 14px 20px 16px; align-items: flex-start; text-align: left; justify-content: center; }
.hx-split .profile-img-wrap { width: 58px !important; height: 58px !important; border: 3px solid #fff; }
.hx-split .rest-name { justify-content: flex-start; padding: 0; margin-top: 10px; }
.hx-split .rest-name .rest-name-text { font-size: 20px !important; }
.hx-split .bio-container, .hx-split .loc-container { margin-left: 0; margin-right: 0; }
.hx-split .bio-web, .hx-split .location-txt { text-align: left; }
.hx-split .hx-meta { justify-content: flex-start; }

/* Arch — photo in an arched window on cream, logo below it */
.hx-arch { padding: 0 18px 22px !important; background-color: #fbf6ee !important; }
.hx-arch::after { content: ""; order: -1; position: relative; display: block; height: 230px; margin: 50px 22px 0; border-radius: 999px 999px 18px 18px; background: var(--hx-photo, linear-gradient(135deg, #94a3b8, #475569)) center / cover; box-shadow: 0 0 0 6px #fff, 0 16px 34px rgba(60,40,20,.18); }
.hx-arch .hero-card { margin-top: -44px; }
.hx-arch .profile-img-wrap { width: 84px !important; height: 84px !important; border: 4px solid #fbf6ee; }
.hx-arch .rest-name { margin-top: 10px; }
.hx-arch .rest-name .rest-name-text { font-family: "Playfair Display", Georgia, serif; font-size: 25px !important; }

/* Story — Instagram-story look: progress bars, ringed logo */
.theme-bg.hx-story { min-height: 440px; justify-content: flex-end; padding: 70px 16px 20px !important; }
.hx-story::before { background: linear-gradient(180deg, rgba(0,0,0,.45) 0, rgba(0,0,0,0) 22%, rgba(0,0,0,.2) 50%, rgba(0,0,0,.88)); }
.hx-story::after { content: ""; position: absolute; top: 14px; left: 14px; right: 64px; height: 3px; z-index: 3; border-radius: 2px; background: linear-gradient(90deg, #fff 0 31.5%, transparent 31.5% 34.2%, #fff 34.2% 52%, rgba(255,255,255,.4) 52% 65.8%, transparent 65.8% 68.5%, rgba(255,255,255,.4) 68.5%); }
.hx-story .hero-card { display: grid; grid-template-columns: auto 1fr; column-gap: 12px; align-items: center; text-align: left; }
.hx-story .profile-section { grid-column: 1; }
.hx-story .rest-name { grid-column: 2; justify-content: flex-start; padding: 0; }
.hx-story .bio-container, .hx-story .hx-meta, .hx-story .loc-container { grid-column: 1 / -1; margin-left: 0; margin-right: 0; }
.hx-story .hx-meta { justify-content: flex-start; }
.hx-story .bio-web, .hx-story .location-txt { text-align: left; }
.hx-story .profile-img-wrap { width: 62px !important; height: 62px !important; border: 3px solid transparent; background: linear-gradient(#fff, #fff) padding-box, linear-gradient(45deg, #f59e0b, #ef4444, #a855f7) border-box; }
.hx-story .rest-name .verify-icon { display: none; }

/* Neon — dimmed photo, glowing name */
.hx-neon { padding: 64px 16px 26px !important; }
.hx-neon::before { background: radial-gradient(circle at 50% 35%, rgba(10,10,20,.55), rgba(5,5,12,.88)); }
.hx-neon .profile-img-wrap { width: 86px !important; height: 86px !important; border: 2px solid var(--primary-red, #e11d48); box-shadow: 0 0 0 4px rgba(0,0,0,.4), 0 0 26px var(--primary-red, #e11d48); }
.hx-neon .rest-name { margin-top: 14px; }
.hx-neon .rest-name .rest-name-text { font-size: 26px !important; color: #fff; text-shadow: 0 0 4px #fff, 0 0 14px var(--primary-red, #e11d48), 0 0 30px var(--primary-red, #e11d48); }
.hx-neon .hx-chip { background: transparent; box-shadow: inset 0 0 0 1.5px rgba(255,255,255,.35); }
.hx-neon .hx-chip.rate { background: transparent; color: #4ade80; box-shadow: inset 0 0 0 1.5px #4ade80, 0 0 12px rgba(74,222,128,.35); }
.hx-neon .hx-chip.closed { background: transparent; color: #f87171; box-shadow: inset 0 0 0 1.5px #f87171; }

/* Paper menu — no photo: a printed menu card */
.hx-paper { padding: 50px 22px 28px !important; background: radial-gradient(rgba(120,90,50,.07) 1px, transparent 1.3px) 0 0 / 14px 14px, #fbf7ef !important; color: #3b2a1a; }
.hx-paper::before { inset: 10px; border: 4px double rgba(140,100,60,.4); border-radius: 6px; }
.hx-paper .profile-img-wrap { width: 78px !important; height: 78px !important; border: 2px solid rgba(140,100,60,.5); box-shadow: none; }
.hx-paper .rest-name { margin-top: 12px; color: #3b2a1a; }
.hx-paper .rest-name .rest-name-text { font-family: "Playfair Display", Georgia, serif; font-size: 27px !important; font-weight: 700; }
.hx-paper .bio-container::before { content: ""; display: block; width: 96px; height: 10px; margin: 6px auto 10px; background: linear-gradient(#a47148, #a47148) center / 100% 1px no-repeat, radial-gradient(circle, #a47148 2.6px, #fbf7ef 3px, #fbf7ef 6px, transparent 6.5px) center / 14px 14px no-repeat; }
.hx-paper .bio-web { color: #5b4632; opacity: 1; font-style: italic; }
.hx-paper .location-txt { color: #7a6450; opacity: 1; }
.hx-paper .location-txt i { color: #a47148; }
.hx-paper .hx-chip { background: rgba(164,113,72,.12); color: #3b2a1a; }
.hx-paper .hx-chip.soft { background: transparent; color: #5b4632; }

/* Profile — cover strip, logo overlapping on the left, details left-aligned */
.hx-profile { padding: 150px 16px 8px !important; background-color: #fff !important; background-size: 100% 172px !important; background-repeat: no-repeat !important; background-position: top center !important; }
.hx-profile::before { height: 172px; bottom: auto; background: linear-gradient(180deg, rgba(0,0,0,0) 50%, rgba(0,0,0,.25)); }
.hx-profile .hero-card { align-items: flex-start; text-align: left; }
.hx-profile .profile-section { margin-top: -26px; }
.hx-profile .profile-img-wrap { width: 88px !important; height: 88px !important; border: 4px solid #fff; }
.hx-profile .rest-name { justify-content: flex-start; padding: 0; margin-top: 8px; }
.hx-profile .rest-name .rest-name-text { font-size: 23px !important; }
.hx-profile .bio-container, .hx-profile .loc-container { margin-left: 0; margin-right: 0; }
.hx-profile .bio-web, .hx-profile .location-txt { text-align: left; }
.hx-profile .hx-meta { justify-content: flex-start; }

/* Aurora — no photo: brand colours slowly flowing */
.hx-aurora { padding: 56px 16px 26px !important; background: linear-gradient(120deg, var(--primary-red, #e11d48), var(--primary-yellow, #fbbf24), var(--dark-red, #9f1239), var(--primary-red, #e11d48)) 0 0 / 300% 300% !important; animation: hxAurora 12s ease-in-out infinite; }
.hx-aurora::before { background: radial-gradient(circle at 20% 15%, rgba(255,255,255,.35), transparent 45%), radial-gradient(circle at 85% 90%, rgba(0,0,0,.18), transparent 50%); }
.hx-aurora .profile-img-wrap { width: 92px !important; height: 92px !important; border: 4px solid rgba(255,255,255,.55); box-shadow: 0 10px 30px rgba(0,0,0,.2); }
.hx-aurora .rest-name { margin-top: 12px; }
.hx-aurora .rest-name .rest-name-text { font-size: 26px !important; text-shadow: 0 2px 14px rgba(0,0,0,.25); }
.hx-aurora .more-btn { background: rgba(255,255,255,.22); box-shadow: inset 0 0 0 1px rgba(255,255,255,.35); }
@keyframes hxAurora { 0%, 100% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } }
@media (prefers-reduced-motion: reduce) { .hx-aurora { animation: none; } }

/* Stack — the photo as a tilted card on a stack */
.hx-stack { padding: 0 16px 22px !important; background-color: #f6f7fb !important; }
.hx-stack::after { content: ""; order: -1; position: relative; display: block; height: 200px; margin: 54px 36px 0; border-radius: 22px; background: var(--hx-photo, linear-gradient(135deg, #94a3b8, #475569)) center / cover; transform: rotate(-3deg); box-shadow: 10px 10px 0 -2px #fff, 12px 12px 0 -1px #e5e7eb, 22px 20px 0 -6px #fff, 23px 21px 0 -5px #d1d5db, 0 20px 34px rgba(17,24,39,.16); }
.hx-stack .hero-card { margin-top: -40px; }
.hx-stack .profile-img-wrap { width: 82px !important; height: 82px !important; border: 4px solid #f6f7fb; }
.hx-stack .rest-name { margin-top: 10px; }

/* ── Today's Special (Offers > Today's Special): showcase card above Bestsellers ── */
.tds { margin: 18px 0 6px; }
.tds-track { display: flex; gap: 12px; overflow-x: auto; scroll-snap-type: x mandatory; padding: 2px 16px 8px; scrollbar-width: none; }
.tds-track::-webkit-scrollbar { display: none; }
.tds-track > .tds-card { flex: 0 0 86%; scroll-snap-align: center; }
.tds-track > .tds-card:only-child { flex-basis: 100%; }
.tds-dots { display: flex; justify-content: center; gap: 5px; margin-top: 4px; }
.tds-dots i { width: 6px; height: 6px; border-radius: 999px; background: #d1d5db; transition: width .3s, background .3s; }
.tds-dots i.on { width: 18px; background: var(--primary-red, #e11d48); }
.tds-fast { position: absolute; left: 12px; bottom: 44px; z-index: 2; padding: 4px 9px; border-radius: 999px; background: #fde047; color: #713f12; font-size: 11px; font-weight: 800; letter-spacing: .02em; animation: tdsPulse 1.6s ease-in-out infinite; }
@keyframes tdsPulse { 50% { transform: scale(1.06); } }
.tds-card { position: relative; border-radius: 24px; padding: 2px; overflow: hidden; cursor: pointer;
  background: conic-gradient(from var(--tds-a, 0deg), var(--primary-red, #e11d48), var(--primary-yellow, #fbbf24), #fff, var(--primary-red, #e11d48)); animation: tdsRing 6s linear infinite; }
@property --tds-a { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
@keyframes tdsRing { to { --tds-a: 360deg; } }
.tds-inner { position: relative; border-radius: 22px; overflow: hidden; background: #fff; height: 100%; display: flex; flex-direction: column; }
.tds-photo { position: relative; height: 190px; overflow: hidden; background: #f3f4f6; }
.tds-photo img { width: 100%; height: 100%; object-fit: cover; animation: tdsZoom 12s ease-in-out infinite alternate; }
@keyframes tdsZoom { from { transform: scale(1.02); } to { transform: scale(1.14) translate(-2%, -2%); } }
.tds-photo::after { content: ""; position: absolute; inset: 0; background: linear-gradient(180deg, rgba(0,0,0,.35), transparent 35%, transparent 60%, rgba(0,0,0,.55)); }
.tds-ribbon { position: absolute; top: 12px; left: 12px; z-index: 2; display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; background: var(--primary-red, #e11d48); color: #fff; font-size: 12px; font-weight: 800; letter-spacing: .02em; box-shadow: 0 6px 16px rgba(0,0,0,.25); }
.tds-ribbon svg { width: 14px; height: 14px; }
.tds-timer { position: absolute; top: 12px; right: 12px; z-index: 2; padding: 6px 10px; border-radius: 999px; background: rgba(0,0,0,.55); color: #fff; font-size: 11.5px; font-weight: 700; font-variant-numeric: tabular-nums; -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px); }
.tds-name { position: absolute; left: 14px; right: 14px; bottom: 12px; z-index: 2; color: #fff; font-size: 21px; font-weight: 800; line-height: 1.15; text-shadow: 0 2px 10px rgba(0,0,0,.4); }
.tds-body { padding: 12px 14px 14px; flex: 1; display: flex; flex-direction: column; }
.tds-body .tds-foot { margin-top: auto; padding-top: 10px; }
.tds-head { padding-bottom: 12px; }
.tds-head .tds-timer { position: static; display: inline-block; margin-top: 8px; background: #111827; }
.tds-note { position: relative; margin: 0 0 12px; padding-left: 14px; font-size: 13.5px; font-style: italic; color: #4b5563; line-height: 1.45; }
.tds-note::before { content: ""; position: absolute; left: 0; top: 2px; bottom: 2px; width: 3px; border-radius: 3px; background: var(--primary-yellow, #fbbf24); }
.tds-left { margin-bottom: 12px; }
.tds-left .bar { height: 7px; border-radius: 999px; background: #f3f4f6; overflow: hidden; }
.tds-left .bar i { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #f97316, var(--primary-red, #e11d48)); transition: width .8s ease; }
.tds-left span { display: block; margin-top: 5px; font-size: 12px; font-weight: 700; color: #b45309; }
.tds-left.low span { color: var(--primary-red, #e11d48); }
.tds-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.tds-add { display: inline-flex; align-items: center; gap: 6px; padding: 10px 18px; border: 0; border-radius: 999px; background: var(--primary-yellow, #fbbf24); color: #111827; font: 800 14px var(--site-font, Poppins), sans-serif; cursor: pointer; box-shadow: 0 6px 14px rgba(0,0,0,.12); transition: transform .15s; }
.tds-add:active { transform: scale(.95); }
.tds-add.added { background: #16a34a; color: #fff; }
.tds.soldout .tds-add { background: #e5e7eb; color: #6b7280; cursor: default; }
.tds.soldout .tds-photo img { filter: grayscale(.6); }
@media (prefers-reduced-motion: reduce) { .tds-card, .tds-photo img { animation: none; } }

/* Header variant: Minimal — compact single bar (logo + name + location)
   instead of a tall background-image hero. */
.theme-bg.header-minimal {
  min-height: 0;
  padding: 14px 56px 12px 16px;
  background: linear-gradient(135deg, var(--primary-red, #F70000), var(--dark-red, #DA020E)) !important;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
}
.theme-bg.header-minimal .top-bar {
  position: absolute;
  top: 8px; right: 8px;
  padding: 0;
  width: auto;
}
.theme-bg.header-minimal .profile-section {
  flex-direction: row;
  order: 1;
}
.theme-bg.header-minimal .profile-img-wrap {
  width: 46px !important; height: 46px !important;
  margin-bottom: 0;
}
.theme-bg.header-minimal .rest-name {
  order: 2;
  justify-content: flex-start;
  text-align: left;
  font-size: 16px;
  padding: 0 0 0 10px;
  flex: 1;
  min-width: 0;
}
.theme-bg.header-minimal .loc-container {
  order: 3;
  width: 100%;
  margin: 8px 0 0;
  padding: 6px 10px;
  background: rgba(255,255,255,0.15);
}
.theme-bg.header-minimal .location-txt {
  text-align: left;
  font-size: 12px;
}

.top-bar {
  display: flex;
  justify-content: flex-end;
  padding: 12px 16px;
}
.more-btn {
  width: 36px; height: 36px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff;
  cursor: pointer; font-size: 20px;
  border: none; position: relative;
}
.more-dropdown {
  position: absolute; top: 44px; right: 0; z-index: 100;
  background: #fff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.15);
  min-width: 180px; overflow: hidden; display: none;
}
.more-dropdown.show { display: block; }
.more-dropdown a {
  display: flex; align-items: center; gap: 10px;
  padding: 12px 16px; color: #1a1b1f; text-decoration: none;
  font-size: 14px; font-family: var(--site-font); cursor: pointer;
  transition: background 0.15s;
}
.more-dropdown a:hover { background: #f5f5f5; }
.more-dropdown a i { width: 20px; text-align: center; color: var(--primary-red, #e17055); }
.more-dropdown .divider { height: 1px; background: #eee; margin: 4px 0; }

.profile-section {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0;
}
.profile-img-wrap {
  width: 90px; height: 90px; border-radius: 50%;
  overflow: hidden; border: 3px solid rgba(255,255,255,0.6);
  margin-bottom: 8px;
  cursor: pointer;
  transition: all 0.3s ease;
}
.profile-img-wrap.logo-square {
  border-radius: 12px !important;
}
.profile-img-wrap img {
  width: 100%; height: 100%; object-fit: cover;
}
.verified-badge {
  position: absolute;
  bottom: 4px; right: 4px;
  width: 22px; height: 22px;
}

.rest-name {
  font-size: 22px; font-weight: 600; color: #fff;
  display: flex; align-items: center; justify-content: center;
  gap: 6px;
  padding: 0 16px;
  white-space: nowrap;
  overflow: hidden;
  max-width: 100%;
}
.rest-name .rest-name-text {
  overflow: hidden;
  text-overflow: ellipsis;
  min-width: 0;
  flex-shrink: 1;
  white-space: nowrap;
}
.rest-name .verify-icon, .rest-name .open-icon {
  display: inline-block; width: 20px; height: 20px;
  flex-shrink: 0;
}
.rest-name .verify-icon i, .rest-name .open-icon i {
  vertical-align: middle;
}
.rest-name .closed-badge {
  white-space: nowrap;
}

.ceo-details { padding: 2px 16px; }
.loc-container {
  margin: 6px 16px 4px;
  background: rgba(0,0,0,0.25);
  border-radius: 10px;
  padding: 8px 14px;
  backdrop-filter: blur(2px);
}
.location-txt {
  text-align: center; padding: 0;
  font-size: 14px; font-weight: 500; color: #fff;
  font-family: var(--site-font); margin: 0;
}
.location-txt i { font-size: 15px; vertical-align: middle; margin-right: 6px; color: rgba(255,255,255,0.85); }

.bio-container {
  margin: 8px 16px;
  background: rgba(0,0,0,0.3);
  border-radius: 12px;
  padding: 12px 16px;
  backdrop-filter: blur(2px);
}
.bio-web {
  text-align: center;
  font-size: 17px; font-weight: 400; color: #fff;
  font-family: var(--site-font);
  line-height: 24px;
  margin: 0;
}

.count-rapper {
  display: flex; justify-content: center; gap: 12px;
  padding: 6px 0 10px;
}
.count-box {
  background: #f4f8fc; border-radius: 10px;
  text-align: center; padding: 6px 14px; min-width: 60px;
  border-radius: 0 0 10px 10px;
}
.count-box .num { font-size: 14px; font-weight: 600; color: #2d3436; }
.count-box .lbl { font-size: 10px; color: #666; }

.action-btn-row {
  display: flex; justify-content: center; gap: 8px;
  padding: 0 16px 14px;
}
.action-btn-row button {
  padding: 6px 14px; border: none; border-radius: 8px;
  font-size: 12px; font-family: var(--site-font);
  cursor: pointer; display: flex; align-items: center; gap: 4px;
}
.btn-fill {
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff;
}
.btn-outline {
  background: transparent; border: 1px solid rgba(255,255,255,0.5);
  color: #fff;
}

.order-tabs {
  display: flex; background: #eef2f7; margin: 4px 16px 10px;
  border-radius: 10px; overflow: hidden;
  box-shadow: inset 0 1px 3px rgba(0,0,0,0.06);
}
.order-tab {
  flex: 1; text-align: center; padding: 10px 0;
  font-size: 14px; font-weight: 500; cursor: pointer;
  color: #888; transition: all 0.25s;
  background: transparent; border: none; font-family: var(--site-font);
  position: relative;
}
.order-tab.active {
  background: #fff;
  color: #2d3436;
  font-weight: 600;
  box-shadow: 0 2px 8px rgba(0,0,0,0.1), 0 0 0 1px rgba(45,52,54,0.08);
  border-radius: 10px;
}

/* Coupon Card Carousel */
.coupon-carousel {
  padding: 10px 16px 2px;
}
.coupon-carousel-inner {
  display: flex;
  gap: 12px;
  overflow-x: auto;
  overflow-y: hidden;
  scroll-snap-type: x mandatory;
  scroll-behavior: smooth;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  padding: 2px 0 6px;
  -ms-overflow-style: none;
  scrollbar-width: none;
}
.coupon-carousel-inner::-webkit-scrollbar { height: 0; }
.coupon-card {
  flex: 0 0 90%;
  scroll-snap-align: start;
  border-radius: 14px;
  overflow: hidden;
  position: relative;
  cursor: pointer;
  transition: transform 0.2s;
  display: flex;
  height: 108px;
  box-shadow: 0 4px 12px rgba(0,0,0,0.14);
  -webkit-user-select: none;
  user-select: none;
}
.coupon-card:only-child { flex-basis: 100%; }
.coupon-card:active { transform: scale(0.98); }
.coupon-card-barcode {
  width: 56px;
  background: #fff;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 1px;
  padding: 10px 4px;
  flex-shrink: 0;
  position: relative;
}
.coupon-card-barcode::after {
  content: '';
  position: absolute;
  right: -7px;
  top: 50%;
  transform: translateY(-50%);
  width: 14px;
  height: 14px;
  background: #fff;
  border-radius: 50%;
}
.coupon-barcode-line {
  background: #333;
  border-radius: 0.5px;
}
.coupon-card-content {
  flex: 1;
  padding: 12px 16px 12px 20px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 2px;
  position: relative;
  overflow: hidden;
  min-width: 0;
}
.coupon-card-discount {
  font-size: 21px;
  font-weight: 800;
  line-height: 1.15;
  color: #fff;
  text-shadow: 0 1px 2px rgba(0,0,0,0.12);
  padding-right: 34px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.coupon-card-divider {
  width: 100%;
  height: 1px;
  background: rgba(255,255,255,0.35);
  margin: 5px 0 4px;
}
.coupon-card-code-row {
  display: flex;
  align-items: center;
  gap: 6px;
  color: #fff;
  flex-wrap: nowrap;
  overflow: hidden;
}
.coupon-card-code-row .use-label {
  opacity: 0.9;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.04em;
  flex-shrink: 0;
}
.coupon-card-code-row .coupon-code-val {
  font-weight: 800;
  letter-spacing: 0.6px;
  font-size: 14px;
  flex-shrink: 0;
  padding: 2px 8px;
  border: 1.5px dashed rgba(255,255,255,0.75);
  border-radius: 6px;
  background: rgba(255,255,255,0.12);
}
.coupon-card-code-row .copy-icon {
  font-size: 13px;
  opacity: 0.9;
  cursor: pointer;
  flex-shrink: 0;
}
.coupon-card-desc {
  margin-top: 4px;
  font-size: 12px;
  font-weight: 500;
  line-height: 1.3;
  color: #fff;
  opacity: 0.9;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.coupon-card-deco {
  position: absolute;
  right: 10px;
  top: 10px;
  font-size: 28px;
  opacity: 0.22;
  line-height: 1;
  pointer-events: none;
}
.coupon-card-gif {
  position: absolute;
  right: 8px;
  top: 50%;
  transform: translateY(-50%);
  width: 36px;
  height: 36px;
  object-fit: contain;
  opacity: 0.8;
  pointer-events: none;
  filter: drop-shadow(0 1px 3px rgba(0,0,0,0.25));
}
.coupon-dots {
  display: flex;
  justify-content: center;
  gap: 6px;
  padding: 2px 0 4px;
}
.coupon-dots:empty { display: none; }
.coupon-dot {
  width: 7px;
  height: 7px;
  padding: 0;
  border: none;
  border-radius: 999px;
  background: #d1d5db;
  cursor: pointer;
  transition: width 0.25s ease, background 0.25s ease;
}
.coupon-dot.active { width: 20px; background: #e91e63; }
@media (prefers-reduced-motion: reduce) {
  .coupon-carousel-inner { scroll-behavior: auto; }
}

/* Bestsellers carousel ("Customer favourites") */
.bsl { padding: 18px 0 6px; }
.bsl[hidden] { display: none; }
.bsl-head { text-align: center; padding: 0 16px 14px; }
.bsl-eyebrow {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: #8a8f98;
}
.bsl-title-row { display: flex; align-items: center; gap: 12px; margin-top: 4px; }
.bsl-title-row::before,
.bsl-title-row::after {
  content: '';
  flex: 1;
  height: 2px;
  border-radius: 2px;
}
.bsl-title-row::before { background: linear-gradient(90deg, rgba(37,99,235,0), rgba(37,99,235,0.28)); }
.bsl-title-row::after { background: linear-gradient(270deg, rgba(37,99,235,0), rgba(37,99,235,0.28)); }
.bsl-title {
  margin: 0;
  font-size: 21px;
  font-weight: 800;
  font-style: italic;
  letter-spacing: 0.01em;
  text-transform: uppercase;
  color: var(--bsl-title);
  white-space: nowrap;
}
.bsl-swipe { display: block; margin-top: 4px; font-size: 11px; color: #9ca3af; }
.bsl-swipe i { font-size: 9px; }

.bsl-viewport { position: relative; }
.bsl-viewport::before,
.bsl-viewport::after {
  content: '';
  position: absolute;
  top: 0;
  bottom: 12px;
  width: 24px;
  z-index: 2;
  pointer-events: none;
  opacity: 0;
  transition: opacity 0.2s ease;
}
.bsl-viewport::before { left: 0; background: linear-gradient(90deg, #fff 10%, rgba(255,255,255,0)); }
.bsl-viewport::after { right: 0; background: linear-gradient(270deg, #fff 10%, rgba(255,255,255,0)); }
.bsl-viewport.can-left::before,
.bsl-viewport.can-right::after { opacity: 1; }
.bsl-track {
  display: flex;
  gap: 14px;
  overflow-x: auto;
  /* Free scrolling: stops wherever the customer lets go (even between two
     cards); only the arrows move card by card */
  scroll-snap-type: none;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  padding: 2px 16px 12px;
  scroll-padding: 0 16px;
  scrollbar-width: none;
}
.bsl-track::-webkit-scrollbar { display: none; }
.bsl-track.is-dragging { scroll-snap-type: none; scroll-behavior: auto; cursor: grabbing; }
.bsl-track.is-dragging .bsl-card { pointer-events: none; }

.bsl-card {
  flex: 0 0 calc((100% - 46px) / 2.15);
  min-width: 150px;
  max-width: 230px;
  scroll-snap-align: start;
  display: flex;
  flex-direction: column;
  cursor: pointer;
}
/* Photo with a notched savings pill on its bottom edge */
.bsl-img {
  position: relative;
  aspect-ratio: 1 / 0.92;
  border-radius: 16px;
  border: 1px solid #e8eaee;
  background: #f3f4f6;
  overflow: visible;
}
/* Absolutely positioned so the photo always fills the fixed 1:0.92 box: a
   tall (portrait) photo used to stretch its box, and the carousel then
   stretched every Bestsellers card to that taller height */
.bsl-img img {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
  border-radius: 15px;
  -webkit-user-drag: none;
  user-select: none;
}
/* SAVE ₹X: corner tab on the photo's top-left */
.bsl-save {
  position: absolute;
  top: 0;
  left: 0;
  max-width: calc(100% - 12px);
  padding: 5px 10px;
  border-radius: 15px 0 10px 0;
  background: var(--bsl-badge);
  color: #fff;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.02em;
  white-space: nowrap;
}
/* Rating: notched pill on the photo's bottom edge (genuine customer ratings only) */
.bsl-rate-pill {
  position: absolute;
  left: -1px;
  bottom: -11px;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 4px 10px;
  border-radius: 999px;
  border: 3px solid #fff;
  background: var(--bsl-badge);
  color: #fff;
  font-size: 12px;
  font-weight: 800;
  line-height: 1.2;
}
.bsl-rate-pill i { font-size: 10px; }
/* Spare height (a one-line name next to a two-line one) is shared evenly
   between name, veg line, offer line, price and ADD instead of one gap */
.bsl-body { display: flex; flex-direction: column; justify-content: space-between; flex: 1; padding: 16px 2px 0; }
.bsl-name {
  font-size: 16.5px;
  font-weight: 700;
  color: #1f2a44;
  line-height: 1.25;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
/* Always one line of fixed height (veg mark + offer note), even when empty:
   a missing or wrapped line made that card shorter/taller, and the carousel
   stretches every card to the tallest, leaving white space above the price */
.bsl-meta { display: flex; align-items: center; flex-wrap: nowrap; gap: 4px 8px; margin-top: 4px; height: 18px; min-width: 0; overflow: hidden; }
.bsl-note-row { margin-top: 2px; }
.bsl-meta .bsl-type { flex: none; white-space: nowrap; }
.bsl-type {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.04em;
}
.bsl-note { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; color: var(--bsl-badge); min-width: 0; white-space: nowrap; overflow: hidden; }
.bsl-note i { font-size: 11px; }
.bsl-note span { overflow: hidden; text-overflow: ellipsis; }
.bsl-foot { padding-top: 6px; display: flex; align-items: center; justify-content: space-between; gap: 6px; }
.bsl-price { display: flex; align-items: center; gap: 7px; white-space: nowrap; line-height: 1.15; }
.bsl-price s { font-size: 12.5px; font-weight: 500; color: #9ca3af; }
/* Current price in a coloured box (Website Appearance > Bestsellers: price colour/style) */
.bsl-price-now {
  padding: 3px 9px;
  border: 1.5px solid var(--bsl-price);
  border-radius: 8px;
  background: #fff;
  color: var(--bsl-price);
  font-size: 15px;
  font-weight: 800;
}
.bsl[data-price-style="filled"] .bsl-price-now { background: var(--bsl-price); color: #fff; }
.bsl[data-price-style="soft"] .bsl-price-now { background: color-mix(in srgb, var(--bsl-price) 12%, #fff); border-color: transparent; }
/* Rating chip (genuine, from customer order feedback) */
.bsl-rating {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 2px 7px;
  border-radius: 999px;
  background: var(--bsl-badge);
  color: #fff;
  font-size: 11px;
  font-weight: 800;
  line-height: 1.3;
}
.bsl-rating i { font-size: 9px; }
.bsl-rating-count { margin-left: 2px; font-weight: 600; opacity: 0.9; }
/* ADD: white button with red outline; becomes a matching "− 1 +" selector */
.bsl-qty { margin-top: 10px; }
.bsl-qty .add-btn,
.bsl-qty .qty-control {
  width: 100%;
  height: 38px;
  border: 1.5px solid var(--bsl-add);
  border-radius: var(--bsl-add-radius);
  background: #fff;
  color: var(--bsl-add);
  box-shadow: 0 1px 3px color-mix(in srgb, var(--bsl-add) 15%, transparent);
}
.bsl-qty .add-btn {
  gap: 0;
  font-size: 15px;
  font-weight: 800;
  letter-spacing: 0.04em;
  transition: background 0.15s ease;
}
.bsl-qty .add-btn i { display: none; }
.bsl-qty .add-btn:not(:has(span))::before { content: var(--bsl-add-label); }
.bsl-qty .add-btn span { font-size: 15px; font-weight: 800; }
.bsl-qty .add-btn:hover,
.bsl-qty .add-btn:active { background: color-mix(in srgb, var(--bsl-add) 7%, #fff); }
.bsl-qty .qty-control { justify-content: space-between; overflow: hidden; }
.bsl-qty .qty-control button {
  width: 40px;
  height: 100%;
  color: var(--bsl-add);
  font-size: 13px;
}
.bsl-qty .qty-control button:active { background: color-mix(in srgb, var(--bsl-add) 7%, #fff); }
.bsl-qty .qty-control .qty-num { flex: 1; min-width: 0; color: var(--bsl-add); font-size: 15px; font-weight: 800; }

/* Button style & "+" icon (Website Appearance > Bestsellers) */
.bsl[data-add-style="filled"] .bsl-qty .add-btn,
.bsl[data-add-style="filled"] .bsl-qty .qty-control { background: var(--bsl-add); color: #fff; }
.bsl[data-add-style="filled"] .bsl-qty .qty-control button,
.bsl[data-add-style="filled"] .bsl-qty .qty-control .qty-num { color: #fff; }
.bsl[data-add-style="filled"] .bsl-qty .add-btn:hover,
.bsl[data-add-style="filled"] .bsl-qty .add-btn:active,
.bsl[data-add-style="filled"] .bsl-qty .qty-control button:active { background: color-mix(in srgb, var(--bsl-add) 85%, #000); }
.bsl[data-add-style="soft"] .bsl-qty .add-btn,
.bsl[data-add-style="soft"] .bsl-qty .qty-control { background: color-mix(in srgb, var(--bsl-add) 12%, #fff); border-color: transparent; box-shadow: none; }
.bsl[data-add-style="soft"] .bsl-qty .add-btn:hover,
.bsl[data-add-style="soft"] .bsl-qty .add-btn:active { background: color-mix(in srgb, var(--bsl-add) 20%, #fff); }
.bsl[data-add-plus="1"] .bsl-qty .add-btn:not(:has(span)) i { display: inline-block; margin-left: 6px; font-size: 12px; }
/* Attention animations on the ADD button (Website Appearance > Bestsellers).
   Effects live on the .bsl-qty wrapper (the button's ::before draws the
   "ADD" label) and only while it holds the ADD button — once added, the
   "− 1 +" selector stays still. */
@property --bsl-spin { syntax: '<angle>'; inherits: false; initial-value: 0deg; }
/* Glow: a bright light travels around the button border */
.bsl[data-add-anim="glow"] .bsl-qty:has(> .add-btn) {
  position: relative;
  padding: 3px;
  border-radius: calc(var(--bsl-add-radius) + 2px);
  background: conic-gradient(from var(--bsl-spin),
    color-mix(in srgb, var(--bsl-add) 22%, #fff) 0deg,
    color-mix(in srgb, var(--bsl-add) 22%, #fff) 200deg,
    color-mix(in srgb, var(--bsl-add) 70%, #fff) 260deg,
    var(--bsl-add) 315deg,
    color-mix(in srgb, var(--bsl-add) 45%, #fff) 330deg,
    color-mix(in srgb, var(--bsl-add) 22%, #fff) 360deg);
  box-shadow: 0 0 12px color-mix(in srgb, var(--bsl-add) 30%, transparent);
  animation: bslSpin 2.2s linear infinite;
}
.bsl[data-add-anim="glow"] .bsl-qty:has(> .add-btn) .add-btn { border-color: transparent; height: 32px; }
@keyframes bslSpin { to { --bsl-spin: 360deg; } }
/* Bounce: a playful hop and squash every few seconds */
.bsl[data-add-anim="bounce"] .bsl-qty .add-btn { transform-origin: 50% 100%; animation: bslBounce 2.8s ease-in-out infinite; }
@keyframes bslBounce {
  0%, 36%, 100% { transform: translateY(0) scale(1, 1); }
  6%  { transform: translateY(0) scale(1.06, 0.92); }
  14% { transform: translateY(-7px) scale(0.97, 1.04); }
  22% { transform: translateY(0) scale(1.04, 0.95); }
  28% { transform: translateY(-2px) scale(1, 1); }
}
/* Ripple: soft rings spread out from the button */
.bsl[data-add-anim="ripple"] .bsl-qty:has(> .add-btn) { position: relative; }
.bsl[data-add-anim="ripple"] .bsl-qty:has(> .add-btn)::before,
.bsl[data-add-anim="ripple"] .bsl-qty:has(> .add-btn)::after {
  content: '';
  position: absolute;
  inset: 0;
  border: 2px solid var(--bsl-add);
  border-radius: var(--bsl-add-radius);
  pointer-events: none;
  animation: bslRipple 2.4s ease-out infinite;
}
.bsl[data-add-anim="ripple"] .bsl-qty:has(> .add-btn)::after { animation-delay: 0.8s; }
@keyframes bslRipple {
  0% { transform: scale(1); opacity: 0.55; }
  70%, 100% { transform: scale(1.12, 1.45); opacity: 0; }
}
.bsl .bsl-qty:hover,
.bsl .bsl-qty:hover .add-btn,
.bsl .bsl-qty:hover::before,
.bsl .bsl-qty:hover::after { animation-play-state: paused; }
@media (prefers-reduced-motion: reduce) {
  .bsl .bsl-qty, .bsl .bsl-qty .add-btn, .bsl .bsl-qty::before, .bsl .bsl-qty::after { animation: none !important; }
}
/* Previous / next arrows over the carousel edges (mouse & trackpad) */
.bsl-nav { display: none; }
.bsl-arrow {
  position: absolute;
  top: calc(50% - 40px);
  z-index: 3;
  width: 34px;
  height: 34px;
  display: grid;
  place-items: center;
  border: 1px solid #e5e7eb;
  border-radius: 50%;
  background: #fff;
  color: #1f2a44;
  font-size: 12px;
  cursor: pointer;
  box-shadow: 0 2px 8px rgba(0,0,0,0.15);
  transition: opacity 0.15s ease, background 0.15s ease;
}
.bsl-arrow.bsl-prev { left: 6px; }
.bsl-arrow.bsl-next { right: 6px; }
.bsl-arrow:hover:not(:disabled) { background: #f3f4f6; }
.bsl-arrow:disabled { opacity: 0; pointer-events: none; }
@media (hover: hover) and (pointer: fine) {
  .bsl-nav { display: block; }
  .bsl-swipe { display: none; }
  .bsl-track { cursor: grab; }
  .bsl-card .bsl-img { transition: transform 0.15s ease, box-shadow 0.15s ease; }
  .bsl-card:hover .bsl-img { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,0.12); }
}
/* Menu list: rating + SAVE chips under the name */
.menu-item-badges { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; margin-top: 4px; }
.menu-item-save {
  display: inline-flex; align-items: center; padding: 2px 7px; border-radius: 999px;
  background: color-mix(in srgb, var(--bsl-badge) 12%, #fff); color: var(--bsl-badge); font-size: 10.5px; font-weight: 800; letter-spacing: 0.02em; line-height: 1.3;
}
/* Long descriptions: show 2 lines, then "…" */
#menuList .menu-item-desc { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; line-clamp: 2; overflow: hidden; }
#menuList .menu-item-footer { align-items: flex-end; }
#menuList .menu-item-price { padding-top: 5px; }
/* Menu list price pill: current price in a coloured block; with an offer,
   the struck regular price sits on the right of the same pill.
   Colour/style follow Website Appearance > Bestsellers: price box. */
.mrp-price { display: inline-flex; align-items: stretch; border: 1.5px solid var(--bsl-price); border-radius: 10px; overflow: hidden; background: #fff; line-height: 1.1; vertical-align: middle; }
.mrp-now { display: flex; align-items: center; padding: 4px 9px; background: var(--bsl-price); color: #fff; font-size: 14px; font-weight: 800; }
.mrp-price.has-mrp .mrp-now { border-radius: 0 9px 9px 0; }
.mrp-was { display: flex; flex-direction: column; justify-content: center; align-items: flex-end; padding: 2px 8px 2px 7px; color: #6b7280; }
.mrp-was small { font-size: 8.5px; font-weight: 600; letter-spacing: 0.05em; }
.mrp-was s { font-size: 11px; font-weight: 700; }
[data-price-style="outline"] .mrp-now { background: #fff; color: var(--bsl-price); }
[data-price-style="soft"] .mrp-now { background: color-mix(in srgb, var(--bsl-price) 14%, #fff); color: var(--bsl-price); }
[data-price-style="outline"] .mrp-price.has-mrp .mrp-now, [data-price-style="soft"] .mrp-price.has-mrp .mrp-now { border-right: 1.5px solid var(--bsl-price); }

/* Toast Notification */
.toast-notification {
  position: fixed; bottom: 100px; left: 50%; transform: translateX(-50%);
  padding: 12px 24px; border-radius: 12px; font-size: 13px; font-weight: 500;
  z-index: 99999; font-family: var(--site-font);
  box-shadow: 0 4px 20px rgba(0,0,0,0.3);
  opacity: 0; transition: opacity 0.3s ease, transform 0.3s ease;
  transform: translateX(-50%) translateY(20px);
  pointer-events: none;
  max-width: 90%; text-align: center;
  display: flex; align-items: center; gap: 8px;
}
.toast-notification.show { opacity: 1; transform: translateX(-50%) translateY(0); }
.toast-notification.success { background: #10b981; color: #fff; }
.toast-notification.error { background: #ef4444; color: #fff; }
.toast-notification.info { background: #3b82f6; color: #fff; }
.toast-notification.warning { background: #f59e0b; color: #fff; }
.toast-icon { font-size: 16px; font-weight: 700; flex-shrink: 0; }

.grid-btn-rapper {
  display: flex; padding: 14px 16px 10px;
}
.gradient-search-container {
  display: flex; align-items: center;
  width: 100%;
  background: #fff;
  border: 1px solid #2d3436;
  border-radius: 999px;
  overflow: hidden;
}
.gradient-search-input {
  flex: 1; border: none; outline: none;
  padding: 6px 14px;
  font-size: 14px; font-family: var(--site-font);
  height: 29px;
  background: transparent;
  color: #111;
}
.gradient-search-input::placeholder {
  color: #999; font-size: 13px;
}
.gradient-search-button {
  width: 39px; height: 35px;
  border: none; border-left: 1px solid #ddd;
  background: transparent;
  cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  color: #333; font-size: 16px;
}

/* ══ Home Page Dishes look (Website Appearance): grid / big / compact / carousel ══ */
/* ── Alignment: equal-height cards, prices + buttons on one line at the bottom ── */
#menuList .menu-item-oos-badge { white-space: nowrap; }
#menuList.hc-grid .menu-item, #menuList.hc-carousel .menu-item, #menuList.hc-tiles .menu-item { height: 100%; }
#menuList.hc-grid .menu-item-content, #menuList.hc-carousel .menu-item-content { flex: 1; display: flex; flex-direction: column; }
#menuList.hc-grid .menu-item-name { min-height: 2.6em; }
#menuList.hc-grid .menu-item-footer, #menuList.hc-carousel .menu-item-footer, #menuList.hc-big .menu-item-footer { margin-top: auto; padding-top: 8px; align-items: center; }
#menuList.hc-grid .menu-item-oos-badge, #menuList.hc-carousel .menu-item-oos-badge { font-size: 9px; padding: 2px 6px; }
#menuList.hc-compact .menu-item-footer { width: 108px; justify-content: flex-end; }
#menuList.hc-compact .mrp-was { display: none; }
#menuList.hc-compact .mrp-price { border: 0; }
#menuList.hc-tiles .menu-item.oos .menu-item-price { display: none; }

/* Magazine: zig-zag cards */
#menuList.hc-magazine [id^="catItems"] { display: flex; flex-direction: column; gap: 12px; padding: 4px 0 10px; }
#menuList.hc-magazine .menu-item { gap: 14px; padding: 12px; border: 0; border-radius: 18px; background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,0.06); align-items: stretch; }
#menuList.hc-magazine .menu-item:nth-child(even) { flex-direction: row-reverse; }
#menuList.hc-magazine .menu-item-img { width: 116px; height: 116px; border-radius: 14px; }
#menuList.hc-magazine .menu-item-name { font-size: 15px; font-weight: 700; }
#menuList.hc-magazine .menu-item-desc { font-size: 11.5px; }
#menuList.hc-magazine .menu-item-footer { margin-top: auto; padding-top: 8px; }

/* Printed menu: no photos, name ····· price */
#menuList.hc-printed .menu-item-img { display: none; }
#menuList.hc-printed .menu-item { padding: 13px 0; border-bottom: 1px solid #f1f1f1; }
#menuList.hc-printed .menu-item-content { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; padding: 0; }
#menuList.hc-printed .menu-item-name { grid-column: 1; grid-row: 1; display: flex; align-items: baseline; min-width: 0; font-family: Georgia, 'Times New Roman', serif; font-size: 15.5px; font-weight: 700; color: #1f2937; }
#menuList.hc-printed .menu-item-name::after { content: ""; flex: 1; min-width: 18px; margin: 0 10px; border-bottom: 2px dotted #d1d5db; transform: translateY(-4px); }
#menuList.hc-printed .menu-item-footer { grid-column: 2; grid-row: 1; margin-top: 0; gap: 8px; }
#menuList.hc-printed .menu-item-badges { grid-column: 1 / -1; grid-row: 2; }
#menuList.hc-printed .menu-item-desc { grid-column: 1 / -1; grid-row: 3; margin-top: 4px; font-size: 12px; font-style: italic; color: #6b7280; }
#menuList.hc-printed .menu-item-variant { display: none; }

/* Tiles: 3 per row, name + price over the photo */
#menuList.hc-tiles [id^="catItems"] { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; padding: 4px 0 10px; }
#menuList.hc-tiles .menu-item { position: relative; flex-direction: column; gap: 0; padding: 0; border: 0; border-radius: 14px; overflow: hidden; aspect-ratio: 3 / 4; background: #111; }
#menuList.hc-tiles .menu-item-img { position: absolute; inset: 0; width: 100%; height: 100%; border-radius: 0; }
#menuList.hc-tiles .menu-item::after { content: ""; position: absolute; inset: 0; z-index: 1; background: linear-gradient(180deg, rgba(0,0,0,0) 35%, rgba(0,0,0,0.82) 100%); pointer-events: none; }
#menuList.hc-tiles .menu-item-content { position: absolute; left: 0; right: 0; bottom: 0; z-index: 2; padding: 6px 6px 7px; }
#menuList.hc-tiles .menu-item-name { color: #fff; font-size: 11.5px; font-weight: 700; line-height: 1.25; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-shadow: 0 1px 3px rgba(0,0,0,0.4); }
#menuList.hc-tiles .menu-item-desc, #menuList.hc-tiles .menu-item-badges, #menuList.hc-tiles .menu-item-variant { display: none; }
#menuList.hc-tiles .menu-item-footer { margin-top: 5px; gap: 4px; }
#menuList.hc-tiles .menu-item-price { font-size: 11px; transform: scale(0.88); transform-origin: left center; }
#menuList.hc-tiles .add-btn { width: 26px; height: 26px; font-size: 14px; }
#menuList.hc-tiles .qty-control button { width: 22px; height: 26px; }
#menuList.hc-tiles .menu-item-oos-badge { font-size: 0; padding: 2px 6px; }
#menuList.hc-tiles .menu-item-oos-badge::after { content: "Sold out"; font-size: 9px; }
#menuList.hc-tiles .veg-icon { z-index: 2; }
#menuList.hc-tiles .mrp-was { display: none; }
#menuList.hc-tiles .mrp-price { border: 0; }
#menuList.hc-tiles .mrp-now { padding: 3px 7px; font-size: 12px; }
#menuList.hc-tiles .menu-item-price { transform: none; }
#menuList.hc-tiles .menu-item-footer { justify-content: space-between; flex-wrap: nowrap; }

/* Delivery app: photo on the right with ADD on it */
#menuList.hc-delivery .menu-item { position: relative; flex-direction: row-reverse; gap: 14px; padding: 16px 0 28px; border-bottom: 1px dashed #e5e7eb; }
#menuList.hc-delivery .menu-item-img { width: 112px; height: 112px; border-radius: 16px; }
#menuList.hc-delivery .menu-item-name { font-size: 15.5px; font-weight: 700; }
#menuList.hc-delivery .menu-item-desc { font-size: 12px; }
#menuList.hc-delivery .menu-item-footer { margin-top: 8px; }
#menuList.hc-delivery span[id^="qty-"] { position: absolute; right: 56px; top: 128px; transform: translate(50%, -50%); z-index: 3; }
#menuList.hc-delivery .add-btn { width: auto; min-width: 92px; height: 34px; padding: 0 12px; gap: 6px; border: 1px solid #e5e7eb; border-radius: 10px; background: #fff; color: var(--primary-red, #e53935); font-size: 13px; font-weight: 800; box-shadow: 0 3px 10px rgba(0,0,0,0.12); }
#menuList.hc-delivery .add-btn:has(> i.fa-plus)::before { content: "ADD"; letter-spacing: 0.04em; }
#menuList.hc-delivery .add-btn i { font-size: 11px; }
#menuList.hc-delivery .qty-control { min-width: 92px; height: 34px; justify-content: space-between; border-radius: 10px; box-shadow: 0 3px 10px rgba(0,0,0,0.12); }

/* Dark: the dish list in dark mode */
#menuList.hc-dark { background: #0f1115; border-radius: 24px 24px 0 0; padding-top: 14px; }
#menuList.hc-dark .category-header { background: #1a1d24; }
#menuList.hc-dark .category-header h3, #menuList.hc-dark .collapse-icon { color: #f3f4f6; }
#menuList.hc-dark .menu-item { border-bottom-color: #23272f; }
#menuList.hc-dark .menu-item-name { color: #f9fafb; }
#menuList.hc-dark .menu-item-desc { color: #9ca3af; }
#menuList.hc-dark .menu-item-variant { background: #2a1d1d; }
#menuList.hc-dark .menu-item-img { box-shadow: 0 6px 16px rgba(0,0,0,0.4); }
#menuList.hc-dark .mrp-price { border-color: #f3f4f6; background: #1a1d24; }
#menuList.hc-dark .mrp-now { background: #f3f4f6; color: #111827; }
#menuList.hc-dark .mrp-was { color: #9ca3af; }
/* Grid: 2 cards per row, photo on top */
#menuList.hc-grid [id^="catItems"] { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; padding: 4px 0 8px; }
#menuList.hc-grid .menu-item { flex-direction: column; gap: 0; padding: 0; border: 0; border-radius: 16px; background: #fff; box-shadow: 0 2px 10px rgba(0,0,0,0.06); overflow: hidden; }
#menuList.hc-grid .menu-item-img { width: 100%; height: auto; aspect-ratio: 5 / 4; border-radius: 0; }
#menuList.hc-grid .menu-item-content { padding: 9px 10px 10px; }
#menuList.hc-grid .menu-item-name { font-size: 13.5px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
#menuList.hc-grid .menu-item-desc { display: none; }
#menuList.hc-grid .menu-item-footer { margin-top: 8px; }
#menuList.hc-grid .menu-item-variant { display: none; }
/* Big photo: one large photo card per dish */
#menuList.hc-big [id^="catItems"] { display: flex; flex-direction: column; gap: 14px; padding: 4px 0 10px; }
#menuList.hc-big .menu-item { flex-direction: column; gap: 0; padding: 0; border: 0; border-radius: 20px; background: #fff; box-shadow: 0 6px 20px rgba(0,0,0,0.08); overflow: hidden; }
#menuList.hc-big .menu-item-img { width: 100%; height: auto; aspect-ratio: 16 / 9; border-radius: 0; }
#menuList.hc-big .menu-item-img img { transition: transform 0.5s ease; }
#menuList.hc-big .menu-item:hover .menu-item-img img { transform: scale(1.04); }
#menuList.hc-big .veg-icon { top: 10px; left: 10px; }
#menuList.hc-big .menu-item-content { padding: 12px 14px 14px; }
#menuList.hc-big .menu-item-name { font-size: 16px; font-weight: 700; }
#menuList.hc-big .menu-item-desc { font-size: 12px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
#menuList.hc-big .menu-item-footer { margin-top: 10px; }
#menuList.hc-big .menu-item-price { font-size: 16px; }
/* Compact: short rows for long menus */
#menuList.hc-compact .menu-item { gap: 10px; padding: 8px 0; align-items: center; }
#menuList.hc-compact .menu-item-img { width: 48px; height: 48px; border-radius: 10px; }
#menuList.hc-compact .veg-icon { top: 2px; left: 2px; width: 13px; height: 13px; }
#menuList.hc-compact .veg-icon svg { width: 11px; height: 11px; }
#menuList.hc-compact .menu-item-content { flex-direction: row; align-items: center; gap: 8px; }
#menuList.hc-compact .menu-item-name { flex: 1; min-width: 0; font-size: 13.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
#menuList.hc-compact .menu-item-desc, #menuList.hc-compact .menu-item-badges, #menuList.hc-compact .menu-item-variant { display: none; }
#menuList.hc-compact .menu-item-footer { margin-top: 0; gap: 10px; flex-shrink: 0; }
#menuList.hc-compact .menu-item-price { font-size: 13px; }
/* Carousel: each category scrolls sideways */
#menuList.hc-carousel [id^="catItems"] { display: flex; gap: 12px; overflow-x: auto; scroll-snap-type: x mandatory; padding: 4px 2px 12px; margin: 0 -16px; padding-left: 16px; padding-right: 16px; scrollbar-width: none; }
#menuList.hc-carousel [id^="catItems"]::-webkit-scrollbar { display: none; }
#menuList.hc-carousel .menu-item { flex: 0 0 150px; scroll-snap-align: start; flex-direction: column; gap: 0; padding: 0; border: 0; border-radius: 16px; background: #fff; box-shadow: 0 2px 10px rgba(0,0,0,0.07); overflow: hidden; }
#menuList.hc-carousel .menu-item-img { width: 100%; height: 120px; border-radius: 0; }
#menuList.hc-carousel .menu-item-content { padding: 8px 10px 10px; }
#menuList.hc-carousel .menu-item-name { font-size: 13px; line-height: 1.3; min-height: 2.6em; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
#menuList.hc-carousel .menu-item-desc, #menuList.hc-carousel .menu-item-variant, #menuList.hc-carousel .menu-item-badges { display: none; }
#menuList.hc-carousel .menu-item-footer { margin-top: 6px; }
@media (prefers-reduced-motion: reduce) { #menuList.hc-big .menu-item-img img { transition: none; } }
.menu-list { padding: 0 16px 100px; }

.category-header {
  display: flex; align-items: center; justify-content: space-between;
  padding: 10px 12px; border-radius: 12px;
  /* Automatic: very light shade of the ADD button colour, same as the Menu page heading */
  background: var(--cat-heading-bg, color-mix(in srgb, var(--bsl-add) 12%, #fff));
  margin-top: 8px;
}
.category-header h3 {
  font-size: 16px; font-weight: 600; color: #1a1b1f;
  display: flex; align-items: center; gap: 8px;
}
.category-header h3 .count-badge {
  font-size: 12px; color: var(--primary-red, #e17055); font-weight: 500;
}
.category-header .collapse-icon {
  color: #999; cursor: pointer; font-size: 14px;
}

.menu-item {
  display: flex; gap: 12px;
  padding: 10px 0; border-bottom: 1px solid #eee;
  align-items: stretch;
}
.menu-item-img {
  width: 80px; height: 80px; border-radius: 8px;
  overflow: hidden; position: relative; flex-shrink: 0;
}
.menu-item-img img {
  width: 100%; height: 100%; object-fit: cover;
}
.veg-icon {
  position: absolute; top: 4px; left: 4px;
  width: 16px; height: 16px; border-radius: 2px;
  background: #fff; display: flex; align-items: center; justify-content: center;
}
.veg-icon img { width: 14px; height: 14px; }

.menu-item-content { flex: 1; min-width: 0; display: flex; flex-direction: column; padding: 2px 0; }
.menu-item-name { font-size: 14px; font-weight: 600; color: #1a1b1f; }
.menu-item-desc { font-size: 11px; color: #777; margin-top: 2px; line-height: 1.4; }
.menu-item-price { font-size: 14px; font-weight: 600; color: #2d3436; margin-top: auto; }
.menu-item-footer { display: flex; align-items: center; justify-content: space-between; margin-top: auto; }
.menu-item-variant { font-size: 10px; color: var(--primary-red, #e17055); font-weight: 500; background: #fdf2f2; padding: 2px 8px; border-radius: 4px; }
.menu-item.oos { opacity: 0.55; pointer-events: none; }
.menu-item.oos .menu-item-img { filter: grayscale(1); }
.menu-item-oos-badge { font-size: 10px; font-weight: 600; color: #e74c3c; background: #fdecea; padding: 2px 8px; border-radius: 4px; display: inline-block; text-transform: uppercase; letter-spacing: 0.3px; }
.oos-btn { width: 32px; height: 32px; border-radius: 8px; border: none; background: #ccc; color: #999; font-size: 18px; cursor: not-allowed; display: flex; align-items: center; justify-content: center; }

.add-btn {
  width: 32px; height: 32px; border-radius: var(--btn-radius, 8px);
  border: none; cursor: pointer; display: flex; align-items: center; justify-content: center;
  background: var(--primary-yellow, #FFD100);
  color: #1a1b1f; font-size: 18px;
}
.qty-control {
  display: flex; align-items: center; gap: 0;
  background: var(--primary-yellow, #FFD100);
  border-radius: 8px; overflow: hidden;
}
.qty-control button {
  width: 30px; height: 32px; border: none;
  background: transparent; color: #1a1b1f;
  font-size: 16px; cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  font-family: var(--site-font);
}
.qty-control .qty-num {
  min-width: 24px; text-align: center;
  color: #fff; font-size: 14px; font-weight: 600;
}

.links-grid { padding: 0 16px; }
.links-grid h2 { font-size: 18px; font-weight: 600; margin: 20px 0 12px; color: #1a1b1f; }
.link-card {
  display: flex; align-items: center; gap: 12px;
  padding: 12px; border-radius: 12px;
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff; margin-bottom: 8px; cursor: pointer;
}
.link-card .link-icon { width: 36px; height: 36px; border-radius: 6px; overflow: hidden; }
.link-card .link-icon img { width: 100%; height: 100%; object-fit: cover; }
.link-icon-i { display: flex !important; align-items: center; justify-content: center; width: 100%; height: 100%; font-size: 18px; color: #fff !important; }
.link-card .link-name { flex: 1; font-size: 14px; font-weight: 500; }
.link-card .link-desc { font-size: 11px; opacity: 0.8; }

.follow-section {
  text-align: center;
  padding: 0 16px;
  margin-top: 20px;
}
.follow-label {
  font-size: 13px;
  color: #888;
  margin-bottom: 10px;
  font-weight: 500;
  letter-spacing: 0.3px;
  text-transform: uppercase;
}
.social-icons-row {
  display: flex;
  justify-content: center;
  gap: 12px;
  flex-wrap: wrap;
}
.social-icon-link {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 42px;
  height: 42px;
  border-radius: 50%;
  background: #f4f4f4;
  color: #555;
  text-decoration: none;
  font-size: 18px;
  transition: all 0.25s ease;
  box-shadow: 0 2px 6px rgba(0,0,0,0.06);
}
.social-icon-link:hover {
  transform: translateY(-3px) scale(1.08);
  box-shadow: 0 6px 16px rgba(0,0,0,0.12);
}
.social-icon-link:active {
  transform: translateY(-1px) scale(1.02);
}
.social-icon-link[title="Instagram"]:hover { background: #E4405F; color: #fff; }
.social-icon-link[title="Facebook"]:hover { background: #1877F2; color: #fff; }
.social-icon-link[title="Twitter / X"]:hover { background: #000; color: #fff; }
.social-icon-link[title="YouTube"]:hover { background: #FF0000; color: #fff; }
.social-icon-link[title="LinkedIn"]:hover { background: #0A66C2; color: #fff; }
.social-icons-row:empty { display: none; }

.share-section { padding: 0 16px; text-align: center; margin-top: 20px; }
.share-section h2 { font-size: 18px; font-weight: 600; margin-bottom: 12px; color: #1a1b1f; }
.share-section .qr-text { font-size: 13px; color: #555; margin-bottom: 12px; }
.qr-placeholder {
  width: 180px; height: 180px; margin: 0 auto;
  background: #f4f4f4; border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
  border: 2px dashed #ccc; position: relative;
}
.qr-placeholder canvas { width: 100%; height: 100%; }
.qr-center-logo {
  position: absolute; top: 50%; left: 50%;
  transform: translate(-50%, -50%);
  width: 50px; height: 50px; border-radius: 50%;
  background: #fff; overflow: hidden;
}
.qr-center-logo img { width: 100%; height: 100%; object-fit: cover; }
.share-btn {
  margin-top: 14px; padding: 10px 40px; border: none; border-radius: 8px;
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff; font-size: 14px; font-family: var(--site-font);
  cursor: pointer; font-weight: 500;
}

.footer-section {
  text-align: center;
  padding: 24px 16px 90px;
}
.footer-icons { display: flex; justify-content: center; gap: 16px; margin-bottom: 12px; }
.footer-icons a {
  display: flex; align-items: center; justify-content: center;
  width: 40px; height: 40px; border-radius: 50%;
  background: #f4f4f4;
}
.footer-icons a img { width: 24px; height: 24px; }
.footer-brand { font-size: 13px; color: #888; }
.footer-brand strong { color: #2d3436; }
.footer-links {
  display: flex; justify-content: center; flex-wrap: wrap; gap: 6px 12px;
  margin-top: 12px;
}
/* the padding is what makes an 11px link big enough to hit with a thumb; the negative margin
   hands the space back so the row of links looks exactly as it did */
.footer-links a { font-size: 11px; color: #888; text-decoration: none; padding: 7px 4px; margin: -7px -4px; }
.footer-links span { color: #ccc; }

.bottom-nav {
  position: fixed; bottom: 0; left: 50%; transform: translateX(-50%);
  width: 100%; max-width: 425px;
  background: #fff; border-top: 1px solid #e8e8e8;
  display: flex; align-items: center; justify-content: space-between; padding: 8px 12px 10px;
  z-index: 100;
  box-shadow: 0 -2px 10px rgba(0,0,0,0.05);
}
.nav-item {
  display: flex; flex-direction: column; align-items: center;
  gap: 2px; cursor: pointer; position: relative;
  border: none; background: none; font-family: var(--site-font);
}
.nav-item img { width: 30px; height: 30px; }
.nav-item span { font-size: 11px; color: #555; }
.nav-item.active span { color: #2d3436; font-weight: 600; }
.nav-icon { font-size: 24px; color: #888; display: block; margin: 0 auto; }
.nav-item.active .nav-icon { color: #2d3436; }
.cart-badge {
  position: absolute; top: -5px; right: 50%;
  transform: translateX(17px);
  background: #ff4444; color: #fff; font-size: 10px;
  width: 18px; height: 18px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-weight: 600;
}
.login-btn {
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff; border: none; border-radius: 8px;
  padding: 6px 14px; font-size: 11px; font-family: var(--site-font);
  cursor: pointer; font-weight: 500;
}

/* Order History styles */
.order-history-list { max-height: 350px; overflow-y: auto; }
.order-history-item {
  background: #fff; border: 2px solid #f0f0f0; border-radius: 12px;
  padding: 14px; margin-bottom: 10px;
}
.order-history-header { display: flex; justify-content: space-between; align-items: flex-start; }
.order-history-header strong { font-size: 13px; color: #2d3436; }
.order-history-items { margin-top: 8px; padding-top: 8px; border-top: 1px solid #eee; font-size: 12px; color: #666; }

.hidden { display: none !important; }

/* Order Type Switch Modal */
.order-type-modal {
  display: none;
  position: fixed;
  top: 0; left: 0; right: 0; bottom: 0;
  background: rgba(0,0,0,0.55);
  z-index: 5000;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.order-type-modal.active { display: flex; }
.order-type-modal-content {
  background: #fff;
  border-radius: 20px;
  max-width: 370px;
  width: 100%;
  box-shadow: 0 25px 60px rgba(0,0,0,0.3);
  overflow: hidden;
}
.order-type-modal-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 14px 18px;
  border-bottom: 1px solid #f0f0f0;
}
.order-type-modal-header h2 {
  font-size: 15px;
  font-weight: 600;
  color: #1a1b1f;
  margin: 0;
}
.order-type-close {
  width: 30px; height: 30px;
  border-radius: 8px;
  background: #1a1b1f;
  color: #fff;
  border: none;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  font-weight: 700;
  font-family: var(--site-font);
}
.order-type-modal-body {
  padding: 20px 18px 18px;
  text-align: center;
}
.order-type-graphic {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 2px;
  margin-bottom: 12px;
}
.order-type-modal-body h3 {
  font-size: 17px;
  font-weight: 700;
  color: #1a1b1f;
  margin: 0 0 3px;
}
.order-type-subheading {
  font-size: 12px;
  color: #999;
  margin: 0 0 16px;
}
.order-type-cards {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  margin-bottom: 16px;
}
.order-type-card {
  flex: 1;
  max-width: 125px;
  padding: 14px 10px;
  border-radius: 12px;
  text-align: center;
}
.order-type-card svg {
  display: block;
  margin: 0 auto 6px;
  width: 48px;
  height: 48px;
}
.order-type-card .card-label {
  display: block;
  font-size: 12px;
  font-weight: 600;
  color: #1a1b1f;
}
.card-takeaway { background: #f5f5f5; }
.card-delivery { background: #fce4ec; }
.card-dinein { background: #e8f5e9; }
.order-type-arrow {
  font-size: 22px;
  color: #1a1b1f;
  font-weight: 700;
  flex-shrink: 0;
}
.order-type-warning {
  font-size: 11.5px;
  color: #e53935;
  margin: 0 0 16px;
  line-height: 1.5;
}
.order-type-buttons {
  display: flex;
  gap: 10px;
}
.order-type-btn {
  flex: 1;
  padding: 11px;
  border-radius: 10px;
  font-size: 13px;
  font-weight: 600;
  border: none;
  cursor: pointer;
  font-family: var(--site-font);
  transition: all 0.2s;
}
.order-type-btn.btn-cancel {
  background: #fce4ec;
  color: #e53935;
}
.order-type-btn.btn-cancel:hover { background: #f8bbd0; }
.order-type-btn.btn-confirm {
  background: var(--dark-red, #d63031);
  color: #fff;
}
.order-type-btn.btn-confirm:hover { background: #c0392b; }

@media (max-width: 400px) {
  .order-type-card { max-width: 110px; padding: 10px 8px; }
  .order-type-card svg { width: 40px; height: 40px; }
  .order-type-modal-body h3 { font-size: 15px; }
}

.skeleton {
  background: linear-gradient(90deg, #f0f0f0 25%, #e0e0e0 50%, #f0f0f0 75%);
  background-size: 200% 100%;
  animation: shimmer 1.5s ease-in-out infinite;
  border-radius: 6px;
}
@keyframes shimmer {
  0% { background-position: 200% 0; }
  100% { background-position: -200% 0; }
}
.skel-cat-header { height: 20px; width: 120px; margin: 16px 0 12px; }
.skel-item { display: flex; gap: 12px; padding: 10px 0; align-items: center; border-bottom: 1px solid #eee; }
.skel-img { width: 80px; height: 80px; border-radius: 8px; flex-shrink: 0; }
.skel-text { flex: 1; display: flex; flex-direction: column; gap: 8px; }
.skel-title { height: 14px; width: 65%; }
.skel-desc { height: 10px; width: 90%; }
.skel-price { height: 14px; width: 25%; margin-top: 4px; }

/* Bottom Sheet Product Detail Modal */
.product-sheet-overlay {
  display: none;
  position: fixed;
  top: 0; left: 0; right: 0; bottom: 0;
  background: rgba(0,0,0,0.5);
  z-index: 6000;
  align-items: flex-end;
  justify-content: center;
}
.product-sheet-overlay.active {
  display: flex;
}
.product-sheet {
  background: #fff;
  width: 100%;
  max-width: 425px;
  max-height: 84vh; /* leaves room at the top */
  border-radius: 24px 24px 0 0;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  animation: sheetSlideUp 0.35s ease;
  position: relative;
}
@keyframes sheetSlideUp {
  from { transform: translateY(100%); }
  to { transform: translateY(0); }
}
.product-sheet-drag {
  width: 40px;
  height: 4px;
  background: #ddd;
  border-radius: 2px;
  margin: 8px auto;
  flex-shrink: 0;
}
.product-sheet-close {
  position: absolute;
  top: 12px;
  right: 12px;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: rgba(0,0,0,0.4);
  color: #fff;
  border: none;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  z-index: 10;
}
.product-sheet-img {
  width: 100%;
  height: 240px;
  object-fit: contain;
  background: #f5f5f5;
  flex-shrink: 0;
  display: block;
}
.product-sheet-body {
  padding: 16px 20px;
  overflow-y: auto;
  flex: 1;
}
.product-sheet-veg {
  width: 20px; height: 20px;
  border: 2px solid #2ecc40;
  border-radius: 4px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.product-sheet-veg-inner {
  width: 10px; height: 10px;
  background: #2ecc40;
  border-radius: 50%;
}
.product-sheet-name-row {
  display: flex;
  align-items: center;
  gap: 10px;
}
.product-sheet-name {
  font-size: 20px;
  font-weight: 700;
  color: #1a1b1f;
}
.product-sheet-price {
  font-size: 24px;
  font-weight: 800;
  color: #2d3436;
  margin: 10px 0 6px;
}
.product-sheet-desc {
  font-size: 13px;
  color: #666;
  line-height: 1.7;
  margin: 8px 0 16px;
}
.product-sheet-section-title {
  font-size: 11px;
  font-weight: 700;
  color: #999;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  margin-bottom: 10px;
}
.variant-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 20px;
}
.variant-chip {
  padding: 8px 18px;
  border-radius: 20px;
  border: 1.5px solid #ddd;
  background: #fff;
  font-size: 13px;
  font-weight: 500;
  color: #1a1b1f;
  cursor: pointer;
  transition: all 0.2s ease;
  font-family: var(--site-font);
}
.variant-chips.need-pick { animation: rgPickShake .4s; }
@keyframes rgPickShake { 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }
.variant-chip.selected {
  border-color: var(--primary-red, #2d3436);
  background: color-mix(in srgb, var(--primary-red, #2d3436) 10%, #fff);
  color: #2d3436;
  font-weight: 600;
  font-weight: 600;
  box-shadow: 0 2px 8px rgba(45,52,54,0.15);
}
.variant-chip.disabled { opacity: 0.4; cursor: not-allowed; background: #f5f5f5; }
.product-sheet-footer {
  padding: 12px 20px 20px;
  border-top: 1px solid #eee;
  flex-shrink: 0;
  position: sticky;
  bottom: 0;
  z-index: 5;
  background: #fff;
}
/* The whole sheet scrolls (photo, text, nutrition) so nothing is cut off */
#productSheetContent { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
#productSheetContent .product-sheet-body { overflow: visible; flex: none; }
.sheet-add-btn {
  width: 100%;
  padding: 14px;
  border: none;
  border-radius: 12px;
  background: var(--primary-yellow, #FFD100);
  color: #1a1b1f;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
  font-family: var(--site-font);
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  transition: opacity 0.2s;
}
.sheet-add-btn:active {
  opacity: 0.85;
}
.sheet-qty-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 16px;
}
.sheet-qty-btn {
  width: 40px;
  height: 40px;
  border-radius: 10px;
  border: none;
  background: linear-gradient(135deg, var(--primary-red, #e17055), var(--dark-red, #d63031));
  color: #fff;
  font-size: 20px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  font-family: var(--site-font);
}
.sheet-qty-btn:active {
  opacity: 0.8;
}
.sheet-qty-num {
  font-size: 22px;
  font-weight: 700;
  color: #1a1b1f;
  min-width: 40px;
  text-align: center;
}
.no-scroll {
  overflow: hidden !important;
}

/* Closed overlay */
.closed-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: rgba(0,0,0,0.65);
  z-index: 9999;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
}
.closed-overlay-inner {
  background: #fff;
  border-radius: 24px;
  max-width: 360px;
  width: 100%;
  padding: 40px 28px 32px;
  text-align: center;
  animation: fadeIn 0.3s ease;
}
.closed-overlay-inner .closed-icon {
  font-size: 64px;
  margin-bottom: 12px;
  display: block;
}
.closed-overlay-inner h2 {
  font-size: 22px;
  font-weight: 700;
  color: #1a1b1f;
  margin: 0 0 6px;
}
.closed-overlay-inner p {
  font-size: 14px;
  color: #666;
  margin: 0 0 24px;
  line-height: 1.6;
}
.closed-overlay-inner button {
  padding: 12px 36px;
  border: none;
  border-radius: 12px;
  background: #2d3436;
  color: #fff;
  font-size: 15px;
  font-weight: 600;
  cursor: pointer;
  font-family: var(--site-font);
  transition: opacity 0.2s;
}
.closed-overlay-inner button:hover { opacity: 0.9; }
.closed-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: #fee2e2;
  color: #dc2626;
  padding: 4px 12px;
  border-radius: 20px;
  font-size: 13px;
  font-weight: 600;
  margin-top: 8px;
}

@media (max-width: 425px) {
  .product-sheet { max-height: 86vh; border-radius: 20px 20px 0 0; }
  .product-sheet-img { height: 200px; }
  .product-sheet-body { padding: 14px 16px; }
  .product-sheet-name { font-size: 18px; }
  .product-sheet-price { font-size: 20px; }
}
</style>
<script>
window.websiteRestaurantId = <?php echo json_encode($restaurant_id ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.websiteRestaurantSlug = <?php echo json_encode($restaurant_slug ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.websitePageBase = <?php echo json_encode($rg_page_base ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>; // a brand outlet's address (config/brand.php)
window.globalCurrencySymbol = <?php echo json_encode($currency_symbol ?? '₹', JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
window.restaurantCountry = <?php echo json_encode($country ?? 'India', JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
window.restaurantDialCode = <?php echo json_encode($phone_dial_code ?? '+91', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantPhoneMin = <?php echo json_encode((int)($phone_min_digits ?? 10), JSON_HEX_TAG); ?>;
window.restaurantPhoneMax = <?php echo json_encode((int)($phone_max_digits ?? 10), JSON_HEX_TAG); ?>;
window.restaurantName = <?php echo json_encode($restaurant_name ?? 'Restaurant', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantLogo = <?php echo json_encode($restaurant_logo, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantPhone = <?php echo json_encode($restaurant_phone ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantEmail = <?php echo json_encode($restaurant_email ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantAddress = <?php echo json_encode($restaurant_address ?? '', JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.restaurantOpen = <?php echo json_encode($restaurant_open, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.openingHours = <?php echo json_encode($opening_hours ? json_decode($opening_hours, true) : null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
window.minimumOrderValue = <?php echo json_encode((float)$minimum_order_value, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.packagingCharge = <?php echo json_encode((float)$packaging_charge, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.showInstallApp = <?php echo json_encode($show_install_app, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.enableGst = <?php echo json_encode($enable_gst ?? 1, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.backgroundTheme = <?php echo json_encode($background_theme, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
window.restaurantTimezoneOffset = <?php echo json_encode($timezone_offset_minutes ?? 330, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
window.enableDelivery = <?php echo json_encode((int)$enable_delivery, JSON_HEX_TAG); ?>;
window.enableTakeaway = <?php echo json_encode((int)$enable_takeaway, JSON_HEX_TAG); ?>;
window.enableDinein = <?php echo json_encode((int)$enable_dinein, JSON_HEX_TAG); ?>;
window.socialLinks = {
  instagram: <?php echo json_encode($instagram_link, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
  facebook: <?php echo json_encode($facebook_link, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
  twitter: <?php echo json_encode($twitter_link, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
  youtube: <?php echo json_encode($youtube_link, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
  linkedin: <?php echo json_encode($linkedin_link, JSON_HEX_TAG | JSON_HEX_AMP); ?>
};
</script>
<script src="rg-notify.js?v=<?php echo @filemtime(__DIR__ . '/rg-notify.js'); ?>" defer></script>
<script>document.documentElement.style.setProperty('--rgn-bottom-m', 'calc(84px + env(safe-area-inset-bottom))'); document.addEventListener('DOMContentLoaded', function () { if (window.RGNotify) RGNotify.setup({ toast: 'web' }); });</script>
</head>
<body>
<?php if (!empty($rg_brand_ctx)) echo brandSwitcherBar($rg_brand_ctx); // a brand outlet: "Change outlet" (website/brand_router.php) ?>
<div class="phone-frame">

  <div class="theme-bg<?php echo $header_style === 'minimal' ? ' header-minimal' : ''; echo $hx_style ? ' hx hx-' . $hx_style : ''; echo !empty($hx_story_photos) ? ' has-slides' : ''; echo in_array($hx_style, THEME_HEADER_LIGHT_STYLES, true) ? ' hx-light' : ''; ?>" id="homeSection" style="<?php
    if ($header_style !== 'minimal' && !in_array($hx_style, THEME_HEADER_NO_PHOTO_STYLES, true)) {
      // --hx-photo: the same photo for headers that draw it inside a shape (Split, Arch, Stack)
      echo $background_theme ? 'background-image: url(' . htmlspecialchars($background_theme, ENT_QUOTES, 'UTF-8') . '); --hx-photo: url(' . htmlspecialchars($background_theme, ENT_QUOTES, 'UTF-8') . ');' : 'background: linear-gradient(135deg, #2d3436, #636e72);';
    }
  ?>">
    <div class="top-bar">
      <div style="position:relative">
        <button class="more-btn" aria-label="More options" title="More options" onclick="toggleDropdown()"><i class="fa fa-ellipsis-v"></i></button>
        <div class="more-dropdown" id="moreDropdown">
          <?php require_once __DIR__ . '/../config/restaurant_contact.php'; $rgPhones = rgPhones($restaurant_phone ?? '', $restaurant_phone_2 ?? ''); ?>
          <a onclick="closeDropdown();window.location.href='tel:<?php echo htmlspecialchars($rgPhones[0] ?? '', ENT_QUOTES, 'UTF-8'); ?>'"><i class="fa fa-phone"></i> Call</a>
          <?php if (count($rgPhones) > 1): ?>
          <a onclick="closeDropdown();window.location.href='tel:<?php echo htmlspecialchars($rgPhones[1], ENT_QUOTES, 'UTF-8'); ?>'"><i class="fa fa-phone"></i> Call <?php echo htmlspecialchars($rgPhones[1], ENT_QUOTES, 'UTF-8'); ?></a>
          <?php endif; ?>
          <a onclick="closeDropdown();window.location.href='mailto:<?php echo htmlspecialchars($restaurant_email ?? '', ENT_QUOTES, 'UTF-8'); ?>'"><i class="fa fa-envelope"></i> Email</a>
          <div class="divider"></div>
          <a onclick="closeDropdown();scrollToSection('homeSection',document.querySelector('.nav-item'))"><i class="fa fa-home"></i> Home</a>
          <a onclick="closeDropdown();scrollToSection('socialSection',document.querySelector('.nav-item'))"><i class="fa fa-share-alt"></i> Social</a>
          <a onclick="closeDropdown();window.location.href='<?php echo restaurantPageUrl('about'); ?>'"><i class="fa fa-info-circle"></i> About Us</a>
          <a onclick="closeDropdown();window.location.href='<?php echo restaurantPageUrl('contact'); ?>'"><i class="fa fa-address-card"></i> Contact Us</a>
          <div class="divider"></div>
          <?php if ($show_install_app): ?><a onclick="closeDropdown();promptInstall()" id="installDropdownLink" style="display:none"><i class="fa fa-download"></i> Install App</a><?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($hx_story_photos): ?>
    <div class="hx-story-slides" aria-hidden="true"><?php foreach ($hx_story_photos as $i => $u): ?><img src="<?php echo htmlspecialchars($u, ENT_QUOTES, 'UTF-8'); ?>" alt=""<?php echo $i ? ' loading="lazy"' : ' class="on"'; ?>><?php endforeach; ?></div>
    <div class="hx-story-bars" aria-hidden="true"><?php foreach ($hx_story_photos as $i => $u): ?><i<?php echo $i ? '' : ' class="on"'; ?>><b></b></i><?php endforeach; ?></div>
    <?php endif; ?>
    <div class="hero-card">
    <div class="profile-section">
      <div class="profile-img-wrap<?php echo ($logo_shape ?? 'circle') === 'square' ? ' logo-square' : ''; ?>" style="width:<?php echo $logo_size ?? 90; ?>px;height:<?php echo $logo_size ?? 90; ?>px">
        <img src="<?php echo htmlspecialchars($restaurant_logo_img ?? $local_placeholder_svg, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($restaurant_name ?? 'Restaurant', ENT_QUOTES, 'UTF-8'); ?>">
      </div>
    </div>

    <h2 class="rest-name" id="restaurantNameHeader">
      <span class="rest-name-text"><?php echo htmlspecialchars($restaurant_name ?? 'Dvani Cafe & Grill', ENT_QUOTES, 'UTF-8'); ?></span>
      <span class="verify-icon"><i class="fa fa-check-circle" style="color:#2196F3;font-size:18px;vertical-align:middle"></i></span>
      <span class="open-icon" id="openStatusIcon"><?php if ($restaurant_open): ?><i class="fa fa-store-alt" style="color:#4CAF50;font-size:20px;vertical-align:middle"></i><?php else: ?><span class="closed-badge"><i class="fa fa-clock"></i> Closed</span><?php endif; ?></span>
    </h2>

    <div class="loc-container">
      <p class="location-txt"><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($restaurant_address ?? 'Address not set', ENT_QUOTES, 'UTF-8'); ?></p>
    </div>

<div class="bio-container">
  <p class="bio-web"><?php
    $desc = htmlspecialchars($restaurant_description ?? 'Serving handcrafted pizzas, delicious pastas, gourmet burgers, tasty starters, and refreshing beverages.', ENT_QUOTES, 'UTF-8');
    $descFmt = $restaurant_description_format ?? 'paragraph';
    echo $descFmt === 'br' ? nl2br($desc) : $desc;
  ?></p>
</div>
    <?php echo $hx_meta_html; ?>
    </div><!-- /.hero-card -->

  </div>

  <div class="grid-btn-rapper">
    <div class="gradient-search-container">
      <input type="text" class="gradient-search-input" id="searchInput" placeholder="Search your favorite food fast ⚡">
      <button type="button" class="gradient-search-button" aria-label="Search the menu" title="Search the menu"><i class="fa-solid fa-magnifying-glass"></i></button>
    </div>
  </div>

  <!-- Banners: Home page — top (Website Appearance > Banner Images) -->
  <?php $bannerPlaces = (function_exists('getConnection') && !empty($restaurant_id)) ? websiteBannerPlacements(getConnection(), $restaurant_id) : []; echo websiteBannerSlot('home_top', $bannerPlaces); ?>

  <div class="order-tabs" id="menuSection">
    <?php if ($enable_delivery): ?><button class="order-tab <?php echo $enable_delivery ? 'active' : ''; ?>" onclick="switchOrder(this, 'delivery')">🛵 Delivery</button><?php endif; ?>
    <?php if ($enable_takeaway): ?><button class="order-tab <?php echo !$enable_delivery && $enable_takeaway ? 'active' : ''; ?>" onclick="switchOrder(this, 'takeaway')">🥡 Take Away</button><?php endif; ?>
    <?php if ($enable_dinein): ?><button class="order-tab <?php echo !$enable_delivery && !$enable_takeaway && $enable_dinein ? 'active' : ''; ?>" onclick="switchOrder(this, 'dinein')">🍽️ Dine In</button><?php endif; ?>
  </div>

<?php
  // No live coupon at all (looser than api/get_coupons.php, so a real one is never left out): no carousel,
  // instead of a placeholder that collapses after the page has drawn and moves everything below it up
  $hasCoupons = true;
  if (function_exists('getConnection') && $restaurant_id) {
      try {
          $cq = getConnection()->prepare("SELECT 1 FROM coupons WHERE restaurant_id = ? AND is_active = 1
              AND (valid_from IS NULL OR valid_from <= CURDATE() + INTERVAL 1 DAY) AND (valid_until IS NULL OR valid_until >= CURDATE() - INTERVAL 1 DAY)
              AND (max_uses = 0 OR current_uses < max_uses) LIMIT 1");
          $cq->execute([$restaurant_id]);
          $hasCoupons = (bool)$cq->fetchColumn();
      } catch (Throwable $e) { $hasCoupons = true; }
  }
  if ($hasCoupons): ?>
  <div class="coupon-carousel" id="couponCarousel" aria-label="Offers">
    <div class="coupon-carousel-inner" id="couponCarouselInner">
      <div class="skeleton" style="flex:0 0 90%;height:108px;border-radius:14px;scroll-snap-align:start"></div>
      <div class="skeleton" style="flex:0 0 90%;height:108px;border-radius:14px;scroll-snap-align:start"></div>
    </div>
    <div class="coupon-dots" id="couponDots"></div>
  </div>
  <?php endif; ?>

  <!-- Today's Special (Offers > Today's Special) -->
  <section class="tds" id="todaySpecial" hidden aria-label="Today's special"></section>

  <section class="bsl" id="bestsellersSection" aria-labelledby="bestsellersTitle" hidden
           data-enabled="<?php echo $bestseller_style['show_section'] ? '1' : '0'; ?>"
           data-add-anim="<?php echo htmlspecialchars($bestseller_style['add_animation'], ENT_QUOTES, 'UTF-8'); ?>"
           data-add-style="<?php echo htmlspecialchars($bestseller_style['add_style'], ENT_QUOTES, 'UTF-8'); ?>"
           data-add-plus="<?php echo $bestseller_style['add_plus'] ? '1' : '0'; ?>"
           data-price-style="<?php echo htmlspecialchars($bestseller_style['price_style'], ENT_QUOTES, 'UTF-8'); ?>"
           data-show-rating="<?php echo $bestseller_style['show_rating'] ? '1' : '0'; ?>"
           data-show-offer="<?php echo $bestseller_style['show_offer'] ? '1' : '0'; ?>">
    <div class="bsl-head">
      <div class="bsl-eyebrow"><?php echo htmlspecialchars($bestseller_style['eyebrow'], ENT_QUOTES, 'UTF-8'); ?></div>
      <div class="bsl-title-row"><h3 class="bsl-title" id="bestsellersTitle"><?php echo htmlspecialchars($bestseller_style['title'], ENT_QUOTES, 'UTF-8'); ?></h3></div>
      <span class="bsl-swipe" aria-hidden="true">Swipe <i class="fa fa-arrow-right"></i></span>
    </div>
    <div class="bsl-viewport" id="bestsellersViewport">
      <div class="bsl-track" id="bestsellersTrack"></div>
      <div class="bsl-nav">
        <button type="button" class="bsl-arrow bsl-prev" id="bestsellersPrev" aria-label="Previous bestsellers"><i class="fa fa-chevron-left"></i></button>
        <button type="button" class="bsl-arrow bsl-next" id="bestsellersNext" aria-label="More bestsellers"><i class="fa fa-chevron-right"></i></button>
      </div>
    </div>
  </section>

  <!-- Combos & Deals (rg-combos.js; dashboard: Offers › Combos & Deals) -->
  <?php require_once __DIR__ . '/../config/combo_helpers.php'; echo websiteCombosMount(function_exists('getConnection') ? getConnection() : null, (string)($restaurant_id ?? ''), 'home'); ?>

  <!-- Banners: Home page — above the menu -->
  <?php echo websiteBannerSlot('home_menu', $bannerPlaces); ?>
  <div class="menu-list<?php echo ($home_card_style ?? 'classic') !== 'classic' ? ' hc-' . htmlspecialchars($home_card_style, ENT_QUOTES, 'UTF-8') : ''; ?>" id="menuList" data-price-style="<?php echo htmlspecialchars($bestseller_style['price_style'], ENT_QUOTES, 'UTF-8'); ?>">
    <div class="skel-cat-header skeleton"></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
    <div class="skel-cat-header skeleton"></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
    <div class="skel-item"><div class="skel-img skeleton"></div><div class="skel-text"><div class="skel-title skeleton"></div><div class="skel-desc skeleton"></div><div class="skel-price skeleton"></div></div></div>
  </div>

  <div class="links-grid" id="socialSection">
    <h2>Social</h2>
    <?php if ($show_install_app): ?><div class="link-card" id="installCardLink" onclick="promptInstall()" style="display:none">
      <div class="link-icon" style="background:var(--primary-red, #e17055)"><i class="fa fa-download link-icon-i"></i></div>
      <div><div class="link-name">Install App</div><div class="link-desc">Add to your home screen</div></div>
    </div><?php endif; ?>
    <div class="link-card" onclick="window.location.href='<?php echo restaurantPageUrl('about'); ?>'">
      <div class="link-icon" style="background:var(--dark-red, #d63031)"><i class="fa fa-info link-icon-i"></i></div>
      <div><div class="link-name">About Us</div><div class="link-desc">Our story & values</div></div>
    </div>

    <div class="link-card" onclick="window.location.href='mailto:<?php echo htmlspecialchars($restaurant_email ?? '', ENT_QUOTES, 'UTF-8'); ?>'">
      <div class="link-icon" style="background:#3b82f6"><i class="fa fa-envelope link-icon-i"></i></div>
      <div><div class="link-name">Email</div><div class="link-desc"><?php echo htmlspecialchars($restaurant_email ?? 'Send us an email', ENT_QUOTES, 'UTF-8'); ?></div></div>
    </div>
    <div class="link-card" onclick="window.location.href='tel:<?php echo htmlspecialchars($rgPhones[0] ?? '', ENT_QUOTES, 'UTF-8'); ?>'">
      <div class="link-icon" style="background:#10b981"><i class="fa fa-phone link-icon-i"></i></div>
      <div><div class="link-name">Call</div><div class="link-desc"><?php echo $rgPhones ? htmlspecialchars(implode(' · ', $rgPhones), ENT_QUOTES, 'UTF-8') : 'Tap to call'; ?></div></div>
    </div>
    <div class="link-card" onclick="showQR()">
      <div class="link-icon" style="background:#8b5cf6"><i class="fa fa-qrcode link-icon-i"></i></div>
      <div><div class="link-name">QR</div><div class="link-desc">My QR</div></div>
    </div>
    <div class="link-card" onclick="window.location.href='<?php echo restaurantPageUrl('contact'); ?>'">
      <div class="link-icon" style="background:#f59e0b"><i class="fa fa-address-card link-icon-i"></i></div>
      <div><div class="link-name">Contact Us</div><div class="link-desc">Get in touch</div></div>
    </div>
  </div>

  <?php if ($instagram_link || $facebook_link || $twitter_link || $youtube_link || $linkedin_link): ?>
  <div class="follow-section" id="followSection">
    <p class="follow-label">Follow us on</p>
    <div class="social-icons-row" id="socialIconsRow">
      <?php if ($instagram_link): ?>
      <a href="<?php echo htmlspecialchars($instagram_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="social-icon-link" title="Instagram">
        <i class="fab fa-instagram"></i>
      </a>
      <?php endif; ?>
      <?php if ($facebook_link): ?>
      <a href="<?php echo htmlspecialchars($facebook_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="social-icon-link" title="Facebook">
        <i class="fab fa-facebook"></i>
      </a>
      <?php endif; ?>
      <?php if ($twitter_link): ?>
      <a href="<?php echo htmlspecialchars($twitter_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="social-icon-link" title="Twitter / X">
        <i class="fab fa-x-twitter"></i>
      </a>
      <?php endif; ?>
      <?php if ($youtube_link): ?>
      <a href="<?php echo htmlspecialchars($youtube_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="social-icon-link" title="YouTube">
        <i class="fab fa-youtube"></i>
      </a>
      <?php endif; ?>
      <?php if ($linkedin_link): ?>
      <a href="<?php echo htmlspecialchars($linkedin_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="social-icon-link" title="LinkedIn">
        <i class="fab fa-linkedin"></i>
      </a>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="share-section">
    <h2>Share</h2>
    <p class="qr-text">Scan below QR to open profile</p>
    <div class="qr-placeholder">
      <canvas id="qrCanvas" width="180" height="180"></canvas>
      <div class="qr-center-logo">
        <img src="<?php echo htmlspecialchars($restaurant_logo_img ?? $local_placeholder_svg, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo">
      </div>
    </div>
    <button class="share-btn" onclick="shareProfile()">Share</button>
  </div>

  <div id="cartSection" style="padding:0 16px;display:none">
    <h2 style="font-size:18px;font-weight:600;margin:20px 0;color:#1a1b1f">Cart</h2>
    <p style="text-align:center;color:#999;padding:40px 0">Your cart is empty</p>
  </div>

  <div class="footer-section">
    <div class="footer-links">
      <a href="<?php echo restaurantPageUrl('privacy-policy'); ?>">Privacy Policy</a>
      <span>|</span>
      <a href="<?php echo restaurantPageUrl('terms-of-service'); ?>">Terms of Service</a>
      <span>|</span>
      <a href="<?php echo restaurantPageUrl('refund-policy'); ?>">Refund Policy</a>
      <span>|</span>
      <a href="<?php echo restaurantPageUrl('shipping-policy'); ?>">Shipping Policy</a>
      <span>|</span>
      <a href="<?php echo restaurantPageUrl('cookie-policy'); ?>">Cookie Policy</a>
    </div>
    <div class="footer-brand">&copy; <?php echo date('Y'); ?> <strong><?php echo htmlspecialchars($restaurant_name ?? 'Restaurant', ENT_QUOTES, 'UTF-8'); ?></strong>. All rights reserved.</div>
  </div>

  <div style="height:80px"></div>

  <?php
  require_once __DIR__ . '/../config/meal_subscription_schema.php';
  $indexNavShowPlans = isset($conn, $restaurant_id) && mealSubscriptionsFeatureEnabled($conn, $restaurant_id);
  require_once __DIR__ . '/../config/reservation_helpers.php';
  $indexNavShowReservations = isset($conn, $restaurant_id) && reservationsFeatureEnabled($conn, $restaurant_id);
  require_once __DIR__ . '/../config/rooms.php';
  $indexNavShowRooms = isset($conn, $restaurant_id) && roomsFeatureEnabled($conn, $restaurant_id);
  ?>
  <?php
  // Same approach as bottom_nav.php: capture each item as a string so
  // "Install App" (when on) can be spliced into the middle of the row
  // instead of always sitting right after Menu.
  ob_start(); ?>
    <div class="nav-item active" onclick="scrollToSection('homeSection', this)">
      <?php echo renderNavIconTag('home', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="home"><?php echo htmlspecialchars($navLabels['home'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavHomeHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" onclick="window.location.href='<?php echo restaurantPageUrl('menu'); ?>'">
      <?php echo renderNavIconTag('menu', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="menu"><?php echo htmlspecialchars($navLabels['menu'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavMenuHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" onclick="scrollToSection('socialSection', this)">
      <?php echo renderNavIconTag('social', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="social"><?php echo htmlspecialchars($navLabels['social'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavSocialHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" id="installNavBtn" onclick="promptInstall()">
      <?php echo renderNavIconTag('install', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="install"><?php echo htmlspecialchars($navLabels['install'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavInstallHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" onclick="window.location.href='<?php echo restaurantPageUrl('plans'); ?>'">
      <?php echo renderNavIconTag('plans', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="plans"><?php echo htmlspecialchars($navLabels['plans'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavPlansHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" onclick="window.location.href='<?php echo restaurantPageUrl('reservations'); ?>'">
      <?php echo renderNavIconTag('reservations', array_merge($navIcons, ['reservations' => 'calendar-check']), $navIconOverrides); ?>
      <span data-nav-label="reservations"><?php echo htmlspecialchars($navLabels['reservations'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavReservationsHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" onclick="window.location.href='<?php echo restaurantPageUrl('rooms'); ?>'">
      <?php echo !empty($navIconOverrides['rooms']) ? renderNavIconTag('rooms', $navIcons, $navIconOverrides) : '<i class="fa fa-bed nav-icon" data-nav-slot="rooms"></i>'; ?>
      <span data-nav-label="rooms"><?php echo htmlspecialchars($navLabels['rooms'] ?? 'Rooms', ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
  <?php $indexNavRoomsHtml = ob_get_clean();

  ob_start(); ?>
    <div class="nav-item" id="navCartItem" onclick="window.location.href='<?php echo restaurantPageUrl('cart'); ?>'">
      <?php echo renderNavIconTag('cart', $navIcons, $navIconOverrides); ?>
      <span data-nav-label="cart"><?php echo htmlspecialchars($navLabels['cart'], ENT_QUOTES, 'UTF-8'); ?></span>
      <div class="cart-badge">0</div>
    </div>
  <?php $indexNavCartHtml = ob_get_clean();

  if (!empty($show_install_app)) {
      $indexOtherItems = [$indexNavHomeHtml, $indexNavMenuHtml];
      if ($indexNavShowPlans) $indexOtherItems[] = $indexNavPlansHtml;
      if ($indexNavShowReservations) $indexOtherItems[] = $indexNavReservationsHtml;
      if ($indexNavShowRooms) $indexOtherItems[] = $indexNavRoomsHtml;
      $indexOtherItems[] = $indexNavCartHtml;
      array_splice($indexOtherItems, (int) ceil(count($indexOtherItems) / 2), 0, [$indexNavInstallHtml]);
      $indexNavItemsHtml = implode('', $indexOtherItems);
  } else {
      $indexNavItemsHtml = $indexNavHomeHtml . $indexNavMenuHtml . $indexNavSocialHtml
          . ($indexNavShowPlans ? $indexNavPlansHtml : '')
          . ($indexNavShowReservations ? $indexNavReservationsHtml : '')
          . ($indexNavShowRooms ? $indexNavRoomsHtml : '')
          . $indexNavCartHtml;
  }
  ?>
  <div class="bottom-nav bn-<?php echo in_array($nav_bar_style ?? 'classic', THEME_NAV_BAR_STYLES, true) ? $nav_bar_style : 'classic'; ?>">
    <?php echo $indexNavItemsHtml; ?>
    <button class="login-btn" onclick="window.location.href='<?php echo restaurantPageUrl('profile'); ?>'" title="<?php echo htmlspecialchars($navLabels['profile'], ENT_QUOTES, 'UTF-8'); ?>" style="font-size:16px;padding:6px 10px;"><?php echo renderNavIconTag('profile', $navIcons, $navIconOverrides, false); ?></button>
  </div>
  <!-- what's in the cart, after something is added (the Menu page has the same bar) -->
  <a class="home-cart-bar" id="homeCartBar" href="<?php echo htmlspecialchars(restaurantPageUrl('cart'), ENT_QUOTES, 'UTF-8'); ?>" hidden>
    <span class="hcb-label" id="homeCartBarLabel"></span>
    <span class="hcb-btn">View Cart <i class="fa fa-arrow-right"></i></span>
  </a>
  <style>
  .home-cart-bar { position: fixed; left: 50%; transform: translateX(-50%); bottom: calc(74px + env(safe-area-inset-bottom, 0px)); z-index: 99;
    width: calc(100% - 24px); max-width: 401px; box-sizing: border-box; display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 9px 9px 9px 16px; border-radius: 14px; text-decoration: none; color: #fff;
    background: linear-gradient(135deg, var(--checkout-color, var(--primary-red, #7f1d1d)), var(--checkout-color-dark, var(--checkout-color, var(--primary-red, #5f1414))));
    box-shadow: 0 10px 24px rgba(0,0,0,.18); animation: hcbIn .3s cubic-bezier(.22,1,.36,1); }
  .home-cart-bar[hidden] { display: none; }
  @keyframes hcbIn { from { transform: translate(-50%, 18px); opacity: 0; } to { transform: translate(-50%, 0); opacity: 1; } }
  .home-cart-bar .hcb-label { font-weight: 700; font-size: 14px; white-space: nowrap; }
  .home-cart-bar .hcb-btn { background: #fff; color: var(--checkout-color, var(--primary-red, #7f1d1d)); font-weight: 800; font-size: 13.5px; border-radius: 10px; padding: 9px 13px; white-space: nowrap; display: flex; align-items: center; gap: 7px; }
  body.has-home-cart-bar { padding-bottom: 64px; }
  </style>
</div>
<?php require __DIR__ . '/bottom_nav_styles.php'; ?>
<style>
/* Draws the eye to "Install App" without using color — bigger icon, bolder
   label, and a slow, gentle scale pulse. */
#installNavBtn .nav-icon { font-size: 30px; }
#installNavBtn span { font-weight: 700; font-size: 12px; }
#installNavBtn { animation: installNavPulse 2.2s ease-in-out infinite; }
@keyframes installNavPulse {
  0%, 100% { transform: scale(1); }
  50% { transform: scale(1.12); }
}
</style>

<!-- Order Type Switch Modal -->
<div class="order-type-modal" id="orderTypeModal">
  <div class="order-type-modal-content">
    <div class="order-type-modal-header">
      <h2>Select Order Type</h2>
      <button class="order-type-close" onclick="closeOrderTypeModal()">&#10005;</button>
    </div>
    <div class="order-type-modal-body">
      <div class="order-type-graphic">
        <svg width="130" height="32" viewBox="0 0 130 32">
          <path d="M12 26 L18 6 L24 26 Z" fill="#FF6B35" opacity=".85"/>
          <path d="M18 6 Q16 2 14 0" stroke="#4CAF50" stroke-width="2" fill="none" stroke-linecap="round"/>
          <path d="M18 6 Q20 2 22 0" stroke="#4CAF50" stroke-width="2" fill="none" stroke-linecap="round"/>
          <circle cx="46" cy="20" r="7" fill="#FF4081" opacity=".85"/>
          <path d="M46 13 Q45 8 46 4" stroke="#4CAF50" stroke-width="1.5" fill="none" stroke-linecap="round"/>
          <path d="M46 13 Q47 8 46 4" stroke="#4CAF50" stroke-width="1.5" fill="none" stroke-linecap="round"/>
          <path d="M43 13 Q42 10 41 7" stroke="#4CAF50" stroke-width="1.5" fill="none" stroke-linecap="round"/>
          <circle cx="76" cy="20" r="7" fill="#FFD600" opacity=".85"/>
          <circle cx="76" cy="20" r="4" fill="none" stroke="#F9A825" stroke-width=".8"/>
          <line x1="76" y1="13" x2="76" y2="27" stroke="#F9A825" stroke-width=".8"/>
          <line x1="69" y1="20" x2="83" y2="20" stroke="#F9A825" stroke-width=".8"/>
          <path d="M108 20 C108 14 103 12 101 14 C99 12 94 14 94 20 C94 25 101 28 101 28 C101 28 108 25 108 20 Z" fill="#e53935" opacity=".85"/>
        </svg>
      </div>
      <h3>Confirm Order Type Change</h3>
      <p class="order-type-subheading">You're switching your order from</p>
      <div class="order-type-cards">
        <div class="order-type-card" id="fromCard"></div>
        <div class="order-type-arrow">&#8594;</div>
        <div class="order-type-card" id="toCard"></div>
      </div>
      <p class="order-type-warning">This may affect delivery charges, availability, or applied offers. Please confirm to continue.</p>
      <div class="order-type-buttons">
        <button class="order-type-btn btn-cancel" onclick="closeOrderTypeModal()">Cancel</button>
        <button class="order-type-btn btn-confirm" onclick="confirmOrderSwitch()">Yes, Switch</button>
      </div>
    </div>
  </div>
</div>

<!-- Product Detail Bottom Sheet -->
<div class="product-sheet-overlay" id="productSheetOverlay" onclick="closeProductSheet(event)">
  <div class="product-sheet" id="productSheet" onclick="event.stopPropagation()">
    <div class="product-sheet-drag"></div>
    <button class="product-sheet-close" onclick="closeProductSheet()"><i class="fa fa-times"></i></button>
    <div id="productSheetContent"></div>
  </div>
</div>

<!-- async: the QR library must not hold up DOMContentLoaded (which starts the
     menu fetch); generateQR() is guarded and re-runs once the library arrives -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrious/4.0.2/qrious.min.js" async onload="if (typeof generateQR === 'function') generateQR();"></script>
<script>
let cartItems = {};
let menus = [];
let menuItems = [];
let menuCategories = [];

const API_BASE = 'api.php';

function apiUrl(action, extra) {
  let p = API_BASE + '?action=' + action + '&restaurant_id=' + encodeURIComponent(window.websiteRestaurantId || 'RES001');
  if (extra) p += '&' + extra;
  return p;
}

// Menu list price pill (see .mrp-price): current price, plus the
// struck regular price when the dish has an offer. "₹224", not "₹224.00".
function mrpPriceHtml(now, was) {
  var f = function(n) { return formatPrice(n).replace(/\.00$/, ''); };
  return '<span class="mrp-price' + (was ? ' has-mrp' : '') + '"><span class="mrp-now">' + f(now) + '</span>' +
    (was ? '<span class="mrp-was"><s>' + f(was) + '</s></span>' : '') + '</span>';
}

function getImageUrl(img, w) {   // w: width of the small copy image.php makes (96, 200, 400, 800)
  if (!img || img === '' || img === 'no-image') return 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22150%22 height=%22150%22 viewBox=%220 0 150 150%22%3E%3Crect width=%22100%25%22 height=%22100%25%22 fill=%22%23f0f0f0%22/%3E%3Ctext x=%2250%25%22 y=%2250%25%22 font-family=%22Arial%22 font-size=%2212%22 fill=%22%23999%22 text-anchor=%22middle%22 dy=%22.3em%22%3ENo Image%3C/text%3E%3C/svg%3E';
  if (img.indexOf('http://') === 0 || img.indexOf('https://') === 0) return img;
  // No per-load cache-buster: every upload gets a new id (db:<uniqid>), so a
  // changed photo already has a new URL. Busting on each load made every refresh
  // re-download all dish photos (they popped in one by one).
  if (img.indexOf('db:') === 0) return 'image.php?id=' + encodeURIComponent(img.substring(3)) + '&w=' + (w || 400);
  // Library photos (local:…) used to be fetched whole: the stored files are 1344x896 and up to
  // 1.9 MB each, for a thumbnail a couple of hundred pixels wide. image.php already makes a small
  // cached WebP when asked for a width — uploaded photos (db:…) above always did — so ask for one
  // here too. Only the sizes image.php actually makes; anything else is served at full size.
  var rgW = [96, 200, 400, 800].indexOf(w) !== -1 ? w : 400;
  return 'image.php?id=' + encodeURIComponent(img) + '&w=' + rgW;
}

// Item/category/menu names and descriptions are admin-entered free text
// rendered straight into the page for every customer who loads this menu —
// escape before inserting, whether as element text or inside a quoted
// attribute (e.g. alt="..."), so a name/description can't break out and
// inject markup or script that runs in every visitor's browser.
function escHtml(str) {
  if (str === null || str === undefined) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function getCurrencySymbol() {
  return window.globalCurrencySymbol || '₹';
}

function formatPrice(price) {
  return getCurrencySymbol() + parseFloat(price).toFixed(2);
}

function getItemTotalQty(itemId) {
  var total = 0;
  for (var k in cartItems) {
    var id = parseInt(k.split('_v')[0]);
    if (id === itemId) {
      var v = cartItems[k];
      total += typeof v === 'number' ? v : (v.qty || 0);
    }
  }
  return total;
}

function getItemById(itemId) {
  for (var ci = 0; ci < menuCategories.length; ci++) {
    var items = menuCategories[ci].items || [];
    for (var ii = 0; ii < items.length; ii++) {
      if (items[ii].id == itemId) return items[ii];
    }
  }
  return null;
}

// Card price for a dish: its price, or for dishes with sizes the cheapest
// size. itemWasPrice() is the struck regular price when that price is an
// offer (Offers > Bestsellers, per size for dishes with sizes), else 0.
function itemNowPrice(item) {
  var hasVar = item.has_variations && item.variations && item.variations.length > 0;
  return hasVar ? getMinVariantPrice(item) : parseFloat(item.base_price || item.price || 0);
}
function itemWasPrice(item) {
  var hasVar = item.has_variations && item.variations && item.variations.length > 0;
  if (!hasVar) return item.original_price ? parseFloat(item.original_price) : 0;
  var now = getMinVariantPrice(item);
  for (var v = 0; v < item.variations.length; v++) {
    var vr = item.variations[v];
    if (vr.is_available == 0 || !vr.original_price) continue;
    if (parseFloat(vr.variation_price || vr.price || 0) === now) return parseFloat(vr.original_price);
  }
  return 0;
}
function getMinVariantPrice(item) {
  if (!item.variations || !item.variations.length) return null;
  var min = Infinity;
  for (var v = 0; v < item.variations.length; v++) {
    if (item.variations[v].is_available == 0) continue;
    var p = parseFloat(item.variations[v].variation_price || item.variations[v].price || 0);
    if (p < min) min = p;
  }
  return min === Infinity ? null : min;
}

function getCartItem(itemId, varIdx) {
  var key = varIdx !== undefined && varIdx !== null ? itemId + '_v' + varIdx : String(itemId);
  var val = cartItems[key];
  if (val === undefined) return { qty: 0, varName: null, varPrice: null };
  if (typeof val === 'number') return { qty: val, varName: null, varPrice: null };
  return { qty: val.qty || 0, varName: val.varName || null, varPrice: val.varPrice || null };
}

function getQty(itemId) {
  return getItemTotalQty(itemId);
}

// A dish that can't be added says why: "Served 7–11 am" (menus by time of day, website/api.php) or out of stock
function oosLabel(item, fallback) {
  var t = item && item.hours_label ? item.hours_label : (fallback || 'Out of Stock');
  return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
}

// A dish with no price cannot be ordered. Some menus have items left at 0 — real dishes, live on
// the site, which a customer could add for nothing. Treated exactly like out of stock: still
// listed, so the restaurant sees it and fixes the price, but not addable.
// Items with variations are fine: the price lives on the variation, not here.
function rgNoPrice(item) {
  if (!item) return false;
  if (item.has_variations && item.variations && item.variations.length) return false;
  var p = parseFloat(item.base_price != null ? item.base_price : item.price);
  return !(p > 0);
}
function renderQtyControl(itemId, item) {
  if (item && item.is_available == 0) return '';
  if (rgNoPrice(item)) return '';
  var hasVar = item && item.has_variations && item.variations && item.variations.length > 0;
  var qty = getItemTotalQty(itemId);
  // The + is the main thing anyone does on this page, and it was a bare icon: a screen reader
  // announced "button" with no idea which dish it belonged to, and with one per row there was no
  // way to tell them apart. Name the dish in the label.
  var aLabel = escHtml(item && (item.item_name_translated || item.item_name_en || item.name) || 'this item');
  if (qty === 0) {
    if (hasVar) {
      return '<button class="add-btn" aria-label="Choose options for ' + aLabel + '" title="Choose options for ' + aLabel + '" onclick="event.stopPropagation();showItemDetail(' + item._ci + ',' + item._ii + ')"><i class="fa fa-plus"></i></button>';
    }
    return '<button class="add-btn" aria-label="Add ' + aLabel + ' to cart" title="Add ' + aLabel + ' to cart" onclick="event.stopPropagation();addToCart(' + itemId + ')"><i class="fa fa-plus"></i></button>';
  }
  if (hasVar) {
    return '<button class="add-btn" aria-label="' + qty + ' in cart. Change ' + aLabel + '" title="Change ' + aLabel + '" onclick="event.stopPropagation();showItemDetail(' + item._ci + ',' + item._ii + ')"><span>' + qty + '</span></button>';
  }
  return '<div class="qty-control">' +
    '<button onclick="event.stopPropagation();removeFromCart(' + itemId + ')"><i class="fa fa-minus"></i></button>' +
    '<span class="qty-num">' + qty + '</span>' +
    '<button onclick="event.stopPropagation();addToCart(' + itemId + ')"><i class="fa fa-plus"></i></button>' +
  '</div>';
}

function addToCart(itemId, varInfo) {
  var item = getItemById(itemId);
  if (item && item.is_available == 0) return;
  if (!varInfo && rgNoPrice(item)) return;
  if (varInfo) {
    var key = itemId + '_v' + varInfo.varIdx;
    var existing = cartItems[key];
    if (existing && typeof existing === 'object') {
      existing.qty = (existing.qty || 0) + 1;
    } else {
      cartItems[key] = { qty: 1, varName: varInfo.varName, varPrice: varInfo.varPrice, varIdx: varInfo.varIdx };
    }
  } else {
    cartItems[itemId] = (cartItems[itemId] || 0) + 1;
  }
  // first one of this dish: say so (the "+" on the card only turns into a number)
  if (item && getItemTotalQty(parseInt(item.id, 10)) === 1 && typeof showToast === 'function') {
    showToast('Added ' + escHtml(item.item_name_translated || item.item_name_en || item.name || 'item') + (varInfo && varInfo.varName ? ' (' + escHtml(varInfo.varName) + ')' : '') + ' to cart');
  }
  updateCartBadge();
  var el = document.getElementById('qty-' + itemId);
  if (el) el.innerHTML = renderQtyControl(itemId, getItemById(itemId));
  syncBestsellerQty(itemId);
  saveCart();
}

function removeFromCart(itemId, varIdx) {
  if (varIdx !== undefined && varIdx !== null) {
    var key = itemId + '_v' + varIdx;
    if (cartItems[key]) {
      if (typeof cartItems[key] === 'object') {
        cartItems[key].qty = (cartItems[key].qty || 0) - 1;
        if (cartItems[key].qty <= 0) delete cartItems[key];
      } else {
        delete cartItems[key];
      }
    }
  } else {
    if (cartItems[itemId] > 0) {
      if (typeof cartItems[itemId] === 'number') {
        cartItems[itemId]--;
        if (cartItems[itemId] <= 0) delete cartItems[itemId];
      } else {
        delete cartItems[itemId];
      }
    }
  }
  updateCartBadge();
  var el = document.getElementById('qty-' + itemId);
  if (el) el.innerHTML = renderQtyControl(itemId, getItemById(itemId));
  syncBestsellerQty(itemId);
  saveCart();
}

function saveCart() {
  try { localStorage.setItem('dvaniCart', JSON.stringify(cartItems)); } catch(e) {}
}
// combos (rg-combos.js) add to this page's cart through here
window.rgCart = { get: function () { return cartItems; }, save: saveCart, refresh: function () { if (typeof updateCartBadge === 'function') updateCartBadge(); } };

function loadCart() {
  try {
    var saved = localStorage.getItem('dvaniCart');
    if (saved) { cartItems = JSON.parse(saved); }
  } catch(e) {}
}

function updateCartBadge() {
  // dishes and combos count as items; order add-ons (gift wrap…) only add to the price, as on the cart page
  var total = 0, price = 0;
  for (var k in cartItems) {
    var v = cartItems[k];
    if (typeof v === 'number') {
      total += v;
      var it = getItemById(k);
      price += it ? (parseFloat(it.base_price || it.price || 0) || 0) * v : 0;
    } else if (v && typeof v === 'object') {
      var q = v.qty || 0;
      if (!v.isAddon) total += q;
      price += (parseFloat(v.isAddon ? v.addonPrice : v.varPrice) || 0) * q;
    }
  }
  var badge = document.querySelector('.cart-badge');
  if (badge) { badge.textContent = total; badge.style.display = total > 0 ? '' : 'none'; }
  // the "N items | ₹… View Cart" bar above the nav
  var bar = document.getElementById('homeCartBar');
  if (bar) {
    bar.hidden = total <= 0;
    document.body.classList.toggle('has-home-cart-bar', total > 0);
    if (total > 0) document.getElementById('homeCartBarLabel').innerHTML = total + (total === 1 ? ' item' : ' items') + '<span style="opacity:.55;margin:0 6px">|</span>' + formatPrice(price);
  }
}

function renderMenu() {
  var el = document.getElementById('menuList');
  var html = '';
  for (var ci = 0; ci < menuCategories.length; ci++) {
    var cat = menuCategories[ci];
    var items = cat.items || [];
    var catImg = cat.image;
    if (!catImg && cat.items && cat.items.length > 0) {
      catImg = cat.items[0].item_image || cat.items[0].image;
    }
    html += '<div class="category-header" style="cursor:pointer">' +
      '<h3>' + (catImg ? '<img src="' + getImageUrl(catImg, 96) + '" alt="' + escHtml(cat.name) + '" style="width:24px;height:24px;border-radius:4px;object-fit:cover"> ' : '') + escHtml(cat.name) + ' <span class="count-badge">' + items.length + '</span></h3>' +
      '<span class="collapse-icon" onclick="event.stopPropagation();toggleCategory(' + ci + ')">' +
        '<i class="fa ' + (cat.collapsed ? 'fa-chevron-right' : 'fa-chevron-down') + '"></i>' +
      '</span>' +
    '</div>' +
    '<div id="catItems' + ci + '"' + (cat.collapsed ? ' style="display:none"' : '') + '>';
    for (var ii = 0; ii < items.length; ii++) {
      var item = items[ii];
      item._ci = ci; item._ii = ii;
      var hasVar = item.has_variations && item.variations && item.variations.length > 0;
      // Price pill: lowest price for dishes with sizes; offer dishes also show the struck regular price
      var displayPrice = mrpPriceHtml(itemNowPrice(item), itemWasPrice(item));
      // SAVE from the real prices, rating only when genuine (same rules as the Bestsellers cards)
      var miWas = itemWasPrice(item);
      var miSave = miWas ? Math.round(miWas - itemNowPrice(item)) : 0;
      var miRating = item.rating ? parseFloat(item.rating) : 0;
      var miBadges = (miRating > 0 ? '<span class="bsl-rating" title="Rated ' + miRating.toFixed(1) + ' out of 5 from ' + (item.rating_count || 0) + ' rated orders">' +
          miRating.toFixed(1) + ' <i class="fa fa-star" aria-hidden="true"></i>' +
          (item.rating_count ? '<span class="bsl-rating-count">(' + parseInt(item.rating_count, 10) + ')</span>' : '') + '</span>' : '') +
        (miSave > 0 ? '<span class="menu-item-save">' + formatPrice(miSave).replace(/\.00$/, '') + ' OFF</span>' : '');
      var oos = item.is_available == 0 || rgNoPrice(item);
      html += '<div class="menu-item' + (oos ? ' oos' : '') + '" onclick="if(!' + oos + ')showItemDetail(' + ci + ',' + ii + ')">' +
        '<div class="menu-item-img">' +
          '<img src="' + getImageUrl(item.item_image || item.image) + '" alt="' + escHtml(item.item_name_translated || item.item_name_en || item.name) + '" loading="lazy">' +
          (item.item_type && (item.item_type === 'Veg' || item.item_type === 'Non Veg' || item.item_type === 'Egg') ? '<div class="veg-icon"><svg width="14" height="14" viewBox="0 0 14 14"><rect x="1" y="1" width="12" height="12" fill="#fff" stroke="' + (item.item_type === 'Veg' ? '#2ecc40' : item.item_type === 'Non Veg' ? '#e53935' : '#ff9800') + '" stroke-width="1.5" rx="2"/><circle cx="7" cy="7" r="3" fill="' + (item.item_type === 'Veg' ? '#2ecc40' : item.item_type === 'Non Veg' ? '#e53935' : '#ff9800') + '"/></svg></div>' : '') +
        '</div>' +
        '<div class="menu-item-content">' +
          '<div class="menu-item-name">' + escHtml(item.item_name_translated || item.item_name_en || item.name) + '</div>' +
          (miBadges ? '<div class="menu-item-badges">' + miBadges + '</div>' : '') +
          '<div class="menu-item-desc">' + (escHtml(item.item_description_en || item.desc || '').replace(/\n/g, item.description_format === 'br' ? '<br>' : ' ')) + '</div>' +
          '<div class="menu-item-footer">' +
            '<div class="menu-item-price">' + displayPrice + '</div>' +
            '<div style="display:flex;align-items:center;gap:6px">' +
              (oos ? '<span class="menu-item-oos-badge">' + oosLabel(item) + '</span>' : '') +
              (!oos && item.has_variations ? '<span class="menu-item-variant">Variants</span>' : '') +
              (!oos ? '<span id="qty-' + item.id + '">' + renderQtyControl(item.id, item) + '</span>' : '') +
            '</div>' +
          '</div>' +
        '</div>' +
      '</div>';
    }
    html += '</div>';
  }
  el.innerHTML = html;
}

function toggleCategory(ci) {
  menuCategories[ci].collapsed = !menuCategories[ci].collapsed;
  renderMenu();
}

function toggleDropdown() {
  var d = document.getElementById('moreDropdown');
  d.classList.toggle('show');
}
function closeDropdown() {
  document.getElementById('moreDropdown').classList.remove('show');
}
document.addEventListener('click', function(e) {
  if (!e.target.closest('.more-btn') && !e.target.closest('.more-dropdown')) {
    closeDropdown();
  }
});

function scrollToSection(id, el) {
  document.querySelectorAll('.nav-item').forEach(function(n) { n.classList.remove('active'); });
  if (el) el.classList.add('active');
  var target = document.getElementById(id);
  if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
  closeDropdown();
}

function getDefaultOrderType() {
  var activeTab = document.querySelector('.order-tab.active');
  if (activeTab) {
    var onclick = activeTab.getAttribute('onclick') || '';
    if (onclick.includes("'delivery'")) return 'delivery';
    if (onclick.includes("'takeaway'")) return 'takeaway';
    if (onclick.includes("'dinein'")) return 'dinein';
  }
  var tabs = document.querySelectorAll('.order-tab');
  for (var i = 0; i < tabs.length; i++) {
    var oc = tabs[i].getAttribute('onclick') || '';
    if (oc.includes("'delivery'")) return 'delivery';
    if (oc.includes("'takeaway'")) return 'takeaway';
    if (oc.includes("'dinein'")) return 'dinein';
  }
  return 'delivery';
}
let currentOrderType = getDefaultOrderType();
let pendingSwitch = null;

function switchOrder(el, type) {
  if (type === currentOrderType) return;
  pendingSwitch = { el, type };
  showOrderTypeModal(currentOrderType, type);
}

function showOrderTypeModal(fromType, toType) {
  var fromCard = document.getElementById('fromCard');
  var toCard = document.getElementById('toCard');

  function setCard(el, type) {
    if (type === 'takeaway') {
      el.className = 'order-type-card card-takeaway';
      el.innerHTML = takeawaySVG() + '<span class="card-label">TakeAway</span>';
    } else if (type === 'dinein') {
      el.className = 'order-type-card card-dinein';
      el.innerHTML = dineinSVG() + '<span class="card-label">Dine In</span>';
    } else {
      el.className = 'order-type-card card-delivery';
      el.innerHTML = deliverySVG() + '<span class="card-label">Delivery</span>';
    }
  }

  setCard(fromCard, fromType);
  setCard(toCard, toType);

  document.getElementById('orderTypeModal').classList.add('active');
}

function closeOrderTypeModal() {
  document.getElementById('orderTypeModal').classList.remove('active');
  pendingSwitch = null;
}

function confirmOrderSwitch() {
  if (!pendingSwitch) return;
  currentOrderType = pendingSwitch.type;
  document.querySelectorAll('.order-tab').forEach(function(t) { t.classList.remove('active'); });
  pendingSwitch.el.classList.add('active');
  pendingSwitch = null;
  closeOrderTypeModal();
  // Save order type to localStorage so cart.php can use it
  try { localStorage.setItem('dvaniOrderType', currentOrderType); } catch(e) {}
}

function takeawaySVG() {
  return '<svg width="48" height="48" viewBox="0 0 48 48" fill="none"><rect x="9" y="15" width="30" height="28" rx="4" fill="#e0e0e0" stroke="#bbb" stroke-width="1.5"/><path d="M9 21 Q14 9 24 9 Q34 9 39 21" fill="none" stroke="#bbb" stroke-width="1.5"/><line x1="20" y1="23" x2="20" y2="35" stroke="#e53935" stroke-width="1.5" stroke-linecap="round"/><line x1="17" y1="25" x2="17" y2="32" stroke="#e53935" stroke-width="1.5" stroke-linecap="round"/><line x1="23" y1="25" x2="23" y2="32" stroke="#e53935" stroke-width="1.5" stroke-linecap="round"/><ellipse cx="30" cy="25" rx="3" ry="4" fill="none" stroke="#e53935" stroke-width="1.5"/><line x1="30" y1="29" x2="30" y2="35" stroke="#e53935" stroke-width="1.5" stroke-linecap="round"/></svg>';
}

function deliverySVG() {
  return '<svg width="48" height="48" viewBox="0 0 48 48" fill="none"><rect x="3" y="18" width="14" height="13" rx="2" fill="#FFC107" stroke="#FF8F00" stroke-width="1.2"/><line x1="10" y1="18" x2="10" y2="31" stroke="#FF8F00" stroke-width="1"/><line x1="3" y1="25" x2="17" y2="25" stroke="#FF8F00" stroke-width="1"/><circle cx="17" cy="38" r="6" fill="none" stroke="#444" stroke-width="1.8"/><circle cx="39" cy="38" r="6" fill="none" stroke="#444" stroke-width="1.8"/><line x1="17" y1="38" x2="39" y2="38" stroke="#444" stroke-width="2"/><line x1="21" y1="38" x2="21" y2="28" stroke="#444" stroke-width="1.5"/><ellipse cx="21" cy="26" rx="4" ry="2" fill="#444"/><line x1="35" y1="38" x2="35" y2="26" stroke="#444" stroke-width="1.5"/><line x1="31" y1="26" x2="40" y2="26" stroke="#444" stroke-width="1.5"/><circle cx="31" cy="19" r="4.5" fill="#e53935"/></svg>';
}

function dineinSVG() {
  return '<svg width="48" height="48" viewBox="0 0 48 48" fill="none"><rect x="6" y="10" width="36" height="28" rx="6" fill="#e8f5e9" stroke="#2e7d32" stroke-width="1.5"/><circle cx="24" cy="20" r="6" fill="none" stroke="#2e7d32" stroke-width="1.5"/><path d="M16 35 C16 30, 20 28, 24 28 C28 28, 32 30, 32 35" fill="none" stroke="#2e7d32" stroke-width="1.5" stroke-linecap="round"/><line x1="8" y1="10" x2="8" y2="6" stroke="#2e7d32" stroke-width="2" stroke-linecap="round"/><line x1="40" y1="10" x2="40" y2="6" stroke="#2e7d32" stroke-width="2" stroke-linecap="round"/><line x1="10" y1="10" x2="38" y2="10" stroke="#2e7d32" stroke-width="3" stroke-linecap="round"/></svg>';
}

function generateQR() {
  if (typeof QRious !== 'undefined') {
    new QRious({
      element: document.getElementById('qrCanvas'),
      value: window.location.href,
      size: 180,
      background: '#fff',
      foreground: '#2d3436',
      level: 'M'
    });
  }
}

function shareProfile() {
  if (navigator.share) {
    navigator.share({ title: window.restaurantName || 'Restaurant', url: window.location.href });
  } else {
    navigator.clipboard.writeText(window.location.href);
    showToast('Link copied to clipboard!');
  }
}

function showQR() {
  var section = document.getElementById('cartSection');
  section.style.display = 'block';
  section.innerHTML = '<h2 style="font-size:18px;font-weight:600;margin:20px 0;color:#1a1b1f">QR Code</h2><div style="text-align:center"><canvas id="qrBig" width="250" height="250" style="margin:0 auto"></canvas><div style="width:60px;height:60px;border-radius:50%;background:#fff;overflow:hidden;margin:-35px auto 0;position:relative;z-index:2"><img src="' + (window.restaurantLogo || '') + '" style="width:100%;height:100%;object-fit:cover"></div></div>';
  if (typeof QRious !== 'undefined') {
    new QRious({ element: document.getElementById('qrBig'), value: window.location.href, size: 250, background: '#fff', foreground: '#2d3436', level: 'M' });
  }
  setTimeout(function() { document.getElementById('cartSection').scrollIntoView({ behavior: 'smooth' }); }, 100);
}

var searchPhrases = [
  'Search your favorite food fast',
  'What are you hungry for?',
  'Find something tasty in seconds',
  'Your next meal is calling...',
];
var phraseIdx = 0, charIdx = 0, isDeleting = false;
function typeEffect() {
  var inp = document.getElementById('searchInput');
  if (!inp) { setTimeout(typeEffect, 500); return; }
  var current = searchPhrases[phraseIdx];
  if (!isDeleting) {
    charIdx++;
    inp.placeholder = current.substring(0, charIdx) + '|';
    if (charIdx === current.length) {
      isDeleting = true;
      setTimeout(typeEffect, 2000);
      return;
    }
  } else {
    charIdx--;
    inp.placeholder = current.substring(0, charIdx) + '|';
    if (charIdx === 0) {
      isDeleting = false;
      phraseIdx = (phraseIdx + 1) % searchPhrases.length;
    }
  }
  setTimeout(typeEffect, isDeleting ? 40 : 70);
}

function fetchAndRender() {
  if (!window.websiteRestaurantId) {
    document.getElementById('menuList').innerHTML = '<div style="text-align:center;padding:40px;color:#999">No restaurant selected</div>';
    return;
  }

  // Categories and items are independent — fetch them in parallel
  Promise.all([
    rgFetchJson(apiUrl('getMenus')),
    rgFetchJson(apiUrl('getMenuItems'))
  ])
    .then(function(results) {
      menus = results[0] || [];
      var itemsData = results[1];
      menuItems = itemsData || [];
      buildCategories();
      loadCart();
      renderMenu();
      renderBestsellers();
      updateCartBadge();
      generateQR();
    })
    .catch(function(err) {
      console.error('Failed to load menu data:', err);
      rgLoadFailed(document.getElementById('menuList'), 'the menu', fetchAndRender);
    });
}

function buildCategories() {
  var catMap = {};
  // First pass: group items by their menu category
  for (var i = 0; i < menuItems.length; i++) {
    var item = menuItems[i];
    var catName = item.menu_name_translated || item.menu_name || item.item_category || 'General';
    if (!catMap[catName]) {
      catMap[catName] = { name: catName, image: null, collapsed: false, items: [] };
      for (var m = 0; m < menus.length; m++) {
        if ((menus[m].menu_name_translated || menus[m].menu_name) === catName || menus[m].id == item.menu_id) {
          catMap[catName].image = menus[m].menu_image;
          break;
        }
      }
    }
    catMap[catName].items.push(item);
  }
  // Build categories respecting the sort_order from the menus API response
  menuCategories = [];
  // First, add categories in the order they appear in the menus array (already sorted by sort_order)
  for (var m = 0; m < menus.length; m++) {
    var menuName = menus[m].menu_name_translated || menus[m].menu_name;
    if (catMap[menuName]) {
      catMap[menuName].image = menus[m].menu_image; // ensure image is up to date
      menuCategories.push(catMap[menuName]);
      delete catMap[menuName];
    }
  }
  // Add any remaining categories that weren't in the menus list
  for (var key in catMap) {
    menuCategories.push(catMap[key]);
  }
}

// Spellings of dish names vary (rasgula / rasgulla, panir / paneer): compare without doubled letters and long vowels
function rgLooseText(s) {
  s = String(s || '').toLowerCase().replace(/[^a-z]/g, '');
  s = s.replace(/ee/g, 'i').replace(/oo/g, 'u').replace(/aa/g, 'a').replace(/w/g, 'v').replace(/z/g, 'j').replace(/([a-z])h/g, '$1');
  return s.replace(/([a-z])\1+/g, '$1');
}
var homeSearchScrolled = false;
document.querySelector('.gradient-search-input')?.addEventListener('input', function() {
  var q = this.value.toLowerCase().trim();
  var lq = rgLooseText(q);
  var anyVisible = false, firstHeader = null;
  document.querySelectorAll('.category-header, [id^="catItems"]').forEach(function(el) {
    if (!q) { el.style.display = ''; return; }
    if (el.classList.contains('category-header')) {
      el.style.display = '';
    } else if (el.id && el.id.startsWith('catItems')) {
      var items = el.querySelectorAll('.menu-item');
      var hasVisible = false;
      items.forEach(function(item) {
        var text = item.textContent.toLowerCase();
        var match = text.includes(q) || (lq.length >= 3 && rgLooseText(text).includes(lq));
        item.style.display = match ? '' : 'none';
        if (match) hasVisible = true;
      });
      el.style.display = hasVisible ? '' : 'none';
      var header = el.previousElementSibling;
      if (header && header.classList.contains('category-header')) {
        header.style.display = hasVisible ? '' : 'none';
        if (hasVisible && !firstHeader) firstHeader = header;
      }
      if (hasVisible) anyVisible = true;
    }
  });
  // say so when nothing matches, and bring the matches into view once (they sit below the offers)
  var list = document.getElementById('menuList');
  var none = document.getElementById('homeSearchNone');
  if (list && !none) {
    none = document.createElement('div');
    none.id = 'homeSearchNone';
    none.style.cssText = 'display:none;text-align:center;padding:28px 16px;color:#6b7280;font-size:14px';
    list.parentNode.insertBefore(none, list);
  }
  if (none) {
    none.style.display = q && !anyVisible ? '' : 'none';
    if (q && !anyVisible) none.textContent = 'No dishes match “' + this.value.trim() + '”. Try a shorter word.';
  }
  if (!q) { homeSearchScrolled = false; return; }
  var target = anyVisible ? firstHeader : none;
  if (target && !homeSearchScrolled) {
    homeSearchScrolled = true;
    clearTimeout(window.__homeSearchT);
    window.__homeSearchT = setTimeout(function() {
      window.scrollTo({ top: Math.max(0, target.getBoundingClientRect().top + window.pageYOffset - 80), behavior: 'smooth' });
    }, 350);
  }
});

// --- Product Detail Bottom Sheet ---
var selectedVariant = null;
var sheetQty = 1;
var sheetCatIdx = -1;
var sheetItemIdx = -1;

function showItemDetail(ci, ii) {
  var cat = menuCategories[ci];
  if (!cat || !cat.items[ii]) return;
  var item = cat.items[ii];
  sheetCatIdx = ci;
  sheetItemIdx = ii;
  sheetQty = getQty(item.id) || 1;
  selectedVariant = null;

  var imgUrl = getImageUrl(item.item_image || item.image, 800);
  var itemName = escHtml(item.item_name_translated || item.item_name_en || item.name);
  var itemDesc = escHtml(item.item_description_en || item.desc || '');
  var descFmt = item.description_format || 'paragraph';
  var itemPrice = parseFloat(item.base_price || item.price || 0);
  var hasVariants = item.has_variations && item.variations && item.variations.length > 0;
  var minVarPrice = hasVariants ? getMinVariantPrice(item) : null;
  if (hasVariants && minVarPrice !== null) itemPrice = minVarPrice;
  var itemType = item.item_type || ''; // Veg, Non Veg, Egg
  var prepTime = item.preparation_time || '';
  var itemCalories = item.calories || 0;
  var itemCategory = item.item_category || '';
  var menuName = escHtml(item.menu_name_translated || item.menu_name || '');

  var html = '';

  // Image
  html += '<img class="product-sheet-img" src="' + imgUrl + '" alt="' + itemName + '" onerror="this.style.display=\'none\'">';

  // Body
  html += '<div class="product-sheet-body">';

  // Name with dynamic type icon (Veg / Non-Veg / Egg)
  var typeColor = itemType ? '#2ecc40' : ''; // green for veg
  if (itemType.toLowerCase().indexOf('non') !== -1 || itemType.toLowerCase().indexOf('non-veg') !== -1) {
    typeColor = '#e53935'; // red for non-veg
  } else if (itemType.toLowerCase().indexOf('egg') !== -1) {
    typeColor = '#ff9800'; // orange for egg
  }
  html += '<div class="product-sheet-name-row">';
  if (itemType) {
    html += '<div class="product-sheet-veg" style="border-color:' + typeColor + '"><div class="product-sheet-veg-inner" style="background:' + typeColor + '"></div></div>';
  }
  html += '<span class="product-sheet-name">' + itemName + '</span>' +
'</div>';

  // Badge row: prep time, type label, category
  var badges = [];
  if (prepTime) {
    badges.push('<span style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:#f5f0eb;font-size:11px;font-weight:500;color:var(--primary-red, #e17055)"><i class="fa fa-clock" style="font-size:10px"></i> ' + prepTime + ' min</span>');
  }
  if (itemCalories > 0) {
    badges.push('<span style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:#fef3c7;font-size:11px;font-weight:500;color:#d97706"><i class="fa fa-fire" style="font-size:10px"></i> ' + itemCalories + ' kcal</span>');
  }
  if (itemType) {
    var typeLabel = itemType;
    var typeBadgeColor = '#2ecc40';
    if (itemType.toLowerCase().indexOf('non') !== -1) typeBadgeColor = '#e53935';
    else if (itemType.toLowerCase().indexOf('egg') !== -1) typeBadgeColor = '#ff9800';
    badges.push('<span style="display:inline-flex;align-items:center;gap:3px;padding:4px 10px;border-radius:6px;background:' + typeBadgeColor + '20;font-size:11px;font-weight:500;color:' + typeBadgeColor + '">' + typeLabel + '</span>');
  }
  if (menuName) {
    badges.push('<span style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;background:#e8f0fe;font-size:11px;font-weight:500;color:#1a73e8"><i class="fa fa-tag" style="font-size:10px"></i> ' + menuName + '</span>');
  }
  if (badges.length > 0) {
    html += '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 6px">' + badges.join('') + '</div>';
  }

  // Price (will update if variant selected)
  html += '<div class="product-sheet-price" id="sheetPrice">' + formatPrice(itemPrice) + '</div>';

  // Description (only if saved in DB)
  if (itemDesc) {
    var displayDesc = descFmt === 'br' ? itemDesc.replace(/\n/g, '<br>') : itemDesc;
    html += '<div class="product-sheet-desc">' + displayDesc + '</div>';
  }
  // Nutritional info + What's inside (rg-nutrition.js, shared with the Menu page)
  if (window.RGNutrition) {
    html += window.RGNutrition.html(item);
  }

  // Variants (only if has_variations flag is true and variations data exists)
  if (hasVariants) {
    html += '<div class="product-sheet-section-title">Choose a Variation</div>';
    html += '<div class="variant-chips" id="variantChips">';
    for (var v = 0; v < item.variations.length; v++) {
      var varItem = item.variations[v];
      var varName = varItem.variation_name || varItem.name || 'Option ' + (v + 1);
      var varPrice = parseFloat(varItem.variation_price || varItem.price || 0);
      var varOos = varItem.is_available == 0;
      html += '<div class="variant-chip' + (varOos ? ' disabled' : '') + '" data-idx="' + v + '"' + (varOos ? '' : ' onclick="selectVariant(' + v + ')') + '">' +
        varName +
        (varOos ? ' <span style="color:#999;font-weight:400;font-size:10px">(Unavailable)</span>' : ' <span style="color:var(--primary-red, #e17055);font-weight:600">' + formatPrice(varPrice) + '</span>' +
          (varItem.original_price ? ' <s style="color:#9ca3af;font-weight:500;font-size:11px">' + formatPrice(varItem.original_price) + '</s>' : '')) +
      '</div>';
    }
    html += '</div>';
  }

  html += '</div>'; // end body

  // Footer with Add to Cart / Qty
  html += '<div class="product-sheet-footer">';
  var oos = item.is_available == 0;
  if (oos) {
    html += '<div style="width:100%;padding:14px 0;text-align:center;color:#e74c3c;font-weight:600;font-size:14px">' + oosLabel(item, 'Currently Out of Stock') + '</div>';
  } else {
    var existingQty = getItemTotalQty(item.id);
    if (existingQty > 0) {
      html += '<div class="sheet-qty-row">' +
        '<button class="sheet-qty-btn" onclick="sheetChangeQty(-1)"><i class="fa fa-minus"></i></button>' +
        '<span class="sheet-qty-num" id="sheetQtyNum">' + existingQty + '</span>' +
        '<button class="sheet-qty-btn" onclick="sheetChangeQty(1)"><i class="fa fa-plus"></i></button>' +
      '</div>';
    } else {
      html += '<button class="sheet-add-btn" onclick="sheetAddToCart()">Add to Cart · <span id="sheetBtnPrice">' + formatPrice(itemPrice) + '</span></button>';
    }
  }
  html += '</div>';

  document.getElementById('productSheetContent').innerHTML = html;
  document.getElementById('productSheetOverlay').classList.add('active');
  document.body.classList.add('no-scroll');
  // a size is always chosen (the first one on sale), so the price on the button is what gets added
  if (hasVariants) {
    for (var fv = 0; fv < item.variations.length; fv++) {
      if (item.variations[fv].is_available != 0) { selectVariant(fv); break; }
    }
  }
}

function closeProductSheet(e) {
  if (e && e.target !== e.currentTarget) return;
  document.getElementById('productSheetOverlay').classList.remove('active');
  document.body.classList.remove('no-scroll');
  selectedVariant = null;
  sheetQty = 1;
}

function selectVariant(idx) {
  var cat = menuCategories[sheetCatIdx];
  if (!cat) return;
  var item = cat.items[sheetItemIdx];
  if (!item || !item.variations || !item.variations[idx]) return;

  selectedVariant = idx;

  // Update chip UI
  var chips = document.querySelectorAll('.variant-chip');
  for (var i = 0; i < chips.length; i++) {
    chips[i].classList.toggle('selected', i === idx);
  }

  // Update price - REPLACE with variant price, don't add to base
  var varPrice = parseFloat(item.variations[idx].variation_price || item.variations[idx].price || 0);
  document.getElementById('sheetPrice').textContent = formatPrice(varPrice);
  var btnPrice = document.getElementById('sheetBtnPrice');
  if (btnPrice) btnPrice.textContent = formatPrice(varPrice);
}

function sheetChangeQty(delta) {
  var itemId = getSheetItemId();
  if (!itemId) return;
  var cat = menuCategories[sheetCatIdx];
  var item = cat ? cat.items[sheetItemIdx] : null;
  var hasVar = item && item.has_variations && item.variations && item.variations.length > 0;

  if (hasVar && selectedVariant !== null) {
    var key = itemId + '_v' + selectedVariant;
    var ci = getCartItem(itemId, selectedVariant);
    var newQty = Math.max(0, ci.qty + delta);
    if (newQty === 0) {
      delete cartItems[key];
    } else {
      cartItems[key] = { qty: newQty, varName: item.variations[selectedVariant].variation_name, varPrice: parseFloat(item.variations[selectedVariant].variation_price || item.variations[selectedVariant].price || 0), varIdx: selectedVariant };
    }
  } else {
    var currentQty = getItemTotalQty(itemId);
    var newQty = Math.max(0, currentQty + delta);
    if (newQty === 0) {
      delete cartItems[itemId];
    } else {
      cartItems[itemId] = newQty;
    }
  }
  saveCart();
  updateCartBadge();
  document.getElementById('sheetQtyNum').textContent = getItemTotalQty(itemId);
  var listEl = document.getElementById('qty-' + itemId);
  if (listEl) listEl.innerHTML = renderQtyControl(itemId, item);
  syncBestsellerQty(itemId);
  if (getItemTotalQty(itemId) === 0) closeProductSheet();
}

function sheetAddToCart() {
  var itemId = getSheetItemId();
  if (!itemId) return;
  var cat = menuCategories[sheetCatIdx];
  if (!cat) return;
  var item = cat.items[sheetItemIdx];
  if (!item) return;
  var hasVar = item.has_variations && item.variations && item.variations.length > 0;
  if (hasVar && selectedVariant === null) {
    var chipsEl = document.getElementById('variantChips');
    if (chipsEl) { chipsEl.scrollIntoView({ block: 'center', behavior: 'smooth' }); chipsEl.classList.remove('need-pick'); void chipsEl.offsetWidth; chipsEl.classList.add('need-pick'); }
    if (typeof showToast === 'function') showToast('Choose a size first');
    return;
  }
  if (hasVar) {
    var v = item.variations[selectedVariant];
    addToCart(itemId, { varIdx: selectedVariant, varName: v.variation_name, varPrice: parseFloat(v.variation_price || v.price || 0) });
  } else {
    addToCart(itemId);
  }
  closeProductSheet();
}

function getSheetItemId() {
  var cat = menuCategories[sheetCatIdx];
  if (!cat || !cat.items[sheetItemIdx]) return null;
  return cat.items[sheetItemIdx].id;
}

// --- PWA Install Prompt ---
let deferredPrompt = null;

// Register Service Worker (silent fail if tracking prevention blocks it)
if ('serviceWorker' in navigator) {
  window.addEventListener('load', function() {
    try {
      navigator.serviceWorker.register('<?php echo $website_base_href ?>sw.php', { scope: '<?php echo $site_root ?>' }).then(function(reg) {
        // SW registered successfully
      }).catch(function() {
        // Silently ignore - tracking prevention or other restrictions
      });
    } catch(e) {
      // Silently ignore
    }
  });
}

window.addEventListener('beforeinstallprompt', function(e) {
  e.preventDefault();
  deferredPrompt = e;
  if (window.showInstallApp) showInstallButtons();
});

window.addEventListener('appinstalled', function() {
  deferredPrompt = null;
  hideInstallButtons();
  // App was installed successfully
});

function isRestaurantOpen(hours) {
  if (!hours) return true;
  var days = ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
  // Use restaurant's timezone if available, else local time
  var now = new Date();
  if (typeof window.restaurantTimezoneOffset === 'number') {
    var utc = now.getTime() + now.getTimezoneOffset() * 60000;
    now = new Date(utc + window.restaurantTimezoneOffset * 60000);
  }
  function toMins(t) {
    var p = String(t || '').split(' ');
    var tp = p[0].split(':');
    var h = parseInt(tp[0], 10), m = parseInt(tp[1], 10) || 0;
    if (p[1] === 'PM' && h !== 12) h += 12;
    if (p[1] === 'AM' && h === 12) h = 0;
    return h * 60 + m;
  }
  var cur = now.getHours() * 60 + now.getMinutes();
  // today's hours, or yesterday's shift that runs past midnight (same rule as config/opening_hours.php)
  var today = hours[days[now.getDay()]], yest = hours[days[(now.getDay() + 6) % 7]];
  if (today && today.open) {
    var o = toMins(today.opening || '09:00 AM'), c = toMins(today.closing || '10:00 PM');
    if (c <= o ? cur >= o : (cur >= o && cur < c)) return true;
  }
  if (yest && yest.open) {
    var yo = toMins(yest.opening || '09:00 AM'), yc = toMins(yest.closing || '10:00 PM');
    if (yc <= yo && cur < yc) return true;
  }
  return false;
}

function showClosedModal() {
  var overlay = document.createElement('div');
  overlay.className = 'closed-overlay';
  overlay.onclick = function(e) { if (e.target === this) this.remove(); };
  overlay.innerHTML = '<div class="closed-overlay-inner">' +
    '<span class="closed-icon">🔒</span>' +
    '<h2>We\'re Closed</h2>' +
    '<p>Our restaurant is currently closed.<br>Please come back during our opening hours!</p>' +
    '<button onclick="this.closest(\'.closed-overlay\').remove()">OK, Got it!</button>' +
    '</div>';
  document.body.appendChild(overlay);
}

function checkRestaurantStatus() {
  if (window.openingHours && !isRestaurantOpen(window.openingHours)) {
    showClosedModal();
    var badge = document.getElementById('openStatusIcon');
    if (badge) badge.innerHTML = '<span class="closed-badge"><i class="fa fa-clock"></i> Closed</span>';
  }
}

function showInstallButtons() {
  var dl = document.getElementById('installDropdownLink');
  var cl = document.getElementById('installCardLink');
  if (dl) dl.style.display = '';
  if (cl) cl.style.display = '';
}

function hideInstallButtons() {
  var dl = document.getElementById('installDropdownLink');
  var cl = document.getElementById('installCardLink');
  if (dl) dl.style.display = 'none';
  if (cl) cl.style.display = 'none';
}

function promptInstall() {
  if (!deferredPrompt) {
    showInstallGuide();
    return;
  }
  deferredPrompt.prompt();
  deferredPrompt.userChoice.then(function(choiceResult) {
    if (choiceResult.outcome === 'accepted') {
      // User accepted install prompt
    } else {
      // User dismissed install prompt
    }
    deferredPrompt = null;
    hideInstallButtons();
  });
}

function showInstallGuide() {
  var overlay = document.createElement('div');
  overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.6);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px';
  overlay.onclick = function(e) { if (e.target === overlay) overlay.remove(); };
  overlay.innerHTML = '<div style="background:#fff;border-radius:20px;max-width:360px;width:100%;padding:32px 24px;text-align:center;animation:fadeIn 0.2s">' +
    '<div style="font-size:48px;margin-bottom:12px">📱</div>' +
    '<h3 style="font-size:18px;font-weight:600;color:#1a1b1f;margin:0 0 6px">Install This App</h3>' +
    '<p style="font-size:13px;color:#666;margin:0 0 20px;line-height:1.5">' +
      'To install, open your browser menu and select<br><strong>"Add to Home Screen"</strong>' +
    '</p>' +
    '<div style="display:flex;flex-direction:column;gap:6px;font-size:12px;color:#888;margin-bottom:20px">' +
      '<div style="display:flex;align-items:center;gap:8px;padding:8px 12px;background:#f5f5f5;border-radius:8px">' +
        '<span style="background:#2d3436;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;flex-shrink:0">1</span>' +
        '<span>Tap the <strong>⋮</strong> or <strong>Share</strong> icon</span>' +
      '</div>' +
      '<div style="display:flex;align-items:center;gap:8px;padding:8px 12px;background:#f5f5f5;border-radius:8px">' +
        '<span style="background:#2d3436;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;flex-shrink:0">2</span>' +
        '<span>Scroll and select <strong>"Add to Home Screen"</strong></span>' +
      '</div>' +
      '<div style="display:flex;align-items:center;gap:8px;padding:8px 12px;background:#f5f5f5;border-radius:8px">' +
        '<span style="background:#2d3436;color:#fff;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;flex-shrink:0">3</span>' +
        '<span>Tap <strong>"Add"</strong> to confirm</span>' +
      '</div>' +
    '</div>' +
    '<button onclick="this.closest(\'div[style]\').remove()" style="padding:10px 32px;border:none;border-radius:10px;background:linear-gradient(135deg,var(--primary-red, #e17055),var(--dark-red, #d63031));color:#fff;font-size:14px;font-weight:600;cursor:pointer;font-family:var(--site-font)">Got it!</button>' +
  '</div>';
  document.body.appendChild(overlay);
}

function fitTextToContainer(containerSel, textSel, maxFontSize, minFontSize) {
  var el = document.querySelector(containerSel);
  if (!el) return;
  var textSpan = textSel ? el.querySelector(textSel) : el;
  if (!textSpan) return;
  // Calculate space taken by non-text children (icons, etc.)
  var otherWidth = 0;
  for (var i = 0; i < el.children.length; i++) {
    if (el.children[i] !== textSpan) {
      otherWidth += el.children[i].offsetWidth || 0;
    }
  }
  // Account for CSS gaps between flex items
  var gapStyle = window.getComputedStyle(el).gap || '6px';
  var gap = parseFloat(gapStyle) || 6;
  var gapsWidth = (el.children.length - 1) * gap;
  var maxWidth = el.clientWidth - otherWidth - gapsWidth - 2;
  if (maxWidth <= 10) return;
  maxFontSize = maxFontSize || 22;
  minFontSize = minFontSize || 10;
  var fontSize = maxFontSize;
  textSpan.style.fontSize = fontSize + 'px';
  while (textSpan.scrollWidth > maxWidth && fontSize > minFontSize) {
    fontSize -= 0.5;
    textSpan.style.fontSize = fontSize + 'px';
  }
}

// Story header: play the story photos (tap right = next, left = previous, hold = pause)
(function() {
  var head = document.querySelector('.hx-story.has-slides');
  if (!head) return;
  var imgs = head.querySelectorAll('.hx-story-slides img'), bars = head.querySelectorAll('.hx-story-bars i');
  if (imgs.length < 2) return;
  var MS = 5000, idx = 0, timer = 0, left = MS, startedAt = 0;
  head.style.setProperty('--hx-story-ms', MS + 'ms');
  function show(n) {
    idx = (n + imgs.length) % imgs.length;
    imgs.forEach(function(im, k) { im.classList.toggle('on', k === idx); if (k === idx + 1 || (idx === imgs.length - 1 && k === 0)) im.loading = 'eager'; });
    bars.forEach(function(b, k) { b.classList.remove('on'); b.classList.toggle('done', k < idx); });
    void head.offsetWidth; // restart the fill animation
    bars[idx].classList.add('on');
    left = MS; run();
  }
  function run() { clearTimeout(timer); startedAt = Date.now(); timer = setTimeout(function() { show(idx + 1); }, left); }
  function pause() { if (head.classList.contains('paused')) return; clearTimeout(timer); left -= Date.now() - startedAt; head.classList.add('paused'); }
  function resume() { if (!head.classList.contains('paused')) return; head.classList.remove('paused'); run(); }
  head.addEventListener('click', function(e) {
    if (e.target.closest('a, button, .top-bar, .profile-img-wrap, .loc-container, .hx-meta')) return;
    var r = head.getBoundingClientRect();
    show(e.clientX - r.left < r.width * 0.33 ? idx - 1 : idx + 1);
  });
  head.addEventListener('pointerdown', function(e) { if (e.pointerType !== 'mouse') pause(); });
  ['pointerup', 'pointercancel', 'pointerleave'].forEach(function(ev) { head.addEventListener(ev, resume); });
  document.addEventListener('visibilitychange', function() { document.hidden ? pause() : resume(); });
  run();
})();

// ── Today's Specials (Offers > Today's Special): a swipeable row above Bestsellers ──
(function() {
  var box = document.getElementById('todaySpecial');
  var rid = (document.querySelector('meta[name="restaurant-id"]') || {}).content || '';
  if (!box || !rid) return;
  var endTs = 0;
  function tdsEsc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function(c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function findItem(id) {
    for (var ci = 0; ci < menuCategories.length; ci++) for (var ii = 0; ii < (menuCategories[ci].items || []).length; ii++) {
      if (String(menuCategories[ci].items[ii].id) === String(id)) return { ci: ci, ii: ii, item: menuCategories[ci].items[ii] };
    }
    return null;
  }
  function tick() {
    var el = box.querySelector('.tds-timer');
    if (!el) return;
    var left = Math.max(0, endTs - Math.floor(Date.now() / 1000));
    el.textContent = 'Ends in ' + pad(Math.floor(left / 3600)) + ':' + pad(Math.floor(left % 3600 / 60)) + ':' + pad(left % 60);
  }
  var FLAME = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2c1 3.5 5 5.4 5 10a5 5 0 0 1-10 0c0-2 1-3.5 2-4.5 0 2 1 3 2 3 0-3-1-5.5 1-8.5z"/></svg>';
  function cardHtml(f, s, k, n) {
    var it = f.item;
    var name = it.item_name_translated || it.item_name_en || it.name || '';
    var limit = s.daily_limit, left = limit ? Math.max(0, limit - s.sold_today) : null;
    var soldOut = (left === 0) || it.is_available == 0;
    var fast = limit && !soldOut && s.sold_today >= limit / 2;
    var priceNow = typeof itemNowPrice === 'function' ? itemNowPrice(it) : parseFloat(it.base_price || 0);
    var priceWas = typeof itemWasPrice === 'function' ? itemWasPrice(it) : 0;
    return '<div class="tds-card' + (soldOut ? ' soldout' : '') + '" data-k="' + k + '"><div class="tds-inner">' +
      '<div class="tds-photo"><img src="' + getImageUrl(it.item_image || it.image) + '" alt="" loading="' + (k ? 'lazy' : 'eager') + '">' +
        '<span class="tds-ribbon">' + (n > 1 ? 'Special ' + (k + 1) : 'Today only') + '</span>' +
        (fast ? '<span class="tds-fast">Selling fast</span>' : '') +
        '<div class="tds-name">' + tdsEsc(name) + '</div></div>' +
      '<div class="tds-body">' +
        (s.note ? '<p class="tds-note">' + tdsEsc(s.note) + '</p>' : '') +
        (limit ? '<div class="tds-left' + (left <= Math.ceil(limit / 4) ? ' low' : '') + '"><div class="bar"><i style="width:' + Math.round(left / limit * 100) + '%"></i></div><span>' + (left ? left + ' of ' + limit + ' plates left today' : 'Sold out for today') + '</span></div>' : '') +
        '<div class="tds-foot">' + mrpPriceHtml(priceNow, priceWas) +
          '<button type="button" class="tds-add"' + (soldOut ? ' disabled' : '') + '>' + (soldOut ? 'Sold out' : 'Add <i class="fa fa-plus" style="font-size:11px"></i>') + '</button></div>' +
      '</div></div></div>';
  }
  function render(data, found) {
    endTs = data.ends_ts;
    var n = found.length;
    box.className = 'tds';
    box.innerHTML = '<div class="bsl-head tds-head"><div class="bsl-eyebrow">' + tdsEsc(data.weekday_name) + ' only' + (n > 1 ? ' \u00b7 ' + n + ' dishes' : '') + '</div>' +
      '<div class="bsl-title-row"><h3 class="bsl-title">Today\u2019s Special' + (n > 1 ? 's' : '') + '</h3></div><span class="tds-timer"></span></div>' +
      '<div class="tds-track">' + found.map(function(f, k) { return cardHtml(f.f, f.s, k, n); }).join('') + '</div>' +
      (n > 1 ? '<div class="tds-dots">' + found.map(function(f, k) { return '<i' + (k ? '' : ' class="on"') + '></i>'; }).join('') + '</div>' : '');
    box.hidden = false;
    tick();
    var track = box.querySelector('.tds-track'), dots = box.querySelectorAll('.tds-dots i');
    if (dots.length) track.addEventListener('scroll', function() {
      var cards = track.children, best = 0, bd = 1e9, mid = track.scrollLeft + track.clientWidth / 2;
      for (var i = 0; i < cards.length; i++) { var d = Math.abs(cards[i].offsetLeft + cards[i].offsetWidth / 2 - mid); if (d < bd) { bd = d; best = i; } }
      dots.forEach(function(dt, i) { dt.classList.toggle('on', i === best); });
    }, { passive: true });
    box.onclick = function(e) {
      var card = e.target.closest('.tds-card');
      if (!card) return;
      var f = found[+card.getAttribute('data-k')].f, it = f.item;
      var add = e.target.closest('.tds-add');
      if (card.classList.contains('soldout')) return;
      var hasVar = it.has_variations && it.variations && it.variations.length;
      if (add && !hasVar) {
        e.stopPropagation();
        addToCart(it.id);
        add.classList.add('added'); add.innerHTML = 'Added <i class="fa fa-check" style="font-size:11px"></i>';
        setTimeout(function() { add.classList.remove('added'); add.innerHTML = 'Add <i class="fa fa-plus" style="font-size:11px"></i>'; }, 1600);
        return;
      }
      showItemDetail(f.ci, f.ii); // dish details (sizes, add-ons, notes)
    };
  }
  rgFetchJson('api.php?action=getTodaysSpecial&restaurant_id=' + encodeURIComponent(rid))
    .then(function(d) {
      var data = d && d.specials;
      if (!data || !data.items || !data.items.length) return;
      // wait for the menu to load, then show them
      var tries = 0, t = setInterval(function() {
        if (!menuCategories.length && ++tries <= 40) return;
        clearInterval(t);
        var found = [];
        data.items.forEach(function(s) { var f = findItem(s.menu_item_id); if (f) found.push({ f: f, s: s }); });
        if (found.length) { render(data, found); setInterval(tick, 1000); }
      }, 250);
    })
    .catch(function() {});
})();
function fitRestaurantName() {
  if (document.querySelector('.theme-bg.hx')) return; // card headers wrap the name to 2 lines instead
  fitTextToContainer('.rest-name', '.rest-name-text', 22, 10);
}

document.addEventListener('DOMContentLoaded', function() {
  setTimeout(typeEffect, 500);
  fetchAndRender();
  checkRestaurantStatus();
  loadCouponCarousel();
  setTimeout(fitRestaurantName, 100);
  setTimeout(fitRestaurantName, 500);
  var fitTimer = null;
  window.addEventListener('resize', function() {
    clearTimeout(fitTimer);
    fitTimer = setTimeout(fitRestaurantName, 100);
  });
  // Apply background theme from database
  if (window.backgroundTheme) {
    var bgEl = document.getElementById('homeSection');
    if (bgEl) {
      bgEl.style.backgroundImage = 'url(' + window.backgroundTheme + ')';
      bgEl.style.backgroundSize = 'cover';
      bgEl.style.backgroundPosition = 'center';
    }
  }
  // Save initial order type to localStorage for cart.php
  try { localStorage.setItem('dvaniOrderType', currentOrderType); } catch(e) {}
});

function loadCouponCarousel() {
  var rid = document.querySelector('meta[name=restaurant-id]')?.content || '';
  if (!rid || !document.getElementById('couponCarousel')) return;   // no coupons (left out by the server)
  rgFetchJson('../api/get_coupons.php?restaurant_id=' + encodeURIComponent(rid))
    .then(function(data) {
      if (!data.success || !data.coupons || data.coupons.length === 0) {
        var carousel = document.getElementById('couponCarousel');
        if (carousel) carousel.style.display = 'none';
        return;
      }
      var inner = document.getElementById('couponCarouselInner');
      if (!inner) return;
      // Alternate pink and green so neighbouring coupons are easy to tell apart
      var gradients = [
        'linear-gradient(135deg, #ff4081, #e91e63)',
        'linear-gradient(135deg, #22c55e, #15803d)',
        'linear-gradient(135deg, #f50057, #c2185b)',
        'linear-gradient(135deg, #10b981, #047857)'
      ];
      var barcodeH = [12, 18, 8, 16, 12, 20, 8, 14, 18, 10, 16, 12, 16, 20, 10];
      inner.innerHTML = data.coupons.map(function(c, i) {
        var gradient = gradients[i % gradients.length];
        var discountLabel = c.discount_type === 'percent'
          ? 'Flat ' + c.discount_value + '% OFF'
          : 'Flat ' + getCurrencySymbol() + parseFloat(c.discount_value).toFixed(0) + ' OFF';
        var desc = c.description || '';
        var bcLines = barcodeH.map(function(h, j) {
          var w = ((i * 7 + j * 3) % 2 === 0) ? 3 : 2;
          return '<div class="coupon-barcode-line" style="width:' + w + 'px;height:' + h + 'px"></div>';
        }).join('');
        return '<div class="coupon-card" style="background:' + gradient + '" onclick="copyCoupon(\'' + c.coupon_code + '\')">' +
          '<div class="coupon-card-barcode">' + bcLines + '</div>' +
          '<div class="coupon-card-content">' +
            '' +
            '<div class="coupon-card-discount">' + discountLabel + '</div>' +
            '<div class="coupon-card-divider"></div>' +
            '<div class="coupon-card-code-row">' +
              '<span class="use-label">USE CODE</span>' +
              '<span class="coupon-code-val">' + c.coupon_code + '</span>' +
              '<span class="copy-icon" role="button" aria-label="Copy code ' + c.coupon_code + '" onclick="event.stopPropagation();copyCoupon(\'' + c.coupon_code + '\')"><i class="fa-regular fa-copy"></i></span>' +
            '</div>' +
            (desc ? '<div class="coupon-card-desc">' + escapeCouponText(desc) + '</div>' : '') +
          '</div>' +
        '</div>';
      }).join('');
      // Start auto-scroll after coupons are rendered
      startCouponAutoScroll();
    })
    .catch(function() {
      // still no answer after the retries: drop the grey placeholders rather than leave them up
      var carousel = document.getElementById('couponCarousel');
      if (carousel) carousel.style.display = 'none';
    });
}

// --- Bestsellers carousel (Offers > Bestsellers in the admin) ---
// The menu API flags featured items (is_bestseller / bestseller_rank) and
// already serves any offer price as base_price, with original_price kept
// for the strike-through — so cart and checkout charge the same price.
function bestsellerVegMark(type) {
  if (type !== 'Veg' && type !== 'Non Veg' && type !== 'Egg') return '';
  var color = type === 'Veg' ? '#2ecc40' : type === 'Non Veg' ? '#e53935' : '#ff9800';
  var label = type === 'Veg' ? 'VEG' : type === 'Non Veg' ? 'NON-VEG' : 'EGG';
  return '<span class="bsl-type" style="color:' + color + '">' +
    '<svg width="11" height="11" viewBox="0 0 14 14" aria-hidden="true"><rect x="1" y="1" width="12" height="12" fill="#fff" stroke="' + color + '" stroke-width="1.6" rx="2"/><circle cx="7" cy="7" r="3" fill="' + color + '"/></svg>' +
    label + '</span>';
}

function renderBestsellers() {
  var section = document.getElementById('bestsellersSection');
  var track = document.getElementById('bestsellersTrack');
  if (!section || !track) return;
  var list = [];
  for (var ci = 0; ci < menuCategories.length; ci++) {
    var items = menuCategories[ci].items || [];
    for (var ii = 0; ii < items.length; ii++) {
      if (items[ii].is_bestseller && items[ii].is_available != 0) list.push(items[ii]);
    }
  }
  // Website Appearance > Bestsellers switches
  var showRating = section.getAttribute('data-show-rating') !== '0';
  var showOffer = section.getAttribute('data-show-offer') !== '0';
  if (!list.length || section.getAttribute('data-enabled') === '0') { section.hidden = true; return; }
  list.sort(function(a, b) { return (a.bestseller_rank || 0) - (b.bestseller_rank || 0); });
  track.innerHTML = list.map(function(item) {
    var name = escHtml(item.item_name_translated || item.item_name_en || item.name);
    var hasVar = item.has_variations && item.variations && item.variations.length > 0;
    var fmt = function(n) { return formatPrice(n).replace(/\.00$/, ''); }; // ₹314, not ₹314.00
    var price = hasVar ? 'From ' + fmt(getMinVariantPrice(item)) : fmt(item.base_price || 0);
    // Savings come only from the real prices: original_price (regular) vs base_price (offer)
    var was = !hasVar && item.original_price ? parseFloat(item.original_price) : 0;
    var save = was ? Math.round(was - parseFloat(item.base_price || 0)) : 0;
    // Rating only when the API sends a genuine one (from customer order feedback)
    var rating = showRating && item.rating ? parseFloat(item.rating) : 0;
    var badgeSave = showOffer ? save : 0; // the price strike-through stays either way
    var meta = bestsellerVegMark(item.item_type);
    // Offer note on its own line under the veg mark; the line keeps its space on
    // every card ("Bestseller" when there is no offer) so all cards stay the same height
    var note = badgeSave > 0
      ? '<span class="bsl-note"><i class="fa fa-bolt" aria-hidden="true"></i><span>Item offer applied</span></span>'
      : '<span class="bsl-note"><i class="fa fa-star" aria-hidden="true"></i><span>Bestseller</span></span>';
    return '<article class="bsl-card" onclick="showItemDetail(' + item._ci + ',' + item._ii + ')">' +
      '<div class="bsl-img">' +
        '<img src="' + getImageUrl(item.item_image || item.image) + '" alt="' + name + '" loading="lazy" draggable="false">' +
        (badgeSave > 0 ? '<span class="bsl-save">' + fmt(badgeSave) + ' OFF</span>' : '') +
        (rating > 0 ? '<span class="bsl-rate-pill" title="Rated ' + rating.toFixed(1) + ' out of 5 from ' + (item.rating_count || 0) + ' rated orders">' +
          rating.toFixed(1) + ' <i class="fa fa-star" aria-hidden="true"></i>' +
          (item.rating_count ? '<span class="bsl-rating-count">(' + parseInt(item.rating_count, 10) + ')</span>' : '') + '</span>' : '') +
      '</div>' +
      '<div class="bsl-body">' +
        '<div class="bsl-name">' + name + '</div>' +
        '<div class="bsl-meta">' + meta + '</div>' +
        '<div class="bsl-meta bsl-note-row">' + note + '</div>' +
        '<div class="bsl-foot">' +
          // Regular price struck through on the left, current price boxed on the right
          '<div class="bsl-price">' + (was ? '<s>' + fmt(was) + '</s>' : '') + '<span class="bsl-price-now">' + price + '</span></div>' +
        '</div>' +
        '<div class="bsl-qty" id="bsqty-' + item.id + '" onclick="event.stopPropagation()">' + renderQtyControl(item.id, item) + '</div>' +
      '</div>' +
    '</article>';
  }).join('');
  section.hidden = false;
  if (window.updateBestsellerNav) window.updateBestsellerNav();
}

function syncBestsellerQty(itemId) {
  var el = document.getElementById('bsqty-' + itemId);
  if (el) el.innerHTML = renderQtyControl(itemId, getItemById(itemId));
}

// Bestsellers scrolling: touch uses native (free) swipe; mouse gets drag-to-scroll
// that glides to a stop wherever it ends; ‹ › arrows move card by card; edge fades on both.
(function() {
  var track = document.getElementById('bestsellersTrack');
  var viewport = document.getElementById('bestsellersViewport');
  var prev = document.getElementById('bestsellersPrev');
  var next = document.getElementById('bestsellersNext');
  if (!track || !viewport) return;

  function padLeft() { return parseFloat(getComputedStyle(track).paddingLeft) || 0; }
  function cards() { return track.querySelectorAll('.bsl-card'); }
  function maxScroll() { return track.scrollWidth - track.clientWidth; }

  function updateNav() {
    var max = maxScroll(), x = track.scrollLeft;
    viewport.classList.toggle('can-left', x > 4);
    viewport.classList.toggle('can-right', x < max - 4);
    if (prev) prev.disabled = x <= 4;
    if (next) next.disabled = x >= max - 4;
    var nav = prev && prev.parentElement;
    if (nav) nav.style.visibility = max > 4 ? '' : 'hidden';
  }

  function nearestCardLeft(x) {
    var list = cards(), best = 0, bestD = Infinity, pad = padLeft();
    for (var i = 0; i < list.length; i++) {
      var left = list[i].offsetLeft - pad;
      var d = Math.abs(left - x);
      if (d < bestD) { bestD = d; best = left; }
    }
    return Math.max(0, Math.min(best, maxScroll()));
  }

  function page(dir) {
    var first = cards()[0];
    if (!first) return;
    var step = first.offsetWidth + 12;
    var perPage = Math.max(1, Math.floor(track.clientWidth / step));
    track.scrollTo({ left: nearestCardLeft(track.scrollLeft + dir * step * perPage), behavior: 'smooth' });
    setTimeout(updateNav, 450);
  }
  if (prev) prev.addEventListener('click', function() { stopGlide(); page(-1); });
  if (next) next.addEventListener('click', function() { stopGlide(); page(1); });

  // Mouse drag-to-scroll
  var down = false, dragging = false, startX = 0, startLeft = 0, suppressClick = false;
  var lastX = 0, lastT = 0, velocity = 0, glideId = 0;
  function stopGlide() { if (glideId) { cancelAnimationFrame(glideId); glideId = 0; } }
  // After a mouse drag, keep moving at the drag speed and ease to a stop
  function glide() {
    velocity *= 0.94;
    if (Math.abs(velocity) < 0.02) { glideId = 0; updateNav(); return; }
    track.scrollLeft -= velocity * 16;
    glideId = requestAnimationFrame(glide);
  }
  track.addEventListener('pointerdown', function(e) {
    if (e.pointerType !== 'mouse' || e.button !== 0) return;
    stopGlide();
    down = true; dragging = false;
    startX = lastX = e.clientX; startLeft = track.scrollLeft;
    lastT = performance.now(); velocity = 0;
  });
  track.addEventListener('pointermove', function(e) {
    if (!down) return;
    var dx = e.clientX - startX;
    if (!dragging && Math.abs(dx) > 5) {
      dragging = true;
      track.classList.add('is-dragging');
      try { track.setPointerCapture(e.pointerId); } catch (err) {}
    }
    if (dragging) {
      track.scrollLeft = startLeft - dx;
      var now = performance.now(), dt = now - lastT;
      if (dt > 0) velocity = 0.8 * ((e.clientX - lastX) / dt) + 0.2 * velocity; // px per ms
      lastX = e.clientX; lastT = now;
    }
  });
  function endDrag() {
    if (!down) return;
    down = false;
    if (!dragging) return;
    dragging = false;
    suppressClick = true;
    setTimeout(function() { suppressClick = false; }, 0);
    track.classList.remove('is-dragging');
    // No snapping: glide on with the drag speed (if the mouse was still moving)
    if (performance.now() - lastT > 80) velocity = 0;
    if (Math.abs(velocity) > 0.05) glideId = requestAnimationFrame(glide); else updateNav();
  }
  track.addEventListener('pointerup', endDrag);
  track.addEventListener('pointercancel', endDrag);
  track.addEventListener('lostpointercapture', endDrag);
  // A drag must not count as a tap on a card (which opens the item)
  track.addEventListener('click', function(e) {
    if (suppressClick) { e.stopPropagation(); e.preventDefault(); suppressClick = false; }
  }, true);

  track.addEventListener('scroll', updateNav, { passive: true });
  window.addEventListener('resize', updateNav);
  window.updateBestsellerNav = function() { track.scrollLeft = 0; updateNav(); };
})();

function escapeCouponText(s) {
  return String(s).replace(/[&<>"']/g, function(ch) {
    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
  });
}

// Coupon carousel: native swipe + snap, autoplay one card at a time, dots.
// Autoplay pauses while the user touches/drags/hovers, when the tab is
// hidden or the carousel is off-screen, and is off for reduced-motion users.
(function() {
  var carousel = document.getElementById('couponCarouselInner');
  var dotsEl = document.getElementById('couponDots');
  if (!carousel) return;

  var INTERVAL = 3500;        // ms between slides
  var RESUME_AFTER = 5000;    // ms after the last interaction
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var timer = null, resumeTimer = null;
  var paused = false, hovering = false, visible = true;

  function cards() { return carousel.querySelectorAll('.coupon-card'); }

  function currentIndex() {
    var list = cards(), best = 0, bestDist = Infinity;
    for (var i = 0; i < list.length; i++) {
      var d = Math.abs(list[i].offsetLeft - carousel.offsetLeft - carousel.scrollLeft);
      if (d < bestDist) { bestDist = d; best = i; }
    }
    return best;
  }

  function goTo(i) {
    var list = cards();
    if (!list.length) return;
    i = (i + list.length) % list.length;
    var left = list[i].offsetLeft - carousel.offsetLeft;
    carousel.scrollTo({ left: left, behavior: reduceMotion ? 'auto' : 'smooth' });
    // Scroll events keep the dots in sync while swiping; this also covers
    // browsers that coalesce events during programmatic smooth scrolls.
    setTimeout(updateDots, 500);
  }

  function renderDots() {
    if (!dotsEl) return;
    var n = cards().length;
    if (n < 2) { dotsEl.innerHTML = ''; return; }
    var html = '';
    for (var i = 0; i < n; i++) {
      html += '<button type="button" class="coupon-dot" aria-label="Show offer ' + (i + 1) + '" data-i="' + i + '"></button>';
    }
    dotsEl.innerHTML = html;
    updateDots();
  }

  function updateDots() {
    if (!dotsEl) return;
    var idx = currentIndex();
    var dots = dotsEl.querySelectorAll('.coupon-dot');
    for (var i = 0; i < dots.length; i++) {
      dots[i].classList.toggle('active', i === idx);
      dots[i].setAttribute('aria-current', i === idx ? 'true' : 'false');
    }
  }

  function tick() {
    if (paused || hovering || !visible || document.hidden) return;
    var list = cards();
    if (list.length < 2) return;
    var maxScroll = carousel.scrollWidth - carousel.clientWidth;
    // At the last reachable position, wrap back to the first coupon
    if (carousel.scrollLeft >= maxScroll - 4) goTo(0);
    else goTo(currentIndex() + 1);
  }

  function start() {
    stop();
    if (reduceMotion || cards().length < 2) return;
    timer = setInterval(tick, INTERVAL);
  }
  function stop() { if (timer) { clearInterval(timer); timer = null; } }

  // Any user interaction pauses autoplay, which resumes a while later
  function interacted() {
    paused = true;
    if (resumeTimer) clearTimeout(resumeTimer);
    resumeTimer = setTimeout(function() { paused = false; }, RESUME_AFTER);
  }
  carousel.addEventListener('touchstart', interacted, { passive: true });
  carousel.addEventListener('wheel', interacted, { passive: true });
  carousel.addEventListener('pointerdown', interacted);
  carousel.addEventListener('pointerenter', function(e) { if (e.pointerType === 'mouse') hovering = true; });
  carousel.addEventListener('pointerleave', function(e) { if (e.pointerType === 'mouse') hovering = false; });

  // Mouse drag-to-scroll on desktop (touch uses native scrolling)
  var dragging = false, dragX = 0, dragLeft = 0, dragMoved = false;
  carousel.addEventListener('mousedown', function(e) {
    dragging = true; dragMoved = false;
    dragX = e.pageX; dragLeft = carousel.scrollLeft;
    carousel.style.scrollSnapType = 'none';
    carousel.style.scrollBehavior = 'auto';
  });
  document.addEventListener('mousemove', function(e) {
    if (!dragging) return;
    var dx = e.pageX - dragX;
    if (Math.abs(dx) > 4) dragMoved = true;
    carousel.scrollLeft = dragLeft - dx;
  });
  document.addEventListener('mouseup', function() {
    if (!dragging) return;
    dragging = false;
    carousel.style.scrollSnapType = '';
    carousel.style.scrollBehavior = '';
    goTo(currentIndex());
  });
  // Don't treat the end of a drag as a tap (which would copy the coupon)
  carousel.addEventListener('click', function(e) {
    if (dragMoved) { e.stopPropagation(); e.preventDefault(); dragMoved = false; }
  }, true);

  carousel.addEventListener('scroll', updateDots, { passive: true });

  if (dotsEl) {
    dotsEl.addEventListener('click', function(e) {
      var b = e.target.closest('.coupon-dot');
      if (!b) return;
      interacted();
      goTo(parseInt(b.getAttribute('data-i'), 10));
    });
  }

  if ('IntersectionObserver' in window) {
    new IntersectionObserver(function(entries) {
      visible = entries[0].isIntersecting;
    }, { threshold: 0.3 }).observe(carousel);
  }

  // Called by loadCouponCarousel() once the coupon cards are rendered
  window.startCouponAutoScroll = function() {
    carousel.scrollLeft = 0;
    renderDots();
    start();
  };
})();

function copyCoupon(code) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(code).then(function() {
      showToast('Coupon ' + code + ' copied! Apply it at checkout.');
    }).catch(function() {
      fallbackCopy(code);
    });
  } else {
    fallbackCopy(code);
  }
}

function fallbackCopy(code) {
  var ta = document.createElement('textarea');
  ta.value = code;
  ta.style.position = 'fixed';
  ta.style.left = '-9999px';
  document.body.appendChild(ta);
  ta.select();
  try {
    document.execCommand('copy');
    showToast('Coupon ' + code + ' copied! Apply it at checkout.');
  } catch(e) {}
  document.body.removeChild(ta);
}

function showToast(msg, type) {
  if (window.RGNotify) return RGNotify.toast(msg, type || 'success', { html: true });
  type = type || 'success';
  var existing = document.querySelector('.toast-notification');
  if (existing) existing.remove();
  var icons = { success: '✓', error: '✕', info: 'ℹ', warning: '⚠' };
  var toast = document.createElement('div');
  toast.className = 'toast-notification ' + type;
  toast.innerHTML = '<span class="toast-icon">' + (icons[type] || icons.success) + '</span>' + msg;
  document.body.appendChild(toast);
  requestAnimationFrame(function() { toast.classList.add('show'); });
  setTimeout(function() {
    toast.classList.remove('show');
    setTimeout(function() { toast.remove(); }, 300);
  }, 2500);
}
</script>

<script>
// Iframe embed auto-resize: when this page is loaded inside an embed iframe,
// report the exact content height to the parent so the iframe always fits perfectly.
(function(){
  if (window.parent === window) return;
  document.documentElement.classList.add('in-iframe');
  document.body.classList.add('in-iframe');
  function getContentHeight() {
    var frame = document.querySelector('.phone-frame');
    if (frame) return Math.max(frame.scrollHeight, frame.offsetHeight);
    return document.body.scrollHeight;
  }
  function sendHeight() {
    var h = getContentHeight();
    try { window.parent.postMessage({ type: 'rg-embed-resize', height: h }, '*'); } catch(e) {}
  }
  sendHeight();
  setTimeout(sendHeight, 300);
  setTimeout(sendHeight, 1000);
  if (typeof ResizeObserver !== 'undefined') {
    try {
      var ro = new ResizeObserver(function(){ sendHeight(); });
      ro.observe(document.body);
      ro.observe(document.querySelector('.phone-frame') || document.body);
    } catch(e){}
  }
})();
</script>
<script>window.RG_MENU_URL = <?php echo json_encode(restaurantPageUrl('menu')); ?>;</script>
<script src="rg-nutrition.js?v=<?php echo @filemtime(__DIR__ . '/rg-nutrition.js'); ?>" defer></script>
<script src="rg-combos.js?v=<?php echo @filemtime(__DIR__ . '/rg-combos.js'); ?>" defer></script>
<script src="rg-banners.js?v=<?php echo @filemtime(__DIR__ . '/rg-banners.js'); ?>" defer></script>
<script src="rg-drag-scroll.js?v=<?php echo @filemtime(__DIR__ . '/rg-drag-scroll.js'); ?>" defer></script>
<?php include __DIR__ . '/call_waiter.php'; ?>
</body>
</html>
