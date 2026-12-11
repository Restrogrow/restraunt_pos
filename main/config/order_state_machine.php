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
