<?php
session_start();
require_once "config.php";

/* =========================
   AUTHENTICATION
========================= */

$user_id = $_SESSION['user_id'] ?? null;

if (!$user_id) {
    header("Location: login.php");
    exit();
}

$user_id = (int)$user_id;

/* =========================
   FILTERS
========================= */

$category = $_GET['category'] ?? 'all';
$status_filter = $_GET['status'] ?? 'all';

$allowed_categories = [
    'all',
    'deposits',
    'investments',
    'withdrawals',
    'transfers'
];

if (!in_array($category, $allowed_categories, true)) {
    $category = 'all';
}

$allowed_statuses = [
    'all',
    'pending',
    'approved',
    'rejected',
    'completed'
];

if (!in_array($status_filter, $allowed_statuses, true)) {
    $status_filter = 'all';
}

/* =========================
   HELPER FUNCTION
========================= */

function escape($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/* =========================
   FETCH TRANSACTIONS
========================= */

$transactions = [];

if ($category !== 'transfers') {

    $sql = "SELECT
                id,
                type,
                amount,
                status,
                purpose,
                plan_name,
                method,
                date,
                created_at
            FROM transactions
            WHERE user_id = ?";

    if ($category === 'deposits') {
        $sql .= " AND type = 'Deposit' AND purpose = 'Wallet'";
    }

    if ($category === 'investments') {
        $sql .= " AND type = 'Deposit' AND purpose = 'Investment'";
    }

    if ($category === 'withdrawals') {
        $sql .= " AND type = 'Withdraw'";
    }

    if ($status_filter !== 'all') {
        $sql .= " AND LOWER(status) = ?";
    }

    $sql .= " ORDER BY id DESC";

    $stmt = mysqli_prepare($conn, $sql);

    if (!$stmt) {
        die("Unable to retrieve transaction history.");
    }

    if ($status_filter !== 'all') {
        mysqli_stmt_bind_param(
            $stmt,
            "is",
            $user_id,
            $status_filter
        );
    } else {
        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $user_id
        );
    }

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($result)) {

        $transaction_date = !empty($row['created_at'])
            ? $row['created_at']
            : $row['date'];

        $row['display_type'] = $row['type'];

        $row['display_purpose'] = $row['purpose'] ?: 'Wallet';

        if (
            $row['purpose'] === 'Investment' &&
            !empty($row['plan_name'])
        ) {
            $row['display_purpose'] = $row['plan_name'];
        }

        $row['display_method'] = $row['method'] ?: 'N/A';

        $row['display_id'] = '#' . $row['id'];

        $row['display_date'] = $transaction_date;

        $row['direction'] = 'normal';

        $transactions[] = $row;
    }

    mysqli_stmt_close($stmt);
}

/* =========================
   FETCH TRANSFERS
========================= */

if (
    $category === 'all' ||
    $category === 'transfers'
) {

    $transfer_sql = "
        SELECT
            t.id,
            t.sender_id,
            t.receiver_id,
            t.amount,
            t.status,
            t.created_at,
            sender.username AS sender_username,
            receiver.username AS receiver_username

        FROM transfers t

        LEFT JOIN users sender
            ON t.sender_id = sender.id

        LEFT JOIN users receiver
            ON t.receiver_id = receiver.id

        WHERE (
            t.sender_id = ?
            OR t.receiver_id = ?
        )
    ";

    if ($status_filter !== 'all') {
        $transfer_sql .= " AND LOWER(t.status) = ?";
    }

    $transfer_sql .= " ORDER BY t.id DESC";

    $transfer_stmt = mysqli_prepare(
        $conn,
        $transfer_sql
    );

    if (!$transfer_stmt) {
        die("Unable to retrieve transfer history. Please check your transfers table.");
    }

    if ($status_filter !== 'all') {

        mysqli_stmt_bind_param(
            $transfer_stmt,
            "iis",
            $user_id,
            $user_id,
            $status_filter
        );

    } else {

        mysqli_stmt_bind_param(
            $transfer_stmt,
            "ii",
            $user_id,
            $user_id
        );
    }

    mysqli_stmt_execute($transfer_stmt);

    $transfer_result = mysqli_stmt_get_result($transfer_stmt);

    while ($row = mysqli_fetch_assoc($transfer_result)) {

        $is_sender = ((int)$row['sender_id'] === $user_id);

        if ($is_sender) {

            $display_type = "Transfer Sent";

            $counterparty = $row['receiver_username'] ?? 'Unknown User';

            $direction = "outgoing";

        } else {

            $display_type = "Transfer Received";

            $counterparty = $row['sender_username'] ?? 'Unknown User';

            $direction = "incoming";
        }

        $transactions[] = [

            'display_id' => 'TR-' . $row['id'],

            'display_type' => $display_type,

            'display_purpose' => $counterparty,

            'amount' => $row['amount'],

            'display_method' => 'Wallet Transfer',

            'status' => $row['status'],

            'display_date' => $row['created_at'],

            'direction' => $direction

        ];
    }

    mysqli_stmt_close($transfer_stmt);
}

/* =========================
   COMBINE AND SORT
========================= */

usort($transactions, function ($a, $b) {

    $date_a = !empty($a['display_date'])
        ? strtotime($a['display_date'])
        : 0;

    $date_b = !empty($b['display_date'])
        ? strtotime($b['display_date'])
        : 0;

    return $date_b <=> $date_a;
});

/* =========================
   STATUS DISPLAY
========================= */

function statusClass($status) {

    $status = strtolower($status ?? '');

    if ($status === 'completed') {
        return 'completed';
    }

    if ($status === 'approved') {
        return 'approved';
    }

    if ($status === 'pending') {
        return 'pending';
    }

    if ($status === 'rejected') {
        return 'rejected';
    }

    return 'unknown';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Transaction History | InvestPro</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #F5F8FA;
            color: #263746;
            min-height: 100vh;
            padding: 30px 15px;
        }

        .container {
            width: 100%;
            max-width: 1200px;
            margin: auto;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .logo {
            font-size: 25px;
            font-weight: 800;
            color: #063154;
            margin-bottom: 18px;
        }

        .logo span {
            color: #2F9094;
        }

        .page-header h1 {
            font-size: 27px;
            color: #063154;
            margin-bottom: 8px;
        }

        .page-header p {
            color: #718096;
            font-size: 14px;
        }

        .transaction-card {
            background: #FFFFFF;
            padding: 25px;
            border-radius: 14px;
            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.04);
        }

        .filter-form {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        .filter-group {
            flex: 1;
            min-width: 180px;
        }

        .filter-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #34495E;
            margin-bottom: 8px;
        }

        select {
            width: 100%;
            padding: 12px;
            border: 1px solid #D8E0E8;
            border-radius: 8px;
            background: white;
            color: #34495E;
            font-size: 13px;
            outline: none;
        }

        select:focus {
            border-color: #2F9094;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th,
        td {
            padding: 16px 12px;
            text-align: left;
            border-bottom: 1px solid #EDF0F3;
            white-space: nowrap;
        }

        th {
            color: #063154;
            background: #F5F8FA;
            font-size: 13px;
            font-weight: 700;
        }

        td {
            font-size: 13px;
            color: #4A5568;
        }

        .transaction-type {
            font-weight: 700;
            color: #063154;
        }

        .amount {
            font-weight: 700;
        }

        .amount.incoming {
            color: #16803C;
        }

        .amount.outgoing {
            color: #D9534F;
        }

        .status {
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            display: inline-block;
            text-transform: capitalize;
        }

        .approved,
        .completed {
            background: #E0F7E9;
            color: #16803C;
        }

        .pending {
            background: #FFF3CD;
            color: #856404;
        }

        .rejected {
            background: #FDE2E2;
            color: #C62828;
        }

        .unknown {
            background: #EDF0F3;
            color: #52606D;
        }

        .empty-state {
            text-align: center;
            padding: 55px 15px;
            color: #718096;
        }

        .empty-state h3 {
            color: #063154;
            margin-bottom: 10px;
        }

        .empty-state p {
            font-size: 13px;
        }

        .back-button {
            display: inline-block;
            margin-top: 22px;
            padding: 12px 20px;
            background: #2F9094;
            color: white;
            text-decoration: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            transition: 0.2s;
        }

        .back-button:hover {
            background: #063154;
        }

        @media(max-width: 600px) {

            body {
                padding: 20px 12px;
            }

            .page-header h1 {
                font-size: 23px;
            }

            .transaction-card {
                padding: 17px 12px;
            }

            .filter-form {
                flex-direction: column;
                gap: 12px;
            }

            .filter-group {
                width: 100%;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="page-header">

        <div class="logo">
            Invest<span>Pro</span>
        </div>

        <h1>Transaction History</h1>

        <p>
            View your deposits, investments, withdrawals and money transfers.
        </p>

    </div>


    <div class="transaction-card">

        <form method="GET" class="filter-form">

            <div class="filter-group">

                <label for="category">Transaction Type</label>

                <select
                    name="category"
                    id="category"
                    onchange="this.form.submit()"
                >

                    <option value="all" <?= $category === 'all' ? 'selected' : ''; ?>>
                        All Transactions
                    </option>

                    <option value="deposits" <?= $category === 'deposits' ? 'selected' : ''; ?>>
                        Wallet Deposits
                    </option>

                    <option value="investments" <?= $category === 'investments' ? 'selected' : ''; ?>>
                        Investments
                    </option>

                    <option value="withdrawals" <?= $category === 'withdrawals' ? 'selected' : ''; ?>>
                        Withdrawals
                    </option>

                    <option value="transfers" <?= $category === 'transfers' ? 'selected' : ''; ?>>
                        Transfers
                    </option>

                </select>

            </div>


            <div class="filter-group">

                <label for="status">Transaction Status</label>

                <select
                    name="status"
                    id="status"
                    onchange="this.form.submit()"
                >

                    <option value="all" <?= $status_filter === 'all' ? 'selected' : ''; ?>>
                        All Statuses
                    </option>

                    <option value="pending" <?= $status_filter === 'pending' ? 'selected' : ''; ?>>
                        Pending
                    </option>

                    <option value="approved" <?= $status_filter === 'approved' ? 'selected' : ''; ?>>
                        Approved
                    </option>

                    <option value="rejected" <?= $status_filter === 'rejected' ? 'selected' : ''; ?>>
                        Rejected
                    </option>

                    <option value="completed" <?= $status_filter === 'completed' ? 'selected' : ''; ?>>
                        Completed
                    </option>

                </select>

            </div>

        </form>


        <?php if (count($transactions) > 0): ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Transaction ID</th>
                            <th>Type</th>
                            <th>Purpose / User</th>
                            <th>Amount</th>
                            <th>Method</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($transactions as $transaction): ?>

                            <?php
                            $status = strtolower($transaction['status'] ?? '');

                            $status_class = statusClass($status);

                            $direction = $transaction['direction'] ?? 'normal';

                            $amount_class = '';

                            if ($direction === 'incoming') {
                                $amount_class = 'incoming';
                            } elseif ($direction === 'outgoing') {
                                $amount_class = 'outgoing';
                            }

                            $transaction_date = $transaction['display_date'] ?? '';
                            ?>

                            <tr>

                                <td>
                                    <?= escape($transaction['display_id']); ?>
                                </td>

                                <td class="transaction-type">
                                    <?= escape($transaction['display_type']); ?>
                                </td>

                                <td>
                                    <?= escape($transaction['display_purpose']); ?>
                                </td>

                                <td class="amount <?= escape($amount_class); ?>">

                                    <?= $direction === 'incoming' ? '+' : ($direction === 'outgoing' ? '-' : ''); ?>$<?= number_format((float)$transaction['amount'], 2); ?>

                                </td>

                                <td>
                                    <?= escape($transaction['display_method']); ?>
                                </td>

                                <td>

                                    <span class="status <?= escape($status_class); ?>">

                                        <?= escape($transaction['status']); ?>

                                    </span>

                                </td>

                                <td>

                                    <?= !empty($transaction_date) && strtotime($transaction_date)
                                        ? date("d M Y, h:i A", strtotime($transaction_date))
                                        : 'N/A'; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php else: ?>

            <div class="empty-state">

                <h3>No Transactions Found</h3>

                <p>
                    Your deposits, investments, withdrawals and transfers
                    will appear here when available.
                </p>

            </div>

        <?php endif; ?>

    </div>


    <a href="dashboard.php" class="back-button">
        ← Back to Dashboard
    </a>

</div>

</body>
</html>