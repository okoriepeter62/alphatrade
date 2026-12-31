<?php
session_start();

require_once "config.php";
require_once "profit.php";

/* =========================================
   AUTHENTICATION
========================================= */

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

/* =========================================
   HELPER FUNCTION
========================================= */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/* =========================================
   CSRF TOKEN
========================================= */

if (empty($_SESSION['dashboard_csrf'])) {
    $_SESSION['dashboard_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['dashboard_csrf'];

$successMessage = "";
$errorMessage = "";

/* =========================================
   FETCH USER
========================================= */

$userStmt = mysqli_prepare(
    $conn,
    "SELECT * FROM users WHERE id = ? LIMIT 1"
);

mysqli_stmt_bind_param($userStmt, "i", $user_id);
mysqli_stmt_execute($userStmt);

$userResult = mysqli_stmt_get_result($userStmt);
$user = mysqli_fetch_assoc($userResult);

mysqli_stmt_close($userStmt);

/* Account no longer exists or has been blocked */
if (
    !$user ||
    strtolower(trim($user['status'] ?? 'active')) !== 'active'
) {
    $_SESSION = [];
    session_destroy();

    header("Location: login.php");
    exit();
}

/* =========================================
   UPDATE INVESTMENT PROFIT
========================================= */

updateUserProfit($conn, $user_id);

/* Refresh user information after profit update */
$userStmt = mysqli_prepare(
    $conn,
    "SELECT * FROM users WHERE id = ? LIMIT 1"
);

mysqli_stmt_bind_param($userStmt, "i", $user_id);
mysqli_stmt_execute($userStmt);

$userResult = mysqli_stmt_get_result($userStmt);
$user = mysqli_fetch_assoc($userResult);

mysqli_stmt_close($userStmt);

/* =========================================
   WITHDRAWAL PIN
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_pin'])) {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        empty($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errorMessage = "Invalid request. Please refresh the page and try again.";
    } else {

        $pin = $_POST['pin'] ?? '';
        $pin_confirm = $_POST['pin_confirm'] ?? '';

        if ($pin !== $pin_confirm) {

            $errorMessage = "Your PINs do not match.";

        } elseif (!preg_match('/^\d{4}$/', $pin)) {

            $errorMessage = "Your PIN must contain exactly 4 digits.";

        } else {

            $hashed_pin = password_hash($pin, PASSWORD_DEFAULT);

            $pinStmt = mysqli_prepare(
                $conn,
                "UPDATE users SET withdraw_pin = ? WHERE id = ?"
            );

            mysqli_stmt_bind_param(
                $pinStmt,
                "si",
                $hashed_pin,
                $user_id
            );

            if (mysqli_stmt_execute($pinStmt)) {

                $successMessage = "Withdrawal PIN set/changed successfully.";

                $user['withdraw_pin'] = $hashed_pin;

                $_SESSION['dashboard_csrf'] = bin2hex(random_bytes(32));
                $csrfToken = $_SESSION['dashboard_csrf'];

            } else {

                $errorMessage = "Unable to update your PIN. Please try again.";

                error_log("Withdrawal PIN update failed for user ID: " . $user_id);
            }

            mysqli_stmt_close($pinStmt);
        }
    }
}

$pin_status = !empty($user['withdraw_pin'])
    ? "Withdrawal PIN is set"
    : "No PIN set yet";

/* =========================================
   FETCH KYC STATUS
========================================= */

$kycStmt = mysqli_prepare(
    $conn,
    "SELECT status FROM kyc WHERE user_id = ? ORDER BY id DESC LIMIT 1"
);

mysqli_stmt_bind_param($kycStmt, "i", $user_id);
mysqli_stmt_execute($kycStmt);

$kycResult = mysqli_stmt_get_result($kycStmt);
$kyc = mysqli_fetch_assoc($kycResult);

$kycStatus = $kyc['status'] ?? "Not Submitted";

mysqli_stmt_close($kycStmt);

/* =========================================
   FETCH REFERRED USERS
========================================= */

$referralStmt = mysqli_prepare(
    $conn,
    "SELECT username FROM users WHERE referred_by = ? ORDER BY id DESC"
);

mysqli_stmt_bind_param(
    $referralStmt,
    "s",
    $user['referral_code']
);

mysqli_stmt_execute($referralStmt);

$referred_users = mysqli_stmt_get_result($referralStmt);

/* =========================================
   FETCH ACTIVE INVESTMENTS
========================================= */

$plansStmt = mysqli_prepare(
    $conn,
    "
    SELECT
        ui.id,
        ui.amount,
        ui.expected_profit,
        ui.profit_earned,
        ui.start_date,
        ui.end_date,
        ip.name AS plan_name

    FROM user_investments AS ui

    LEFT JOIN investment_plans AS ip
        ON ui.plan_id = ip.id

    WHERE ui.user_id = ?
      AND ui.status = 'Active'

    ORDER BY ui.id DESC
    "
);

mysqli_stmt_bind_param($plansStmt, "i", $user_id);
mysqli_stmt_execute($plansStmt);

$plans = mysqli_stmt_get_result($plansStmt);

$total_live_profit = 0;
$investment_list = [];

while ($plan = mysqli_fetch_assoc($plans)) {

    $amount = (float) $plan['amount'];
    $expected_profit = (float) $plan['expected_profit'];
    $profit = (float) $plan['profit_earned'];

    $total_live_profit += $profit;

    $investment_list[] = [
        'plan' => $plan['plan_name'] ?? 'Investment Plan',
        'amount' => $amount,
        'profit' => $profit,
        'expected_profit' => $expected_profit,
        'start_time' => strtotime($plan['start_date']),
        'end_time' => strtotime($plan['end_date']),
        'end_date' => $plan['end_date']
    ];
}

mysqli_stmt_close($plansStmt);

/* =========================================
   DASHBOARD VALUES
========================================= */

$balance = (float) ($user['balance'] ?? 0);
$totalWithdraw = (float) ($user['total_withdraw'] ?? 0);
$totalDeposit = (float) ($user['total_deposit'] ?? 0);
$totalBonus = (float) ($user['total_bonus'] ?? 0);
$totalTransactions = (float) ($user['total_transaction'] ?? 0);

$initials = strtoupper(substr($user['username'], 0, 1));

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#063154">

    <title>Dashboard | InvestPro</title>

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
            --text: #253746;
            --muted: #788895;
            --border: #DFE7EC;
            --success: #168653;
            --danger: #C62828;
            --warning: #E69B22;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: var(--background);
            color: var(--text);
            min-height: 100vh;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button,
        input {
            font-family: inherit;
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
            padding: 25px 17px;
            color: var(--white);
            z-index: 1000;
            transition: 0.3s ease;
            overflow-y: auto;
        }

        .logo {
            font-size: 23px;
            font-weight: bold;
            padding: 5px 12px 35px;
        }

        .logo span {
            color: #55C5C5;
        }

        .menu-title {
            color: rgba(255,255,255,0.5);
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 1.5px;
            padding: 15px 12px 10px;
        }

        .sidebar a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px 14px;
            margin-bottom: 5px;
            border-radius: 8px;
            color: rgba(255,255,255,0.78);
            font-size: 13px;
            transition: 0.2s;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: var(--secondary);
            color: var(--white);
        }

        .sidebar a.logout {
            color: #FFAAAA;
        }

        .sidebar a.logout:hover {
            background: rgba(198,40,40,0.2);
        }

        .sidebar hr {
            border: none;
            border-top: 1px solid rgba(255,255,255,0.12);
            margin: 15px 5px;
        }

        /* =====================================
           MAIN CONTENT
        ===================================== */

        .main {
            margin-left: 250px;
            padding: 0 30px 40px;
            min-height: 100vh;
        }

        /* =====================================
           TOPBAR
        ===================================== */

        .topbar {
            height: 80px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--white);
            margin: 0 -30px 30px;
            padding: 0 30px;
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 500;
        }

        .topbar-left {
            display: flex;
            align-items: center;
            gap: 18px;
        }

        .topbar h2 {
            font-size: 19px;
            color: var(--primary);
        }

        .topbar p {
            color: var(--muted);
            font-size: 12px;
            margin-top: 4px;
        }

        .hamburger {
            display: none;
            border: none;
            background: none;
            font-size: 25px;
            color: var(--primary);
            cursor: pointer;
        }

        .profile {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .profile-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--secondary);
            color: var(--white);
            display: flex;
            justify-content: center;
            align-items: center;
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
           PAGE HEADING
        ===================================== */

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            font-size: 24px;
            color: var(--primary);
            margin-bottom: 7px;
        }

        .page-heading p {
            color: var(--muted);
            font-size: 13px;
        }

        /* =====================================
           CARDS
        ===================================== */

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 23px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px rgba(6,49,84,0.035);
        }

        .card-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            gap: 10px;
        }

        .card-heading h3 {
            color: var(--primary);
            font-size: 16px;
        }

        .card-description {
            color: var(--muted);
            font-size: 12px;
            margin-top: 5px;
        }

        /* =====================================
           BALANCE CARD
        ===================================== */

        .balance-card {
            background: linear-gradient(120deg, #063154, #0B5873);
            color: var(--white);
            border-radius: 14px;
            padding: 28px;
            margin-bottom: 25px;
            position: relative;
            overflow: hidden;
        }

        .balance-card::after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            border-radius: 50%;
            background: rgba(255,255,255,0.05);
            right: -65px;
            top: -100px;
        }

        .balance-label {
            color: rgba(255,255,255,0.75);
            font-size: 13px;
            margin-bottom: 12px;
        }

        .balance-amount {
            font-size: 34px;
            font-weight: bold;
            margin-bottom: 22px;
        }

        .balance-bottom {
            display: flex;
            justify-content: space-between;
            gap: 20px;
            flex-wrap: wrap;
        }

        .balance-bottom span {
            display: block;
            color: rgba(255,255,255,0.7);
            font-size: 11px;
            margin-bottom: 6px;
        }

        .balance-bottom strong {
            font-size: 16px;
        }

        /* =====================================
           STATISTICS
        ===================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: var(--white);
            padding: 21px;
            border-radius: 11px;
            border: 1px solid var(--border);
            box-shadow: 0 3px 12px rgba(6,49,84,0.035);
        }

        .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 9px;
            background: #E9F4F5;
            color: var(--secondary);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            margin-bottom: 16px;
        }

        .stat-card p {
            color: var(--muted);
            font-size: 12px;
            margin-bottom: 9px;
        }

        .stat-card h3 {
            color: var(--primary);
            font-size: 20px;
        }

        /* =====================================
           QUICK ACTIONS
        ===================================== */

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
        }

        .action-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 9px;
            transition: 0.2s;
        }

        .action-link:hover {
            border-color: var(--secondary);
            background: #F5FBFB;
            transform: translateY(-2px);
        }

        .action-icon {
            width: 39px;
            height: 39px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #E9F4F5;
            border-radius: 9px;
            color: var(--secondary);
            font-size: 18px;
        }

        .action-link strong {
            display: block;
            font-size: 12px;
            color: var(--primary);
        }

        .action-link small {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-top: 5px;
        }

        /* =====================================
           TABLE
        ===================================== */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 550px;
        }

        th {
            background: #F5F8FA;
            color: var(--muted);
            font-size: 11px;
            text-align: left;
            padding: 14px 12px;
            white-space: nowrap;
        }

        td {
            padding: 15px 12px;
            border-bottom: 1px solid var(--border);
            font-size: 12px;
            color: var(--text);
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .profit-text {
            color: var(--success);
            font-weight: bold;
        }

        .empty-state {
            text-align: center;
            color: var(--muted);
            padding: 25px;
        }

        /* =====================================
           STATUS BADGES
        ===================================== */

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: bold;
            background: #E9F4F5;
            color: var(--secondary);
        }

        .status-approved,
        .status-active {
            background: #E6F5EC;
            color: #168653;
        }

        .status-pending {
            background: #FFF5DF;
            color: #A36B00;
        }

        .status-rejected {
            background: #FDECEC;
            color: var(--danger);
        }

        /* =====================================
           BUTTONS
        ===================================== */

        .btn {
            display: inline-block;
            border: none;
            padding: 11px 17px;
            border-radius: 7px;
            background: var(--secondary);
            color: var(--white);
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
            transition: 0.2s;
        }

        .btn:hover {
            background: #23777B;
        }

        .btn-outline {
            background: transparent;
            border: 1px solid var(--secondary);
            color: var(--secondary);
        }

        .btn-outline:hover {
            color: var(--white);
        }

        /* =====================================
           INVESTMENT PLANS
        ===================================== */

        .plans-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
        }

        .plan-card {
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 18px;
            transition: 0.2s;
        }

        .plan-card:hover {
            border-color: var(--secondary);
            transform: translateY(-3px);
        }

        .plan-card h4 {
            color: var(--primary);
            font-size: 14px;
            margin-bottom: 12px;
        }

        .plan-roi {
            font-size: 23px;
            font-weight: bold;
            color: var(--secondary);
            margin-bottom: 14px;
        }

        .plan-card a {
            display: inline-block;
            color: var(--secondary);
            font-size: 12px;
            font-weight: bold;
            margin-top: 12px;
        }

        /* =====================================
           REFERRAL
        ===================================== */

        .referral-code {
            display: inline-block;
            padding: 12px 18px;
            background: #E9F4F5;
            color: var(--primary);
            border: 1px dashed var(--secondary);
            border-radius: 8px;
            font-weight: bold;
            letter-spacing: 1px;
            margin: 10px 0 15px;
        }

        .referral-list {
            list-style: none;
        }

        .referral-list li {
            padding: 11px 0;
            border-bottom: 1px solid var(--border);
            font-size: 12px;
        }

        .referral-list li:last-child {
            border-bottom: none;
        }

        /* =====================================
           PIN FORM
        ===================================== */

        .pin-form {
            display: grid;
            grid-template-columns: 1fr 1fr auto;
            gap: 12px;
            align-items: end;
        }

        .form-group label {
            display: block;
            color: var(--text);
            font-size: 12px;
            font-weight: bold;
            margin-bottom: 8px;
        }

        .form-group input {
            width: 100%;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            outline: none;
            font-size: 13px;
        }

        .form-group input:focus {
            border-color: var(--secondary);
        }

        /* =====================================
           ALERT MESSAGES
        ===================================== */

        .alert {
            padding: 13px 15px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 12px;
        }

        .alert-success {
            background: #E6F5EC;
            color: #168653;
            border: 1px solid #B8E4C9;
        }

        .alert-error {
            background: #FDECEC;
            color: var(--danger);
            border: 1px solid #F5C6C6;
        }

        /* =====================================
           FOOTER
        ===================================== */

        .footer {
            text-align: center;
            padding: 25px 10px;
            color: var(--muted);
            font-size: 11px;
        }

        /* =====================================
           MOBILE OVERLAY
        ===================================== */

        .sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            z-index: 900;
        }

        /* =====================================
           RESPONSIVE DESIGN
        ===================================== */

        @media (max-width: 1100px) {

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .quick-actions {
                grid-template-columns: repeat(2, 1fr);
            }

            .plans-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 768px) {

            .sidebar {
                left: -260px;
            }

            .sidebar.show {
                left: 0;
            }

            .sidebar-overlay.show {
                display: block;
            }

            .main {
                margin-left: 0;
                padding: 0 17px 30px;
            }

            .topbar {
                margin: 0 -17px 25px;
                padding: 0 17px;
                height: 70px;
            }

            .hamburger {
                display: block;
            }

            .topbar h2 {
                font-size: 16px;
            }

            .profile-info {
                display: none;
            }

            .page-heading h1 {
                font-size: 21px;
            }

            .balance-card {
                padding: 23px;
            }

            .balance-amount {
                font-size: 29px;
            }

            .pin-form {
                grid-template-columns: 1fr;
            }

        }

        @media (max-width: 480px) {

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card h3 {
                font-size: 16px;
            }

            .quick-actions {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .action-link {
                padding: 12px 9px;
                gap: 8px;
            }

            .action-link strong {
                font-size: 10px;
            }

            .action-link small {
                font-size: 9px;
            }

            .plans-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .plan-card {
                padding: 13px;
            }

            .plan-roi {
                font-size: 19px;
            }

            .card {
                padding: 17px;
            }

            .balance-bottom strong {
                font-size: 14px;
            }

        }

    </style>

</head>

<body>

<!-- =====================================
     SIDEBAR
===================================== -->

<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleMenu()"></div>

<aside class="sidebar" id="sidebar">

    <div class="logo">
        Invest<span>Pro</span>
    </div>

    <div class="menu-title">MAIN MENU</div>

    <a href="dashboard.php" class="active">
        <span>▦</span> Dashboard
    </a>

    <a href="invest.php">
        <span>📈</span> Invest
    </a>

    <a href="choose_purpose.php">
        <span>💳</span> Make Deposit
    </a>

    <a href="withdraw.php">
        <span>💸</span> Withdraw
    </a>

    <a href="transfer.php">
        <span>⇄</span> Transfer
    </a>

    <hr>

    <div class="menu-title">ACCOUNT</div>

    <a href="transactions.php">
        <span>📋</span> Transactions
    </a>

    <a href="kyc.php">
        <span>🪪</span> KYC Verification
    </a>

    <a href="wallet.php">
        <span>👛</span> Wallet Address
    </a>

    <a href="card.php">
        <span>💳</span> Card Application
    </a>

    <hr>

    <a href="logout.php" class="logout">
        <span>↪</span> Logout
    </a>

</aside>


<!-- =====================================
     MAIN CONTENT
===================================== -->

<main class="main">

    <!-- TOPBAR -->

    <header class="topbar">

        <div class="topbar-left">

            <button class="hamburger" onclick="toggleMenu()">
                ☰
            </button>

            <div>
                <h2>Dashboard</h2>
                <p>Manage your investment account</p>
            </div>

        </div>

        <div class="profile">

            <div class="profile-avatar">
                <?php echo e($initials); ?>
            </div>

            <div class="profile-info">

                <strong><?php echo e($user['username']); ?></strong>

                <small>Investor Account</small>

            </div>

        </div>

    </header>


    <!-- PAGE HEADING -->

    <section class="page-heading">

        <h1>
            Welcome back, <?php echo e($user['username']); ?>!
        </h1>

        <p>
            Here's an overview of your InvestPro account.
        </p>

    </section>


    <!-- ALERT MESSAGES -->

    <?php if (!empty($successMessage)): ?>

        <div class="alert alert-success">
            <?php echo e($successMessage); ?>
        </div>

    <?php endif; ?>


    <?php if (!empty($errorMessage)): ?>

        <div class="alert alert-error">
            <?php echo e($errorMessage); ?>
        </div>

    <?php endif; ?>


    <!-- =====================================
         BALANCE CARD
    ====================================== -->

    <section class="balance-card">

        <div class="balance-label">
            Total Wallet Balance
        </div>

        <div class="balance-amount">
            $<?php echo number_format($balance, 2); ?>
        </div>

        <div class="balance-bottom">

            <div>

                <span>Total Profit Earned</span>

                <strong>
                    $<span id="total-live-profit">
                        <?php echo number_format($total_live_profit, 2); ?>
                    </span>
                </strong>

            </div>

            <div>

                <span>Account Status</span>

                <strong>Active</strong>

            </div>

        </div>

    </section>


    <!-- =====================================
         STATISTICS
    ====================================== -->

    <section class="stats-grid">

        <div class="stat-card">

            <div class="stat-icon">💸</div>

            <p>Total Withdrawals</p>

            <h3>
                $<?php echo number_format($totalWithdraw, 2); ?>
            </h3>

        </div>


        <div class="stat-card">

            <div class="stat-icon">💰</div>

            <p>Total Deposits</p>

            <h3>
                $<?php echo number_format($totalDeposit, 2); ?>
            </h3>

        </div>


        <div class="stat-card">

            <div class="stat-icon">🎁</div>

            <p>Total Bonuses</p>

            <h3>
                $<?php echo number_format($totalBonus, 2); ?>
            </h3>

        </div>


        <div class="stat-card">

            <div class="stat-icon">📊</div>

            <p>Total Transactions</p>

            <h3>
                <?php echo number_format($totalTransactions, 0); ?>
            </h3>

        </div>

    </section>


    <!-- =====================================
         QUICK ACTIONS
    ====================================== -->

    <section class="card">

        <div class="card-heading">

            <div>

                <h3>Quick Actions</h3>

                <p class="card-description">
                    Quickly access your account services.
                </p>

            </div>

        </div>


        <div class="quick-actions">

            <a href="invest.php" class="action-link">

                <div class="action-icon">📈</div>

                <div>
                    <strong>Invest Now</strong>
                    <small>Start investing</small>
                </div>

            </a>


            <a href="choose_purpose.php" class="action-link">

                <div class="action-icon">💳</div>

                <div>
                    <strong>Deposit</strong>
                    <small>Add funds</small>
                </div>

            </a>


            <a href="withdraw.php" class="action-link">

                <div class="action-icon">💸</div>

                <div>
                    <strong>Withdraw</strong>
                    <small>Request payout</small>
                </div>

            </a>


            <a href="transfer.php" class="action-link">

                <div class="action-icon">⇄</div>

                <div>
                    <strong>Transfer</strong>
                    <small>Send funds</small>
                </div>

            </a>

        </div>

    </section>


    <!-- =====================================
         ACTIVE INVESTMENTS
    ====================================== -->

    <section class="card">

        <div class="card-heading">

            <div>

                <h3>Active Investments</h3>

                <p class="card-description">
                    Monitor your ongoing investments and earnings.
                </p>

            </div>

            <a href="invest.php" class="btn btn-outline">
                New Investment
            </a>

        </div>


        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>Investment Plan</th>
                        <th>Amount</th>
                        <th>Profit Earned</th>
                        <th>End Date</th>
                        <th>Status</th>
                    </tr>

                </thead>


                <tbody>

                    <?php if (!empty($investment_list)): ?>

                        <?php foreach ($investment_list as $inv): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?php echo e($inv['plan']); ?>
                                    </strong>
                                </td>


                                <td>
                                    $<?php echo number_format($inv['amount'], 2); ?>
                                </td>


                                <td class="profit-text">

                                    $<span
                                        class="investment-live-profit"
                                        data-expected="<?php echo e($inv['expected_profit']); ?>"
                                        data-earned="<?php echo e($inv['profit']); ?>"
                                        data-start="<?php echo (int)$inv['start_time']; ?>"
                                        data-end="<?php echo (int)$inv['end_time']; ?>"
                                    ><?php echo number_format($inv['profit'], 2); ?></span>

                                </td>


                                <td>
                                    <?php echo e($inv['end_date']); ?>
                                </td>


                                <td>
                                    <span class="status status-active">
                                        Active
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="5" class="empty-state">
                                You currently have no active investments.
                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>


    <!-- =====================================
         KYC AND WALLET
    ====================================== -->

    <section class="stats-grid">

        <div class="card">

            <div class="card-heading">

                <div>
                    <h3>KYC Verification</h3>
                    <p class="card-description">
                        Your identity verification status.
                    </p>
                </div>

            </div>


            <?php

            $kycClass = 'status-pending';

            if (strtolower($kycStatus) === 'approved') {
                $kycClass = 'status-approved';
            } elseif (strtolower($kycStatus) === 'rejected') {
                $kycClass = 'status-rejected';
            }

            ?>

            <p style="margin-bottom:18px; font-size:13px;">

                Current Status:

                <span class="status <?php echo e($kycClass); ?>">
                    <?php echo e($kycStatus); ?>
                </span>

            </p>

            <a href="kyc.php" class="btn">
                View KYC

            </a>

        </div>


        <div class="card">

            <div class="card-heading">

                <div>
                    <h3>Wallet Address</h3>
                    <p class="card-description">
                        Manage your payment wallet details.
                    </p>
                </div>

            </div>


            <p style="font-size:12px; color:var(--muted); margin-bottom:18px;">

                Add or manage your wallet address for receiving payments.

            </p>


            <a href="wallet.php" class="btn">
                Manage Wallet
            </a>

        </div>

    </section>


    <!-- =====================================
         WITHDRAWAL PIN
    ====================================== -->

    <section class="card">

        <div class="card-heading">

            <div>

                <h3>Withdrawal PIN</h3>

                <p class="card-description">
                    Set or change the PIN used to authorize withdrawals.
                </p>

            </div>

        </div>


        <p style="font-size:12px; margin-bottom:18px;">

            Current Status:

            <strong>
                <?php echo e($pin_status); ?>
            </strong>

        </p>


        <form method="POST" class="pin-form">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo e($csrfToken); ?>"
            >


            <div class="form-group">

                <label>New 4-Digit PIN</label>

                <input
                    type="password"
                    name="pin"
                    placeholder="Enter new PIN"
                    maxlength="4"
                    inputmode="numeric"
                    pattern="[0-9]{4}"
                    autocomplete="new-password"
                    required
                >

            </div>


            <div class="form-group">

                <label>Confirm PIN</label>

                <input
                    type="password"
                    name="pin_confirm"
                    placeholder="Confirm PIN"
                    maxlength="4"
                    inputmode="numeric"
                    pattern="[0-9]{4}"
                    autocomplete="new-password"
                    required
                >

            </div>


            <button type="submit" name="set_pin" class="btn">
                Save PIN
            </button>

        </form>

    </section>


    <!-- =====================================
         INVESTMENT PLANS
    ====================================== -->

    <section class="card" id="investment-plans">

        <div class="card-heading">

            <div>

                <h3>Our Investment Plans</h3>

                <p class="card-description">
                    Explore the available investment options.
                </p>

            </div>

            <a href="invest.php" class="btn btn-outline">
                View All
            </a>

        </div>


        <div class="plans-grid">


            <div class="plan-card">

                <h4>Basic Plan</h4>

                <div class="plan-roi">17.5%</div>

                <p class="card-description">
                    Total ROI
                </p>

                <a href="invest.php?plan=1">
                    Invest Now →
                </a>

            </div>


            <div class="plan-card">

                <h4>Silver Plan</h4>

                <div class="plan-roi">21%</div>

                <p class="card-description">
                    Total ROI
                </p>

                <a href="invest.php?plan=2">
                    Invest Now →
                </a>

            </div>


            <div class="plan-card">

                <h4>Platinum Plan</h4>

                <div class="plan-roi">28%</div>

                <p class="card-description">
                    Total ROI
                </p>

                <a href="invest.php?plan=3">
                    Invest Now →
                </a>

            </div>


            <div class="plan-card">

                <h4>VIP Plan</h4>

                <div class="plan-roi">35%</div>

                <p class="card-description">
                    Total ROI
                </p>

                <a href="invest.php?plan=4">
                    Invest Now →
                </a>

            </div>


        </div>

    </section>


    <!-- =====================================
         REFERRAL INFORMATION
    ====================================== -->

    <section class="card">

        <div class="card-heading">

            <div>

                <h3>Your Referral Information</h3>

                <p class="card-description">
                    Your referral details and invited users.
                </p>

            </div>

        </div>


        <p style="font-size:12px;">
            Your Referral Code:
        </p>


        <div class="referral-code">
            <?php echo e($user['referral_code']); ?>
        </div>


        <p style="font-size:12px; margin-bottom:20px;">

            Total Referral Bonuses:

            <strong style="color:var(--success);">
                $<?php echo number_format($totalBonus, 2); ?>
            </strong>

        </p>


        <h4 style="font-size:13px; color:var(--primary); margin-bottom:12px;">
            Users You Referred
        </h4>


        <ul class="referral-list">

            <?php if (mysqli_num_rows($referred_users) > 0): ?>

                <?php while ($ref = mysqli_fetch_assoc($referred_users)): ?>

                    <li>
                        <?php echo e($ref['username']); ?>
                    </li>

                <?php endwhile; ?>

            <?php else: ?>

                <li>No users referred yet.</li>

            <?php endif; ?>

        </ul>

    </section>


    <!-- FOOTER -->

    <footer class="footer">

        &copy; <?php echo date('Y'); ?> InvestPro.
        All rights reserved.

    </footer>

</main>


<!-- =====================================
     JAVASCRIPT
===================================== -->

<script>

/* =====================================
   MOBILE SIDEBAR
===================================== */

function toggleMenu() {

    document.getElementById("sidebar").classList.toggle("show");

    document.getElementById("sidebarOverlay").classList.toggle("show");

}


/* =====================================
   LIVE INVESTMENT PROFIT
===================================== */

function updateLiveProfits() {

    const investmentRows = document.querySelectorAll(
        ".investment-live-profit"
    );

    let totalProfit = 0;

    const now = Date.now() / 1000;

    investmentRows.forEach(function(row) {

        const expectedProfit = parseFloat(row.dataset.expected);

        const alreadyEarned = parseFloat(row.dataset.earned);

        const startTime = parseInt(row.dataset.start);

        const endTime = parseInt(row.dataset.end);

        const duration = endTime - startTime;

        if (
            !Number.isFinite(expectedProfit) ||
            !Number.isFinite(alreadyEarned) ||
            !Number.isFinite(startTime) ||
            !Number.isFinite(endTime) ||
            duration <= 0
        ) {
            totalProfit += alreadyEarned || 0;
            return;
        }

        const calculationTime = Math.min(now, endTime);

        const elapsed = Math.max(
            0,
            calculationTime - startTime
        );

        let currentProfit = Math.round(
            expectedProfit * (elapsed / duration) * 100
        ) / 100;

        currentProfit = Math.min(
            expectedProfit,
            Math.max(alreadyEarned, currentProfit)
        );

        row.textContent = currentProfit.toFixed(2);

        totalProfit += currentProfit;

    });


    const totalElement = document.getElementById(
        "total-live-profit"
    );

    if (totalElement) {

        totalElement.textContent = totalProfit.toFixed(2);

    }

}


/* Update immediately */

updateLiveProfits();


/* Update every second */

setInterval(updateLiveProfits, 1000);

</script>

</body>
</html>