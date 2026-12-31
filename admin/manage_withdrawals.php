<?php
session_start();
require_once "../public/config.php";

// Authentication
if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$error = "";
$success = "";

// Generate CSRF token
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

// HTML escaping function
function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Process withdrawal approval or rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !isset($_SESSION['admin_csrf_token']) ||
        !hash_equals($_SESSION['admin_csrf_token'], $_POST['csrf_token'])
    ) {
        $error = "Invalid or expired request. Please refresh the page.";
    } else {

        $transaction_id = filter_input(
            INPUT_POST,
            'transaction_id',
            FILTER_VALIDATE_INT
        );

        $action = $_POST['action'] ?? '';

        if (
            !$transaction_id ||
            !in_array($action, ['approve', 'reject'], true)
        ) {
            $error = "Invalid withdrawal request.";
        } else {

            mysqli_begin_transaction($conn);

            try {

                // Lock the withdrawal transaction
                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id, user_id, amount, status, type, purpose
                     FROM transactions
                     WHERE id = ?
                     AND type = 'Withdraw'
                     AND purpose = 'Wallet'
                     FOR UPDATE"
                );

                if (!$stmt) {
                    throw new Exception("Unable to prepare withdrawal lookup.");
                }

                mysqli_stmt_bind_param($stmt, "i", $transaction_id);

                if (!mysqli_stmt_execute($stmt)) {
                    throw new Exception("Unable to retrieve withdrawal.");
                }

                $result = mysqli_stmt_get_result($stmt);
                $withdrawal = mysqli_fetch_assoc($result);

                mysqli_stmt_close($stmt);

                if (!$withdrawal) {
                    throw new Exception("Withdrawal request not found.");
                }

                if ($withdrawal['status'] !== 'Pending') {
                    throw new Exception(
                        "This withdrawal has already been processed."
                    );
                }

                $user_id = (int)$withdrawal['user_id'];
                $amount = (float)$withdrawal['amount'];

                if ($user_id <= 0 || $amount <= 0) {
                    throw new Exception("Invalid withdrawal details.");
                }

                // APPROVE WITHDRAWAL
                if ($action === 'approve') {

                    // The money was already deducted when
                    // the user submitted the withdrawal request.
                    // Do not deduct it again.

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE transactions
                         SET status = 'Approved'
                         WHERE id = ?
                         AND type = 'Withdraw'
                         AND purpose = 'Wallet'
                         AND status = 'Pending'"
                    );

                    if (!$stmt) {
                        throw new Exception("Unable to prepare approval.");
                    }

                    mysqli_stmt_bind_param($stmt, "i", $transaction_id);

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception("Unable to approve withdrawal.");
                    }

                    mysqli_stmt_close($stmt);

                    // Update total withdrawals
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET total_withdraw = total_withdraw + ?
                         WHERE id = ?"
                    );

                    if (!$stmt) {
                        throw new Exception(
                            "Unable to prepare withdrawal total update."
                        );
                    }

                    mysqli_stmt_bind_param($stmt, "di", $amount, $user_id);

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception(
                            "Unable to update withdrawal total."
                        );
                    }

                    mysqli_stmt_close($stmt);

                    $success = "Withdrawal approved successfully.";
                } else {

                    // REJECT WITHDRAWAL
                    // Refund the money reserved from the wallet.

                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET balance = balance + ?
                         WHERE id = ?"
                    );

                    if (!$stmt) {
                        throw new Exception("Unable to prepare wallet refund.");
                    }

                    mysqli_stmt_bind_param($stmt, "di", $amount, $user_id);

                    if (
                        !mysqli_stmt_execute($stmt) ||
                        mysqli_stmt_affected_rows($stmt) !== 1
                    ) {
                        throw new Exception("Unable to refund user's wallet.");
                    }

                    mysqli_stmt_close($stmt);

                    // Mark withdrawal as rejected
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE transactions
                         SET status = 'Rejected'
                         WHERE id = ?
                         AND type = 'Withdraw'
                         AND purpose = 'Wallet'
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
                        throw new Exception("Unable to reject withdrawal.");
                    }

                    mysqli_stmt_close($stmt);

                    $success = "Withdrawal rejected and wallet refunded successfully.";
                }

                mysqli_commit($conn);

                // Refresh CSRF token after successful processing
                $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
            } catch (Throwable $e) {

                mysqli_rollback($conn);

                error_log(
                    "Withdrawal processing failed for transaction "
                        . $transaction_id . ": " . $e->getMessage()
                );

                $error = "The withdrawal could not be processed. Please try again.";
            }
        }
    }
}

// Fetch withdrawal statistics
$statsQuery = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'Pending') AS pending,
        SUM(status = 'Approved') AS approved,
        SUM(status = 'Rejected') AS rejected,
        SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END) AS pending_amount
     FROM transactions
     WHERE type = 'Withdraw'
     AND purpose = 'Wallet'"
);

$stats = $statsQuery
    ? mysqli_fetch_assoc($statsQuery)
    : [
        'total' => 0,
        'pending' => 0,
        'approved' => 0,
        'rejected' => 0,
        'pending_amount' => 0
    ];

if (!$statsQuery) {
    error_log("Withdrawal statistics query failed: " . mysqli_error($conn));
    $error = "Unable to load withdrawal statistics.";
}

// Retrieve wallet withdrawal requests
$withdrawals = mysqli_query(
    $conn,
    "SELECT transactions.*, users.username
     FROM transactions
     INNER JOIN users
        ON users.id = transactions.user_id
     WHERE transactions.type = 'Withdraw'
     AND transactions.purpose = 'Wallet'
     ORDER BY transactions.id DESC"
);

if (!$withdrawals) {
    error_log("Withdrawal list query failed: " . mysqli_error($conn));
    $error = "Unable to load withdrawal requests.";
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Withdrawals | InvestPro Admin</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #F5F8FA;
            color: #263746;
        }

        /* SIDEBAR */

        .sidebar {
            width: 250px;
            height: 100vh;
            background: #063154;
            color: white;
            position: fixed;
            top: 0;
            left: 0;
            padding: 25px 15px;
            z-index: 1000;
            transition: 0.3s;
        }

        .logo {
            font-size: 23px;
            font-weight: bold;
            margin-bottom: 35px;
            padding-left: 12px;
        }

        .logo span {
            color: #2F9094;
        }

        .sidebar-label {
            font-size: 11px;
            color: #9bb5c9;
            margin: 20px 12px 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .sidebar a {
            display: block;
            padding: 13px 14px;
            color: #dce8f0;
            text-decoration: none;
            border-radius: 7px;
            margin-bottom: 5px;
            font-size: 14px;
            transition: 0.3s;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: #2F9094;
            color: white;
        }

        .sidebar a.logout {
            margin-top: 35px;
            color: #ffb8b8;
        }

        /* MAIN CONTENT */

        .main {
            margin-left: 250px;
            min-height: 100vh;
        }

        /* TOPBAR */

        .topbar {
            background: white;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.04);
        }

        .topbar h2 {
            color: #063154;
            font-size: 21px;
        }

        .admin-profile {
            font-size: 14px;
            color: #64748b;
        }

        .menu-btn {
            display: none;
            border: none;
            background: #063154;
            color: white;
            padding: 9px 12px;
            border-radius: 6px;
            font-size: 20px;
            cursor: pointer;
        }

        /* CONTENT */

        .container {
            padding: 30px;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #063154;
            font-size: 25px;
            margin-bottom: 8px;
        }

        .page-heading p {
            color: #718096;
            font-size: 14px;
        }

        /* ALERTS */

        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #e7f7ed;
            color: #187443;
        }

        .error {
            background: #fdecec;
            color: #b42318;
        }

        /* STATISTICS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
            border-left: 4px solid #2F9094;
        }

        .stat-card h3 {
            font-size: 13px;
            color: #718096;
            margin-bottom: 12px;
        }

        .stat-card h2 {
            color: #063154;
            font-size: 25px;
        }

        .stat-card small {
            display: block;
            color: #718096;
            margin-top: 7px;
        }

        .stat-card.pending {
            border-left-color: #e9a23b;
        }

        .stat-card.approved {
            border-left-color: #20a464;
        }

        .stat-card.rejected {
            border-left-color: #d9534f;
        }

        /* TABLE SECTION */

        .table-section {
            background: white;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
        }

        .table-header h3 {
            color: #063154;
            font-size: 17px;
        }

        .search-box {
            width: 280px;
            max-width: 100%;
            padding: 11px 13px;
            border: 1px solid #dce3e9;
            border-radius: 7px;
            outline: none;
            font-size: 13px;
        }

        .search-box:focus {
            border-color: #2F9094;
        }

        /* TABLE */

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }

        th {
            background: #f5f8fa;
            color: #64748b;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 15px 12px;
            text-align: left;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid #edf0f3;
            font-size: 13px;
            color: #475569;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #f9fbfc;
        }

        .username {
            font-weight: bold;
            color: #063154;
        }

        .amount {
            font-weight: bold;
            color: #063154;
            white-space: nowrap;
        }

        .details {
            max-width: 280px;
            overflow-wrap: anywhere;
            line-height: 1.8;
        }

        .crypto-details {
            background: #EAF4F5;
            border: 1px solid #CDE5E6;
            border-radius: 8px;
            padding: 10px;
            min-width: 220px;
            line-height: 1.8;
        }

        .crypto-details strong {
            color: #063154;
        }

        .crypto-address {
            display: block;
            color: #315C62;
            font-size: 12px;
            overflow-wrap: anywhere;
            margin-top: 5px;
        }

        /* STATUS */

        .badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .badge.pending {
            background: #fff4dc;
            color: #a36b00;
        }

        .badge.approved {
            background: #e4f7ec;
            color: #16834b;
        }

        .badge.rejected {
            background: #fde9e9;
            color: #bd3434;
        }

        /* BUTTONS */

        .btn {
            border: none;
            padding: 8px 11px;
            border-radius: 6px;
            color: white;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            margin: 2px;
        }

        .green {
            background: #20a464;
        }

        .green:hover {
            background: #16834b;
        }

        .red {
            background: #d9534f;
        }

        .red:hover {
            background: #bd3434;
        }

        .gray {
            background: #94a3b8;
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #718096;
        }

        .empty-state h3 {
            color: #063154;
            margin-bottom: 8px;
        }

        .no-results {
            display: none;
            text-align: center;
            padding: 25px;
            color: #718096;
        }

        /* MOBILE OVERLAY */

        .overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.4);
            z-index: 999;
        }

        @media(max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 768px) {

            .sidebar {
                left: -260px;
            }

            .sidebar.show {
                left: 0;
            }

            .main {
                margin-left: 0;
            }

            .menu-btn {
                display: block;
            }

            .topbar {
                padding: 16px 18px;
            }

            .topbar h2 {
                font-size: 17px;
            }

            .admin-profile {
                display: none;
            }

            .container {
                padding: 20px 15px;
            }

            .table-header {
                align-items: stretch;
                flex-direction: column;
            }

            .search-box {
                width: 100%;
            }
        }

        @media(max-width: 480px) {

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .page-heading h1 {
                font-size: 21px;
            }

            .table-section {
                padding: 15px;
            }
        }
    </style>

</head>

<body>

    <!-- SIDEBAR -->

    <aside class="sidebar" id="sidebar">

        <div class="logo">
            Invest<span>Pro</span>
        </div>

        <div class="sidebar-label">Main Menu</div>

        <a href="dashboard.php">Dashboard</a>

        <div class="sidebar-label">Management</div>

        <a href="manage_users.php">Manage Users</a>

        <a href="manage_deposits.php">Manage Deposits</a>

        <a href="manage_withdrawals.php" class="active">Manage Withdrawals</a>

        <a href="kyc_approval.php">KYC Verification</a>

        <a href="manage_transfers.php">Manage Transfers</a>

        <div class="sidebar-label">Investment</div>

        <a href="manage_plans.php">Investment Plans</a>

        <a href="mnage_cards.php">Manage Cards</a>

        <a href="logout.php" class="logout">Logout</a>

    </aside>

    <div class="overlay" id="overlay"></div>

    <!-- MAIN -->

    <main class="main">

        <header class="topbar">

            <div style="display:flex;align-items:center;gap:15px;">

                <button class="menu-btn" id="menuBtn" type="button">
                    ☰
                </button>

                <h2>Withdrawal Management</h2>

            </div>

            <div class="admin-profile">
                Administrator
            </div>

        </header>

        <div class="container">

            <div class="page-heading">

                <h1>Manage Withdrawals</h1>

                <p>Review, approve and reject users' wallet withdrawal requests.</p>

            </div>

            <?php if ($success !== ""): ?>

                <div class="alert success">
                    <?php echo e($success); ?>
                </div>

            <?php endif; ?>

            <?php if ($error !== ""): ?>

                <div class="alert error">
                    <?php echo e($error); ?>
                </div>

            <?php endif; ?>

            <!-- STATISTICS -->

            <section class="stats-grid">

                <div class="stat-card">
                    <h3>Total Requests</h3>
                    <h2><?php echo number_format((int)$stats['total']); ?></h2>
                </div>

                <div class="stat-card pending">
                    <h3>Pending Requests</h3>
                    <h2><?php echo number_format((int)$stats['pending']); ?></h2>
                    <small>
                        $<?php echo number_format((float)$stats['pending_amount'], 2); ?>
                        awaiting processing
                    </small>
                </div>

                <div class="stat-card approved">
                    <h3>Approved Withdrawals</h3>
                    <h2><?php echo number_format((int)$stats['approved']); ?></h2>
                </div>

                <div class="stat-card rejected">
                    <h3>Rejected Withdrawals</h3>
                    <h2><?php echo number_format((int)$stats['rejected']); ?></h2>
                </div>

            </section>

            <!-- WITHDRAWAL TABLE -->

            <section class="table-section">

                <div class="table-header">

                    <h3>Withdrawal Requests</h3>

                    <input
                        type="text"
                        id="searchInput"
                        class="search-box"
                        placeholder="Search user, ID or method...">

                </div>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>
                                <th>Transaction ID</th>
                                <th>User</th>
                                <th>Amount</th>
                                <th>Method</th>
                                <th>Withdrawal Destination</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>

                        </thead>

                        <tbody id="withdrawalTable">

                            <?php if ($withdrawals && mysqli_num_rows($withdrawals) > 0): ?>

                                <?php while ($row = mysqli_fetch_assoc($withdrawals)): ?>

                                    <?php
                                    $status = strtolower($row['status'] ?? 'pending');

                                    $badgeClass = in_array(
                                        $status,
                                        ['pending', 'approved', 'rejected'],
                                        true
                                    ) ? $status : 'pending';
                                    ?>

                                    <tr>

                                        <td>
                                            #<?php echo (int)$row['id']; ?>
                                        </td>

                                        <td class="username">
                                            <?php echo e($row['username'] ?? 'Unknown User'); ?>
                                        </td>

                                        <td class="amount">
                                            $<?php echo number_format((float)$row['amount'], 2); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['method'] ?? 'Not specified'); ?>
                                        </td>

                                        <td class="details">

                                            <?php if (
                                                ($row['method'] ?? '') === 'Crypto' &&
                                                !empty($row['crypto_currency'])
                                            ): ?>

                                                <div class="crypto-details">

                                                    <strong>Currency:</strong>
                                                    <?php echo e($row['crypto_currency']); ?>
                                                    <br>

                                                    <strong>Network:</strong>
                                                    <?php echo e($row['crypto_network'] ?? 'Not specified'); ?>
                                                    <br>

                                                    <strong>Provider:</strong>
                                                    <?php echo e($row['wallet_provider'] ?? 'Not specified'); ?>

                                                    <span class="crypto-address">

                                                        <strong>Wallet Address:</strong><br>

                                                        <?php echo e($row['wallet_address'] ?? 'Not provided'); ?>

                                                    </span>

                                                </div>

                                            <?php else: ?>

                                                <?php
                                                echo e(
                                                    $row['account_details']
                                                        ?? $row['wallet_type']
                                                        ?? 'Not provided'
                                                );
                                                ?>

                                            <?php endif; ?>

                                        </td>

                                        <td>
                                            <span class="badge <?php echo e($badgeClass); ?>">
                                                <?php echo e(ucfirst($status)); ?>
                                            </span>
                                        </td>

                                        <td>

                                            <?php if ($status === 'pending'): ?>

                                                <form method="POST" style="display:inline-block;">

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?php echo e($_SESSION['admin_csrf_token']); ?>">

                                                    <input
                                                        type="hidden"
                                                        name="transaction_id"
                                                        value="<?php echo (int)$row['id']; ?>">

                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="approve"
                                                        class="btn green"
                                                        onclick="return confirm('Approve this withdrawal request? For crypto withdrawals, ensure the actual cryptocurrency payout has been completed before marking it Approved.');">
                                                        Approve
                                                    </button>

                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="reject"
                                                        class="btn red"
                                                        onclick="return confirm('Reject this withdrawal and refund the user wallet?');">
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
                                    <td colspan="7">
                                        <div class="empty-state">
                                            <h3>No Withdrawal Requests</h3>
                                            <p>Withdrawal requests will appear here when users submit them.</p>
                                        </div>
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                    <div class="no-results" id="noResults">
                        No matching withdrawal requests found.
                    </div>

                </div>

            </section>

        </div>

    </main>

    <script>
        // MOBILE SIDEBAR

        const sidebar = document.getElementById("sidebar");
        const menuBtn = document.getElementById("menuBtn");
        const overlay = document.getElementById("overlay");

        menuBtn.addEventListener("click", function() {
            sidebar.classList.toggle("show");
            overlay.style.display = sidebar.classList.contains("show") ?
                "block" :
                "none";
        });

        overlay.addEventListener("click", function() {
            sidebar.classList.remove("show");
            overlay.style.display = "none";
        });

        // SEARCH WITHDRAWAL REQUESTS

        const searchInput = document.getElementById("searchInput");
        const table = document.getElementById("withdrawalTable");
        const noResults = document.getElementById("noResults");

        searchInput.addEventListener("input", function() {

            const searchValue = this.value.toLowerCase().trim();

            const rows = table.querySelectorAll("tr");

            let visibleCount = 0;

            rows.forEach(function(row) {

                const text = row.textContent.toLowerCase();

                if (text.includes(searchValue)) {
                    row.style.display = "";
                    visibleCount++;
                } else {
                    row.style.display = "none";
                }

            });

            noResults.style.display =
                visibleCount === 0 ? "block" : "none";

        });
    </script>

</body>

</html>