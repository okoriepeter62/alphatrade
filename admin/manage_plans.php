<?php
session_start();
require_once "../public/config.php";

/* ================= SECURITY ================= */

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

/* ================= CSRF TOKEN ================= */

if (empty($_SESSION['manage_plans_csrf'])) {
    $_SESSION['manage_plans_csrf'] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "";

/* ================= ADD INVESTMENT PLAN ================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_plan'])) {

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        empty($csrfToken) ||
        !hash_equals($_SESSION['manage_plans_csrf'], $csrfToken)
    ) {
        $message = "Invalid request. Please refresh the page.";
        $messageType = "error";

    } else {

        $name = trim($_POST['name'] ?? '');
        $roi = $_POST['roi'] ?? '';
        $duration = $_POST['duration'] ?? '';
        $minAmount = $_POST['min_amount'] ?? '';
        $maxAmount = $_POST['max_amount'] ?? '';

        /* VALIDATION */

        if (
            $name === '' ||
            !is_numeric($roi) ||
            !is_numeric($duration) ||
            !is_numeric($minAmount) ||
            !is_numeric($maxAmount)
        ) {
            $message = "Please provide valid information for all fields.";
            $messageType = "error";

        } elseif (
            (float)$roi <= 0 ||
            (int)$duration <= 0 ||
            (float)$minAmount <= 0 ||
            (float)$maxAmount <= 0
        ) {
            $message = "All numerical values must be greater than zero.";
            $messageType = "error";

        } elseif (
            (int)$duration != (float)$duration ||
            (float)$maxAmount < (float)$minAmount
        ) {
            $message = "Check the duration and investment limits.";
            $messageType = "error";

        } else {

            $roi = (float)$roi;
            $duration = (int)$duration;
            $minAmount = (float)$minAmount;
            $maxAmount = (float)$maxAmount;

            /* CHECK DUPLICATE PLAN NAME */

            $check = mysqli_prepare(
                $conn,
                "SELECT id FROM investment_plans
                 WHERE LOWER(name) = LOWER(?)
                 LIMIT 1"
            );

            if ($check) {

                mysqli_stmt_bind_param($check, "s", $name);
                mysqli_stmt_execute($check);

                $duplicate = mysqli_stmt_get_result($check);

                if (mysqli_num_rows($duplicate) > 0) {

                    $message = "An investment plan with this name already exists.";
                    $messageType = "error";

                } else {

                    /* INSERT PLAN */

                    $stmt = mysqli_prepare(
                        $conn,
                        "INSERT INTO investment_plans
                        (name, roi, duration_days, min_amount, max_amount)
                        VALUES (?, ?, ?, ?, ?)"
                    );

                    if ($stmt) {

                        mysqli_stmt_bind_param(
                            $stmt,
                            "sdidd",
                            $name,
                            $roi,
                            $duration,
                            $minAmount,
                            $maxAmount
                        );

                        if (mysqli_stmt_execute($stmt)) {

                            $message = "Investment plan added successfully!";
                            $messageType = "success";

                            $_SESSION['manage_plans_csrf'] =
                                bin2hex(random_bytes(32));

                        } else {

                            error_log(
                                "Plan insertion error: " . mysqli_stmt_error($stmt)
                            );

                            $message = "Unable to add investment plan.";
                            $messageType = "error";
                        }

                        mysqli_stmt_close($stmt);

                    } else {

                        $message = "Database error. Unable to prepare the request.";
                        $messageType = "error";
                    }
                }

                mysqli_stmt_close($check);

            } else {

                $message = "Unable to check existing investment plans.";
                $messageType = "error";
            }
        }
    }
}

/* ================= FETCH PLANS ================= */

$plans = mysqli_query(
    $conn,
    "SELECT * FROM investment_plans ORDER BY id DESC"
);

$totalPlans = $plans ? mysqli_num_rows($plans) : 0;

$adminUsername = htmlspecialchars(
    $_SESSION['admin_username'] ?? 'Administrator',
    ENT_QUOTES,
    'UTF-8'
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Plans | InvestPro Admin</title>

<style>

:root {
    --primary: #063154;
    --secondary: #2F9094;
    --background: #F5F8FA;
    --white: #ffffff;
    --text: #263746;
    --muted: #718096;
    --border: #e5edf2;
    --success: #198754;
    --danger: #dc3545;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* SIDEBAR */

.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    width: 250px;
    height: 100vh;
    background: var(--primary);
    color: white;
    padding: 25px 15px;
    z-index: 1000;
    transition: transform 0.3s ease;
}

.logo {
    font-size: 23px;
    font-weight: bold;
    padding: 0 15px 30px;
}

.logo span {
    color: #54c4c4;
}

.sidebar a {
    display: block;
    color: #d5e3ed;
    text-decoration: none;
    padding: 13px 15px;
    margin-bottom: 6px;
    border-radius: 7px;
    font-size: 14px;
}

.sidebar a:hover,
.sidebar a.active {
    background: var(--secondary);
    color: white;
}

/* OVERLAY */

.overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.45);
    z-index: 999;
}

/* MAIN */

.main {
    margin-left: 250px;
    padding: 25px;
}

/* TOPBAR */

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: white;
    padding: 18px 22px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}

.topbar h2 {
    color: var(--primary);
    font-size: 21px;
}

.admin-info {
    color: var(--muted);
    font-size: 14px;
}

.logout {
    color: var(--danger);
    text-decoration: none;
    margin-left: 12px;
    font-weight: bold;
}

.menu-toggle {
    display: none;
    border: none;
    background: var(--primary);
    color: white;
    padding: 9px 12px;
    font-size: 20px;
    border-radius: 6px;
    cursor: pointer;
}

/* PAGE HEADER */

.page-header {
    margin-bottom: 22px;
}

.page-header h1 {
    color: var(--primary);
    font-size: 25px;
    margin-bottom: 7px;
}

.page-header p {
    color: var(--muted);
    font-size: 14px;
}

/* STATISTICS */

.stat-card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    border-left: 4px solid var(--secondary);
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
    margin-bottom: 25px;
}

.stat-card p {
    color: var(--muted);
    font-size: 14px;
    margin-bottom: 10px;
}

.stat-card h2 {
    color: var(--primary);
    font-size: 27px;
}

/* MESSAGE */

.message {
    padding: 13px 16px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

.message.success {
    background: #d1e7dd;
    color: #0f5132;
}

.message.error {
    background: #f8d7da;
    color: #842029;
}

/* CARDS */

.content-card {
    background: white;
    padding: 23px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
    margin-bottom: 25px;
}

.content-card h3 {
    color: var(--primary);
    margin-bottom: 20px;
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
}

.form-group label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: bold;
    color: var(--text);
}

.form-group input {
    width: 100%;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 7px;
    outline: none;
    font-size: 14px;
}

.form-group input:focus {
    border-color: var(--secondary);
}

.form-note {
    color: var(--muted);
    font-size: 12px;
    margin-top: 7px;
}

.submit-btn {
    margin-top: 20px;
    padding: 13px 22px;
    border: none;
    background: var(--secondary);
    color: white;
    border-radius: 7px;
    font-weight: bold;
    cursor: pointer;
    font-size: 14px;
}

.submit-btn:hover {
    background: var(--primary);
}

/* TABLE */

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th, td {
    padding: 15px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
}

th {
    background: #f5f8fa;
    color: var(--primary);
}

td {
    color: #465565;
}

tbody tr:hover {
    background: #f8fbfc;
}

.plan-badge {
    background: #e0f2f1;
    color: #176c70;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.empty {
    text-align: center;
    padding: 25px;
    color: var(--muted);
}

/* RESPONSIVE */

@media(max-width: 1000px) {

    .sidebar {
        transform: translateX(-100%);
    }

    .sidebar.show {
        transform: translateX(0);
    }

    .overlay.show {
        display: block;
    }

    .main {
        margin-left: 0;
        padding: 18px;
    }

    .menu-toggle {
        display: block;
    }

}

@media(max-width: 650px) {

    .form-grid {
        grid-template-columns: 1fr;
    }

    .topbar {
        flex-wrap: wrap;
        gap: 12px;
    }

    .topbar h2 {
        font-size: 17px;
    }

    .admin-info {
        width: 100%;
        font-size: 12px;
    }

    .content-card {
        padding: 16px;
    }

    .page-header h1 {
        font-size: 21px;
    }

}

</style>

</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar" id="sidebar">

    <div class="logo">Invest<span>Pro</span></div>

    <a href="dashboard.php">Dashboard</a>

    <a href="manage_users.php">Manage Users</a>

    <a href="manage_deposits.php">Manage Deposits</a>

    <a href="manage_withdrawals.php">Manage Withdrawals</a>

    <a href="kyc_approval.php">KYC Approval</a>

    <a href="manage_plans.php" class="active">Manage Plans</a>

    <a href="manage_transfers.php">Transfers</a>

    <a href="mnage_cards.php">Manage Cards</a>

    <a href="logout.php">Logout</a>

</aside>

<div class="overlay" id="overlay"></div>

<!-- MAIN CONTENT -->

<main class="main">

    <div class="topbar">

        <button class="menu-toggle" id="menuToggle">☰</button>

        <h2>Investment Plans</h2>

        <div class="admin-info">
            Welcome, <?php echo $adminUsername; ?>
            <a href="logout.php" class="logout">Logout</a>
        </div>

    </div>

    <div class="page-header">

        <h1>Manage Investment Plans</h1>

        <p>Create and monitor the investment packages available on InvestPro.</p>

    </div>

    <!-- STATISTICS -->

    <div class="stat-card">

        <p>Total Investment Plans</p>

        <h2><?php echo number_format($totalPlans); ?></h2>

    </div>

    <!-- MESSAGE -->

    <?php if (!empty($message)) { ?>

        <div class="message <?php echo $messageType; ?>">
            <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
        </div>

    <?php } ?>

    <!-- ADD PLAN FORM -->

    <section class="content-card">

        <h3>Add New Investment Plan</h3>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo htmlspecialchars($_SESSION['manage_plans_csrf']); ?>"
            >

            <div class="form-grid">

                <div class="form-group">

                    <label>Plan Name</label>

                    <input
                        type="text"
                        name="name"
                        placeholder="Example: Gold Plan"
                        maxlength="100"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>Total ROI (%)</label>

                    <input
                        type="number"
                        name="roi"
                        placeholder="Example: 20"
                        step="0.01"
                        min="0.01"
                        required
                    >

                    <p class="form-note">
                        Total profit percentage for the entire investment duration.
                    </p>

                </div>

                <div class="form-group">

                    <label>Duration (Days)</label>

                    <input
                        type="number"
                        name="duration"
                        placeholder="Example: 7"
                        min="1"
                        step="1"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>Minimum Investment ($)</label>

                    <input
                        type="number"
                        name="min_amount"
                        placeholder="Example: 300"
                        min="0.01"
                        step="0.01"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>Maximum Investment ($)</label>

                    <input
                        type="number"
                        name="max_amount"
                        placeholder="Example: 1999"
                        min="0.01"
                        step="0.01"
                        required
                    >

                </div>

            </div>

            <button type="submit" name="add_plan" class="submit-btn">
                + Add Investment Plan
            </button>

        </form>

    </section>

    <!-- EXISTING PLANS -->

    <section class="content-card">

        <h3>Existing Investment Plans</h3>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Plan Name</th>
                        <th>Total ROI</th>
                        <th>Duration</th>
                        <th>Minimum Amount</th>
                        <th>Maximum Amount</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if ($plans && mysqli_num_rows($plans) > 0) { ?>

                        <?php while ($plan = mysqli_fetch_assoc($plans)) { ?>

                            <tr>

                                <td>
                                    <?php echo (int)$plan['id']; ?>
                                </td>

                                <td>
                                    <span class="plan-badge">
                                        <?php echo htmlspecialchars($plan['name']); ?>
                                    </span>
                                </td>

                                <td>
                                    <?php echo number_format((float)$plan['roi'], 2); ?>%
                                </td>

                                <td>
                                    <?php echo (int)$plan['duration_days']; ?> days
                                </td>

                                <td>
                                    $<?php echo number_format((float)$plan['min_amount'], 2); ?>
                                </td>

                                <td>
                                    $<?php echo number_format((float)$plan['max_amount'], 2); ?>
                                </td>

                            </tr>

                        <?php } ?>

                    <?php } else { ?>

                        <tr>
                            <td colspan="6" class="empty">
                                No investment plans found.
                            </td>
                        </tr>

                    <?php } ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<script>

/* MOBILE SIDEBAR */

const sidebar = document.getElementById('sidebar');
const overlay = document.getElementById('overlay');
const menuToggle = document.getElementById('menuToggle');

menuToggle.addEventListener('click', function () {
    sidebar.classList.toggle('show');
    overlay.classList.toggle('show');
});

overlay.addEventListener('click', function () {
    sidebar.classList.remove('show');
    overlay.classList.remove('show');
});

</script>

</body>
</html>