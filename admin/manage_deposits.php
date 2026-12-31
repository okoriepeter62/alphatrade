<?php
session_start();
require_once "../public/config.php";

// Only logged-in administrators can access this page.
if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$error = "";
$success = "";

// Generate CSRF token.
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['admin_csrf_token'];


// =====================================================
// PROCESS DEPOSIT APPROVAL OR REJECTION
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $transaction_id = filter_input(
        INPUT_POST,
        'transaction_id',
        FILTER_VALIDATE_INT
    );

    $action = $_POST['action'] ?? '';

    $submitted_token = $_POST['csrf_token'] ?? '';

    // Validate CSRF token.
    if (
        !is_string($submitted_token) ||
        !hash_equals($_SESSION['admin_csrf_token'], $submitted_token)
    ) {

        $error = "Invalid or expired request. Please refresh the page.";

    } elseif (
        !$transaction_id ||
        !in_array($action, ['approve', 'reject'], true)
    ) {

        $error = "Invalid deposit request.";

    } else {

        mysqli_begin_transaction($conn);

        try {

            // -------------------------------------------------
            // 1. LOCK THE DEPOSIT TRANSACTION
            // -------------------------------------------------

            $stmt = mysqli_prepare(
                $conn,
                "SELECT *
                 FROM transactions
                 WHERE id = ?
                   AND type = 'Deposit'
                 FOR UPDATE"
            );

            if (!$stmt) {
                throw new Exception("Unable to prepare deposit lookup.");
            }

            mysqli_stmt_bind_param($stmt, "i", $transaction_id);

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception("Unable to retrieve deposit.");
            }

            $result = mysqli_stmt_get_result($stmt);
            $trx = mysqli_fetch_assoc($result);

            mysqli_stmt_close($stmt);

            if (!$trx) {
                throw new Exception("Deposit request not found.");
            }

            if ($trx['status'] !== 'Pending') {
                throw new Exception(
                    "This deposit has already been processed."
                );
            }

            $user_id = (int) $trx['user_id'];
            $amount = (float) $trx['amount'];
            $purpose = $trx['purpose'] ?? 'Wallet';

            if ($user_id <= 0 || $amount <= 0) {
                throw new Exception("Invalid deposit amount or user.");
            }


            // -------------------------------------------------
            // 2. LOCK THE USER ACCOUNT
            // -------------------------------------------------

            $stmt = mysqli_prepare(
                $conn,
                "SELECT id, referred_by
                 FROM users
                 WHERE id = ?
                 FOR UPDATE"
            );

            if (!$stmt) {
                throw new Exception("Unable to prepare user lookup.");
            }

            mysqli_stmt_bind_param($stmt, "i", $user_id);

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception("Unable to retrieve user.");
            }

            $user_result = mysqli_stmt_get_result($stmt);
            $user = mysqli_fetch_assoc($user_result);

            mysqli_stmt_close($stmt);

            if (!$user) {
                throw new Exception("Deposit owner does not exist.");
            }


            // =================================================
            // 3. REJECT DEPOSIT
            // =================================================

            if ($action === 'reject') {

                $stmt = mysqli_prepare(
                    $conn,
                    "UPDATE transactions
                     SET status = 'Rejected'
                     WHERE id = ?
                       AND type = 'Deposit'
                       AND status = 'Pending'"
                );

                if (!$stmt) {
                    throw new Exception("Unable to prepare rejection.");
                }

                mysqli_stmt_bind_param($stmt, "i", $transaction_id);

                if (
                    !mysqli_stmt_execute($stmt) ||
                    mysqli_stmt_affected_rows($stmt) !== 1
                ) {
                    throw new Exception("Unable to reject deposit.");
                }

                mysqli_stmt_close($stmt);

                $success = "Deposit rejected successfully.";

            }


            // =================================================
            // 4. APPROVE DEPOSIT
            // =================================================

            else {

                if (!in_array($purpose, ['Wallet', 'Investment'], true)) {
                    throw new Exception("Invalid deposit purpose.");
                }


                // ---------------------------------------------
                // INVESTMENT DEPOSIT
                // ---------------------------------------------

                if ($purpose === 'Investment') {

                    $plan_id = (int) ($trx['plan_id'] ?? 0);

                    if ($plan_id <= 0) {
                        throw new Exception("Invalid investment plan.");
                    }


                    // Retrieve the selected database plan.
                    $stmt = mysqli_prepare(
                        $conn,
                        "SELECT
                            id,
                            name,
                            roi,
                            duration_days,
                            min_amount,
                            max_amount
                         FROM investment_plans
                         WHERE id = ?"
                    );

                    if (!$stmt) {
                        throw new Exception("Unable to prepare plan lookup.");
                    }

                    mysqli_stmt_bind_param($stmt, "i", $plan_id);

                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception("Unable to retrieve investment plan.");
                    }

                    $plan_result = mysqli_stmt_get_result($stmt);
                    $plan = mysqli_fetch_assoc($plan_result);

                    mysqli_stmt_close($stmt);

                    if (!$plan) {
                        throw new Exception("Investment plan not found.");
                    }


                    // Read the investment details saved when
                    // the user originally submitted the deposit.
                    $daily_percent = (float) ($trx['daily_percent'] ?? 0);

                    $duration_days = (int) ($trx['duration_days'] ?? 0);

                    $plan_roi = (float) $plan['roi'];

                    $plan_duration = (int) $plan['duration_days'];

                    $min_amount = (float) $plan['min_amount'];

                    $max_amount = (float) $plan['max_amount'];


                    // Validate plan settings.
                    if (
                        $daily_percent <= 0 ||
                        $duration_days <= 0 ||
                        $plan_roi <= 0 ||
                        $plan_duration <= 0 ||
                        $min_amount <= 0 ||
                        $max_amount < $min_amount
                    ) {
                        throw new Exception("Invalid investment plan settings.");
                    }


                    // Ensure the submitted transaction still
                    // matches the database investment plan.
                    $total_roi = round(
                        $daily_percent * $duration_days,
                        4
                    );

                    if (
                        $duration_days !== $plan_duration ||
                        abs($total_roi - $plan_roi) > 0.01
                    ) {
                        throw new Exception(
                            "Investment details do not match the selected plan."
                        );
                    }


                    // Validate investment amount.
                    if (
                        $amount < $min_amount ||
                        $amount > $max_amount
                    ) {
                        throw new Exception(
                            "Deposit amount is outside the selected plan limits."
                        );
                    }


                    // Calculate expected investment profit.
                    $expected_profit = round(
                        $amount * $total_roi / 100,
                        2
                    );


                    // Investment start and maturity dates.
                    $start_date = date('Y-m-d H:i:s');

                    $end_date = date(
                        'Y-m-d H:i:s',
                        strtotime("+{$duration_days} days")
                    );

                    $created_at = date('Y-m-d H:i:s');


                    // Check that this transaction has not already
                    // created an investment.
                    $stmt = mysqli_prepare(
                        $conn,
                        "SELECT id
                         FROM user_investments
                         WHERE transaction_id = ?
                         LIMIT 1"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to check existing investment."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "i",
                        $transaction_id
                    );

                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception(
                            "Unable to check existing investment."
                        );
                    }

                    $existing_result = mysqli_stmt_get_result($stmt);

                    $existing_investment = mysqli_fetch_assoc(
                        $existing_result
                    );

                    mysqli_stmt_close($stmt);

                    if ($existing_investment) {
                        throw new Exception(
                            "An investment already exists for this deposit."
                        );
                    }


                    // Create the investment.
                    // Notice that transaction_id is included.
                    // The principal is NOT added to the wallet.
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
                        )
                        VALUES (
                            ?, ?, ?, ?, ?, 0, ?, ?, 'Active', ?, ?
                        )"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare investment creation."
                        );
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
                        $created_at,
                        $transaction_id
                    );

                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception(
                            "Unable to create investment."
                        );
                    }

                    mysqli_stmt_close($stmt);


                    // Approve the investment deposit.
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE transactions
                         SET status = 'Approved',
                             start_date = ?,
                             end_date = ?,
                             daily_percent = ?,
                             duration_days = ?
                         WHERE id = ?
                           AND status = 'Pending'
                           AND type = 'Deposit'"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare investment approval."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "ssdii",
                        $start_date,
                        $end_date,
                        $daily_percent,
                        $duration_days,
                        $transaction_id
                    );

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception(
                            "Unable to approve investment deposit."
                        );
                    }

                    mysqli_stmt_close($stmt);


                    // Update total deposits.
                    // Do not increase wallet balance.
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET total_deposit = total_deposit + ?
                         WHERE id = ?"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare deposit total update."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "di",
                        $amount,
                        $user_id
                    );

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception(
                            "Unable to update total deposits."
                        );
                    }

                    mysqli_stmt_close($stmt);


                    $success = "Deposit approved and investment started.";

                }


                // ---------------------------------------------
                // WALLET DEPOSIT
                // ---------------------------------------------

                else {

                    // Credit the user's spendable wallet.
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET balance = balance + ?,
                             total_deposit = total_deposit + ?
                         WHERE id = ?"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare wallet update."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "ddi",
                        $amount,
                        $amount,
                        $user_id
                    );

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception(
                            "Unable to update user wallet."
                        );
                    }

                    mysqli_stmt_close($stmt);


                    // Approve wallet deposit.
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE transactions
                         SET status = 'Approved'
                         WHERE id = ?
                           AND status = 'Pending'
                           AND type = 'Deposit'"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare wallet approval."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "i",
                        $transaction_id
                    );

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception(
                            "Unable to approve wallet deposit."
                        );
                    }

                    mysqli_stmt_close($stmt);


                    $success = "Wallet deposit approved successfully.";

                }


                // =================================================
                // 5. FIRST DEPOSIT REFERRAL BONUS
                // =================================================

                // Count all approved deposits belonging to this user.
                // The current deposit has already been approved above.
                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT COUNT(*) AS total
                     FROM transactions
                     WHERE user_id = ?
                       AND type = 'Deposit'
                       AND status = 'Approved'"
                );

                if (!$stmt) {
                    throw new Exception(
                        "Unable to prepare referral deposit check."
                    );
                }

                mysqli_stmt_bind_param($stmt, "i", $user_id);

                if (!mysqli_stmt_execute($stmt)) {
                    throw new Exception(
                        "Unable to check approved deposits."
                    );
                }

                $count_result = mysqli_stmt_get_result($stmt);

                $count_row = mysqli_fetch_assoc($count_result);

                mysqli_stmt_close($stmt);

                $approved_deposits = (int) ($count_row['total'] ?? 0);


                // Only the first approved deposit qualifies.
                if (
                    $approved_deposits === 1 &&
                    !empty($user['referred_by'])
                ) {

                    $referral_code = $user['referred_by'];

                    // Find and lock the referring user.
                    $stmt = mysqli_prepare(
                        $conn,
                        "SELECT id
                         FROM users
                         WHERE referral_code = ?
                         LIMIT 1
                         FOR UPDATE"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare referrer lookup."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmt,
                        "s",
                        $referral_code
                    );

                    if (!mysqli_stmt_execute($stmt)) {
                        throw new Exception(
                            "Unable to retrieve referrer."
                        );
                    }

                    $referrer_result = mysqli_stmt_get_result($stmt);

                    $referrer = mysqli_fetch_assoc($referrer_result);

                    mysqli_stmt_close($stmt);


                    if (
                        $referrer &&
                        (int) $referrer['id'] !== $user_id
                    ) {

                        $referrer_id = (int) $referrer['id'];

                        // Calculate 5% referral bonus.
                        $referral_bonus = round(
                            $amount * 0.05,
                            2
                        );


                        if ($referral_bonus > 0) {

                            // Credit the referrer's wallet and bonus total.
                            $stmt = mysqli_prepare(
                                $conn,
                                "UPDATE users
                                 SET balance = balance + ?,
                                     total_bonus = total_bonus + ?
                                 WHERE id = ?"
                            );

                            if (!$stmt) {
                                throw new Exception(
                                    "Unable to prepare referral bonus."
                                );
                            }

                            mysqli_stmt_bind_param(
                                $stmt,
                                "ddi",
                                $referral_bonus,
                                $referral_bonus,
                                $referrer_id
                            );

                            if (
                                !mysqli_stmt_execute($stmt) ||
                                mysqli_stmt_affected_rows($stmt) !== 1
                            ) {
                                throw new Exception(
                                    "Unable to credit referral bonus."
                                );
                            }

                            mysqli_stmt_close($stmt);
                        }
                    }
                }
            }


            // =================================================
            // 6. COMMIT DATABASE TRANSACTION
            // =================================================

            mysqli_commit($conn);

            // Rotate CSRF token after successful processing.
            $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));

            $csrf_token = $_SESSION['admin_csrf_token'];

        } catch (Throwable $e) {

            mysqli_rollback($conn);

            error_log(
                "Deposit processing failed for transaction "
                . $transaction_id . ": " . $e->getMessage()
            );

            $error = "The deposit could not be processed. Please check the server logs.";
        }
    }
}


// =====================================================
// RETRIEVE DEPOSITS FOR DISPLAY
// =====================================================

$deposits = mysqli_query(
    $conn,
    "SELECT
        transactions.*,
        users.username
     FROM transactions
     INNER JOIN users
        ON users.id = transactions.user_id
     WHERE transactions.type = 'Deposit'
     ORDER BY transactions.id DESC"
);

if (!$deposits) {

    error_log(
        "Deposit list query failed: " . mysqli_error($conn)
    );

    $error = "Unable to load deposit requests.";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Deposits | InvestPro Admin</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #F5F8FA;
            color: #263746;
        }

        .topbar {
            background: #063154;
            color: white;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .topbar h2 {
            margin: 0 0 8px;
        }

        .topbar a {
            color: white;
            text-decoration: none;
            font-size: 14px;
        }

        .topbar a:hover {
            text-decoration: underline;
        }

        .container {
            width: 95%;
            max-width: 1400px;
            margin: 30px auto;
        }

        .page-heading {
            margin-bottom: 20px;
        }

        .page-heading h2 {
            color: #063154;
            margin-bottom: 6px;
        }

        .page-heading p {
            color: #718096;
            margin: 0;
        }

        .alert {
            padding: 14px 18px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #E5F7ED;
            color: #187744;
            border: 1px solid #B8E8CC;
        }

        .error {
            background: #FDECEC;
            color: #B42318;
            border: 1px solid #F5C2C0;
        }

        .table-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 3px 15px rgba(0, 0, 0, 0.05);
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        th {
            background: #F0F5F8;
            color: #063154;
            font-size: 13px;
            font-weight: 600;
            padding: 15px 12px;
            text-align: left;
            white-space: nowrap;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #E8EEF2;
            font-size: 14px;
            text-align: left;
        }

        tr:hover td {
            background: #FAFCFD;
        }

        .amount {
            font-weight: bold;
            color: #063154;
        }

        .status {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .pending {
            background: #FFF3D6;
            color: #946200;
        }

        .approved {
            background: #DDF5E6;
            color: #187744;
        }

        .rejected {
            background: #FDE5E5;
            color: #B42318;
        }

        .btn {
            border: none;
            padding: 8px 13px;
            border-radius: 5px;
            color: white;
            font-size: 12px;
            cursor: pointer;
            margin: 2px;
        }

        .green {
            background: #2F9094;
        }

        .green:hover {
            background: #24777A;
        }

        .red {
            background: #D9534F;
        }

        .red:hover {
            background: #B93F3B;
        }

        .gray {
            background: #777;
        }

        .empty {
            text-align: center;
            padding: 35px;
            color: #718096;
        }

        @media (max-width: 600px) {

            .topbar {
                padding: 18px;
            }

            .container {
                width: 94%;
                margin: 20px auto;
            }

            .table-card {
                padding: 12px;
            }

            .topbar h2 {
                font-size: 20px;
            }

        }

    </style>

</head>

<body>

    <div class="topbar">

        <div>
            <h2>InvestPro Admin</h2>
            <span>Deposit Management</span>
        </div>

        <a href="dashboard.php">← Back to Dashboard</a>

    </div>


    <div class="container">

        <div class="page-heading">

            <h2>Manage Deposits</h2>

            <p>Review, approve, and reject user deposit requests.</p>

        </div>


        <?php if ($success !== ""): ?>

            <div class="alert success">
                <?php echo htmlspecialchars($success); ?>
            </div>

        <?php endif; ?>


        <?php if ($error !== ""): ?>

            <div class="alert error">
                <?php echo htmlspecialchars($error); ?>
            </div>

        <?php endif; ?>


        <div class="table-card">

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Transaction ID</th>
                            <th>User</th>
                            <th>Amount</th>
                            <th>Purpose</th>
                            <th>Payment Method</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php if ($deposits && mysqli_num_rows($deposits) > 0): ?>

                            <?php while ($row = mysqli_fetch_assoc($deposits)): ?>

                                <tr>

                                    <td>
                                        #<?php echo (int) $row['id']; ?>
                                    </td>

                                    <td>
                                        <?php echo htmlspecialchars($row['username']); ?>
                                    </td>

                                    <td class="amount">
                                        $<?php echo number_format((float) $row['amount'], 2); ?>
                                    </td>

                                    <td>
                                        <?php echo htmlspecialchars($row['purpose'] ?? 'Wallet'); ?>
                                    </td>

                                    <td>
                                        <?php echo htmlspecialchars($row['method'] ?? 'Bank'); ?>
                                    </td>

                                    <td>

                                        <?php

                                        $status_class = strtolower(
                                            $row['status']
                                        );

                                        ?>

                                        <span class="status <?php echo htmlspecialchars($status_class); ?>">

                                            <?php echo htmlspecialchars($row['status']); ?>

                                        </span>

                                    </td>

                                    <td>

                                        <?php if ($row['status'] === 'Pending'): ?>

                                            <form method="POST">

                                                <input
                                                    type="hidden"
                                                    name="transaction_id"
                                                    value="<?php echo (int) $row['id']; ?>">

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?php echo htmlspecialchars($csrf_token); ?>">

                                                <button
                                                    class="btn green"
                                                    type="submit"
                                                    name="action"
                                                    value="approve"
                                                    onclick="return confirm('Are you sure you want to approve this deposit?');">

                                                    Approve

                                                </button>

                                                <button
                                                    class="btn red"
                                                    type="submit"
                                                    name="action"
                                                    value="reject"
                                                    onclick="return confirm('Are you sure you want to reject this deposit?');">

                                                    Reject

                                                </button>

                                            </form>

                                        <?php else: ?>

                                            <span class="btn gray">
                                                Processed
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endwhile; ?>

                        <?php else: ?>

                            <tr>
                                <td colspan="7" class="empty">
                                    No deposit records found.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

</body>

</html>