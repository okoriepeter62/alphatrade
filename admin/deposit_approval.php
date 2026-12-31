<?php
session_start();
include "../public/config.php";

if(!isset($_SESSION['admin_id'])){
    header("Location: login.php");
    exit();
}

//////////////////////////////////////////////////////
// FETCH PENDING DEPOSITS
//////////////////////////////////////////////////////
$deposits = mysqli_query($conn, "
    SELECT t.*, u.username 
    FROM transactions t
    JOIN users u ON u.id = t.user_id
    WHERE t.type='Deposit' AND t.status='Pending'
    ORDER BY t.id DESC
");

//////////////////////////////////////////////////////
// FETCH PENDING WITHDRAWALS
//////////////////////////////////////////////////////
$withdrawals = mysqli_query($conn, "
    SELECT t.*, u.username 
    FROM transactions t
    JOIN users u ON u.id = t.user_id
    WHERE t.type='Withdraw' AND t.status='Pending'
    ORDER BY t.id DESC
");

//////////////////////////////////////////////////////
// APPROVE DEPOSIT
//////////////////////////////////////////////////////

if (isset($_GET['approve'])) {

    $deposit_id = (int) $_GET['approve'];

    mysqli_begin_transaction($conn);

    try {

        // Fetch and lock the pending transaction.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT * FROM transactions
             WHERE id = ? AND type = 'Deposit'
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, "i", $deposit_id);
        mysqli_stmt_execute($stmt);

        $result = mysqli_stmt_get_result($stmt);
        $txn = mysqli_fetch_assoc($result);

        mysqli_stmt_close($stmt);

        if (!$txn || $txn['status'] !== 'Pending') {
            throw new Exception("Transaction not found or already processed.");
        }

        $user_id = (int) $txn['user_id'];
        $amount = (float) $txn['amount'];
        $purpose = $txn['purpose'];

        if ($amount <= 0) {
            throw new Exception("Invalid deposit amount.");
        }

        $start_date = date("Y-m-d H:i:s");

        // Default transaction dates.
        $transaction_end_date = null;
        $last_profit_update = null;

        //////////////////////////////////////////////////
        // WALLET DEPOSIT APPROVAL
        //////////////////////////////////////////////////

        if ($purpose === 'Wallet') {

            $stmt = mysqli_prepare(
                $conn,
                "UPDATE users
                 SET balance = balance + ?,
                     total_deposit = total_deposit + ?
                 WHERE id = ?"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ddi",
                $amount,
                $amount,
                $user_id
            );

            if (!mysqli_stmt_execute($stmt) ||
                mysqli_stmt_affected_rows($stmt) !== 1) {

                throw new Exception("Unable to credit user wallet.");
            }

            mysqli_stmt_close($stmt);

        }

        //////////////////////////////////////////////////
        // INVESTMENT DEPOSIT APPROVAL
        //////////////////////////////////////////////////

        elseif ($purpose === 'Investment') {

            $plan_id = (int) $txn['plan_id'];
            $daily_percent = (float) $txn['daily_percent'];
            $duration = (int) $txn['duration_days'];

            if ($plan_id <= 0 || $daily_percent <= 0 || $duration <= 0) {
                throw new Exception("Invalid investment information.");
            }

            // Calculate total ROI for the investment period.
            $total_roi = $daily_percent * $duration;

            // Calculate expected profit.
            $expected_profit = $amount * ($total_roi / 100);

            // Calculate investment end date.
            $end_date = date(
                "Y-m-d H:i:s",
                strtotime("+$duration days", strtotime($start_date))
            );

            $transaction_end_date = $end_date;
            $last_profit_update = $start_date;

            // Check whether this transaction already created an investment.
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id FROM user_investments
                 WHERE transaction_id = ?"
            );

            mysqli_stmt_bind_param($stmt, "i", $deposit_id);
            mysqli_stmt_execute($stmt);

            $existing = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmt)
            );

            mysqli_stmt_close($stmt);

            if ($existing) {
                throw new Exception("Investment already exists for this transaction.");
            }

            // Create the investment record.
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO user_investments (
                    user_id,
                    plan_id,
                    amount,
                    roi,
                    expected_profit,
                    profit_earned,
                    start_date,
                    end_date,
                    status,
                    created_at,
                    transaction_id
                ) VALUES (?, ?, ?, ?, ?, 0, ?, ?, 'Active', ?, ?)"
            );

            if (!$stmt) {
                throw new Exception("Unable to prepare investment record.");
            }

            mysqli_stmt_bind_param(
                $stmt,
                "iidddsssi",
                $user_id,
                $plan_id,
                $amount,
                $total_roi,
                $expected_profit,
                $start_date,
                $end_date,
                $start_date,
                $deposit_id
            );

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception(
                    "Unable to create investment: " .
                    mysqli_stmt_error($stmt)
                );
            }

            mysqli_stmt_close($stmt);

            // Update total deposits without crediting wallet balance.
            $stmt = mysqli_prepare(
                $conn,
                "UPDATE users
                 SET total_deposit = total_deposit + ?
                 WHERE id = ?"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "di",
                $amount,
                $user_id
            );

            if (!mysqli_stmt_execute($stmt) ||
                mysqli_stmt_affected_rows($stmt) !== 1) {

                throw new Exception("Unable to update user deposit total.");
            }

            mysqli_stmt_close($stmt);

        } else {

            throw new Exception("Invalid deposit purpose.");

        }

        //////////////////////////////////////////////////
        // UPDATE TRANSACTION STATUS
        //////////////////////////////////////////////////

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE transactions
             SET status = 'Approved',
                 start_date = ?,
                 end_date = ?,
                 last_profit_update = ?
             WHERE id = ? AND status = 'Pending'"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "sssi",
            $start_date,
            $transaction_end_date,
            $last_profit_update,
            $deposit_id
        );

        if (!mysqli_stmt_execute($stmt) ||
            mysqli_stmt_affected_rows($stmt) !== 1) {

            throw new Exception("Unable to approve transaction.");
        }

        mysqli_stmt_close($stmt);

        //////////////////////////////////////////////////
        // REFERRAL BONUS - FIRST APPROVED DEPOSIT
        //////////////////////////////////////////////////

        $stmt = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM transactions
             WHERE user_id = ?
             AND type = 'Deposit'
             AND status = 'Approved'"
        );

        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);

        $depositCount = mysqli_fetch_assoc(
            mysqli_stmt_get_result($stmt)
        )['total'];

        mysqli_stmt_close($stmt);

        if ((int) $depositCount === 1) {

            $stmt = mysqli_prepare(
                $conn,
                "SELECT referred_by FROM users WHERE id = ?"
            );

            mysqli_stmt_bind_param($stmt, "i", $user_id);
            mysqli_stmt_execute($stmt);

            $user = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmt)
            );

            mysqli_stmt_close($stmt);

            if (!empty($user['referred_by'])) {

                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id FROM users WHERE referral_code = ?"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "s",
                    $user['referred_by']
                );

                mysqli_stmt_execute($stmt);

                $referrer = mysqli_fetch_assoc(
                    mysqli_stmt_get_result($stmt)
                );

                mysqli_stmt_close($stmt);

                if ($referrer) {

                    $bonus = $amount * 0.05;

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET balance = balance + ?,
                             total_bonus = total_bonus + ?
                         WHERE id = ?"
                    );

                    mysqli_stmt_bind_param(
                        $stmt,
                        "ddi",
                        $bonus,
                        $bonus,
                        $referrer['id']
                    );

                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception("Unable to process referral bonus.");
                    }

                    mysqli_stmt_close($stmt);
                }
            }
        }

        // Save all changes together.
        mysqli_commit($conn);

    } catch (Throwable $e) {

        mysqli_rollback($conn);

        error_log("Deposit approval error: " . $e->getMessage());

        die("Deposit approval failed. Please check the server error log.");

    }

    header("Location: deposit_approval.php");
    exit();
}

//////////////////////////////////////////////////////
// REJECT DEPOSIT
//////////////////////////////////////////////////////
if(isset($_GET['reject'])){
    $deposit_id = intval($_GET['reject']);
    mysqli_query($conn,"UPDATE transactions SET status='Rejected' WHERE id='$deposit_id'");
    header("Location: deposit_approval.php");
    exit();
}


// ======================================
// APPROVE WITHDRAWAL
// ======================================

if (isset($_GET['approve_withdraw'])) {

    $withdraw_id = (int) $_GET['approve_withdraw'];

    mysqli_begin_transaction($conn);

    try {

        // Lock and retrieve the pending withdrawal.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT *
             FROM transactions
             WHERE id = ?
             AND type = 'Withdraw'
             AND purpose = 'Wallet'
             AND status = 'Pending'
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, "i", $withdraw_id);
        mysqli_stmt_execute($stmt);

        $txn = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        mysqli_stmt_close($stmt);

        if (!$txn) {
            throw new Exception("Withdrawal not found or already processed.");
        }

        $amount = (float) $txn['amount'];
        $user_id = (int) $txn['user_id'];

        if ($amount <= 0 || $user_id <= 0) {
            throw new Exception("Invalid withdrawal details.");
        }

        // Mark withdrawal as approved.
        // Money was already deducted when the request was submitted.
        $update = mysqli_prepare(
            $conn,
            "UPDATE transactions
             SET status = 'Approved'
             WHERE id = ?
             AND status = 'Pending'"
        );

        mysqli_stmt_bind_param($update, "i", $withdraw_id);

        if (
            !mysqli_stmt_execute($update) ||
            mysqli_stmt_affected_rows($update) !== 1
        ) {
            throw new Exception("Unable to approve withdrawal.");
        }

        mysqli_stmt_close($update);

        // Update user's total withdrawal record.
        $total = mysqli_prepare(
            $conn,
            "UPDATE users
             SET total_withdraw = total_withdraw + ?
             WHERE id = ?"
        );

        mysqli_stmt_bind_param($total, "di", $amount, $user_id);

        if (
            !mysqli_stmt_execute($total) ||
            mysqli_stmt_affected_rows($total) !== 1
        ) {
            throw new Exception("Unable to update withdrawal total.");
        }

        mysqli_stmt_close($total);

        mysqli_commit($conn);

    } catch (Throwable $e) {

        mysqli_rollback($conn);

        error_log("Withdrawal approval error: " . $e->getMessage());
    }

    header("Location: deposit_approval.php");
    exit();
}


// ======================================
// REJECT WITHDRAWAL
// ======================================

if (isset($_GET['reject_withdraw'])) {

    $withdraw_id = (int) $_GET['reject_withdraw'];

    mysqli_begin_transaction($conn);

    try {

        // Lock and retrieve the pending withdrawal.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT *
             FROM transactions
             WHERE id = ?
             AND type = 'Withdraw'
             AND purpose = 'Wallet'
             AND status = 'Pending'
             FOR UPDATE"
        );

        mysqli_stmt_bind_param($stmt, "i", $withdraw_id);
        mysqli_stmt_execute($stmt);

        $txn = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        mysqli_stmt_close($stmt);

        if (!$txn) {
            throw new Exception("Withdrawal not found or already processed.");
        }

        $amount = (float) $txn['amount'];
        $user_id = (int) $txn['user_id'];

        if ($amount <= 0 || $user_id <= 0) {
            throw new Exception("Invalid withdrawal details.");
        }

        // Refund the reserved amount to the user's wallet.
        $refund = mysqli_prepare(
            $conn,
            "UPDATE users
             SET balance = balance + ?
             WHERE id = ?"
        );

        mysqli_stmt_bind_param($refund, "di", $amount, $user_id);

        if (
            !mysqli_stmt_execute($refund) ||
            mysqli_stmt_affected_rows($refund) !== 1
        ) {
            throw new Exception("Unable to refund user's wallet.");
        }

        mysqli_stmt_close($refund);

        // Mark withdrawal as rejected.
        $update = mysqli_prepare(
            $conn,
            "UPDATE transactions
             SET status = 'Rejected'
             WHERE id = ?
             AND status = 'Pending'"
        );

        mysqli_stmt_bind_param($update, "i", $withdraw_id);

        if (
            !mysqli_stmt_execute($update) ||
            mysqli_stmt_affected_rows($update) !== 1
        ) {
            throw new Exception("Unable to reject withdrawal.");
        }

        mysqli_stmt_close($update);

        mysqli_commit($conn);

    } catch (Throwable $e) {

        mysqli_rollback($conn);

        error_log("Withdrawal rejection error: " . $e->getMessage());
    }

    header("Location: deposit_approval.php");
    exit();
}


?>

<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Admin - Deposit & Withdrawal Approval</title>
<style>
body { font-family: Arial; background:#f4f6f9; padding:20px; }
h2 { margin-bottom:15px; }
a { text-decoration:none; }
table { width:100%; background:white; border-collapse:collapse; font-size:13px; margin-bottom:30px;}
th, td { padding:8px; border:1px solid #ddd; text-align:center; }
th { background:#007bff; color:white; }
.btn { padding:5px 8px; color:white; border-radius:4px; font-size:12px; margin:3px; display:inline-block; }
.green{background:green;}
.red{background:red;}
.gray{background:gray;}
</style>
</head>
<body>

<h2>Pending Deposits</h2>
<a href="dashboard.php">← Back to Dashboard</a>
<table>
<tr>
<th>User</th>
<th>Amount</th>
<th>Method</th>
<th>Status</th>
<th>Action</th>
</tr>
<?php if(mysqli_num_rows($deposits) > 0): ?>
    <?php while($d = mysqli_fetch_assoc($deposits)): ?>
        <tr>
            <td><?php echo htmlspecialchars($d['username']); ?></td>
            <td>$<?php echo number_format($d['amount'],2); ?></td>
            <td><?php echo htmlspecialchars($d['method']); ?></td>
            <td><?php echo htmlspecialchars($d['status']); ?></td>
            <td>
                <a class="btn green" href="?approve=<?php echo $d['id']; ?>">Approve</a>
                <a class="btn red" href="?reject=<?php echo $d['id']; ?>">Reject</a>
            </td>
        </tr>
    <?php endwhile; ?>
<?php else: ?>
    <tr><td colspan="5" style="text-align:center;">No pending deposits</td></tr>
<?php endif; ?>
</table>

<h2>Pending Withdrawals</h2>
<table>
<tr>
<th>User</th>
<th>Amount</th>
<th>Method</th>
<th>Status</th>
<th>Action</th>
</tr>
<?php if(mysqli_num_rows($withdrawals) > 0): ?>
    <?php while($w = mysqli_fetch_assoc($withdrawals)): ?>
        <tr>
            <td><?php echo htmlspecialchars($w['username']); ?></td>
            <td>$<?php echo number_format($w['amount'],2); ?></td>
            <td><?php echo htmlspecialchars($w['method']); ?></td>
            <td><?php echo htmlspecialchars($w['status']); ?></td>
            <td>
                <a class="btn green" href="?approve_withdraw=<?php echo $w['id']; ?>">Approve</a>
                <a class="btn red" href="?reject_withdraw=<?php echo $w['id']; ?>">Reject</a>
            </td>
        </tr>
    <?php endwhile; ?>
<?php else: ?>
    <tr><td colspan="5" style="text-align:center;">No pending withdrawals</td></tr>
<?php endif; ?>
</table>

</body>
</html>