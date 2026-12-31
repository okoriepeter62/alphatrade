<?php
session_start();
require_once "../public/config.php";

/* =========================================
   SECURITY CHECK
========================================= */

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$adminUsername = htmlspecialchars(
    $_SESSION['admin_username'] ?? 'Administrator',
    ENT_QUOTES,
    'UTF-8'
);


/* =========================================
   DASHBOARD STATISTICS
========================================= */

$error = "";

function getDashboardValue($conn, $sql, $field, $default = 0)
{
    $result = mysqli_query($conn, $sql);

    if (!$result) {
        error_log("Dashboard query failed: " . mysqli_error($conn));
        return $default;
    }

    $row = mysqli_fetch_assoc($result);

    return $row[$field] ?? $default;
}


// Total Users
$totalUsers = getDashboardValue(
    $conn,
    "SELECT COUNT(*) AS total FROM users",
    "total"
);


// Total Approved Deposits
$totalDeposits = getDashboardValue(
    $conn,
    "SELECT COALESCE(SUM(amount), 0) AS total
     FROM transactions
     WHERE type = 'Deposit'
     AND status = 'Approved'",
    "total"
);


// Total Approved Withdrawals
$totalWithdrawals = getDashboardValue(
    $conn,
    "SELECT COALESCE(SUM(amount), 0) AS total
     FROM transactions
     WHERE type = 'Withdraw'
     AND status = 'Approved'",
    "total"
);


// Pending Deposits
$pendingDeposits = getDashboardValue(
    $conn,
    "SELECT COUNT(*) AS total
     FROM transactions
     WHERE type = 'Deposit'
     AND status = 'Pending'",
    "total"
);


// Pending Withdrawals
$pendingWithdrawals = getDashboardValue(
    $conn,
    "SELECT COUNT(*) AS total
     FROM transactions
     WHERE type = 'Withdraw'
     AND status = 'Pending'",
    "total"
);


/* =========================================
   RECENT TRANSACTIONS
========================================= */

$recentTransactions = mysqli_query(
    $conn,
    "SELECT
        transactions.id,
        transactions.type,
        transactions.amount,
        transactions.status,
        transactions.purpose,
        transactions.created_at,
        users.username
     FROM transactions
     INNER JOIN users
        ON users.id = transactions.user_id
     ORDER BY transactions.id DESC
     LIMIT 8"
);

if (!$recentTransactions) {
    error_log(
        "Recent transactions query failed: " . mysqli_error($conn)
    );

    $error = "Unable to load recent transactions.";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Dashboard | InvestPro</title>

    <style>

        /* =====================================
           GLOBAL STYLES
        ===================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #063154;
            --secondary: #2F9094;
            --background: #F5F8FA;
            --white: #FFFFFF;
            --text: #263746;
            --muted: #718096;
            --border: #E6EDF2;
            --success: #21865A;
            --danger: #D9534F;
            --warning: #D99A25;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: var(--background);
            color: var(--text);
            min-height: 100vh;
        }

        a {
            text-decoration: none;
        }


        /* =====================================
           SIDEBAR
        ===================================== */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: 250px;
            height: 100vh;
            background: var(--primary);
            color: white;
            padding: 25px 16px;
            z-index: 1000;
            transition: transform 0.3s ease;
            overflow-y: auto;
        }

        .logo {
            font-size: 25px;
            font-weight: bold;
            padding: 0 12px 35px;
        }

        .logo span {
            color: #5BC0BE;
        }

        .menu-title {
            color: #9FB5C8;
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 1px;
            padding: 12px;
            margin-top: 10px;
        }

        .sidebar-menu {
            list-style: none;
        }

        .sidebar-menu li {
            margin-bottom: 7px;
        }

        .sidebar-menu a {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 13px 14px;
            color: #D6E2EC;
            border-radius: 8px;
            font-size: 14px;
            transition: 0.2s;
        }

        .sidebar-menu a:hover,
        .sidebar-menu a.active {
            background: rgba(47, 144, 148, 0.25);
            color: white;
        }

        .menu-icon {
            width: 22px;
            text-align: center;
            font-size: 17px;
        }

        .sidebar-bottom {
            margin-top: 35px;
            padding-top: 20px;
            border-top: 1px solid rgba(255,255,255,0.15);
        }

        .sidebar-bottom a {
            color: #FFB6B2;
        }


        /* =====================================
           MAIN CONTENT
        ===================================== */

        .main-content {
            margin-left: 250px;
            min-height: 100vh;
        }


        /* =====================================
           TOPBAR
        ===================================== */

        .topbar {
            height: 75px;
            background: white;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 30px;
            position: sticky;
            top: 0;
            z-index: 500;
        }

        .topbar-left {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .topbar-left h2 {
            font-size: 20px;
            color: var(--primary);
        }

        .hamburger {
            display: none;
            border: none;
            background: transparent;
            font-size: 27px;
            color: var(--primary);
            cursor: pointer;
        }

        .admin-profile {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .profile-icon {
            width: 40px;
            height: 40px;
            background: #E3F2F2;
            color: var(--secondary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
        }

        .profile-info strong {
            display: block;
            font-size: 13px;
            color: var(--primary);
        }

        .profile-info small {
            color: var(--muted);
            font-size: 11px;
        }


        /* =====================================
           PAGE CONTAINER
        ===================================== */

        .container {
            padding: 30px;
            max-width: 1600px;
            margin: auto;
        }

        .welcome-section {
            margin-bottom: 28px;
        }

        .welcome-section h1 {
            font-size: 25px;
            color: var(--primary);
            margin-bottom: 8px;
        }

        .welcome-section p {
            color: var(--muted);
            font-size: 14px;
        }


        /* =====================================
           STATISTICS CARDS
        ===================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 23px;
            border-radius: 12px;
            border: 1px solid var(--border);
            box-shadow: 0 3px 12px rgba(0,0,0,0.03);
            transition: transform 0.2s;
        }

        .stat-card:hover {
            transform: translateY(-3px);
        }

        .stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
        }

        .stat-title {
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 10px;
            font-size: 20px;
        }

        .icon-blue {
            background: #E6F0FA;
            color: #27659C;
        }

        .icon-green {
            background: #E5F7ED;
            color: #21865A;
        }

        .icon-red {
            background: #FDECEC;
            color: #D9534F;
        }

        .icon-orange {
            background: #FFF3DC;
            color: #C58A20;
        }

        .icon-teal {
            background: #E3F4F4;
            color: var(--secondary);
        }

        .stat-value {
            font-size: 27px;
            font-weight: bold;
            color: var(--primary);
            overflow-wrap: anywhere;
        }

        .stat-description {
            font-size: 12px;
            color: var(--muted);
            margin-top: 8px;
        }


        /* =====================================
           SECTION CARDS
        ===================================== */

        .section-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 23px;
            margin-bottom: 25px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.03);
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 22px;
            gap: 15px;
        }

        .section-header h3 {
            color: var(--primary);
            font-size: 17px;
        }

        .section-header p {
            color: var(--muted);
            font-size: 12px;
            margin-top: 5px;
        }


        /* =====================================
           QUICK ACTIONS
        ===================================== */

        .actions-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .action-item {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 17px;
            border: 1px solid var(--border);
            border-radius: 9px;
            color: var(--primary);
            transition: 0.2s;
        }

        .action-item:hover {
            border-color: var(--secondary);
            background: #F3FAFA;
            transform: translateY(-2px);
        }

        .action-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #E5F4F4;
            color: var(--secondary);
            border-radius: 9px;
            font-size: 19px;
            flex-shrink: 0;
        }

        .action-item strong {
            display: block;
            font-size: 13px;
            margin-bottom: 5px;
        }

        .action-item small {
            color: var(--muted);
            font-size: 11px;
        }


        /* =====================================
           TRANSACTION TABLE
        ===================================== */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        th {
            text-align: left;
            padding: 14px 12px;
            background: #F4F7F9;
            color: var(--muted);
            font-size: 12px;
            white-space: nowrap;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
        }

        tbody tr:hover {
            background: #FAFCFD;
        }

        .transaction-id {
            color: var(--secondary);
            font-weight: bold;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .status-approved {
            background: #E5F7ED;
            color: #21865A;
        }

        .status-pending {
            background: #FFF3DC;
            color: #A87513;
        }

        .status-rejected {
            background: #FDECEC;
            color: #C43F3B;
        }

        .type-deposit {
            color: #21865A;
            font-weight: bold;
        }

        .type-withdraw {
            color: #D9534F;
            font-weight: bold;
        }

        .view-all {
            color: var(--secondary);
            font-size: 13px;
            font-weight: bold;
        }

        .empty-state {
            padding: 25px;
            text-align: center;
            color: var(--muted);
        }


        /* =====================================
           OVERLAY
        ===================================== */

        .sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            z-index: 900;
        }


        /* =====================================
           FOOTER
        ===================================== */

        .footer {
            padding: 20px 30px;
            color: var(--muted);
            font-size: 12px;
            text-align: center;
        }


        /* =====================================
           TABLET RESPONSIVENESS
        ===================================== */

        @media (max-width: 1100px) {

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .actions-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }


        /* =====================================
           MOBILE RESPONSIVENESS
        ===================================== */

        @media (max-width: 768px) {

            .sidebar {
                transform: translateX(-100%);
                width: 270px;
            }

            .sidebar.active {
                transform: translateX(0);
            }

            .sidebar-overlay.active {
                display: block;
            }

            .main-content {
                margin-left: 0;
            }

            .hamburger {
                display: block;
            }

            .topbar {
                height: 65px;
                padding: 0 16px;
            }

            .topbar-left h2 {
                font-size: 17px;
            }

            .profile-info {
                display: none;
            }

            .profile-icon {
                width: 36px;
                height: 36px;
            }

            .container {
                padding: 20px 15px;
            }

            .welcome-section h1 {
                font-size: 21px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 12px;
            }

            .stat-card {
                padding: 16px;
            }

            .stat-value {
                font-size: 21px;
            }

            .stat-title {
                font-size: 11px;
            }

            .stat-icon {
                width: 35px;
                height: 35px;
                font-size: 16px;
            }

            .actions-grid {
                grid-template-columns: 1fr;
            }

            .section-card {
                padding: 16px;
            }

            .footer {
                padding: 20px 10px;
            }

        }


        @media (max-width: 380px) {

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .stat-card {
                padding: 20px;
            }

        }

    </style>

</head>


<body>


<!-- =====================================
     MOBILE SIDEBAR OVERLAY
===================================== -->

<div class="sidebar-overlay" id="sidebarOverlay"></div>


<!-- =====================================
     SIDEBAR
===================================== -->

<aside class="sidebar" id="sidebar">

    <div class="logo">
        Invest<span>Pro</span>
    </div>


    <div class="menu-title">
        MAIN MENU
    </div>


    <ul class="sidebar-menu">

        <li>
            <a href="dashboard.php" class="active">
                <span class="menu-icon">▦</span>
                Dashboard
            </a>
        </li>

        <li>
            <a href="manage_users.php">
                <span class="menu-icon">♙</span>
                Manage Users
            </a>
        </li>

        <li>
            <a href="manage_deposits.php">
                <span class="menu-icon">↓</span>
                Manage Deposits
            </a>
        </li>

        <li>
            <a href="manage_withdrawals.php">
                <span class="menu-icon">↑</span>
                Manage Withdrawals
            </a>
        </li>

        <li>
            <a href="manage_plans.php">
                <span class="menu-icon">▤</span>
                Investment Plans
            </a>
        </li>

        <li>
            <a href="kyc_approval.php">
                <span class="menu-icon">✓</span>
                KYC Verification
            </a>
        </li>

        <li>
            <a href="manage_transfers.php">
                <span class="menu-icon">⇄</span>
                Transfers
            </a>
        </li>

        <li>
            <a href="mnage_cards.php">
                <span class="menu-icon">▣</span>
                Card Requests
            </a>
        </li>

    </ul>


    <div class="sidebar-bottom">

        <ul class="sidebar-menu">

            <li>
                <a href="logout.php">
                    <span class="menu-icon">⇥</span>
                    Logout
                </a>
            </li>

        </ul>

    </div>

</aside>



<!-- =====================================
     MAIN CONTENT
===================================== -->

<main class="main-content">


    <!-- TOPBAR -->

    <header class="topbar">

        <div class="topbar-left">

            <button
                class="hamburger"
                id="menuToggle"
                aria-label="Open navigation menu"
                aria-expanded="false">

                ☰

            </button>

            <h2>Dashboard</h2>

        </div>


        <div class="admin-profile">

            <div class="profile-icon">
                <?php echo strtoupper(substr($adminUsername, 0, 1)); ?>
            </div>

            <div class="profile-info">

                <strong>
                    <?php echo $adminUsername; ?>
                </strong>

                <small>Administrator</small>

            </div>

        </div>

    </header>



    <!-- PAGE CONTENT -->

    <div class="container">


        <!-- WELCOME -->

        <section class="welcome-section">

            <h1>Welcome back, <?php echo $adminUsername; ?> 👋</h1>

            <p>
                Here's what's happening with your InvestPro platform today.
            </p>

        </section>



        <?php if ($error !== ""): ?>

            <div class="section-card" style="color:#B42318;">
                <?php echo htmlspecialchars($error); ?>
            </div>

        <?php endif; ?>



        <!-- =================================
             STATISTICS
        ================================== -->

        <section class="stats-grid">


            <div class="stat-card">

                <div class="stat-top">

                    <span class="stat-title">
                        Total Users
                    </span>

                    <span class="stat-icon icon-blue">
                        ♙
                    </span>

                </div>

                <div class="stat-value">
                    <?php echo number_format((int) $totalUsers); ?>
                </div>

                <div class="stat-description">
                    Registered platform users
                </div>

            </div>



            <div class="stat-card">

                <div class="stat-top">

                    <span class="stat-title">
                        Total Deposits
                    </span>

                    <span class="stat-icon icon-green">
                        ↓
                    </span>

                </div>

                <div class="stat-value">
                    $<?php echo number_format((float) $totalDeposits, 2); ?>
                </div>

                <div class="stat-description">
                    All approved deposits
                </div>

            </div>



            <div class="stat-card">

                <div class="stat-top">

                    <span class="stat-title">
                        Total Withdrawals
                    </span>

                    <span class="stat-icon icon-red">
                        ↑
                    </span>

                </div>

                <div class="stat-value">
                    $<?php echo number_format((float) $totalWithdrawals, 2); ?>
                </div>

                <div class="stat-description">
                    All approved withdrawals
                </div>

            </div>



            <div class="stat-card">

                <div class="stat-top">

                    <span class="stat-title">
                        Pending Deposits
                    </span>

                    <span class="stat-icon icon-orange">
                        ◷
                    </span>

                </div>

                <div class="stat-value">
                    <?php echo number_format((int) $pendingDeposits); ?>
                </div>

                <div class="stat-description">
                    Deposits awaiting approval
                </div>

            </div>



            <div class="stat-card">

                <div class="stat-top">

                    <span class="stat-title">
                        Pending Withdrawals
                    </span>

                    <span class="stat-icon icon-teal">
                        ◷
                    </span>

                </div>

                <div class="stat-value">
                    <?php echo number_format((int) $pendingWithdrawals); ?>
                </div>

                <div class="stat-description">
                    Withdrawals awaiting approval
                </div>

            </div>


        </section>



        <!-- =================================
             QUICK ACTIONS
        ================================== -->

        <section class="section-card">

            <div class="section-header">

                <div>

                    <h3>Quick Actions</h3>

                    <p>
                        Quickly access important administrative functions.
                    </p>

                </div>

            </div>


            <div class="actions-grid">


                <a href="manage_deposits.php" class="action-item">

                    <div class="action-icon">↓</div>

                    <div>

                        <strong>Manage Deposits</strong>

                        <small>Review and approve deposits</small>

                    </div>

                </a>



                <a href="manage_withdrawals.php" class="action-item">

                    <div class="action-icon">↑</div>

                    <div>

                        <strong>Manage Withdrawals</strong>

                        <small>Review withdrawal requests</small>

                    </div>

                </a>



                <a href="manage_users.php" class="action-item">

                    <div class="action-icon">♙</div>

                    <div>

                        <strong>Manage Users</strong>

                        <small>View and manage accounts</small>

                    </div>

                </a>



                <a href="kyc_approval.php" class="action-item">

                    <div class="action-icon">✓</div>

                    <div>

                        <strong>KYC Verification</strong>

                        <small>Review identity verification</small>

                    </div>

                </a>



                <a href="manage_transfers.php" class="action-item">

                    <div class="action-icon">⇄</div>

                    <div>

                        <strong>Manage Transfers</strong>

                        <small>View user transfers</small>

                    </div>

                </a>



                <a href="manage_plans.php" class="action-item">

                    <div class="action-icon">▤</div>

                    <div>

                        <strong>Investment Plans</strong>

                        <small>Manage investment packages</small>

                    </div>

                </a>



            </div>

        </section>



        <!-- =================================
             RECENT TRANSACTIONS
        ================================== -->

        <section class="section-card">


            <div class="section-header">

                <div>

                    <h3>Recent Transactions</h3>

                    <p>
                        Latest deposit and withdrawal activities.
                    </p>

                </div>

                <a href="manage_deposits.php" class="view-all">
                    View Deposits →
                </a>

            </div>



            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>Transaction ID</th>

                            <th>User</th>

                            <th>Type</th>

                            <th>Amount</th>

                            <th>Purpose</th>

                            <th>Status</th>

                            <th>Date</th>

                        </tr>

                    </thead>


                    <tbody>


                        <?php if (
                            $recentTransactions &&
                            mysqli_num_rows($recentTransactions) > 0
                        ): ?>


                            <?php while (
                                $transaction = mysqli_fetch_assoc($recentTransactions)
                            ): ?>


                                <tr>

                                    <td class="transaction-id">

                                        #<?php echo (int) $transaction['id']; ?>

                                    </td>


                                    <td>

                                        <?php echo htmlspecialchars(
                                            $transaction['username']
                                        ); ?>

                                    </td>


                                    <td>

                                        <?php if ($transaction['type'] === 'Deposit'): ?>

                                            <span class="type-deposit">
                                                Deposit
                                            </span>

                                        <?php else: ?>

                                            <span class="type-withdraw">
                                                Withdrawal
                                            </span>

                                        <?php endif; ?>

                                    </td>


                                    <td>

                                        $<?php echo number_format(
                                            (float) $transaction['amount'],
                                            2
                                        ); ?>

                                    </td>


                                    <td>

                                        <?php echo htmlspecialchars(
                                            $transaction['purpose'] ?? 'Wallet'
                                        ); ?>

                                    </td>


                                    <td>

                                        <?php

                                        $statusClass = 'status-pending';

                                        if ($transaction['status'] === 'Approved') {
                                            $statusClass = 'status-approved';
                                        } elseif ($transaction['status'] === 'Rejected') {
                                            $statusClass = 'status-rejected';
                                        }

                                        ?>

                                        <span class="status <?php echo $statusClass; ?>">

                                            <?php echo htmlspecialchars(
                                                $transaction['status']
                                            ); ?>

                                        </span>

                                    </td>


                                    <td>

                                        <?php

                                        echo !empty($transaction['created_at'])
                                            ? date(
                                                'd M Y',
                                                strtotime($transaction['created_at'])
                                            )
                                            : 'N/A';

                                        ?>

                                    </td>


                                </tr>


                            <?php endwhile; ?>


                        <?php else: ?>


                            <tr>

                                <td colspan="7" class="empty-state">

                                    No transactions found.

                                </td>

                            </tr>


                        <?php endif; ?>


                    </tbody>

                </table>

            </div>

        </section>


    </div>



    <!-- FOOTER -->

    <footer class="footer">

        © <?php echo date('Y'); ?> InvestPro. Admin Dashboard.

    </footer>


</main>



<!-- =====================================
     MOBILE MENU JAVASCRIPT
===================================== -->

<script>

    const menuToggle = document.getElementById("menuToggle");

    const sidebar = document.getElementById("sidebar");

    const sidebarOverlay = document.getElementById("sidebarOverlay");


    function openSidebar() {

        sidebar.classList.add("active");

        sidebarOverlay.classList.add("active");

        menuToggle.setAttribute("aria-expanded", "true");

        menuToggle.innerHTML = "✕";

    }


    function closeSidebar() {

        sidebar.classList.remove("active");

        sidebarOverlay.classList.remove("active");

        menuToggle.setAttribute("aria-expanded", "false");

        menuToggle.innerHTML = "☰";

    }


    menuToggle.addEventListener("click", function () {

        if (sidebar.classList.contains("active")) {

            closeSidebar();

        } else {

            openSidebar();

        }

    });


    sidebarOverlay.addEventListener("click", closeSidebar);


    // Close menu after clicking a navigation link on mobile.
    const sidebarLinks = sidebar.querySelectorAll("a");

    sidebarLinks.forEach(function (link) {

        link.addEventListener("click", function () {

            if (window.innerWidth <= 768) {

                closeSidebar();

            }

        });

    });


    // Close sidebar when switching back to desktop.
    window.addEventListener("resize", function () {

        if (window.innerWidth > 768) {

            closeSidebar();

        }

    });

</script>


</body>
</html>