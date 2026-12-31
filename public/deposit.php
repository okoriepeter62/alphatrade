<?php
session_start();
require_once "config.php";

/* ================= SECURITY CHECK ================= */

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int)$_SESSION['user_id'];

/* ================= CSRF TOKEN ================= */

if (empty($_SESSION['deposit_csrf_token'])) {
    $_SESSION['deposit_csrf_token'] = bin2hex(random_bytes(32));
}

/* ================= DETERMINE PURPOSE ================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $purpose = $_POST['purpose'] ?? '';
} else {
    $purpose = $_GET['purpose'] ?? '';

    if ($purpose === '' && isset($_SESSION['selected_plan_id'])) {
        $purpose = 'Investment';
    }
}

if (!in_array($purpose, ['Wallet', 'Investment'], true)) {
    header("Location: choose_purpose.php");
    exit();
}

/* ================= LOAD SELECTED PLAN FROM DATABASE ================= */

$plan = null;
$plan_id = 0;

if ($purpose === 'Investment') {

    $plan_id = (int)($_SESSION['selected_plan_id'] ?? 0);

    if ($plan_id <= 0) {
        header("Location: choose_plan.php");
        exit();
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT id, name, roi, duration_days, min_amount, max_amount
         FROM investment_plans
         WHERE id = ?
         LIMIT 1"
    );

    if (!$stmt) {
        die("Unable to load investment plan.");
    }

    mysqli_stmt_bind_param($stmt, "i", $plan_id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);
    $plan = mysqli_fetch_assoc($result);

    mysqli_stmt_close($stmt);

    if (!$plan) {
        unset($_SESSION['selected_plan_id']);

        header("Location: choose_plan.php");
        exit();
    }

    // Convert database values to appropriate types.
    $plan['id'] = (int)$plan['id'];
    $plan['roi'] = (float)$plan['roi'];
    $plan['duration_days'] = (int)$plan['duration_days'];
    $plan['min_amount'] = (float)$plan['min_amount'];
    $plan['max_amount'] = (float)$plan['max_amount'];
}

/* ================= MESSAGES ================= */

$error = "";
$success = "";

/* ================= HANDLE DEPOSIT ================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['submit_deposit'])
) {

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        empty($csrfToken) ||
        !hash_equals($_SESSION['deposit_csrf_token'], $csrfToken)
    ) {

        $error = "Invalid request. Please refresh the page.";

    } else {

        $amount = filter_var(
            $_POST['amount'] ?? '',
            FILTER_VALIDATE_FLOAT
        );

        $method = $_POST['method'] ?? '';
        $wallet_type = $_POST['wallet_type'] ?? '';

        /* ================= VALIDATION ================= */

        if (!in_array($purpose, ['Wallet', 'Investment'], true)) {

            $error = "Invalid deposit purpose.";

        } elseif (!in_array($method, ['Bank', 'Crypto'], true)) {

            $error = "Please select a valid payment method.";

        } elseif ($amount === false || $amount <= 0) {

            $error = "Please enter a valid deposit amount.";

        } elseif (
            $purpose === 'Investment'
            && (
                $amount < $plan['min_amount']
                || $amount > $plan['max_amount']
            )
        ) {

            $error = "Investment amount must be between $"
                . number_format($plan['min_amount'], 2)
                . " and $"
                . number_format($plan['max_amount'], 2)
                . ".";

        } elseif ($purpose === 'Wallet' && $amount < 1) {

            $error = "Minimum wallet deposit is $1.";

        } elseif (
            $method === 'Crypto'
            && !in_array(
                $wallet_type,
                ['USDT Bybit', 'USDT Binance', 'BTC', 'ETH'],
                true
            )
        ) {

            $error = "Please select a valid crypto wallet.";

        } else {

            /* ================= TRANSACTION DETAILS ================= */

            $type = 'Deposit';
            $status = 'Pending';
            $created_at = date('Y-m-d H:i:s');

            if ($purpose === 'Investment') {

                $transaction_plan_id = $plan['id'];
                $plan_name = $plan['name'];

                // Convert total ROI into daily ROI.
                $daily_percent = $plan['roi'] / $plan['duration_days'];

                $duration_days = $plan['duration_days'];

            } else {

                $transaction_plan_id = null;
                $plan_name = null;
                $daily_percent = null;
                $duration_days = null;
            }

            /* ================= INSERT DEPOSIT ================= */

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO transactions (
                    user_id,
                    type,
                    amount,
                    method,
                    wallet_type,
                    status,
                    purpose,
                    plan_id,
                    plan_name,
                    daily_percent,
                    created_at,
                    duration_days
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            if (!$stmt) {

                $error = "Unable to prepare deposit request.";

                error_log(mysqli_error($conn));

            } else {

                mysqli_stmt_bind_param(
                    $stmt,
                    "isdssssisdsi",
                    $user_id,
                    $type,
                    $amount,
                    $method,
                    $wallet_type,
                    $status,
                    $purpose,
                    $transaction_plan_id,
                    $plan_name,
                    $daily_percent,
                    $created_at,
                    $duration_days
                );

                if (mysqli_stmt_execute($stmt)) {

                    if ($purpose === 'Wallet') {

                        $success = "Your wallet deposit request has been submitted. Your wallet will be credited after admin approval.";

                    } else {

                        $success = "Your investment deposit request has been submitted. Your investment will start after payment verification and admin approval.";
                    }

                    // Rotate token after successful submission.
                    $_SESSION['deposit_csrf_token'] =
                        bin2hex(random_bytes(32));

                } else {

                    $error = "Unable to submit deposit request. Please try again.";

                    error_log(mysqli_stmt_error($stmt));
                }

                mysqli_stmt_close($stmt);
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>
<?php echo $purpose === 'Wallet' ? 'Wallet Deposit' : 'Investment Deposit'; ?>
| InvestPro
</title>

<style>

:root {
    --primary: #063154;
    --secondary: #2F9094;
    --secondary-dark: #23777b;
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
    font-family: Arial, Helvetica, sans-serif;
    background: var(--background);
    color: var(--text);
    min-height: 100vh;
    padding: 35px 15px;
}

/* MAIN CONTAINER */

.container {
    max-width: 680px;
    width: 100%;
    margin: 25px auto;
    background: var(--white);
    padding: 35px;
    border-radius: 15px;
    border: 1px solid var(--border);
    box-shadow: 0 8px 30px rgba(6, 49, 84, 0.06);
}

/* LOGO */

.logo {
    text-align: center;
    color: var(--primary);
    font-size: 27px;
    font-weight: 800;
    margin-bottom: 25px;
    letter-spacing: -0.5px;
}

.logo span {
    color: var(--secondary);
}

/* PAGE HEADING */

h2 {
    text-align: center;
    color: var(--primary);
    font-size: 25px;
    margin-bottom: 12px;
}

.subtitle {
    text-align: center;
    color: var(--muted);
    font-size: 14px;
    line-height: 1.7;
    margin-bottom: 25px;
}

/* INVESTMENT PLAN INFORMATION */

.plan-info {
    background: #f0f8f8;
    border: 1px solid #d5eeee;
    padding: 22px;
    border-radius: 11px;
    margin-bottom: 25px;
}

.plan-info h3 {
    color: var(--primary);
    font-size: 20px;
    margin-bottom: 18px;
}

.plan-details {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
}

.plan-details p {
    font-size: 13px;
    color: var(--muted);
    line-height: 1.5;
}

.plan-details strong {
    display: block;
    color: var(--primary);
    margin-top: 6px;
    font-size: 17px;
}

/* FORM */

.form-group {
    margin-bottom: 20px;
}

label {
    display: block;
    margin-bottom: 9px;
    font-size: 14px;
    font-weight: 700;
    color: var(--primary);
}

input,
select {
    width: 100%;
    padding: 14px;
    border: 1px solid var(--border);
    border-radius: 8px;
    font-size: 14px;
    outline: none;
    background: white;
    color: var(--text);
    transition: 0.2s;
}

input:focus,
select:focus {
    border-color: var(--secondary);
    box-shadow: 0 0 0 3px rgba(47, 144, 148, 0.10);
}

/* PAYMENT SECTIONS */

.section {
    display: none;
    margin-top: 25px;
    padding-top: 23px;
    border-top: 1px solid var(--border);
}

.section h3 {
    color: var(--primary);
    font-size: 19px;
    margin-bottom: 18px;
}

/* BANK DETAILS */

.bank-details {
    background: #f4f7fa;
    border: 1px solid var(--border);
    padding: 20px;
    border-radius: 10px;
    margin-bottom: 22px;
}

.bank-details p {
    margin: 11px 0;
    font-size: 14px;
    color: var(--muted);
}

.bank-details strong {
    color: var(--primary);
}

/* CRYPTO WALLET DETAILS */

.section h4 {
    color: var(--primary);
    font-size: 14px;
    margin: 20px 0 12px;
}

.wallet {
    background: #f4f7fa;
    border: 1px solid var(--border);
    padding: 15px;
    border-radius: 8px;
    margin: 10px 0;
    font-size: 13px;
    color: var(--text);
    overflow-wrap: anywhere;
    line-height: 1.6;
}

/* SUBMIT BUTTON */

button {
    width: 100%;
    padding: 15px;
    background: var(--secondary);
    color: white;
    border: none;
    border-radius: 8px;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    margin-top: 12px;
    transition: 0.2s;
}

button:hover {
    background: var(--secondary-dark);
}

/* SUCCESS MESSAGE */

.success {
    background: #eaf8f0;
    color: #137447;
    border: 1px solid #c8ead6;
    padding: 15px;
    border-radius: 8px;
    text-align: center;
    margin-bottom: 20px;
    font-size: 14px;
    line-height: 1.6;
}

/* ERROR MESSAGE */

.error {
    background: #fff0ef;
    color: #b42318;
    border: 1px solid #ffd5d1;
    padding: 15px;
    border-radius: 8px;
    text-align: center;
    margin-bottom: 20px;
    font-size: 14px;
    line-height: 1.6;
}

/* BACK LINK */

.back {
    display: block;
    text-align: center;
    margin-top: 25px;
    color: var(--primary);
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
    transition: 0.2s;
}

.back:hover {
    color: var(--secondary);
}

/* MOBILE RESPONSIVENESS */

@media(max-width: 600px) {

    body {
        padding: 15px 12px;
    }

    .container {
        padding: 23px 18px;
        margin: 10px auto;
        border-radius: 12px;
    }

    .logo {
        font-size: 24px;
    }

    h2 {
        font-size: 22px;
    }

    .plan-info {
        padding: 18px;
    }

    .plan-details {
        grid-template-columns: 1fr 1fr;
        gap: 15px;
    }

}

@media(max-width: 350px) {

    .plan-details {
        grid-template-columns: 1fr;
    }

}

</style>

</head>

<body>

<div class="container">

    <div class="logo">
        Invest<span>Pro</span>
    </div>

    <h2>
        <?php
        echo $purpose === 'Wallet'
            ? 'Add Money to Wallet'
            : 'Deposit and Invest';
        ?>
    </h2>

    <?php if ($purpose === 'Investment'): ?>

        <p class="subtitle">
            Complete your deposit to start your selected investment.
        </p>

        <div class="plan-info">

            <h3>
                <?php echo htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8'); ?>
            </h3>

            <div class="plan-details">

                <p>
                    Total ROI
                    <strong>
                        <?php echo number_format($plan['roi'], 2); ?>%
                    </strong>
                </p>

                <p>
                    Duration
                    <strong>
                        <?php echo $plan['duration_days']; ?> Days
                    </strong>
                </p>

                <p>
                    Minimum Investment
                    <strong>
                        $<?php echo number_format($plan['min_amount'], 2); ?>
                    </strong>
                </p>

                <p>
                    Maximum Investment
                    <strong>
                        $<?php echo number_format($plan['max_amount'], 2); ?>
                    </strong>
                </p>

            </div>

        </div>

    <?php else: ?>

        <p class="subtitle">
            Fund your wallet for future transactions and investments.
        </p>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="error">
            <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>

    <?php endif; ?>

    <?php if ($success): ?>

        <div class="success">
            <?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?>
        </div>

    <?php endif; ?>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?php echo htmlspecialchars($_SESSION['deposit_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>"
        >

        <input
            type="hidden"
            name="purpose"
            value="<?php echo htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8'); ?>"
        >

        <div class="form-group">

            <label>Payment Method</label>

            <select name="method" id="methodSelect" required>

                <option value="">Select Payment Method</option>

                <option value="Bank">Bank Transfer</option>

                <option value="Crypto">Crypto Deposit</option>

            </select>

        </div>

        <!-- BANK TRANSFER -->

        <div id="bankSection" class="section">

            <h3>Bank Transfer Details</h3>

            <div class="bank-details">

                <p>Bank: <strong>GTBank</strong></p>

                <p>Account Name: <strong>InvestPro Ltd</strong></p>

                <p>Account Number: <strong>0123456789</strong></p>

            </div>

            <div class="form-group">

                <label>Amount ($)</label>

                <input
                    type="number"
                    name="amount"
                    id="bankAmount"
                    min="<?php echo $purpose === 'Investment' ? $plan['min_amount'] : 1; ?>"
                    max="<?php echo $purpose === 'Investment' ? $plan['max_amount'] : ''; ?>"
                    step="0.01"
                    placeholder="Enter amount"
                    disabled
                >

            </div>

            <button type="submit" name="submit_deposit">
                Submit Deposit
            </button>

        </div>

        <!-- CRYPTO -->

        <div id="cryptoSection" class="section">

            <h3>Crypto Deposit</h3>

            <div class="form-group">

                <label>Select Crypto Wallet</label>

                <select name="wallet_type" id="cryptoWallet" disabled>

                    <option value="">Select Wallet</option>

                    <option value="USDT Bybit">USDT (Bybit)</option>

                    <option value="USDT Binance">USDT (Binance)</option>

                    <option value="BTC">Bitcoin</option>

                    <option value="ETH">Ethereum</option>

                </select>

            </div>

            <h4>Wallet Addresses</h4>

            <div class="wallet">
                USDT Bybit: YourBybitWalletAddressHere
            </div>

            <div class="wallet">
                USDT Binance: YourBinanceWalletAddressHere
            </div>

            <div class="wallet">
                BTC: YourBTCAddressHere
            </div>

            <div class="wallet">
                ETH: YourETHAddressHere
            </div>

            <div class="form-group">

                <label>Amount ($)</label>

                <input
                    type="number"
                    name="amount"
                    id="cryptoAmount"
                    min="<?php echo $purpose === 'Investment' ? $plan['min_amount'] : 1; ?>"
                    max="<?php echo $purpose === 'Investment' ? $plan['max_amount'] : ''; ?>"
                    step="0.01"
                    placeholder="Enter amount"
                    disabled
                >

            </div>

            <button type="submit" name="submit_deposit">
                Submit Deposit
            </button>

        </div>

    </form>

    <a href="choose_purpose.php" class="back">
        ← Back to Deposit Purpose
    </a>

</div>

<script>

const methodSelect = document.getElementById("methodSelect");

const bankSection = document.getElementById("bankSection");
const cryptoSection = document.getElementById("cryptoSection");

const bankAmount = document.getElementById("bankAmount");
const cryptoAmount = document.getElementById("cryptoAmount");

const cryptoWallet = document.getElementById("cryptoWallet");

/* UPDATE PAYMENT FORM */

function updatePaymentForm() {

    const method = methodSelect.value;

    bankSection.style.display = "none";
    cryptoSection.style.display = "none";

    bankAmount.disabled = true;
    bankAmount.required = false;

    cryptoAmount.disabled = true;
    cryptoAmount.required = false;

    cryptoWallet.disabled = true;
    cryptoWallet.required = false;

    if (method === "Bank") {

        bankSection.style.display = "block";

        bankAmount.disabled = false;
        bankAmount.required = true;

    } else if (method === "Crypto") {

        cryptoSection.style.display = "block";

        cryptoAmount.disabled = false;
        cryptoAmount.required = true;

        cryptoWallet.disabled = false;
        cryptoWallet.required = true;

    }

}

methodSelect.addEventListener("change", updatePaymentForm);

updatePaymentForm();

</script>

</body>
</html>