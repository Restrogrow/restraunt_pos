<?php
// Manual payment-status update (e.g. marking a cash order "Paid" once the
// customer hands over cash) — mirrors update_order_status.php's structure,
// but drives orders.payment_status via the state machine's payment-status
// transition guard instead of order_status.
require_once __DIR__ . '/../config/session_config.php';
startSecureSession();

require_once __DIR__ . '/../config/authorization_config.php';

header('Content-Type: application/json');
require_once __DIR__ . '/../config/cors_helper.php';
allowAppOrigin();

requirePermission(PERMISSION_MANAGE_ORDERS);

if (file_exists(__DIR__ . '/../db_connection.php')) {
    require_once __DIR__ . '/../db_connection.php';
}

require_once __DIR__ . '/../config/order_state_machine.php';

try {
    $conn = getConnection();
    $restaurant_id = $_SESSION['restaurant_id'] ?? null;

    if (!$restaurant_id && isset($_SESSION['staff_id'])) {
        $staff_stmt = $conn->prepare("SELECT restaurant_id FROM staff WHERE id = ?");
        $staff_stmt->execute([$_SESSION['staff_id']]);
        $staff = $staff_stmt->fetch();
        if ($staff) {
            $restaurant_id = $staff['restaurant_id'];
        }
    }
    session_write_close(); // only reads $_SESSION from here on; lets the dashboard's parallel requests run

    if (!$restaurant_id) {
        echo json_encode(['success' => false, 'message' => 'Restaurant ID not found']);
        exit();
    }

    $orderId = (int)($_POST['orderId'] ?? 0);
    $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : null;
    // optional: how it was paid (Update payment window); anything else is ignored
    $method = trim((string)($_POST['payment_method'] ?? ''));
    // the fixed ones, Nepal's wallets, and any method the restaurant added itself (Settings › Payment methods)
    $methods = ['Cash', 'UPI', 'Card', 'Online', 'Wallet', 'Other', 'eSewa', 'Khalti'];
    if ($method !== '' && !in_array($method, $methods, true)) {
        try {
            $own = $conn->prepare('SELECT COUNT(*) FROM payment_methods WHERE restaurant_id = ? AND method_name = ?');
            $own->execute([$restaurant_id, $method]);
            if ((int)$own->fetchColumn() > 0) $methods[] = $method;
        } catch (PDOException $e) { /* no payment_methods table yet */ }
    }
    if ($method !== '' && !in_array($method, $methods, true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid payment method']);
        exit();
    }

    // Optional: the bill settled across more than one method — [{"method":"Cash","amount":300},
    // {"method":"UPI","amount":299}]. Half in cash and the rest on a QR is ordinary at a counter,
    // and without this the whole bill had to be filed under a single method, which made the
    // Payments page wrong about where the money actually came from.
    // Absent means the old single-method behaviour, untouched.
    $splits = [];
    $splitsRaw = trim((string)($_POST['splits'] ?? ''));
    if ($splitsRaw !== '') {
        $decoded = json_decode($splitsRaw, true);
        if (!is_array($decoded)) {
            echo json_encode(['success' => false, 'message' => 'Could not read the payment split']);
            exit();
        }
        foreach ($decoded as $row) {
            $rm = trim((string)($row['method'] ?? ''));
            $ra = round((float)($row['amount'] ?? 0), 2);
            if ($rm === '' || $ra <= 0) continue;
            if (!in_array($rm, $methods, true)) {
                try {
                    $own = $conn->prepare('SELECT COUNT(*) FROM payment_methods WHERE restaurant_id = ? AND method_name = ?');
                    $own->execute([$restaurant_id, $rm]);
                    if ((int)$own->fetchColumn() > 0) $methods[] = $rm;
                } catch (PDOException $e) { /* no payment_methods table yet */ }
            }
            if (!in_array($rm, $methods, true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid payment method: ' . $rm]);
                exit();
            }
            $splits[] = ['method' => $rm, 'amount' => $ra];
        }
    }

    if (!$orderId || !$status) {
        echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
        exit();
    }

    // Matches orders.payment_status's actual enum — 'Failed' belongs to the
    // separate payments-table/gateway-callback state machine, not this column.
    $validStatuses = ['Pending', 'Paid', 'Partially Paid', 'Refunded'];
    if (!in_array($status, $validStatuses)) {
        echo json_encode(['success' => false, 'message' => 'Invalid status: ' . $status . '. Allowed: ' . implode(', ', $validStatuses)]);
        exit();
    }

    // giving money back is for the owner and managers only (a waiter can mark cash as received)
    if ($status === 'Refunded' && !in_array(getUserRole(), [ROLE_ADMIN, ROLE_MANAGER], true)) {
        echo json_encode(['success' => false, 'message' => 'Only the owner or a manager can mark a payment as refunded.']);
        exit();
    }

    $conn->beginTransaction();

    try {
        $result = validateAndUpdatePaymentStatus($conn, $orderId, $status, $restaurant_id);

        if (!$result['success']) {
            $conn->rollBack();
            echo json_encode(['success' => false, 'message' => $result['message']]);
            exit();
        }

        if ($method !== '') {
            $conn->prepare('UPDATE orders SET payment_method = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND restaurant_id = ?')->execute([$method, $orderId, $restaurant_id]);
        }

        // The Payments page counts the payments table, so the money moves there too
        if (!empty($result['transitioned']) && ($status === 'Paid' || $status === 'Refunded')) {
            $ord = $conn->prepare('SELECT total, payment_method, order_type, table_id FROM orders WHERE id = ? AND restaurant_id = ?');
            $ord->execute([$orderId, $restaurant_id]);
            $ordRow = $ord->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($status === 'Paid') {
                // a waiting gateway / cash-on-delivery row is now collected, and whatever is still
                // missing (open bill, rest of a part payment) is recorded with the chosen method
                $conn->prepare("UPDATE payments SET payment_status = 'Success' WHERE order_id = ? AND restaurant_id = ? AND payment_status = 'Pending'")->execute([$orderId, $restaurant_id]);
                $paid = $conn->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = ? AND restaurant_id = ? AND payment_status = 'Success'");
                $paid->execute([$orderId, $restaurant_id]);
                $rest = round((float)($ordRow['total'] ?? 0) - (float)$paid->fetchColumn(), 2);
                if ($rest > 0) {
                    $ins = $conn->prepare("INSERT INTO payments (restaurant_id, order_id, amount, payment_method, payment_status) VALUES (?, ?, ?, ?, 'Success')");
                    if ($splits) {
                        // The split has to add up to what is still owed, to the paisa. Letting it
                        // through otherwise would leave the Payments page saying a different number
                        // from the bill, which is worse than refusing and saying why.
                        $sum = 0.0;
                        foreach ($splits as $s) $sum += $s['amount'];
                        if (abs(round($sum, 2) - $rest) > 0.01) {
                            $conn->rollBack();
                            // `due` goes back as a number so the window can correct itself — part of
                            // this bill may already be paid, which the Orders list does not know.
                            echo json_encode([
                                'success' => false,
                                'due' => $rest,
                                'message' => 'The split adds up to ' . number_format($sum, 2) . ', but ' . number_format($rest, 2) . ' is still due on this bill.',
                            ]);
                            exit();
                        }
                        foreach ($splits as $s) $ins->execute([$restaurant_id, $orderId, $s['amount'], $s['method']]);
                        // the order's own column holds one name: the method that took the most
                        usort($splits, fn($a, $b) => $b['amount'] <=> $a['amount']);
                        $conn->prepare('UPDATE orders SET payment_method = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND restaurant_id = ?')
                             ->execute([$splits[0]['method'], $orderId, $restaurant_id]);
                    } else {
                        $payMethod = $method !== '' ? $method : (string)($ordRow['payment_method'] ?? '');
                        if ($payMethod === '' || $payMethod === 'Due') $payMethod = 'Cash';
                        $ins->execute([$restaurant_id, $orderId, $rest, $payMethod]);
                    }
                }
                // a dine-in bill settled: its kitchen tickets are done and the table frees up
                if (($ordRow['order_type'] ?? '') === 'Dine-in' && !empty($ordRow['table_id'])) {
                    require_once __DIR__ . '/../config/table_busy.php';
                    rgCloseOrderKots($conn, (string)$restaurant_id, $orderId);
                }
            } else {
                $conn->prepare("UPDATE payments SET payment_status = 'Refunded' WHERE order_id = ? AND restaurant_id = ? AND payment_status = 'Success'")->execute([$orderId, $restaurant_id]);
            }
        }

        $conn->commit();

        // Nothing left to wait for, so the order is done. A bill with no kitchen ticket -
        // one made with the POS "Bill" button, or a counter sale that never needed the
        // kitchen - has nothing that would ever move it along: the kitchen is what walks
        // an order to Ready, and a human marks it Completed from Orders. So it sat under
        // New for ever, paid. The same is true once every ticket is done: the food is out
        // and the money is in, and leaving it short of Completed only means someone has to
        // go and close it by hand. An order with a ticket still cooking is left alone -
        // paying early at the counter must not finish an order the kitchen is still on.
        if ($status === 'Paid') {
            try {
                $k = $conn->prepare("SELECT COUNT(*) FROM kot WHERE order_id = ? AND kot_status NOT IN ('Completed', 'Cancelled')");
                $k->execute([$orderId]);
                if ((int)$k->fetchColumn() === 0 && function_exists('advanceLinkedOrderWithKitchen')) {
                    advanceLinkedOrderWithKitchen($conn, (int)$orderId, 'Completed', $restaurant_id);
                }
            } catch (Throwable $e) {
                error_log('update_payment_status.php: completing a ticketless paid bill: ' . $e->getMessage());
            }
        }

        require_once __DIR__ . '/../config/activity_log.php';
        $on = $conn->prepare('SELECT order_number, total FROM orders WHERE id = ?'); $on->execute([$orderId]); $onRow = $on->fetch(PDO::FETCH_ASSOC) ?: [];
        logActivity($conn, $restaurant_id, $status === 'Refunded' ? 'payment.refund' : 'payment.update',
            'Payment of order ' . ($onRow['order_number'] ?? '#' . $orderId) . ' set to ' . $status . ($method !== '' ? ' (' . $method . ')' : ''),
            array_filter(['status' => $status, 'method' => $method, 'total' => $onRow['total'] ?? null]), 'order', $orderId);

        echo json_encode([
            'success' => true,
            'message' => $result['message'],
        ]);
    } catch (Throwable $e) {
        // Guarded rollback — after a successful commit (or an engine-level
        // implicit rollback) there is no active transaction left, and an
        // unguarded rollBack() would throw its own PDOException that masks
        // the real error.
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
} catch (Throwable $e) {
    error_log('update_payment_status.php: ' . $e->getMessage() . ' | orderId=' . ($orderId ?? '?') . ' status=' . ($status ?? '?'));
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error updating payment status. Please try again.',
    ]);
}
