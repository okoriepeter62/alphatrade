<?php
session_start();
require_once "config.php";

// Check user login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Generate CSRF token
if (empty($_SESSION['choose_plan_csrf'])) {
    $_SESSION['choose_plan_csrf'] = bin2hex(random_bytes(32));
}

$error = "";

// Handle plan selection
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        !hash_equals($_SESSION['choose_plan_csrf'], $csrfToken)
    ) {
        $error = "Invalid request. Please refresh the page and try again.";
    } else {

        $plan_id = filter_input(INPUT_POST, 'plan_id', FILTER_VALIDATE_INT);

        if (!$plan_id || $plan_id < 1) {
            $error = "Please select a valid investment plan.";
        } else {

            // Confirm that the selected plan exists
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id FROM investment_plans WHERE id = ? LIMIT 1"
            );

            mysqli_stmt_bind_param($stmt, "i", $plan_id);
            mysqli_stmt_execute($stmt);

            $result = mysqli_stmt_get_result($stmt);
            $plan = mysqli_fetch_assoc($result);

            mysqli_stmt_close($stmt);

            if ($plan) {
                $_SESSION['selected_plan_id'] = (int)$plan['id'];

                // Rotate token
                $_SESSION['choose_plan_csrf'] = bin2hex(random_bytes(32));

                header("Location: deposit.php");
                exit();
            } else {
                $error = "This investment plan does not exist.";
            }
        }
    }
}

// Fetch investment plans from database
$plansQuery = mysqli_query(
    $conn,
    "SELECT id, name, roi, duration_days, min_amount, max_amount
     FROM investment_plans
     ORDER BY id ASC"
);

if (!$plansQuery) {
    die("Unable to load investment plans. Please try again later.");
}

$plans = [];

while ($row = mysqli_fetch_assoc($plansQuery)) {
    $plans[] = $row;
}

// Plan colours
$planColors = [
    1 => '#3498db',
    2 => '#7f8c8d',
    3 => '#d4a017',
    4 => '#8e44ad'
];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Select Investment Plan | InvestPro</title>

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
    min-height: 100vh;
}

.header {
    background: #063154;
    padding: 20px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    color: white;
}

.logo {
    font-size: 23px;
    font-weight: bold;
}

.logo span {
    color: #2F9094;
}

.header a {
    color: white;
    text-decoration: none;
    font-size: 14px;
}

.container {
    max-width: 1200px;
    margin: 45px auto;
    padding: 0 20px 50px;
}

.page-heading {
    text-align: center;
    margin-bottom: 35px;
}

.page-heading h1 {
    color: #063154;
    font-size: 30px;
    margin-bottom: 10px;
}

.page-heading p {
    color: #718096;
    font-size: 15px;
    line-height: 1.6;
}

.plan-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 24px;
}

.plan-card {
    background: white;
    border-radius: 14px;
    padding: 28px 22px;
    border-top: 5px solid #2F9094;
    box-shadow: 0 5px 20px rgba(6, 49, 84, 0.07);
    transition: 0.3s ease;
    display: flex;
    flex-direction: column;
}

.plan-card:hover {
    transform: translateY(-6px);
    box-shadow: 0 10px 28px rgba(6, 49, 84, 0.13);
}

.plan-name {
    font-size: 21px;
    margin-bottom: 18px;
}

.roi-box {
    background: #EAF5F5;
    padding: 18px;
    border-radius: 10px;
    margin-bottom: 20px;
}

.roi-box small {
    display: block;
    color: #64748b;
    margin-bottom: 7px;
}

.roi-box h2 {
    color: #2F9094;
    font-size: 30px;
}

.plan-details {
    margin-bottom: 22px;
}

.detail {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 12px 0;
    border-bottom: 1px solid #edf0f3;
    font-size: 14px;
}

.detail span:first-child {
    color: #718096;
}

.detail strong {
    color: #063154;
    text-align: right;
}

.select-btn {
    width: 100%;
    padding: 13px;
    border: none;
    border-radius: 8px;
    background: #063154;
    color: white;
    font-size: 15px;
    font-weight: bold;
    cursor: pointer;
    margin-top: auto;
    transition: 0.3s;
}

.select-btn:hover {
    background: #2F9094;
}

.error {
    background: #fdecec;
    color: #b42318;
    padding: 13px;
    border-radius: 8px;
    margin-bottom: 22px;
    text-align: center;
}

.empty-state {
    background: white;
    padding: 35px;
    text-align: center;
    border-radius: 12px;
    color: #718096;
}

.footer {
    text-align: center;
    padding: 25px;
    color: #718096;
    font-size: 13px;
}

@media (max-width: 600px) {
    .header {
        padding: 17px 20px;
    }

    .logo {
        font-size: 20px;
    }

    .container {
        margin-top: 30px;
    }

    .page-heading h1 {
        font-size: 25px;
    }

    .plan-grid {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<header class="header">
    <div class="logo">Invest<span>Pro</span></div>
    <a href="dashboard.php">Back to Dashboard</a>
</header>

<main class="container">

    <div class="page-heading">
        <h1>Choose Your Investment Plan</h1>
        <p>Explore our available investment plans and select one to continue.</p>
    </div>

    <?php if (!empty($error)): ?>
        <div class="error">
            <?php echo e($error); ?>
        </div>
    <?php endif; ?>

    <?php if (count($plans) > 0): ?>

        <div class="plan-grid">

            <?php foreach ($plans as $plan): ?>

                <?php
                    $color = $planColors[$plan['id']] ?? '#2F9094';
                ?>

                <div class="plan-card"
                     style="border-top-color: <?php echo e($color); ?>;">

                    <h3 class="plan-name"
                        style="color: <?php echo e($color); ?>;">
                        <?php echo e($plan['name']); ?>
                    </h3>

                    <div class="roi-box">
                        <small>Total Return on Investment</small>

                        <h2>
                            <?php echo number_format((float)$plan['roi'], 2); ?>%
                        </h2>
                    </div>

                    <div class="plan-details">

                        <div class="detail">
                            <span>Minimum Amount</span>
                            <strong>
                                $<?php echo number_format((float)$plan['min_amount'], 2); ?>
                            </strong>
                        </div>

                        <div class="detail">
                            <span>Maximum Amount</span>
                            <strong>
                                $<?php echo number_format((float)$plan['max_amount'], 2); ?>
                            </strong>
                        </div>

                        <div class="detail">
                            <span>Duration</span>
                            <strong>
                                <?php echo (int)$plan['duration_days']; ?> Days
                            </strong>
                        </div>

                    </div>

                    <form method="POST" action="choose_plan.php">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?php echo e($_SESSION['choose_plan_csrf']); ?>">

                        <input type="hidden"
                               name="plan_id"
                               value="<?php echo (int)$plan['id']; ?>">

                        <button type="submit" class="select-btn">
                            Select & Invest →
                        </button>

                    </form>

                </div>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <div class="empty-state">
            <h3>No Investment Plans Available</h3>
            <p>Please check back later.</p>
        </div>

    <?php endif; ?>

</main>

<footer class="footer">
    &copy; <?php echo date('Y'); ?> InvestPro. All rights reserved.
</footer>

</body>
</html>