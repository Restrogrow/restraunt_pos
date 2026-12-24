<?php
/**
 * Order State Machine — guards against illegal status transitions
 * and concurrent-write corruption for the orders table.
 *
 * Two independent state machines:
 *   1) order_status — lifecycle of an order (Pending → Preparing → Ready → Served → Completed)
 *   2) payment_status — lifecycle of payment (Pending → Paid/Refunded, Pending → Failed)
 *
 * Every status update SHOULD go through validateAndUpdateOrderStatus() or
 * validateAndUpdatePaymentStatus() which atomically:
 *   a) lock the row (SELECT … FOR UPDATE)
 *   b) check the current status
 *   c) validate the transition
 *   d) execute the UPDATE
 */

// ─── Order Status (order_status) ─────────────────────────────────────────────
// DB ENUM: ('Scheduled', 'Pending', 'Accepted', 'Preparing', 'Ready', 'Served', 'Completed', 'Cancelled', 'Rejected')
//
// Valid forward transitions:
//   Scheduled → Pending, Cancelled
//   Pending   → Preparing, Cancelled, Accepted, Rejected
//   Accepted  → Preparing, Cancelled
//   Preparing → Ready, Cancelled
//   Ready     → Served, Cancelled
//   Served    → Completed
//   Completed → ∅  (terminal)
//   Cancelled → ∅  (terminal)
//   Rejected  → ∅  (terminal)
//
// 'Scheduled' is a "not yet placed with the kitchen" holding state for
// customer order-ahead requests — see scheduled_order_helpers.php. It's
// invisible to the KOT/kitchen board until activateDueScheduledOrders()
// moves it to Pending at (or after) its scheduled_at time.

if (!defined('ORDER_STATUS_TRANSITIONS')) {
    define('ORDER_STATUS_TRANSITIONS', serialize([
        'Scheduled' => ['Pending', 'Cancelled'],
        'Pending'   => ['Preparing', 'Cancelled', 'Accepted', 'Rejected'],
        'Accepted'  => ['Preparing', 'Cancelled'],
        'Preparing' => ['Ready', 'Cancelled'],
        'Ready'     => ['Served', 'Cancelled'],
        'Served'    => ['Completed'],
        'Completed' => [],
        'Cancelled' => [],
        'Rejected'  => [],
    ]));
}

// 'Failed' is intentionally absent — orders.payment_status is
// enum('Pending','Paid','Partially Paid','Refunded'), so validating a
// transition TO 'Failed' would pass here and then throw a raw PDOException
// at the UPDATE below (STRICT_TRANS_TABLES rejects the out-of-enum value).
// No caller has ever passed 'Failed' to validateAndUpdatePaymentStatus()
// (checked: confirm_payment_proof.php, phonepe_order_callback.php,
// phonepe_order_payment.php, reconcile_pending_payments.php all only ever
// pass 'Paid') — a failed gateway attempt is handled by simply not calling
// this function, leaving payment_status at 'Pending' for retry.
if (!defined('PAYMENT_STATUS_TRANSITIONS')) {
    define('PAYMENT_STATUS_TRANSITIONS', serialize([
        'Pending'        => ['Paid', 'Partially Paid', 'Refunded'],
        'Paid'           => ['Refunded', 'Partially Paid'],
        'Partially Paid' => ['Paid', 'Refunded'],
        'Refunded'       => [],
    ]));
}

// ─── Lookup helpers ──────────────────────────────────────────────────────────

function getAllowedOrderStatusTransitions(): array {
    return unserialize(ORDER_STATUS_TRANSITIONS);
}

function getAllowedPaymentStatusTransitions(): array {
    return unserialize(PAYMENT_STATUS_TRANSITIONS);
}

/**
 * Get the list of legal next statuses from a given status.
 */
function getNextOrderStatuses(string $currentStatus): array {
    $map = getAllowedOrderStatusTransitions();
    return $map[$currentStatus] ?? [];
}

/**
 * Check whether a transition is allowed.
 */
function isAllowedOrderStatusTransition(string $currentStatus, string $newStatus): bool {
    return in_array($newStatus, getNextOrderStatuses($currentStatus), true);
}

function isAllowedPaymentStatusTransition(string $currentStatus, string $newStatus): bool {
    $map = getAllowedPaymentStatusTransitions();
    return isset($map[$currentStatus]) && in_array($newStatus, $map[$currentStatus], true);
}

/**
 * Return an ORDER BY / LIMIT sub-priority for status-based locking.
 * Higher priority = more "locked in" statuses.
 */
function orderStatusLockPriority(string $status): int {
    $p = [
        'Completed' => 10,
        'Cancelled' => 10,
        'Rejected'  => 10,
        'Served'    => 8,
        'Ready'     => 6,
        'Preparing' => 4,
        'Accepted'  => 3,
        'Pending'   => 2,
        'Scheduled' => 1,
    ];
    return $p[$status] ?? 0;
}

/**
 * Customer-facing notifications (WhatsApp, push, e-mail) fire from
 * validateAndUpdateOrderStatus() at the bottom of this file. A caller working
 * through a backlog turns them off first — see config/stale_orders.php, which
 * closes orders nobody ever answered. Telling someone their order from last
 * August was "cancelled, a refund is on its way" is worse than saying nothing,
 * and 150 of those at once is worse still.
 *
 * Call with true/false to set, with nothing to read. Deliberately a function
 * and not a constant: the stale-order cron flips it per order, quiet for the
 * old ones and loud for the ones placed yesterday.
 */
function rgOrderNotifyQuiet(?bool $set = null): bool {
    static $quiet = false;
    if ($set !== null) $quiet = $set;
    return $quiet;
}

// ─── Atomic UPDATE helpers (SELECT…FOR UPDATE + transition guard) ────────────

/**
 * Atomically validate and update order_status with row-level locking.
 *
 * The caller MUST have started a transaction via $conn->beginTransaction()
 * before calling this function. This function performs SELECT … FOR UPDATE
 * to prevent concurrent-write corruption.
 *
 * @param PDO         $conn          Active DB connection (inside a transaction)
 * @param int         $orderId       Order ID
 * @param string      $newStatus     Desired new status
 * @param array       $extraSet      Extra SET clauses as ["column = ?", …]
 * @param array       $extraParams   Values for extraSet
 * @param string|null $restaurantId  Scopes lock/update to this restaurant
 * @param string|null $appendNotes   If set, appends text to existing notes in the update
 *
 * @return array ['success' => bool, 'message' => string, 'current_status' => string|null]
 *
 * @throws Exception on DB errors
 */
function validateAndUpdateOrderStatus(
    PDO $conn,
    int $orderId,
    string $newStatus,
    array $extraSet = [],
    array $extraParams = [],
    ?string $restaurantId = null,
    ?string $appendNotes = null
): array {
    // 1. Lock the row and read current status + notes
    $sql = 'SELECT id, order_status, payment_status, notes, restaurant_id FROM orders WHERE id = ?';
    $params = [$orderId];
    if ($restaurantId !== null) {
        $sql .= ' AND restaurant_id = ?';
        $params[] = $restaurantId;
    }
    $sql .= ' FOR UPDATE';

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        return ['success' => false, 'message' => 'Order not found', 'current_status' => null];
    }

    $currentStatus = $order['order_status'];

    // 2. Check if already in target status
    if ($currentStatus === $newStatus) {
        return ['success' => false, 'message' => "Order is already {$currentStatus}", 'current_status' => $currentStatus];
    }

    // 3. Validate transition
    if (!isAllowedOrderStatusTransition($currentStatus, $newStatus)) {
        $allowed = getNextOrderStatuses($currentStatus);
        $msg = 'Illegal transition: cannot change from ' . $currentStatus . ' to ' . $newStatus;
        if (!empty($allowed)) {
            $msg .= '. Allowed: ' . implode(', ', $allowed);
        } else {
            $msg .= ' — ' . $currentStatus . ' is a terminal state';
        }
        // Log state machine violation to error monitor
        if (function_exists('logStateMachineViolation')) {
            logStateMachineViolation($conn, $orderId, $currentStatus, $newStatus, $restaurantId ?? $order['restaurant_id'] ?? null);
        }
        return ['success' => false, 'message' => $msg, 'current_status' => $currentStatus];
    }

    // 4. Build SET clauses
    $setClauses = ['order_status = ?', 'updated_at = CURRENT_TIMESTAMP'];
    $allParams  = [$newStatus];

    // 4a. Handle notes appending
    if ($appendNotes !== null) {
        $existingNotes = $order['notes'] ?? '';
        $newNotes = $existingNotes ? $existingNotes . ' ' . $appendNotes : $appendNotes;
        $setClauses[] = 'notes = ?';
        $allParams[] = $newNotes;
    }

    // 4b. Handle extra SET clauses
    foreach ($extraSet as $i => $clause) {
        $setClauses[] = $clause;
        if (isset($extraParams[$i])) {
            $allParams[] = $extraParams[$i];
        }
    }

    $allParams[] = $orderId;
    if ($restaurantId !== null) {
        $allParams[] = $restaurantId;
    }

    $updateSql = 'UPDATE orders SET ' . implode(', ', $setClauses) . ' WHERE id = ?';
    if ($restaurantId !== null) {
        $updateSql .= ' AND restaurant_id = ?';
    }

    $updateStmt = $conn->prepare($updateSql);
    $updateStmt->execute($allParams);

    // The kitchen is told the moment an order is accepted - whatever kind of order it is.
    //
    // Until now a kitchen ticket was only ever made for a guest sitting at a table (see
    // fireOrderConfirmedActions, which calls createDineInKOT inside a Dine-in-with-a-table
    // branch). So a website Delivery or Takeaway order appeared on the Orders screen and
    // nowhere else: no ticket on the kitchen display, nothing out of the kitchen printer.
    // Over sixty days that was 111 orders across 12 restaurants - food nobody in the kitchen
    // was ever shown. The POS has been writing table-less Takeaway tickets all along and the
    // kitchen board has never filtered on order type, so there was nothing holding it back.
    //
    // Made on accept, not when the order arrives, so an order the restaurant rejects never
    // reaches the line. createDineInKOT (name is historical) refuses to make a second ticket
    // for an order that already has one, so running this on both Accepted and Preparing is safe.
    if ($newStatus === 'Accepted' || $newStatus === 'Preparing') {
        try {
            $ticketRid = $restaurantId ?? ($order['restaurant_id'] ?? null);
            if ($ticketRid) {
                $hasTicket = $conn->prepare('SELECT 1 FROM kot WHERE order_id = ? LIMIT 1');
                $hasTicket->execute([$orderId]);
                if (!$hasTicket->fetchColumn()) {
                    $fullStmt2 = $conn->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
                    $fullStmt2->execute([$orderId]);
                    $fullOrder2 = $fullStmt2->fetch(PDO::FETCH_ASSOC);
                    // A POS bill writes its own tickets from the till. A meal-plan delivery is not
                    // cooked to order and would bury the board, so it stays off it as before.
                    $src = $fullOrder2 ? (string)($fullOrder2['source'] ?? '') : '';
                    if ($fullOrder2 && $src !== 'pos' && $src !== 'subscription') {
                        $itStmt2 = $conn->prepare('SELECT menu_item_id AS id, item_name AS name, variation_name, quantity, unit_price AS price, addons, notes FROM order_items WHERE order_id = ?');
                        $itStmt2->execute([$orderId]);
                        $ticketItems = [];
                        foreach ($itStmt2->fetchAll(PDO::FETCH_ASSOC) as $ri) {
                            $ticketItems[] = [
                                'id' => $ri['id'],
                                'name' => $ri['name'],
                                'variation_name' => $ri['variation_name'],
                                'quantity' => (int)$ri['quantity'],
                                'price' => (float)$ri['price'],
                                'addons' => $ri['addons'] ? json_decode($ri['addons'], true) : [],
                                'notes' => $ri['notes'] ?? null,
                            ];
                        }
                        if ($ticketItems) {
                            require_once __DIR__ . '/order_confirmation.php';
                            createDineInKOT($conn, $ticketRid, $fullOrder2, $ticketItems);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // never block the accept itself: the order still moves, the ticket is just missing
            error_log('kitchen ticket on accept, order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    // Growth module hook: award loyalty points / complete a pending referral
    // exactly once, the moment an order lands on 'Completed'. Runs inside
    // the same lock/transaction as the status update above. Failures here
    // must never break order completion, so they're swallowed and logged.
    if ($newStatus === 'Completed') {
        try {
            $orderRestaurantId = $restaurantId ?? ($order['restaurant_id'] ?? null);
            if ($orderRestaurantId) {
                $detailStmt = $conn->prepare('SELECT * FROM orders WHERE id = ?');
                $detailStmt->execute([$orderId]);
                $detail = $detailStmt->fetch(PDO::FETCH_ASSOC);
                // a meal-plan delivery (₹0, paid with plan credits) earns nothing: no stamps, milestones or referral
                $isPlanDelivery = $detail && (($detail['source'] ?? '') === 'subscription' || !empty($detail['subscription_id']) || (float)$detail['total'] <= 0);
                if ($detail && !empty($detail['customer_phone']) && !$isPlanDelivery) {
                    // Loyalty on every channel (website, POS, table): a POS / waiter
                    // order's phone gets a customer record the first time, so it earns too.
                    // The program type decides what's earned (points here; stamps and
                    // milestones in loyalty_engine.php; cashback via the wallet hook).
                    require_once __DIR__ . '/loyalty_autopilot.php';
                    require_once __DIR__ . '/vip_membership.php';
                    $fullStmt = $conn->prepare('SELECT * FROM orders WHERE id = ?');
                    $fullStmt->execute([$orderId]);
                    $fullOrder = $fullStmt->fetch(PDO::FETCH_ASSOC);
                    $customerId = $fullOrder ? loyaltyEnsureCustomerForOrder($conn, $fullOrder) : null;
                    if ($customerId) {
                        $growthSettingsNow = getGrowthSettings($conn, $orderRestaurantId);
                        if (loyaltyProgramType($growthSettingsNow) === 'points') {
                            awardLoyaltyPoints($conn, $orderRestaurantId, $customerId, $orderId, (float)$detail['total']);
                        }
                        // points programs reward the referrer with points; the others
                        // give both friends a gift code (autopilot, in loyaltyOnOrderCompleted)
                        if (loyaltyProgramType($growthSettingsNow) === 'points') {
                            completeReferralIfPending($conn, $orderRestaurantId, $customerId);
                        }
                        loyaltyOnOrderCompleted($conn, $orderId, $customerId);
                    }
                }
            }
        } catch (Exception $e) {
            error_log('Growth module hook failed for order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    // Growth module hook: an order cancelled before reaching Completed can
    // still have had loyalty points redeemed against it at checkout — give
    // those back. (Points can't have been *earned* yet on this path, since
    // awarding only happens on Completed, and Completed is a terminal state
    // that can't transition to Cancelled — see reverseLoyaltyForOrder().)
    if ($newStatus === 'Cancelled' || $newStatus === 'Rejected') {
        try {
            $orderRestaurantId = $restaurantId ?? ($order['restaurant_id'] ?? null);
            if ($orderRestaurantId) {
                require_once __DIR__ . '/growth_helpers.php';
                reverseLoyaltyForOrder($conn, $orderRestaurantId, $orderId, strtolower($newStatus));
            }
        } catch (Exception $e) {
            error_log('Growth module cancellation reversal failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        // A website order added its total and a visit to the customer's record when it was placed
        // (process_website_order.php); a cancelled / rejected one takes them back, so fake orders can't
        // push someone into a higher loyalty tier. Runs once: an order is cancelled only once.
        try {
            $sp = $conn->prepare("SELECT restaurant_id, customer_phone, total, source FROM orders WHERE id = ?");
            $sp->execute([$orderId]);
            $so = $sp->fetch(PDO::FETCH_ASSOC);
            if ($so && $so['source'] === 'website' && (string)$so['customer_phone'] !== '') {
                $conn->prepare("UPDATE customers SET total_spent = GREATEST(0, total_spent - ?), total_visits = GREATEST(0, total_visits - 1) WHERE restaurant_id = ? AND phone = ?")
                     ->execute([(float)$so['total'], $so['restaurant_id'], $so['customer_phone']]);
            }
        } catch (PDOException $e) {
            error_log('Customer spend reversal failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        // A meal-plan delivery (subscription_delivery_generator.php) used one credit for its day: give it back
        // once nothing of that day is still on (a "both" plan has a lunch and a dinner order on one credit).
        // Runs once: an order is cancelled only once, and the last one of the day is the one that refunds.
        try {
            $ms = $conn->prepare("SELECT subscription_id, delivery_date FROM orders WHERE id = ?");
            $ms->execute([$orderId]);
            $md = $ms->fetch(PDO::FETCH_ASSOC);
            if ($md && !empty($md['subscription_id']) && !empty($md['delivery_date'])) {
                $left = $conn->prepare("SELECT COUNT(*) FROM orders WHERE subscription_id = ? AND delivery_date = ? AND order_status NOT IN ('Cancelled', 'Rejected')");
                $left->execute([(int)$md['subscription_id'], $md['delivery_date']]);
                if ((int)$left->fetchColumn() === 0) {
                    $conn->prepare("UPDATE customer_meal_subscriptions SET credits_used = GREATEST(credits_used - 1, 0),
                            status = IF(status = 'completed', 'active', status) WHERE id = ?")->execute([(int)$md['subscription_id']]);
                }
            }
        } catch (PDOException $e) {
            // no subscription columns on this database yet: nothing to give back
            if (strpos($e->getMessage(), 'Unknown column') === false) error_log('Meal credit refund failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        // Cascade to the linked KOT (kot.order_id — see kot_operations.php's
        // ensureKotSchema()) so a cancelled order's ticket stops showing as
        // active on the kitchen/KOT board. Without this the kitchen would
        // keep cooking an order that's already been cancelled, since
        // get_kot.php only filters out Completed/Cancelled tickets.
        try {
            $conn->prepare(
                "UPDATE kot SET kot_status = 'Cancelled', updated_at = CURRENT_TIMESTAMP
                 WHERE order_id = ? AND kot_status NOT IN ('Completed', 'Cancelled')"
            )->execute([$orderId]);
        } catch (PDOException $e) {
            error_log('KOT cancellation cascade failed for order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    // Wallet hook (Offers > Wallet): money paid from the wallet goes back when
    // an order is cancelled or rejected; cashback lands when it's completed.
    // Once per order; never blocks the status change.
    if (in_array($newStatus, ['Cancelled', 'Rejected', 'Completed'], true)) {
        try {
            require_once __DIR__ . '/wallet_helpers.php';
            walletOrderStatusHook($conn, $orderId, $newStatus);
        } catch (Exception $e) {
            error_log('Wallet hook failed for order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    // Waiter "order Ready" push notification is intentionally NOT fired
    // here. It used to be, but that meant sending a synchronous network
    // call to the push service while still holding this row's FOR UPDATE
    // lock inside the caller's open transaction — a slow push response
    // could hold up other operations on the same order. It now lives in
    // notifyWaitersOrderReady() (push_notification.php), called by callers
    // of this function AFTER they commit — see update_order_status.php and
    // kot_operations.php.

    // stock follows the order once the caller has committed (taken out, or put back on cancel / reject)
    require_once __DIR__ . '/inventory_engine.php';
    invKick($conn, (string)$order['restaurant_id']);

    // WhatsApp orders: tell the customer in their chat. Sent after the request is done (the caller
    // has committed by then, and this row lock is long gone); it reads the saved status, so a
    // rolled-back change sends nothing.
    if (strpos((string)$order['notes'], '[WhatsApp order]') === 0 && !rgOrderNotifyQuiet()) {
        static $waQueued = [];
        if (empty($waQueued[$orderId])) {
            $waQueued[$orderId] = true;
            register_shutdown_function(function () use ($conn, $orderId) {
                if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
                require_once __DIR__ . '/wa_order_engine.php';
                woNotifyStatus($conn, $orderId);
            });
        }
    }

    // push notification to the customer's phone, if they turned it on for this order (also after the request is done)
    if (!rgOrderNotifyQuiet()) {
        try {
            require_once __DIR__ . '/customer_push.php';
            cpQueue($conn, $orderId);
        } catch (Throwable $e) { error_log('cpQueue: ' . $e->getMessage()); }
    }

    // email updates to the customer (accepted, ready, on the way, e-bill), also after the request is done
    static $mailQueued = [];
    if (!rgOrderNotifyQuiet() && empty($mailQueued[$orderId . ':' . $newStatus])) {
        $mailQueued[$orderId . ':' . $newStatus] = true;
        register_shutdown_function(function () use ($conn, $orderId) {
            try {
                require_once __DIR__ . '/mail_engine.php';
                mailOrderStatus($conn, $orderId);
            } catch (Throwable $e) { error_log('mailOrderStatus: ' . $e->getMessage()); }
        });
    }

    return [
        'success'       => true,
        'message'       => "Order status updated from {$currentStatus} to {$newStatus}",
        'current_status' => $currentStatus,
    ];
}

/**
 * Atomically validate and update payment_status with row-level locking.
 *
 * The caller MUST have started a transaction via $conn->beginTransaction()
 * before calling this function. This function performs SELECT … FOR UPDATE
 * to prevent concurrent-write corruption.
 *
 * @param PDO    $conn         Database connection (inside an active transaction)
 * @param int    $orderId      Order ID
 * @param string $newStatus    Desired new payment status
 * @param string|null $restaurantId  If set, scopes lock/update to this restaurant
 *
 * @return array ['success' => bool, 'message' => string]
 *
 * @throws Exception on DB errors
 */
function validateAndUpdatePaymentStatus(
    PDO $conn,
    int $orderId,
    string $newStatus,
    ?string $restaurantId = null
): array {
    $sql = 'SELECT id, payment_status, restaurant_id FROM orders WHERE id = ?';
    $params = [$orderId];
    if ($restaurantId !== null) {
        $sql .= ' AND restaurant_id = ?';
        $params[] = $restaurantId;
    }
    $sql .= ' FOR UPDATE';

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        return ['success' => false, 'message' => 'Order not found'];
    }

    $currentStatus = $order['payment_status'];

    if ($currentStatus === $newStatus) {
        return ['success' => true, 'transitioned' => false, 'message' => "Payment already {$currentStatus}"];
    }

    if (!isAllowedPaymentStatusTransition($currentStatus, $newStatus)) {
        $map = getAllowedPaymentStatusTransitions();
        $allowed = $map[$currentStatus] ?? [];
        $msg = 'Illegal payment transition: cannot go from ' . $currentStatus . ' to ' . $newStatus;
        if (!empty($allowed)) {
            $msg .= '. Allowed: ' . implode(', ', $allowed);
        }
        // Log state machine violation to error monitor
        if (function_exists('logStateMachineViolation')) {
            logStateMachineViolation($conn, $orderId, $currentStatus, $newStatus, $restaurantId ?? $order['restaurant_id'] ?? null);
        }
        return ['success' => false, 'transitioned' => false, 'message' => $msg];
    }

    $updateStmt = $conn->prepare('UPDATE orders SET payment_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $updateStmt->execute([$newStatus, $orderId]);

    // Growth module hook: a refunded order needs its loyalty effects
    // reversed — points earned on it clawed back, points redeemed against
    // it given back. This is the path that matters most, since an order
    // usually reaches Completed (and earns points) before anyone refunds
    // it; order_status can't go Completed → Cancelled to hit the other hook.
    if ($newStatus === 'Refunded') {
        try {
            $orderRestaurantId = $restaurantId ?? ($order['restaurant_id'] ?? null);
            if ($orderRestaurantId) {
                require_once __DIR__ . '/growth_helpers.php';
                reverseLoyaltyForOrder($conn, $orderRestaurantId, $orderId, 'refunded');
            }
        } catch (Exception $e) {
            error_log('Growth module refund reversal failed for order ' . $orderId . ': ' . $e->getMessage());
        }
        try {
            require_once __DIR__ . '/wallet_helpers.php';
            walletOrderStatusHook($conn, $orderId, 'Refunded');
        } catch (Throwable $e) {
            error_log('Wallet refund for order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    // 'transitioned' => true means THIS call is the one that actually moved
    // payment_status into $newStatus (as opposed to it already being there,
    // or a retry losing a race under the FOR UPDATE lock). Callers that need
    // to fire one-time side effects (KOT creation, notifications, emails) on
    // "payment just became Paid" should gate on this flag, not just 'success'.
    return ['success' => true, 'transitioned' => true, 'message' => "Payment updated from {$currentStatus} to {$newStatus}"];
}

if (!function_exists('advanceLinkedOrderWithKitchen')) {
    /**
     * Keep a linked order (e.g. a website dine-in order) in step with its
     * kitchen ticket: ticket Preparing → order Preparing, ticket Ready /
     * Completed → order Ready. Only ever moves forward, one allowed step at a
     * time (Pending/Accepted → Preparing → Ready → Served → Completed), so it
     * never skips the order state machine and never touches a finished or
     * cancelled order.
     *
     * On a full kitchen it stops at Ready and staff mark Served/Completed. On a
     * one-step kitchen (Settings › Ordering › Kitchen ticket steps) there is no
     * cooking-then-ready to report and the button on the ticket says "Complete
     * order", so it is given 'Completed' and walks the whole way: otherwise the
     * order sat in Orders under New for ever while the kitchen had long finished
     * with it. Loyalty points still fire once, on that last step, because every
     * step goes through validateAndUpdateOrderStatus.
     *
     * An order with a kitchen ticket and a bar ticket (config/prep_stations.php)
     * is Ready only when both are: until then it stays at Preparing.
     * Returns true when this call moved the order onto $target.
     */
    function advanceLinkedOrderWithKitchen($conn, $orderId, $target, $restaurant_id, $kotId = 0) {
        if (!$orderId || !function_exists('validateAndUpdateOrderStatus')) return false;
        if (($target === 'Ready' || $target === 'Completed') && $kotId) {
            require_once __DIR__ . '/prep_stations.php';
            if (stationOtherTicketsOpen($conn, (int)$orderId, (int)$kotId) > 0) $target = 'Preparing';
        }
        $rank = ['Pending' => 0, 'Accepted' => 1, 'Preparing' => 2, 'Ready' => 3, 'Served' => 4, 'Completed' => 5];
        if (!isset($rank[$target])) return false;
        $st = $conn->prepare("SELECT order_status FROM orders WHERE id = ? AND restaurant_id = ?");
        $st->execute([$orderId, $restaurant_id]);
        $current = $st->fetchColumn();
        if ($current === false || !isset($rank[$current]) || $rank[$current] >= $rank[$target]) return false;
        foreach (['Preparing', 'Ready', 'Served', 'Completed'] as $step) {
            if ($rank[$step] <= $rank[$current]) continue;
            $r = validateAndUpdateOrderStatus($conn, (int)$orderId, $step, [], [], $restaurant_id);
            if (empty($r['success'])) {
                error_log('advanceLinkedOrderWithKitchen: order ' . $orderId . ' → ' . $step . ' skipped: ' . ($r['message'] ?? ''));
                return false;
            }
            $current = $step;
            if ($step === $target) return true;
        }
        return false;
    }
}

if (!function_exists('kotNotifyReady')) {
    /** "Order ready" (or "Drinks ready" for a bar ticket) push to the waiters; never fails the kitchen's request. */
    function kotNotifyReady($conn, $restaurant_id, int $orderId, string $station = '') {
        try {
            require_once __DIR__ . '/../config/push_notification.php';
            notifyWaitersOrderReady($conn, (string)$restaurant_id, $orderId, $station);
        } catch (Throwable $e) {
            error_log('kot_operations.php: waiter notification failed (non-fatal): ' . $e->getMessage());
        }
        // a delivery order the kitchen just made ready: its Shiprocket Quick rider (config/quick_delivery.php)
        require_once __DIR__ . '/../config/quick_delivery.php';
        qdAfterOrderChange($conn, (string)$restaurant_id, $orderId);
    }
}

if (!function_exists('linkWebsiteKotToOrder')) {
    /**
     * Website dine-in tickets ("Order #ORD-… - Website Order") belong to an
     * order that already exists. Older tickets were saved without kot.order_id,
     * so marking them Ready/Complete created a second, 'Paid' order from the
     * ticket and double-counted the sale. Link such a ticket to its real order
     * (by order number, same restaurant) before acting on it.
     */
    function linkWebsiteKotToOrder($conn, array &$kot, $restaurant_id) {
        if (!empty($kot['order_id'])) return;
        if (!preg_match('/^Order #(\S+) - Website Order/', (string)($kot['notes'] ?? ''), $m)) return;
        $st = $conn->prepare("SELECT id FROM orders WHERE order_number = ? AND restaurant_id = ? LIMIT 1");
        $st->execute([$m[1], $restaurant_id]);
        $orderId = (int)$st->fetchColumn();
        if (!$orderId) return;
        try {
            $conn->prepare("UPDATE kot SET order_id = ? WHERE id = ?")->execute([$orderId, $kot['id']]);
        } catch (PDOException $e) {
            error_log('linkWebsiteKotToOrder: ' . $e->getMessage());
        }
        $kot['order_id'] = $orderId;
    }
}

if (!function_exists('verifyKotCartItemPrices')) {
    /**
     * Verifies every cart item's price against menu_items/menu_item_variations
     * before it's trusted for a counter/KOT order — mirrors
     * process_website_order.php's server-side price verification and
     * pos_operations.php's verifyPosCartItemPrices(). Without this, $item['price']
     * from the POST body was inserted into kot_items unchecked, so a modified
     * request (or a page CSRFing a logged-in staff session) could under-ring
     * every item.
     *
     * @return string|null An error message if any item fails verification, or
     *                      null if every item is valid.
     */
    function verifyKotCartItemPrices($conn, $restaurant_id, array $cartItems): ?string {
        $menuItemIds = [];
        foreach ($cartItems as $ci) {
            $mid = (int)($ci['id'] ?? 0);
            if ($mid > 0) $menuItemIds[] = $mid;
        }
        $menuItemIds = array_values(array_unique($menuItemIds));
        if (empty($menuItemIds)) {
            return 'Cart contains no valid items';
        }

        $placeholders = implode(',', array_fill(0, count($menuItemIds), '?'));
        $menuStmt = $conn->prepare("SELECT id, base_price, is_available FROM menu_items WHERE id IN ($placeholders) AND restaurant_id = ?");
        $menuStmt->execute(array_merge($menuItemIds, [$restaurant_id]));
        $menuItemsById = [];
        foreach ($menuStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $menuItemsById[(int)$row['id']] = $row;
        }

        $varStmt = $conn->prepare("SELECT menu_item_id, variation_name, price FROM menu_item_variations WHERE menu_item_id IN ($placeholders)");
        $varStmt->execute($menuItemIds);
        $variationsByItem = [];
        foreach ($varStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $variationsByItem[(int)$row['menu_item_id']][$row['variation_name']] = (float)$row['price'];
        }

        foreach ($cartItems as $ci) {
            $mid = (int)($ci['id'] ?? 0);
            $menuRow = $menuItemsById[$mid] ?? null;
            if (!$menuRow || !$menuRow['is_available']) {
                return 'One or more items are no longer available';
            }

            $expectedPrice = (float)$menuRow['base_price'];
            $variationName = $ci['variation_name'] ?? ($ci['variationName'] ?? '');
            if (!empty($variationName)) {
                if (!isset($variationsByItem[$mid][$variationName])) {
                    return 'Invalid item variation';
                }
                $expectedPrice = $variationsByItem[$mid][$variationName];
            }

            if (abs((float)($ci['price'] ?? 0) - $expectedPrice) > 0.01) {
                error_log("KOT price mismatch for menu item $mid (restaurant $restaurant_id): client sent " . ($ci['price'] ?? 'null') . ", expected $expectedPrice");
                return 'Item price mismatch — please refresh the menu and try again';
            }
        }

        return null;
    }
}

if (!function_exists('handleCreateKOT')) {
function handleCreateKOT() {
    // Get connection using getConnection() for lazy connection support
    if (function_exists('getConnection')) {
        $conn = getConnection();
    } else {
        // Fallback to $pdo if getConnection() doesn't exist (backward compatibility)
        global $pdo;
        $conn = $pdo ?? null;
        if (!$conn) {
            throw new Exception('Database connection not available');
        }
    }
    $restaurant_id = $_SESSION['restaurant_id'];
    $table_id = $_POST['tableId'] ?? null;
    $order_type = $_POST['orderType'] ?? 'Dine-in';
    $customer_name = $_POST['customerName'] ?? '';
    $cart_items = json_decode($_POST['cartItems'], true);
    $subtotal = floatval($_POST['subtotal']);
    $tax = floatval($_POST['tax']);
    $total = floatval($_POST['total']);
    $notes = $_POST['notes'] ?? '';
    
    if (empty($cart_items)) {
        echo json_encode(['success' => false, 'message' => 'No items in cart'], JSON_UNESCAPED_UNICODE);
        return;
    }

    $priceError = verifyKotCartItemPrices($conn, $restaurant_id, $cart_items);
    if ($priceError !== null) {
        echo json_encode(['success' => false, 'message' => $priceError], JSON_UNESCAPED_UNICODE);
        return;
    }

    $kot_number = generateKOTNumber($conn, $restaurant_id);
    
    // Get customer details if provided
    $customer_phone = $_POST['customerPhone'] ?? '';
    $customer_email = $_POST['customerEmail'] ?? '';
    $customer_address = $_POST['customerAddress'] ?? '';
    
    
    try {
        $conn->beginTransaction();
        
        // Check if customer columns exist
        $checkKotCols = $conn->query("SHOW COLUMNS FROM kot LIKE 'customer_phone'");
        if ($checkKotCols->rowCount() > 0) {
            // Insert KOT with customer details
            $kot_sql = "INSERT INTO kot (restaurant_id, kot_number, table_id, order_type, customer_name, customer_phone, customer_email, customer_address, subtotal, tax, total, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $kot_stmt = $conn->prepare($kot_sql);
            $kot_stmt->execute([$restaurant_id, $kot_number, $table_id, $order_type, $customer_name, $customer_phone, $customer_email, $customer_address, $subtotal, $tax, $total, $notes]);
        } else {
            // Insert KOT without customer details (fallback)
            $kot_sql = "INSERT INTO kot (restaurant_id, kot_number, table_id, order_type, customer_name, subtotal, tax, total, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $kot_stmt = $conn->prepare($kot_sql);
            $kot_stmt->execute([$restaurant_id, $kot_number, $table_id, $order_type, $customer_name, $subtotal, $tax, $total, $notes]);
        }
        $kot_id = $conn->lastInsertId();
        
        // Insert KOT items
        foreach ($cart_items as $item) {
            // Check if addons column exists in kot_items
            $kotItemsHasAddons = false;
            try {
                $checkAddonsCol = $conn->query("SHOW COLUMNS FROM kot_items LIKE 'addons'");
                $kotItemsHasAddons = $checkAddonsCol && $checkAddonsCol->rowCount() > 0;
            } catch (Exception $e) {}
            
            if ($kotItemsHasAddons) {
                // --- Server-side addon price verification ---
                // Look up actual addon prices from DB; ignore client-provided prices
                $verifiedAddons = [];
                if (!empty($item['addons']) && is_array($item['addons'])) {
                    foreach ($item['addons'] as $addon) {
                        $addonId = (int)($addon['id'] ?? 0);
                        if ($addonId <= 0) continue; // skip client-invented addons without IDs
                        require_once __DIR__ . '/../config/addon_tables.php';
                        ensureAddonScopeSchema($conn);
                        $addonStmt = $conn->prepare("SELECT id, addon_name, addon_price, " . addonScopeSelect($conn) . ", is_available FROM meal_addons WHERE id = ? AND restaurant_id = ? AND is_available = 1");
                        $addonStmt->execute([$addonId, $restaurant_id]);
                        $dbAddon = $addonStmt->fetch(PDO::FETCH_ASSOC);
                        // an "only certain items" add-on may only ride on a dish it belongs to
                        if ($dbAddon && !addonFitsItem($dbAddon, (int)($item['id'] ?? 0), addonItemLinks($conn, (string)$restaurant_id, [$addonId]))) {
                            error_log("KOT addon validation: addon id={$addonId} is not offered with item " . (int)($item['id'] ?? 0));
                            $dbAddon = null;
                        }
                        if ($dbAddon) {
                            $verifiedAddons[] = [
                                'id'    => (int)$dbAddon['id'],
                                'name'  => $dbAddon['addon_name'],
                                'price' => (float)$dbAddon['addon_price'],
                            ];
                        } else {
                            error_log("KOT addon validation: addon id={$addonId} not found or unavailable for restaurant {$restaurant_id}");
                        }
                    }
                }
                $addonsJson = !empty($verifiedAddons) ? json_encode($verifiedAddons, JSON_UNESCAPED_UNICODE) : null;
                // --- End addon price verification ---
                $item_sql = "INSERT INTO kot_items (kot_id, menu_item_id, item_name, quantity, unit_price, total_price, addons) VALUES (?, ?, ?, ?, ?, ?, ?)";
                $item_stmt = $conn->prepare($item_sql);
                $item_stmt->execute([$kot_id, $item['id'], $item['name'], $item['quantity'], $item['price'], $item['price'] * $item['quantity'], $addonsJson]);
            } else {
                $item_sql = "INSERT INTO kot_items (kot_id, menu_item_id, item_name, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?, ?)";
                $item_stmt = $conn->prepare($item_sql);
                $item_stmt->execute([$kot_id, $item['id'], $item['name'], $item['quantity'], $item['price'], $item['price'] * $item['quantity']]);
            }
        }
        
        $conn->commit();
        invKick($conn, $restaurant_id);   // stock, sold-out dishes, low-stock alerts
        
        echo json_encode([
            'success' => true,
            'message' => 'KOT created successfully',
            'kot_id' => $kot_id,
            'kot_number' => $kot_number
        ], JSON_UNESCAPED_UNICODE);
        
    } catch (Exception $e) {
        $conn->rollBack();
        throw $e;
    }
}
}
