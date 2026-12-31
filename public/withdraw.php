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

$error = "";
$success = "";

/* =========================
   CSRF TOKEN
========================= */

if (empty($_SESSION['withdraw_csrf_token'])) {
    $_SESSION['withdraw_csrf_token'] = bin2hex(random_bytes(32));
}

/* =========================
   HELPER FUNCTION
========================= */

function escape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* =========================
   CHECK USER AND KYC
========================= */

$user_stmt = mysqli_prepare(
    $conn,
    "SELECT balance, withdraw_pin
     FROM users
     WHERE id = ?"
);

mysqli_stmt_bind_param($user_stmt, "i", $user_id);
mysqli_stmt_execute($user_stmt);

$user_result = mysqli_stmt_get_result($user_stmt);
$user = mysqli_fetch_assoc($user_result);

mysqli_stmt_close($user_stmt);

if (!$user) {
    session_unset();
    session_destroy();

    header("Location: login.php");
    exit();
}

$kyc_stmt = mysqli_prepare(
    $conn,
    "SELECT status
     FROM kyc
     WHERE user_id = ?
     ORDER BY id DESC
     LIMIT 1"
);

mysqli_stmt_bind_param($kyc_stmt, "i", $user_id);
mysqli_stmt_execute($kyc_stmt);

$kyc_result = mysqli_stmt_get_result($kyc_stmt);
$kyc = mysqli_fetch_assoc($kyc_result);

mysqli_stmt_close($kyc_stmt);

$kyc_approved = ($kyc && $kyc['status'] === "Approved");

$wallet_balance = (float)$user['balance'];

/* =========================
   LOAD SAVED CRYPTO WALLETS
========================= */

$wallets = [];

$wallet_stmt = mysqli_prepare(
    $conn,
    "SELECT id, currency, network, wallet_provider, wallet_address, status
     FROM user_wallets
     WHERE user_id = ?
     AND status != 'Rejected'
     ORDER BY id DESC"
);

mysqli_stmt_bind_param($wallet_stmt, "i", $user_id);
mysqli_stmt_execute($wallet_stmt);

$wallet_result = mysqli_stmt_get_result($wallet_stmt);

while ($wallet = mysqli_fetch_assoc($wallet_result)) {
    $wallets[] = $wallet;
}

mysqli_stmt_close($wallet_stmt);

/* =========================
   HANDLE WITHDRAWAL
========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['withdraw'])) {

    $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_FLOAT);

    $method = $_POST['method'] ?? '';

    $details = trim($_POST['details'] ?? '');

    $wallet_id = filter_var(
        $_POST['wallet_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $selected_wallet = null;

    $entered_pin = $_POST['withdraw_pin'] ?? '';

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!$kyc_approved) {

        $error = "Your KYC must be approved before you can withdraw.";
    } elseif (
        !is_string($csrf_token) ||
        !hash_equals($_SESSION['withdraw_csrf_token'], $csrf_token)
    ) {

        $error = "Invalid request. Please refresh the page and try again.";
    } elseif (
        empty($user['withdraw_pin']) ||
        !password_verify($entered_pin, $user['withdraw_pin'])
    ) {

        $error = "Incorrect or missing withdrawal PIN.";
    } elseif (
        $amount === false ||
        $amount < 50 ||
        $amount > 20000
    ) {

        $error = "Amount must be between $50 and $20,000.";
    } elseif (!in_array($method, ['Bank', 'Crypto'], true)) {

        $error = "Please select a valid withdrawal method.";
    } elseif (
        $method === 'Bank' &&
        ($details === '' || strlen($details) > 1000)
    ) {

        $error = "Please enter valid bank account details.";
    } elseif (
        $method === 'Crypto' &&
        (!$wallet_id || $wallet_id < 1)
    ) {

        $error = "Please select one of your saved crypto wallets.";
    } elseif ($amount > $wallet_balance) {

        $error = "Insufficient wallet balance.";
    } else {

        mysqli_begin_transaction($conn);

        try {

            /*
 * Validate selected crypto wallet.
 */

            if ($method === 'Crypto') {

                $wallet_check = mysqli_prepare(
                    $conn,
                    "SELECT id, currency, network, wallet_provider,
                wallet_address, status
         FROM user_wallets
         WHERE id = ?
         AND user_id = ?
         AND status != 'Rejected'
         FOR UPDATE"
                );

                if (!$wallet_check) {
                    throw new Exception("Unable to verify selected wallet.");
                }

                mysqli_stmt_bind_param(
                    $wallet_check,
                    "ii",
                    $wallet_id,
                    $user_id
                );

                mysqli_stmt_execute($wallet_check);

                $wallet_result = mysqli_stmt_get_result($wallet_check);

                $selected_wallet = mysqli_fetch_assoc($wallet_result);

                mysqli_stmt_close($wallet_check);

                if (!$selected_wallet) {
                    throw new Exception("The selected crypto wallet is invalid.");
                }

                // Save a readable snapshot of the destination.
                $details =
                    $selected_wallet['currency'] . " - " .
                    $selected_wallet['network'] . " - " .
                    $selected_wallet['wallet_provider'] . " - " .
                    $selected_wallet['wallet_address'];
            }

            /*
             * Lock wallet balance.
             */

            $lock = mysqli_prepare(
                $conn,
                "SELECT balance
                 FROM users
                 WHERE id = ?
                 FOR UPDATE"
            );

            if (!$lock) {
                throw new Exception("Unable to check wallet balance.");
            }

            mysqli_stmt_bind_param($lock, "i", $user_id);
            mysqli_stmt_execute($lock);

            $locked_user = mysqli_fetch_assoc(
                mysqli_stmt_get_result($lock)
            );

            mysqli_stmt_close($lock);

            if (!$locked_user) {
                throw new Exception("User account not found.");
            }

            $current_balance = (float)$locked_user['balance'];

            if ($amount > $current_balance) {
                throw new Exception("Insufficient wallet balance.");
            }

            /*
             * Reserve withdrawal amount.
             */

            $deduct = mysqli_prepare(
                $conn,
                "UPDATE users
                 SET balance = balance - ?
                 WHERE id = ?
                 AND balance >= ?"
            );

            if (!$deduct) {
                throw new Exception("Unable to reserve wallet funds.");
            }

            mysqli_stmt_bind_param(
                $deduct,
                "did",
                $amount,
                $user_id,
                $amount
            );

            if (
                !mysqli_stmt_execute($deduct) ||
                mysqli_stmt_affected_rows($deduct) !== 1
            ) {
                throw new Exception("Unable to reserve withdrawal amount.");
            }

            mysqli_stmt_close($deduct);

            /*
             * Create pending withdrawal.
             */

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO transactions
    (
        user_id,
        type,
        amount,
        method,
        account_details,
        status,
        purpose,
        wallet_id,
        crypto_currency,
        crypto_network,
        wallet_provider,
        wallet_address
    )
    VALUES (
        ?, 'Withdraw', ?, ?, ?, 'Pending', 'Wallet',
        NULLIF(?, 0), NULLIF(?, ''), NULLIF(?, ''),
        NULLIF(?, ''), NULLIF(?, '')
    )"
            );

            if (!$stmt) {
                throw new Exception("Unable to create withdrawal request.");
            }

            $saved_wallet_id = $method === 'Crypto'
                ? (int)$selected_wallet['id']
                : 0;

            $crypto_currency = $selected_wallet['currency'] ?? '';
            $crypto_network = $selected_wallet['network'] ?? '';
            $wallet_provider = $selected_wallet['wallet_provider'] ?? '';
            $wallet_address = $selected_wallet['wallet_address'] ?? '';

            mysqli_stmt_bind_param(
                $stmt,
                "idssissss",
                $user_id,
                $amount,
                $method,
                $details,
                $saved_wallet_id,
                $crypto_currency,
                $crypto_network,
                $wallet_provider,
                $wallet_address
            );

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception("Unable to submit withdrawal request.");
            }

            mysqli_stmt_close($stmt);

            /*
             * Save both operations together.
             */

            mysqli_commit($conn);

            $success = "Your withdrawal request has been submitted successfully. Please wait for admin approval.";

            // Generate a fresh token after successful submission.
            $_SESSION['withdraw_csrf_token'] = bin2hex(random_bytes(32));
        } catch (Throwable $e) {

            mysqli_rollback($conn);

            error_log("Withdrawal error: " . $e->getMessage());

            $error = "We could not process your withdrawal request. Please try again.";
        }
    }
}

/* =========================
   REFRESH WALLET BALANCE
========================= */

$balance_stmt = mysqli_prepare(
    $conn,
    "SELECT balance
     FROM users
     WHERE id = ?"
);

mysqli_stmt_bind_param($balance_stmt, "i", $user_id);
mysqli_stmt_execute($balance_stmt);

$balance_result = mysqli_stmt_get_result($balance_stmt);
$balance_data = mysqli_fetch_assoc($balance_result);

mysqli_stmt_close($balance_stmt);

$wallet_balance = (float)($balance_data['balance'] ?? 0);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Withdraw | InvestPro</title>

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

        .page-container {
            width: 100%;
            max-width: 650px;
            margin: auto;
        }

        .header {
            text-align: center;
            margin-bottom: 28px;
        }

        .logo {
            font-size: 27px;
            font-weight: 800;
            color: #063154;
            margin-bottom: 12px;
        }

        .logo span {
            color: #2F9094;
        }

        .header h1 {
            font-size: 27px;
            color: #063154;
            margin-bottom: 8px;
        }

        .header p {
            color: #718096;
            font-size: 14px;
        }

        .balance-card {
            background: linear-gradient(135deg, #063154, #0D5275);
            color: white;
            padding: 28px;
            border-radius: 16px;
            text-align: center;
            margin-bottom: 25px;
            box-shadow: 0 8px 25px rgba(6, 49, 84, 0.15);
        }

        .balance-card p {
            font-size: 14px;
            color: #D6E7F1;
            margin-bottom: 10px;
        }

        .balance-card h2 {
            font-size: 34px;
            margin-bottom: 12px;
        }

        .balance-card small {
            color: #D6E7F1;
            font-size: 12px;
            line-height: 1.6;
        }

        .info-card {
            background: #EAF4F5;
            border: 1px solid #CDE5E6;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 22px;
            font-size: 13px;
            line-height: 1.7;
            color: #315C62;
        }

        .info-card strong {
            color: #063154;
        }

        .form-card {
            background: #FFFFFF;
            padding: 30px;
            border-radius: 16px;
            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.05);
        }

        .form-card h2 {
            color: #063154;
            font-size: 21px;
            margin-bottom: 8px;
        }

        .form-subtitle {
            color: #718096;
            font-size: 13px;
            margin-bottom: 25px;
        }

        .form-group {
            margin-bottom: 19px;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #34495E;
            margin-bottom: 8px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #D8E0E8;
            border-radius: 8px;
            font-size: 14px;
            font-family: inherit;
            outline: none;
            background: #FFFFFF;
            transition: 0.2s;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #2F9094;
            box-shadow: 0 0 0 3px rgba(47, 144, 148, 0.12);
        }

        textarea {
            min-height: 110px;
            resize: vertical;
        }

        .field-hint {
            display: block;
            font-size: 11px;
            color: #82909D;
            margin-top: 6px;
        }

        .message {
            padding: 14px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 13px;
            line-height: 1.6;
        }

        .message.error {
            background: #FFF0F0;
            border: 1px solid #FFD0D0;
            color: #B42318;
        }

        .message.success {
            background: #EAF8EF;
            border: 1px solid #BDE8CC;
            color: #167044;
        }

        .withdraw-btn {
            width: 100%;
            padding: 15px;
            background: #2F9094;
            color: #FFFFFF;
            border: none;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s;
        }

        .withdraw-btn:hover {
            background: #063154;
        }

        .withdraw-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .back-link {
            display: block;
            text-align: center;
            margin-top: 22px;
            color: #2F9094;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }

        .back-link:hover {
            color: #063154;
        }

        .kyc-warning {
            background: #FFF5E5;
            border: 1px solid #F5D9A8;
            color: #8A5A13;
            padding: 18px;
            border-radius: 10px;
            text-align: center;
            line-height: 1.7;
        }

        @media (max-width: 600px) {

            body {
                padding: 20px 12px;
            }

            .header h1 {
                font-size: 23px;
            }

            .balance-card {
                padding: 23px 15px;
            }

            .balance-card h2 {
                font-size: 29px;
            }

            .form-card {
                padding: 22px 17px;
            }

        }
    </style>

</head>

<body>

    <div class="page-container">

        <div class="header">

            <div class="logo">
                Invest<span>Pro</span>
            </div>

            <h1>Request Withdrawal</h1>

            <p>Withdraw available funds from your wallet.</p>

        </div>


        <?php if (!$kyc_approved): ?>

            <div class="kyc-warning">

                <strong>KYC Verification Required</strong>

                <p>
                    Your KYC verification must be approved before you can request a withdrawal.
                    Please complete your verification or contact support.
                </p>

                <a href="kyc.php" class="back-link">
                    Go to KYC Verification
                </a>

            </div>

        <?php else: ?>


            <div class="balance-card">

                <p>Available Wallet Balance</p>

                <h2>
                    $<?php echo number_format($wallet_balance, 2); ?>
                </h2>

                <small>
                    Only your wallet balance is available for withdrawal.
                </small>

            </div>


            <div class="info-card">

                <strong>Important information</strong>

                <p>
                    Minimum withdrawal: $50.
                    Maximum withdrawal: $20,000.
                </p>

                <p>
                    Active investment funds and their current profit are not
                    withdrawable until the investment is completed.
                </p>

                <p>
                    Your withdrawal will remain pending until an administrator
                    reviews and approves it.
                </p>

            </div>


            <div class="form-card">

                <h2>Withdrawal Details</h2>

                <p class="form-subtitle">
                    Enter your withdrawal amount and payment information.
                </p>


                <?php if ($error): ?>

                    <div class="message error">
                        <?php echo escape($error); ?>
                    </div>

                <?php endif; ?>


                <?php if ($success): ?>

                    <div class="message success">
                        <?php echo escape($success); ?>
                    </div>

                <?php endif; ?>


                <form method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo escape($_SESSION['withdraw_csrf_token']); ?>">


                    <div class="form-group">

                        <label for="amount">Withdrawal Amount ($)</label>

                        <input
                            type="number"
                            id="amount"
                            name="amount"
                            placeholder="Enter amount"
                            min="50"
                            max="20000"
                            step="0.01"
                            required>

                        <small class="field-hint">
                            Enter an amount between $50 and $20,000.
                        </small>

                    </div>


                    <div class="form-group">

                        <label for="method">Withdrawal Method</label>

                        <select id="method" name="method" required>

                            <option value="">Select Withdrawal Method</option>

                            <option value="Bank">Bank Transfer</option>

                            <option value="Crypto">Crypto Wallet</option>

                        </select>

                    </div>


                    <!-- BANK DETAILS -->

                    <div class="form-group" id="bankDetails">

                        <label for="details">Bank Account Details</label>

                        <textarea
                            id="details"
                            name="details"
                            placeholder="Enter your bank name, account number and account name"
                            maxlength="1000"></textarea>

                    </div>


                    <!-- CRYPTO WALLET SELECTION -->

                    <div class="form-group" id="cryptoDetails" style="display:none;">

                        <label for="wallet_id">Select Saved Crypto Wallet</label>

                        <select name="wallet_id" id="wallet_id">

                            <option value="">Select a saved wallet</option>

                            <?php foreach ($wallets as $wallet): ?>

                                <option value="<?php echo (int)$wallet['id']; ?>">

                                    <?php
                                    echo escape(
                                        $wallet['currency'] . " | " .
                                            $wallet['network'] . " | " .
                                            $wallet['wallet_provider'] . " | " .
                                            substr($wallet['wallet_address'], 0, 12) . "..."
                                    );
                                    ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <?php if (empty($wallets)): ?>

                            <small class="field-hint">
                                You have not added a crypto wallet yet.
                                <a href="wallet.php">Add a wallet here.</a>
                            </small>

                        <?php else: ?>

                            <small class="field-hint">
                                Select the destination wallet you want to receive your withdrawal.
                            </small>

                        <?php endif; ?>

                    </div>


                    <div class="form-group">

                        <label for="withdraw_pin">Withdrawal PIN</label>

                        <input
                            type="password"
                            id="withdraw_pin"
                            name="withdraw_pin"
                            placeholder="Enter your 4-digit PIN"
                            maxlength="4"
                            inputmode="numeric"
                            pattern="[0-9]{4}"
                            autocomplete="off"
                            required>

                    </div>


                    <button
                        type="submit"
                        name="withdraw"
                        class="withdraw-btn">
                        Submit Withdrawal Request
                    </button>

                </form>

            </div>

        <?php endif; ?>


        <a href="dashboard.php" class="back-link">
            ← Back to Dashboard
        </a>

    </div>

    <script>
        const methodSelect = document.getElementById("method");

        const bankDetails = document.getElementById("bankDetails");

        const cryptoDetails = document.getElementById("cryptoDetails");

        const bankInput = document.getElementById("details");

        const walletSelect = document.getElementById("wallet_id");


        function updateWithdrawalFields() {

            if (methodSelect.value === "Crypto") {

                bankDetails.style.display = "none";

                cryptoDetails.style.display = "block";

                bankInput.required = false;

                walletSelect.required = true;

            } else if (methodSelect.value === "Bank") {

                bankDetails.style.display = "block";

                cryptoDetails.style.display = "none";

                bankInput.required = true;

                walletSelect.required = false;

            } else {

                bankDetails.style.display = "none";

                cryptoDetails.style.display = "none";

                bankInput.required = false;

                walletSelect.required = false;

            }

        }

        methodSelect.addEventListener("change", updateWithdrawalFields);

        updateWithdrawalFields();
    </script>

</body>

</html>