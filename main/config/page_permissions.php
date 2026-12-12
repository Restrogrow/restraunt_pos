<?php
/**
 * Which permission each screen of the owner's dashboard belongs to.
 *
 * Only the Custom role uses this. The fixed roles go to their own dashboards (waiter, chef,
 * manager); the owner sees everything. A Custom member lands here, on the full dashboard, so the
 * sections they were not given have to come off the menu.
 *
 * **This is the menu, not the lock.** The lock is requirePermission() inside each API — hiding a
 * link stops someone wandering in, it does not stop someone typing. Both are needed and they are
 * not the same thing; nothing here should ever be the only check.
 *
 * Anything missing from this list is the owner's alone. That is deliberate: a screen nobody
 * thought about should stay shut rather than quietly open because it had no entry.
 */

require_once __DIR__ . '/authorization_config.php';

if (!defined('RG_PAGE_EVERYONE')) define('RG_PAGE_EVERYONE', '*');

if (!function_exists('rgPagePermissions')) {
    /** page id => the permission that opens it. RG_PAGE_EVERYONE means any signed-in staff member. */
    function rgPagePermissions(): array
    {
        return [
            // always available: the shell itself, the help page, and your own profile
            'dashboardPage'         => RG_PAGE_EVERYONE,
            'howToPage'             => RG_PAGE_EVERYONE,
            'profilePage'           => RG_PAGE_EVERYONE,

            // orders and the counter
            'posPage'               => PERMISSION_MANAGE_ORDERS,
            'ordersPage'            => PERMISSION_MANAGE_ORDERS,
            'onlineOrdersPage'      => PERMISSION_MANAGE_ORDERS,
            'waiterRequestsPage'    => PERMISSION_MANAGE_ORDERS,
            'cateringPage'          => PERMISSION_MANAGE_ORDERS,
            'kotPage'               => PERMISSION_VIEW_KOT,
            'paymentsPage'          => PERMISSION_MANAGE_PAYMENTS,
            'cashbookPage'          => PERMISSION_MANAGE_CASH,
            'creditPage'            => PERMISSION_MANAGE_CREDIT,
            'discountsPage'         => PERMISSION_APPROVE_DISCOUNT,

            // the floor
            'tablesPage'            => PERMISSION_MANAGE_TABLES,
            'qrCodesPage'           => PERMISSION_MANAGE_TABLES,
            'tableMapPage'          => PERMISSION_MANAGE_TABLES,
            'roomsPage'             => PERMISSION_MANAGE_TABLES,
            'areaPage'              => PERMISSION_MANAGE_AREAS,
            'reservationsPage'      => PERMISSION_MANAGE_RESERVATIONS,

            // the menu
            'menuPage'              => PERMISSION_MANAGE_MENU,
            'menuItemsPage'         => PERMISSION_MANAGE_MENU,
            'addonsPage'            => PERMISSION_MANAGE_MENU,
            'galleryPage'           => PERMISSION_MANAGE_MENU,
            'mealPlansPage'         => PERMISSION_MANAGE_MENU,
            'inventoryPage'         => PERMISSION_MANAGE_INVENTORY,

            // customers
            'customersPage'         => PERMISSION_MANAGE_CUSTOMERS,
            'blocklistPage'         => PERMISSION_MANAGE_CUSTOMERS,
            'feedbackPage'          => PERMISSION_MANAGE_CUSTOMERS,
            'mealSubscriptionsPage' => PERMISSION_MANAGE_CUSTOMERS,
            'customerSegmentsPage'  => PERMISSION_MANAGE_CUSTOMERS,

            // offers and loyalty
            'couponsPage'           => PERMISSION_MANAGE_COUPONS,
            'offersHomePage'        => PERMISSION_MANAGE_LOYALTY,
            'offerFiltersPage'      => PERMISSION_MANAGE_LOYALTY,
            'dealsPage'             => PERMISSION_MANAGE_LOYALTY,
            'todaysSpecialPage'     => PERMISSION_MANAGE_LOYALTY,
            'upsellPage'            => PERMISSION_MANAGE_LOYALTY,
            'scratchPage'           => PERMISSION_MANAGE_LOYALTY,
            'walletPage'            => PERMISSION_MANAGE_LOYALTY,
            'referralsPage'         => PERMISSION_MANAGE_LOYALTY,
            'growthSettingsPage'    => PERMISSION_MANAGE_LOYALTY,
            'growthReportsPage'     => PERMISSION_MANAGE_LOYALTY,

            // the books
            'reportsPage'           => PERMISSION_VIEW_REPORTS,
            'analyticsPage'         => PERMISSION_VIEW_REPORTS,
            'bestsellersPage'       => PERMISSION_VIEW_REPORTS,
            'attendancePage'        => PERMISSION_MANAGE_ATTENDANCE,
            'payrollPage'           => PERMISSION_MANAGE_ATTENDANCE,

            // settings and the website
            'settingsPage'          => PERMISSION_MANAGE_SETTINGS,
            'gatewayPage'           => PERMISSION_MANAGE_SETTINGS,
            'deliveryPage'          => PERMISSION_MANAGE_SETTINGS,
            'websiteThemePage'      => PERMISSION_MANAGE_SETTINGS,
            'policyPagesPage'       => PERMISSION_MANAGE_SETTINGS,
            'embedPage'             => PERMISSION_MANAGE_SETTINGS,
            'seoPage'               => PERMISSION_MANAGE_SETTINGS,
            'googleBusinessPage'    => PERMISSION_MANAGE_SETTINGS,

            // riders: the map and the board are floor work, the settings are not
            'deliveryMapPage'       => PERMISSION_MANAGE_ORDERS,
            'ridersPage'            => PERMISSION_MANAGE_ORDERS,

            // Left out on purpose, so they stay the owner's: staffPage (its APIs are Admin-only
            // anyway), apiKeysPage, whatsappPage, waOrderPage, ownerManagerPage, aiAppsPage and the
            // marketing studio pages.
        ];
    }

    /** The pages this signed-in person may open. */
    function rgAllowedPages(): array
    {
        $map = rgPagePermissions();
        $out = [];
        foreach ($map as $page => $perm) {
            if ($perm === RG_PAGE_EVERYONE || hasPermission($perm)) $out[] = $page;
        }
        return $out;
    }
}
