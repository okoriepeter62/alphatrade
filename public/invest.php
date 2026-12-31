<?php
session_start();
include "config.php";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Check user login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$error = "";
$success = "";

// CSRF protection
if (empty($_SESSION['invest_csrf_token'])) {
    $_SESSION['invest_csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['invest_csrf_token'];

// Helper function for safe output
function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Fetch user information
$stmt = $conn->prepare("
    SELECT id, username, balance, referred_by, referral_code
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $user_id);
$stmt->execute();

$user = $stmt->get_result()->fetch_assoc();

if (!$user) {
    die("User account not found.");
}

$balance = (float) $user['balance'];

// Check whether a plan was selected
$plan_id = isset($_GET['plan']) ? (int) $_GET['plan'] : 0;

// Fetch all investment plans
$plans_result = $conn->query("
    SELECT id, name, roi, duration_days, min_amount, max_amount
    FROM investment_plans
    ORDER BY id ASC
");

$plans = [];

while ($row = $plans_result->fetch_assoc()) {
    $plans[] = $row;
}

// Find selected plan
$plan = null;

if ($plan_id > 0) {

    $stmt = $conn->prepare("
        SELECT id, name, roi, duration_days, min_amount, max_amount
        FROM investment_plans
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $plan_id);
    $stmt->execute();

    $plan = $stmt->get_result()->fetch_assoc();

    if (!$plan) {
        $error = "The selected investment plan does not exist.";
    }
}

// Handle investment submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['invest'])) {

    // Verify CSRF token
    $submitted_token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submitted_token) ||
        !hash_equals($_SESSION['invest_csrf_token'], $submitted_token)
    ) {

        $error = "Your session verification failed. Please refresh the page and try again.";

    } else {

        $plan_id = (int) ($_POST['plan_id'] ?? 0);

        $amount = filter_var(
            $_POST['amount'] ?? '',
            FILTER_VALIDATE_FLOAT
        );

        // Fetch selected plan again
        $stmt = $conn->prepare("
            SELECT id, name, roi, duration_days, min_amount, max_amount
            FROM investment_plans
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->bind_param("i", $plan_id);
        $stmt->execute();

        $plan = $stmt->get_result()->fetch_assoc();

        if (!$plan) {

            $error = "Please select a valid investment plan.";

        } elseif ($amount === false || $amount <= 0) {

            $error = "Please enter a valid investment amount.";

        } elseif (
            $amount < (float) $plan['min_amount'] ||
            $amount > (float) $plan['max_amount']
        ) {

            $error = "Investment amount must be between $" .
                number_format($plan['min_amount'], 2) .
                " and $" .
                number_format($plan['max_amount'], 2) . ".";

        } else {

            try {

                // Start database transaction
                $conn->begin_transaction();

                // Lock user wallet
                $stmt = $conn->prepare("
                    SELECT balance, referred_by
                    FROM users
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->bind_param("i", $user_id);
                $stmt->execute();

                $locked_user = $stmt->get_result()->fetch_assoc();

                if (!$locked_user) {
                    throw new Exception("User account not found.");
                }

                $current_balance = (float) $locked_user['balance'];

                if ($amount > $current_balance) {
                    throw new Exception(
                        "Insufficient wallet balance. Please deposit money into your wallet first."
                    );
                }

                // Calculate investment profit
                $roi = (float) $plan['roi'];

                $duration_days = (int) $plan['duration_days'];

                $expected_profit = $amount * ($roi / 100);

                $start_date = date("Y-m-d H:i:s");

                $end_date = date(
                    "Y-m-d H:i:s",
                    strtotime("+{$duration_days} days")
                );

                // Deduct investment amount from wallet
                $stmt = $conn->prepare("
                    UPDATE users
                    SET balance = balance - ?
                    WHERE id = ?
                    AND balance >= ?
                ");

                $stmt->bind_param(
                    "did",
                    $amount,
                    $user_id,
                    $amount
                );

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {
                    throw new Exception(
                        "Unable to deduct money from your wallet."
                    );
                }

                // Create investment record
                $stmt = $conn->prepare("
                    INSERT INTO user_investments
                    (
                        user_id,
                        plan_id,
                        amount,
                        roi,
                        expected_profit,
                        profit_earned,
                        start_date,
                        end_date,
                        status
                    )
                    VALUES (?, ?, ?, ?, ?, 0, ?, ?, 'Active')
                ");

                $stmt->bind_param(
                    "iidddss",
                    $user_id,
                    $plan_id,
                    $amount,
                    $roi,
                    $expected_profit,
                    $start_date,
                    $end_date
                );

                $stmt->execute();

                // Process referral bonus
                if (!empty($locked_user['referred_by'])) {

                    $referral_code = $locked_user['referred_by'];

                    $stmt = $conn->prepare("
                        SELECT id
                        FROM users
                        WHERE referral_code = ?
                        LIMIT 1
                        FOR UPDATE
                    ");

                    $stmt->bind_param("s", $referral_code);
                    $stmt->execute();

                    $referrer = $stmt->get_result()->fetch_assoc();

                    if ($referrer) {

                        $referrer_id = (int) $referrer['id'];

                        $bonus = $amount * 0.05;

                        // Update referrer's bonus
                        $stmt = $conn->prepare("
                            UPDATE users
                            SET total_bonus = total_bonus + ?
                            WHERE id = ?
                        ");

                        $stmt->bind_param(
                            "di",
                            $bonus,
                            $referrer_id
                        );

                        $stmt->execute();

                        // Record referral bonus
                        $stmt = $conn->prepare("
                            INSERT INTO referral_bonus
                            (
                                user_id,
                                referred_user_id,
                                amount
                            )
                            VALUES (?, ?, ?)
                        ");

                        $stmt->bind_param(
                            "iid",
                            $referrer_id,
                            $user_id,
                            $bonus
                        );

                        $stmt->execute();
                    }
                }

                // Complete database operations
                $conn->commit();

                // Store success message
                $_SESSION['invest_success'] =
                    "Investment started successfully! $" .
                    number_format($amount, 2) .
                    " has been invested in " .
                    $plan['name'] . ".";

                // Prevent accidental duplicate submission on refresh
                header("Location: invest.php?plan=" . $plan_id);
                exit();

            } catch (Exception $e) {

                $conn->rollback();

                error_log("Investment Error: " . $e->getMessage());

                $error = $e->getMessage();
            }
        }
    }
}

// Retrieve success message after redirect
if (isset($_SESSION['invest_success'])) {

    $success = $_SESSION['invest_success'];

    unset($_SESSION['invest_success']);

    // Refresh wallet balance
    $stmt = $conn->prepare("
        SELECT balance
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $user_id);
    $stmt->execute();

    $updated_user = $stmt->get_result()->fetch_assoc();

    if ($updated_user) {
        $balance = (float) $updated_user['balance'];
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Invest | InvestPro</title>

<style>

:root {
    --primary: #063154;
    --secondary: #2F9094;
    --secondary-dark: #23777b;
    --background: #F5F8FA;
    --white: #ffffff;
    --text: #263445;
    --muted: #788797;
    --border: #e5ebf0;
    --success: #138a55;
    --danger: #c0392b;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* TOP NAVIGATION */

.topbar {
    background: var(--white);
    padding: 17px 5%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-bottom: 1px solid var(--border);
    position: sticky;
    top: 0;
    z-index: 100;
}

.brand {
    color: var(--primary);
    font-size: 23px;
    font-weight: 800;
    text-decoration: none;
}

.brand span {
    color: var(--secondary);
}

.nav-right {
    display: flex;
    align-items: center;
    gap: 15px;
}

.nav-link {
    color: var(--primary);
    text-decoration: none;
    font-weight: 600;
    font-size: 14px;
}

.nav-button {
    background: var(--primary);
    color: white;
    padding: 11px 18px;
    border-radius: 7px;
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

/* MAIN CONTAINER */

.container {
    width: 92%;
    max-width: 1150px;
    margin: 40px auto;
}

/* PAGE HEADER */

.page-heading {
    margin-bottom: 30px;
}

.page-heading h1 {
    color: var(--primary);
    font-size: 30px;
    margin-bottom: 9px;
}

.page-heading p {
    color: var(--muted);
    font-size: 15px;
    line-height: 1.6;
}

/* BALANCE CARD */

.balance-card {
    background: linear-gradient(120deg, #063154, #105b79);
    color: white;
    padding: 27px 30px;
    border-radius: 14px;
    margin-bottom: 35px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    box-shadow: 0 8px 25px rgba(6, 49, 84, 0.12);
}

.balance-info p {
    color: #c9dce8;
    font-size: 14px;
    margin-bottom: 12px;
}

.balance-info h2 {
    font-size: 30px;
    font-weight: 800;
}

.balance-icon {
    width: 55px;
    height: 55px;
    background: rgba(255,255,255,0.13);
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
}

/* SECTION HEADING */

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    gap: 12px;
}

.section-heading h2 {
    color: var(--primary);
    font-size: 21px;
}

.section-heading span {
    color: var(--muted);
    font-size: 13px;
}

/* PLAN CARDS */

.plans {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 22px;
}

.plan-card {
    background: white;
    padding: 25px;
    border-radius: 13px;
    border: 1px solid var(--border);
    box-shadow: 0 4px 15px rgba(0,0,0,0.035);
    transition: 0.25s ease;
}

.plan-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 10px 25px rgba(6,49,84,0.09);
    border-color: #b7d8d9;
}

.plan-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 22px;
    gap: 10px;
}

.plan-top h3 {
    color: var(--primary);
    font-size: 20px;
}

.plan-label {
    background: #e8f5f5;
    color: var(--secondary-dark);
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
}

.roi-box {
    background: #f1f8f8;
    padding: 17px;
    border-radius: 9px;
    margin-bottom: 20px;
}

.roi-box small {
    display: block;
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 7px;
}

.roi-box strong {
    color: var(--secondary-dark);
    font-size: 29px;
}

.plan-details {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
    margin-bottom: 22px;
}

.detail-item small {
    display: block;
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 6px;
}

.detail-item strong {
    color: var(--primary);
    font-size: 14px;
}

.select-button {
    display: block;
    width: 100%;
    padding: 13px;
    background: var(--secondary);
    color: white;
    border-radius: 7px;
    text-decoration: none;
    text-align: center;
    font-weight: 700;
    font-size: 14px;
    transition: 0.2s;
}

.select-button:hover {
    background: var(--secondary-dark);
}

/* INVESTMENT FORM */

.investment-wrapper {
    max-width: 680px;
    margin: 0 auto;
}

.investment-form {
    background: white;
    padding: 30px;
    border-radius: 14px;
    border: 1px solid var(--border);
    box-shadow: 0 5px 20px rgba(0,0,0,0.04);
}

.selected-plan-header {
    background: #f1f8f8;
    border: 1px solid #d8ebeb;
    padding: 20px;
    border-radius: 10px;
    margin-bottom: 25px;
}

.selected-plan-header small {
    color: var(--muted);
    display: block;
    margin-bottom: 7px;
}

.selected-plan-header h2 {
    color: var(--primary);
    font-size: 24px;
}

.selected-plan-header p {
    color: var(--secondary-dark);
    font-size: 14px;
    margin-top: 7px;
    font-weight: 600;
}

.form-group {
    margin-bottom: 20px;
}

.form-group label {
    display: block;
    color: var(--primary);
    font-size: 14px;
    font-weight: 700;
    margin-bottom: 9px;
}

.form-group input {
    width: 100%;
    padding: 14px;
    border: 1px solid #dce3e9;
    border-radius: 8px;
    outline: none;
    font-size: 15px;
    color: var(--text);
    transition: 0.2s;
}

.form-group input:focus {
    border-color: var(--secondary);
    box-shadow: 0 0 0 3px rgba(47,144,148,0.12);
}

.form-hint {
    color: var(--muted);
    font-size: 12px;
    margin-top: 7px;
    line-height: 1.5;
}

.submit-button {
    display: block;
    width: 100%;
    padding: 15px;
    background: var(--secondary);
    border: none;
    border-radius: 8px;
    color: white;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.submit-button:hover {
    background: var(--secondary-dark);
}

.back-link {
    display: inline-block;
    color: var(--primary);
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
    margin-top: 22px;
}

.back-link:hover {
    color: var(--secondary);
}

/* ALERTS */

.alert {
    padding: 15px 18px;
    border-radius: 8px;
    margin-bottom: 22px;
    font-size: 14px;
    line-height: 1.5;
}

.error {
    background: #fff0ef;
    color: var(--danger);
    border: 1px solid #ffd5d1;
}

.success {
    background: #eaf8f0;
    color: var(--success);
    border: 1px solid #c8ead6;
}

/* EMPTY STATE */

.empty-state {
    background: white;
    padding: 45px 20px;
    border: 1px solid var(--border);
    border-radius: 12px;
    text-align: center;
}

.empty-state h3 {
    color: var(--primary);
    margin-bottom: 10px;
}

.empty-state p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.6;
}

/* INFORMATION BOX */

.info-box {
    background: #edf5fa;
    border-left: 4px solid var(--secondary);
    padding: 16px 18px;
    border-radius: 5px;
    margin-top: 25px;
}

.info-box p {
    color: #526779;
    font-size: 13px;
    line-height: 1.7;
}

/* FOOTER */

.footer {
    text-align: center;
    padding: 25px 15px;
    color: var(--muted);
    font-size: 12px;
    border-top: 1px solid var(--border);
    margin-top: 60px;
}

/* MOBILE RESPONSIVENESS */

@media (max-width: 700px) {

    .topbar {
        padding: 15px 4%;
    }

    .brand {
        font-size: 20px;
    }

    .nav-link {
        display: none;
    }

    .container {
        width: 92%;
        margin: 28px auto;
    }

    .page-heading h1 {
        font-size: 25px;
    }

    .balance-card {
        padding: 22px;
    }

    .balance-info h2 {
        font-size: 25px;
    }

    .plans {
        grid-template-columns: 1fr;
    }

    .investment-form {
        padding: 22px;
    }

    .section-heading {
        align-items: flex-start;
        flex-direction: column;
    }

}

@media (max-width: 380px) {

    .nav-button {
        padding: 10px 12px;
        font-size: 12px;
    }

    .balance-info h2 {
        font-size: 22px;
    }

    .plan-card {
        padding: 20px;
    }

}

</style>

</head>

<body>

<!-- TOP NAVIGATION -->

<header class="topbar">

    <a href="dashboard.php" class="brand">
        Invest<span>Pro</span>
    </a>

    <div class="nav-right">

        <a href="dashboard.php" class="nav-link">
            Dashboard
        </a>

        <a href="dashboard.php" class="nav-button">
            Back to Dashboard
        </a>

    </div>

</header>


<main class="container">

    <!-- PAGE HEADING -->

    <div class="page-heading">

        <h1>Investment Plans</h1>

        <p>
            Choose an investment plan that matches your budget
            and review its details before investing.
        </p>

    </div>


    <!-- WALLET BALANCE -->

    <div class="balance-card">

        <div class="balance-info">

            <p>Available Wallet Balance</p>

            <h2>
                $<?php echo number_format($balance, 2); ?>
            </h2>

        </div>

        <div class="balance-icon">
            $
        </div>

    </div>


    <!-- ALERT MESSAGES -->

    <?php if ($error): ?>

        <div class="alert error">
            <?php echo e($error); ?>
        </div>

    <?php endif; ?>


    <?php if ($success): ?>

        <div class="alert success">
            <?php echo e($success); ?>
        </div>

    <?php endif; ?>


    <?php if (!$plan): ?>

        <!-- ALL INVESTMENT PLANS -->

        <div class="section-heading">

            <h2>Available Plans</h2>

            <span>
                <?php echo count($plans); ?> investment plans available
            </span>

        </div>


        <?php if (count($plans) > 0): ?>

            <div class="plans">

                <?php foreach ($plans as $available_plan): ?>

                    <div class="plan-card">

                        <div class="plan-top">

                            <h3>
                                <?php echo e($available_plan['name']); ?>
                            </h3>

                            <span class="plan-label">
                                Investment Plan
                            </span>

                        </div>


                        <div class="roi-box">

                            <small>Total Return on Investment</small>

                            <strong>
                                <?php echo number_format($available_plan['roi'], 2); ?>%
                            </strong>

                        </div>


                        <div class="plan-details">

                            <div class="detail-item">

                                <small>Duration</small>

                                <strong>
                                    <?php echo (int) $available_plan['duration_days']; ?> Days
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Minimum</small>

                                <strong>
                                    $<?php echo number_format($available_plan['min_amount'], 2); ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Maximum</small>

                                <strong>
                                    $<?php echo number_format($available_plan['max_amount'], 2); ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Expected Profit</small>

                                <strong>
                                    Based on Amount
                                </strong>

                            </div>

                        </div>


                        <a
                            href="invest.php?plan=<?php echo (int) $available_plan['id']; ?>"
                            class="select-button"
                        >
                            Select This Plan
                        </a>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="empty-state">

                <h3>No Investment Plans Available</h3>

                <p>
                    There are currently no investment plans available.
                    Please check again later.
                </p>

            </div>

        <?php endif; ?>


    <?php else: ?>

        <!-- SELECTED PLAN AND INVESTMENT FORM -->

        <div class="investment-wrapper">

            <div class="investment-form">

                <div class="selected-plan-header">

                    <small>Selected Investment Plan</small>

                    <h2>
                        <?php echo e($plan['name']); ?>
                    </h2>

                    <p>
                        <?php echo number_format($plan['roi'], 2); ?>% total ROI
                        ·
                        <?php echo (int) $plan['duration_days']; ?> days
                    </p>

                </div>


                <div class="plan-details">

                    <div class="detail-item">

                        <small>Minimum Investment</small>

                        <strong>
                            $<?php echo number_format($plan['min_amount'], 2); ?>
                        </strong>

                    </div>


                    <div class="detail-item">

                        <small>Maximum Investment</small>

                        <strong>
                            $<?php echo number_format($plan['max_amount'], 2); ?>
                        </strong>

                    </div>

                </div>


                <form method="POST" action="invest.php?plan=<?php echo (int) $plan['id']; ?>">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo e($csrf_token); ?>"
                    >

                    <input
                        type="hidden"
                        name="plan_id"
                        value="<?php echo (int) $plan['id']; ?>"
                    >


                    <div class="form-group">

                        <label for="amount">
                            Investment Amount ($)
                        </label>

                        <input
                            type="number"
                            id="amount"
                            name="amount"
                            min="<?php echo e($plan['min_amount']); ?>"
                            max="<?php echo e($plan['max_amount']); ?>"
                            step="0.01"
                            placeholder="Enter investment amount"
                            required
                        >

                        <p class="form-hint">

                            Minimum:
                            $<?php echo number_format($plan['min_amount'], 2); ?>

                            ·

                            Maximum:
                            $<?php echo number_format($plan['max_amount'], 2); ?>

                        </p>

                    </div>


                    <button
                        type="submit"
                        name="invest"
                        class="submit-button"
                    >
                        Confirm Investment
                    </button>

                </form>


                <a href="invest.php" class="back-link">
                    ← Choose Another Investment Plan
                </a>

            </div>


            <div class="info-box">

                <p>
                    <strong>Important:</strong>
                    Your investment amount will be deducted from your
                    wallet when you confirm. The expected profit is
                    calculated using the selected plan's ROI and duration.
                    Please review the details before proceeding.
                </p>

            </div>

        </div>

    <?php endif; ?>


    <div style="text-align:center;">

        <a href="dashboard.php" class="back-link">
            ← Return to Dashboard
        </a>

    </div>

</main>


<footer class="footer">

    © <?php echo date("Y"); ?> InvestPro. All rights reserved.

</footer>

</body>
</html>