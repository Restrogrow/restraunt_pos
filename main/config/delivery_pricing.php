<?php
/**
 * Delivery charged on the size of the order: free at or above a threshold, otherwise a percentage
 * of the order. "Free over Rs.500, otherwise 10%" — a shape none of the three older models (flat
 * packaging charge, per-km, pincode zone) could express.
 *
 * One function, used by every way an order can arrive — the customer website and QR ordering
 * (process_website_order.php), the POS, and WhatsApp ordering — so the number a customer is shown
 * is the number the order is actually charged.
 *
 * Priority: when a restaurant switches this on it decides the delivery charge outright, replacing
 * per-km and zone pricing for that order. Adding a percentage on top of a per-km charge would mean
 * two delivery charges on one bill, which no restaurant asked for and no customer would follow.
 */

if (!function_exists('dpvEnabled')) {

    /** Whether this restaurant prices delivery by order value. $row is a users row (or a subset). */
    function dpvEnabled(?array $row): bool
    {
        return !empty($row['enable_order_value_delivery']);
    }

    /**
     * The delivery charge for an order of $subtotal, or null when this model is not in use (so the
     * caller keeps whatever per-km or zone charge it already worked out).
     *
     * $subtotal is the items total — not including delivery, tax or packaging. Charging a
     * percentage of a figure that already had delivery in it would compound on itself.
     */
    function dpvCharge(?array $row, float $subtotal): ?float
    {
        if (!dpvEnabled($row)) return null;

        $freeAbove = (float)($row['delivery_free_above'] ?? 0);
        $percent   = (float)($row['delivery_percent'] ?? 0);

        // at or above the free level — the common case the restaurant is advertising
        if ($freeAbove > 0 && $subtotal >= $freeAbove) return 0.0;

        if ($percent <= 0) return 0.0;      // switched on but no percentage set: delivery is free
        if ($subtotal <= 0) return 0.0;     // nothing ordered yet

        return round($subtotal * $percent / 100, 2);
    }

    /**
     * What to tell the customer, or '' when there is nothing to say. Shown in the cart and at
     * checkout so the charge never appears without an explanation.
     */
    function dpvNote(?array $row, float $subtotal, string $currency = ''): string
    {
        if (!dpvEnabled($row)) return '';
        $freeAbove = (float)($row['delivery_free_above'] ?? 0);
        $percent   = (float)($row['delivery_percent'] ?? 0);
        if ($freeAbove <= 0 || $percent <= 0) return '';

        if ($subtotal >= $freeAbove) return 'Free delivery on this order';

        $short = $freeAbove - $subtotal;
        return 'Add ' . $currency . number_format(ceil($short)) . ' more for free delivery'
            . ' (otherwise ' . rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '% delivery)';
    }
}
