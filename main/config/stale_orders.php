<?php
/**
 * Orders nobody ever answered: close them after a day.
 *
 * An order arrives, the tablet is off or the phone is in a drawer, and it sits
 * at 'Pending' for ever. The customer's tracking page says "waiting for the
 * restaurant to accept" months later, the order keeps its place in the open
 * count, and nobody is ever going to cook it. This cancels those.
 *
 * ── What it will touch, and nothing else ────────────────────────────────────
 * Only an order that is ALL of:
 *   • order_status = 'Pending'        — never answered. Not Accepted, not
 *     Preparing, not Ready, not Served: somebody picked those up, and on this
 *     database most of them are POS orders that were cooked, served and paid
 *     for in cash and simply never got marked Completed. Cancelling one of
 *     those would erase a real sale, reverse the customer's loyalty points and
 *     put stock back that was eaten. They need Completed, not Cancelled, and
 *     that is a different decision from this one.
 *   • payment_status = 'Pending'      — no money has been taken. A paid order
 *     left hanging is a refund to settle, not a row to tidy up, and this cron
 *     cannot refund anyone.
 *   • not waiting on a schedule       — an order-ahead for Friday is not late.
 *   • not a meal-plan delivery        — a subscription credit was spent on it
 *     (subscription_delivery_generator.php); those are the plan's business.
 *   • not a POS open bill             — a running tab. It sits at 'Pending' and
 *     unpaid like an ignored order does, but it is nothing of the kind: the KOT
 *     went to the kitchen, the food was cooked, and the bill is open because it
 *     gets settled at the end (pos_operations.php, notes [POS open bill], and
 *     on this database every one of them is payment_method 'Due' — money a
 *     customer owes the restaurant). Cancelling one deletes the record of a
 *     debt. An unsettled tab is a receivable for the owner to chase, not a row
 *     for a cron to tidy away.
 *   • not soft-deleted.
 *
 * ── Why it goes through the state machine ───────────────────────────────────
 * validateAndUpdateOrderStatus() is what makes a cancellation honest: it takes
 * back loyalty points redeemed at checkout, undoes the spend and visit added
 * to the customer's record, refunds a wallet payment, cancels the kitchen
 * ticket and puts stock back. A bare UPDATE would leave all of that behind.
 *
 * ── Why the customer usually hears nothing ──────────────────────────────────
 * That same function e-mails and WhatsApps the customer on 'Cancelled'. For an
 * order placed yesterday that message is the right thing to send. For one from
 * last August, "your order was cancelled, a refund is on its way" is a message
 * about nothing, and there is a backlog of them. So each order is cancelled
 * with notifications on only while it is younger than STALE_ORDER_NOTIFY_HOURS.
 *
 * No abuse strike is recorded either (update_order_status.php adds one when an
 * owner rejects an unpaid order). The restaurant not answering is not the
 * customer's fault, and three unanswered orders must not block their number.
 */

require_once __DIR__ . '/order_state_machine.php';

if (!defined('STALE_ORDER_MINUTES')) {
    /**
     * How long an unanswered order waits before it is cancelled, for a restaurant that has not
     * picked its own. Each restaurant can override it in Settings (users.auto_close_minutes),
     * and 0 there turns the whole thing off for them.
     *
     * Short is deliberate but it cuts both ways: half an hour is right for a quiet shop whose
     * tablet is simply off, and wrong for a busy kitchen mid-rush that was about to accept. That
     * is why it is a setting the owner can see and change, not a number buried in here.
     */
    define('STALE_ORDER_MINUTES', 30);
}
if (!defined('STALE_ORDER_HOURS')) {
    /** Kept for callers that still think in hours. */
    define('STALE_ORDER_HOURS', 24);
}
if (!defined('STALE_HELD_ORDER_MINUTES')) {
    /**
     * A POS "Hold" is a parked bill — a waiter deliberately saved that cart to
     * come back to it (pos_operations.php, notes = 'Order on hold'). Nobody
     * forgot it, so it gets a week regardless of what the restaurant set for
     * unanswered orders: a tab left open overnight must never disappear from
     * the held list mid-shift, and half an hour would eat it before the
     * waiter got back to the table.
     */
    define('STALE_HELD_ORDER_MINUTES', 168 * 60);
}
if (!defined('STALE_ORDER_NOTIFY_HOURS')) {
    /** Still worth telling the customer about, up to this age. Beyond it, cancel quietly. */
    define('STALE_ORDER_NOTIFY_HOURS', 72);
}
if (!defined('STALE_ORDER_RUN_LIMIT')) {
    /** Ceiling per run, so the first run over a long backlog cannot become one huge job. */
    define('STALE_ORDER_RUN_LIMIT', 200);
}

if (!function_exists('staleOrderEnsureColumn')) {
    /**
     * users.auto_close_minutes — how long this restaurant lets an unanswered order wait.
     * NULL means "use the default"; 0 means this restaurant has switched auto-closing off.
     * Lazy ALTER, the same pattern the rest of this codebase uses for new columns.
     */
    function staleOrderEnsureColumn(PDO $conn): bool
    {
        static $done = null;
        if ($done !== null) return $done;
        try {
            if ($conn->query("SHOW COLUMNS FROM users LIKE 'auto_close_minutes'")->rowCount() === 0) {
                // DDL commits an open transaction on MySQL, so never do this inside one
                if ($conn->inTransaction()) return false;
                $conn->exec("ALTER TABLE users ADD COLUMN auto_close_minutes INT NULL DEFAULT NULL");
            }
            return $done = true;
        } catch (PDOException $e) {
            error_log('staleOrderEnsureColumn: ' . $e->getMessage());
            return $done = false;
        }
    }
}

if (!function_exists('staleOrderWhereSql')) {
    /**
     * The one definition of "an unanswered order that is now too old", shared by
     * the count, the listing and the close, so the three can never disagree.
     *
     * The clock runs from the later of created_at and scheduled_at: an
     * order-ahead that was activated at its scheduled time and then ignored is
     * late from that time, not from when the customer placed it. A parked POS
     * bill waits STALE_HELD_ORDER_MINUTES instead — see that constant.
     *
     * Each restaurant's own window comes from users.auto_close_minutes, so one busy kitchen can
     * give itself two hours while a dark kitchen clears in ten minutes. 0 there means that
     * restaurant has switched auto-closing off and none of its orders are ever picked up here.
     * $overrideMinutes ignores all of that and applies one window to everybody — only the
     * command line passes it, for a hand-run.
     *
     * @return array{0: string, 1: array} SQL fragment (no WHERE keyword) and its params.
     *                                    The caller must join `users u` on o.restaurant_id.
     */
    function staleOrderWhereSql(?int $overrideMinutes = null, ?string $restaurantId = null): array
    {
        // one window for everybody, or each restaurant's own with the default behind it
        $window = $overrideMinutes !== null
            ? '?'
            : 'COALESCE(u.auto_close_minutes, ?)';
        $windowParam = $overrideMinutes !== null ? max(1, $overrideMinutes) : STALE_ORDER_MINUTES;

        $sql = "o.order_status = 'Pending'
            AND o.deleted_at IS NULL
            AND o.payment_status = 'Pending'
            AND COALESCE(o.is_scheduled, 0) = 0
            AND o.subscription_id IS NULL
            AND COALESCE(o.source, '') <> 'subscription'
            AND COALESCE(o.notes, '') NOT LIKE '%[POS open bill]%'
            AND $window > 0
            AND GREATEST(o.created_at, COALESCE(o.scheduled_at, o.created_at))
                < DATE_SUB(NOW(), INTERVAL IF(o.notes = 'Order on hold', ?, $window) MINUTE)";
        $params = [$windowParam, STALE_HELD_ORDER_MINUTES, $windowParam];
        if ($restaurantId !== null && $restaurantId !== '') {
            $sql .= ' AND o.restaurant_id = ?';
            $params[] = $restaurantId;
        }
        return [$sql, $params];
    }
}

if (!function_exists('staleOrderCandidates')) {
    /**
     * The orders that would be cancelled, oldest first. Read-only.
     */
    function staleOrderCandidates(PDO $conn, ?int $overrideMinutes = null, ?string $restaurantId = null, int $limit = STALE_ORDER_RUN_LIMIT): array
    {
        staleOrderEnsureColumn($conn);
        [$where, $params] = staleOrderWhereSql($overrideMinutes, $restaurantId);
        // the join is what gives each restaurant its own window; INNER, so an order whose
        // restaurant row has gone is left alone rather than closed on a guess
        $sql = "SELECT o.id, o.order_number, o.restaurant_id, o.order_type, o.source, o.total,
                       o.customer_name, o.customer_phone, o.created_at,
                       TIMESTAMPDIFF(MINUTE, GREATEST(o.created_at, COALESCE(o.scheduled_at, o.created_at)), NOW()) AS waited_minutes
                FROM orders o
                JOIN users u ON u.restaurant_id = o.restaurant_id
                WHERE $where
                ORDER BY o.created_at ASC
                LIMIT " . max(1, min(5000, $limit));
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('staleOrdersAutoCloseIfDue')) {
    /**
     * Run the auto-close at most once an hour, from whichever process gets there first.
     *
     * This exists so the feature does not depend on its own cron entry. Hostinger's shared hosting
     * has no crontab command over SSH — jobs are added by hand in hPanel — and a feature that only
     * works after somebody remembers to do that is a feature that quietly does not work. So
     * cron/owner_brief.php, which is already scheduled and already does other housekeeping, calls
     * this on every run and this decides whether it is due.
     *
     * The admin-poll trigger used by activateDueScheduledOrders() would be wrong here: the whole
     * point of an unanswered order is that nobody is looking at the dashboard.
     *
     * The due-check claims its slot with a conditional UPDATE, so two overlapping runs cannot both
     * do the work. Returns null when it was not due (or could not safely run), otherwise whatever
     * staleOrdersAutoClose() returned.
     */
    function staleOrdersAutoCloseIfDue(PDO $conn, array $opts = []): ?array
    {
        // Opens a transaction per order, so it must not start inside someone else's.
        if ($conn->inTransaction()) return null;

        // Checked often enough that the window the owner set is roughly the window they get. With
        // an hourly check a thirty-minute rule really meant "somewhere between thirty and ninety
        // minutes", which is not what the setting says. owner_brief runs every fifteen minutes, so
        // ten here means it runs every time that does.
        $everyMinutes = max(1, (int)($opts['every_minutes'] ?? 10));
        $key = 'stale_orders_closed_at';
        $now = date('Y-m-d H:i:s');
        $due = date('Y-m-d H:i:s', time() - $everyMinutes * 60);

        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS sa_settings (k VARCHAR(60) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // Claim the window. Only the run that actually moves the timestamp does the work.
            $claim = $conn->prepare("UPDATE sa_settings SET v = ? WHERE k = ? AND (v IS NULL OR v < ?)");
            $claim->execute([$now, $key, $due]);
            if ($claim->rowCount() === 0) {
                // Either it is not due yet, or this is the very first run and the row is missing.
                $seen = $conn->prepare('SELECT 1 FROM sa_settings WHERE k = ?');
                $seen->execute([$key]);
                if ($seen->fetchColumn()) return null;   // not due
                $first = $conn->prepare('INSERT IGNORE INTO sa_settings (k, v) VALUES (?, ?)');
                $first->execute([$key, $now]);
                if ($first->rowCount() === 0) return null;   // another run inserted it first
            }
        } catch (Throwable $e) {
            error_log('staleOrdersAutoCloseIfDue: ' . $e->getMessage());
            return null;
        }

        // Smaller batch than a hand-run: this shares a cron with other work, and in steady state
        // there are only ever a handful. A backlog simply takes a few hours to drain.
        return staleOrdersAutoClose($conn, $opts + ['limit' => 25]);
    }
}

if (!function_exists('staleOrdersAutoClose')) {
    /**
     * Cancel every unanswered order that has waited too long.
     *
     * Each order is its own transaction: one that cannot be cancelled (a race
     * with an owner finally accepting it, a lock timeout) is logged and skipped,
     * and the rest still go through.
     *
     * @param array $opts minutes (override, all restaurants), restaurant_id, limit, dry_run, notify_hours
     * @return array{closed: int, skipped: int, notified: int, candidates: int, dry_run: bool, orders: array}
     */
    function staleOrdersAutoClose(PDO $conn, array $opts = []): array
    {
        $override    = isset($opts['minutes']) && $opts['minutes'] !== null ? max(1, (int)$opts['minutes']) : null;
        $notifyHours = max(0, (int)($opts['notify_hours'] ?? STALE_ORDER_NOTIFY_HOURS));
        $limit       = max(1, (int)($opts['limit'] ?? STALE_ORDER_RUN_LIMIT));
        $dryRun      = !empty($opts['dry_run']);
        $restaurantId = isset($opts['restaurant_id']) && $opts['restaurant_id'] !== '' ? (string)$opts['restaurant_id'] : null;

        $out = ['closed' => 0, 'skipped' => 0, 'notified' => 0, 'candidates' => 0, 'dry_run' => $dryRun, 'orders' => []];

        try {
            $candidates = staleOrderCandidates($conn, $override, $restaurantId, $limit);
        } catch (PDOException $e) {
            // An older database without the schedule / subscription columns: nothing to do rather than a crash.
            error_log('staleOrdersAutoClose: lookup failed: ' . $e->getMessage());
            return $out;
        }
        $out['candidates'] = count($candidates);

        $wasQuiet = rgOrderNotifyQuiet();
        foreach ($candidates as $row) {
            $orderId = (int)$row['id'];
            $waited  = (int)$row['waited_minutes'];
            // Loud only while the message still means something to the customer.
            $notify  = $waited <= $notifyHours * 60;
            // Said in the customer's own terms: "within 35 minutes" reads as a real promise
            // the restaurant missed, where "within 0 hours" reads as a bug.
            $note = '[Cancelled (expired): No response from the restaurant within '
                . ($waited < 120 ? $waited . ' minutes' : round($waited / 60) . ' hours') . ']';

            if ($dryRun) {
                $out['orders'][] = $row + ['action' => 'would cancel', 'notify' => $notify];
                $out['closed']++;
                if ($notify) $out['notified']++;
                continue;
            }

            try {
                rgOrderNotifyQuiet(!$notify);
                $conn->beginTransaction();
                $result = validateAndUpdateOrderStatus(
                    $conn,
                    $orderId,
                    'Cancelled',
                    [],
                    [],
                    (string)$row['restaurant_id'],
                    $note
                );
                $conn->commit();

                if (!empty($result['success'])) {
                    $out['closed']++;
                    if ($notify) $out['notified']++;
                    $out['orders'][] = $row + ['action' => 'cancelled', 'notify' => $notify];

                    // The owner's activity log, so this never looks like an order
                    // that vanished on its own.
                    try {
                        require_once __DIR__ . '/activity_log.php';
                        logActivity(
                            $conn,
                            (string)$row['restaurant_id'],
                            'order.auto_cancel',
                            'Auto-cancelled order ' . ($row['order_number'] ?: '#' . $orderId)
                                . ' — not answered for ' . ($waited < 120 ? $waited . ' minutes' : round($waited / 60) . ' hours'),
                            ['waited_minutes' => $waited, 'total' => $row['total'], 'customer_told' => $notify],
                            'order',
                            $orderId,
                            ['name' => 'RestroGrow', 'role' => 'system', 'staff_id' => null]
                        );
                    } catch (Throwable $e) {
                        error_log('staleOrdersAutoClose: activity log failed for order ' . $orderId . ': ' . $e->getMessage());
                    }
                } else {
                    // Somebody got to it first, or it is no longer Pending.
                    $out['skipped']++;
                    $out['orders'][] = $row + ['action' => 'skipped', 'why' => $result['message'] ?? ''];
                }
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                $out['skipped']++;
                $out['orders'][] = $row + ['action' => 'failed', 'why' => $e->getMessage()];
                error_log('staleOrdersAutoClose: order ' . $orderId . ': ' . $e->getMessage());
            } finally {
                rgOrderNotifyQuiet($wasQuiet);
            }
        }

        return $out;
    }
}
