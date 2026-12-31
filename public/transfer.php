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

if (empty($_SESSION['transfer_csrf_token'])) {
    $_SESSION['transfer_csrf_token'] = bin2hex(random_bytes(32));
}

/* =========================
   HELPER FUNCTION
========================= */

function escape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* =========================
   FETCH SENDER DETAILS
========================= */

$user_stmt = mysqli_prepare(
    $conn,
    "SELECT username, balance, withdraw_pin, status
     FROM users
     WHERE id = ?"
);

mysqli_stmt_bind_param($user_stmt, "i", $user_id);
mysqli_stmt_execute($user_stmt);

$user_result = mysqli_stmt_get_result($user_stmt);
$sender = mysqli_fetch_assoc($user_result);

mysqli_stmt_close($user_stmt);

if (!$sender || $sender['status'] !== 'Active') {
    session_unset();
    session_destroy();

    header("Location: login.php");
    exit();
}

$wallet_balance = (float)$sender['balance'];

/* =========================
   HANDLE TRANSFER
========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['transfer'])) {

    $amount = filter_var(
        $_POST['amount'] ?? '',
        FILTER_VALIDATE_FLOAT
    );

    $receiver_username = trim($_POST['receiver'] ?? '');

    $entered_pin = $_POST['transaction_pin'] ?? '';

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($csrf_token) ||
        !hash_equals($_SESSION['transfer_csrf_token'], $csrf_token)
    ) {

        $error = "Invalid request. Please refresh the page and try again.";
    } elseif (
        empty($sender['withdraw_pin']) ||
        !password_verify($entered_pin, $sender['withdraw_pin'])
    ) {

        $error = "Incorrect or missing transaction PIN.";
    } elseif (
        $amount === false ||
        $amount < 50 ||
        $amount > 50000
    ) {

        $error = "Transfer amount must be between $50 and $50,000.";
    } elseif ($receiver_username === '') {

        $error = "Please enter the receiver's username.";
    } elseif (strlen($receiver_username) > 100) {

        $error = "Invalid receiver username.";
    } elseif ($amount > $wallet_balance) {

        $error = "Insufficient wallet balance.";
    } else {

        /* =========================
           FIND RECEIVER
        ========================= */

        $receiver_stmt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM users
             WHERE username = ?
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $receiver_stmt,
            "s",
            $receiver_username
        );

        mysqli_stmt_execute($receiver_stmt);

        $receiver_result = mysqli_stmt_get_result($receiver_stmt);

        $receiver = mysqli_fetch_assoc($receiver_result);

        mysqli_stmt_close($receiver_stmt);

        if (!$receiver) {

            $error = "Receiver account was not found.";
        } else {

            $receiver_id = (int)$receiver['id'];

            if ($receiver_id === (int)$user_id) {

                $error = "You cannot transfer money to your own account.";
            } else {

                /* =========================
                   START DATABASE TRANSACTION
                ========================= */

                mysqli_begin_transaction($conn);

                try {

                    /*
                     * Lock both accounts in ID order.
                     * This helps prevent simultaneous balance changes.
                     */

                    $lock = mysqli_prepare(
                        $conn,
                        "SELECT id, balance, status
                         FROM users
                         WHERE id IN (?, ?)
                         ORDER BY id
                         FOR UPDATE"
                    );

                    if (!$lock) {
                        throw new Exception("Unable to verify accounts.");
                    }

                    mysqli_stmt_bind_param(
                        $lock,
                        "ii",
                        $user_id,
                        $receiver_id
                    );

                    mysqli_stmt_execute($lock);

                    $lock_result = mysqli_stmt_get_result($lock);

                    $accounts = [];

                    while ($row = mysqli_fetch_assoc($lock_result)) {
                        $accounts[(int)$row['id']] = $row;
                    }

                    mysqli_stmt_close($lock);

                    if (
                        !isset($accounts[(int)$user_id]) ||
                        !isset($accounts[$receiver_id])
                    ) {
                        throw new Exception("One of the accounts could not be found.");
                    }

                    $locked_sender = $accounts[(int)$user_id];
                    $locked_receiver = $accounts[$receiver_id];

                    /*
                     * Check account status again.
                     */

                    if ($locked_sender['status'] !== 'Active') {
                        throw new Exception("Your account is not active.");
                    }

                    if ($locked_receiver['status'] !== 'Active') {
                        throw new Exception("The receiver's account is not active.");
                    }

                    /*
                     * Check balance again using the locked balance.
                     */

                    $current_balance = (float)$locked_sender['balance'];

                    if ($amount > $current_balance) {
                        throw new Exception("Insufficient wallet balance.");
                    }

                    /*
                     * Deduct money from sender.
                     */

                    $debit = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET balance = balance - ?
                         WHERE id = ?
                         AND balance >= ?"
                    );

                    if (!$debit) {
                        throw new Exception("Unable to debit sender account.");
                    }

                    mysqli_stmt_bind_param(
                        $debit,
                        "did",
                        $amount,
                        $user_id,
                        $amount
                    );

                    if (
                        !mysqli_stmt_execute($debit) ||
                        mysqli_stmt_affected_rows($debit) !== 1
                    ) {
                        throw new Exception("Unable to deduct transfer amount.");
                    }

                    mysqli_stmt_close($debit);

                    /*
                     * Credit receiver.
                     */

                    $credit = mysqli_prepare(
                        $conn,
                        "UPDATE users
                         SET balance = balance + ?
                         WHERE id = ?
                         AND status = 'Active'"
                    );

                    if (!$credit) {
                        throw new Exception("Unable to credit receiver account.");
                    }

                    mysqli_stmt_bind_param(
                        $credit,
                        "di",
                        $amount,
                        $receiver_id
                    );

                    if (
                        !mysqli_stmt_execute($credit) ||
                        mysqli_stmt_affected_rows($credit) !== 1
                    ) {
                        throw new Exception("Unable to credit receiver account.");
                    }

                    mysqli_stmt_close($credit);

                    /*
                     * Record transfer.
                     */

                    $record = mysqli_prepare(
                        $conn,
                        "INSERT INTO transfers
                         (sender_id, receiver_id, amount, status)
                         VALUES (?, ?, ?, 'Completed')"
                    );

                    if (!$record) {
                        throw new Exception("Unable to record transfer.");
                    }

                    mysqli_stmt_bind_param(
                        $record,
                        "iid",
                        $user_id,
                        $receiver_id,
                        $amount
                    );

                    if (!mysqli_stmt_execute($record)) {
                        throw new Exception("Unable to save transfer record.");
                    }

                    mysqli_stmt_close($record);

                    /*
                     * Complete all operations together.
                     */

                    mysqli_commit($conn);

                    $success = "Transfer of $" . number_format($amount, 2) .
                        " to " . $receiver_username . " was successful.";

                    $_SESSION['transfer_csrf_token'] = bin2hex(random_bytes(32));
                } catch (Throwable $e) {

                    mysqli_rollback($conn);

                    error_log("Transfer error: " . $e->getMessage());

                    $error = "Transfer could not be completed. Please try again.";
                }
            }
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

    <title>Transfer Funds | InvestPro</title>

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
            margin-bottom: 22px;
            box-shadow: 0 8px 25px rgba(6, 49, 84, 0.15);
        }

        .balance-card p {
            font-size: 14px;
            color: #D6E7F1;
            margin-bottom: 10px;
        }

        .balance-card h2 {
            font-size: 34px;
            margin-bottom: 8px;
        }

        .balance-card small {
            color: #D6E7F1;
            font-size: 12px;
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

        input {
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

        input:focus {
            border-color: #2F9094;
            box-shadow: 0 0 0 3px rgba(47, 144, 148, 0.12);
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

        .transfer-btn {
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

        .transfer-btn:hover {
            background: #063154;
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

            <h1>Send Money</h1>

            <p>Transfer funds directly to another InvestPro user.</p>

        </div>


        <div class="balance-card">

            <p>Available Wallet Balance</p>

            <h2>
                $<?php echo number_format($wallet_balance, 2); ?>
            </h2>

            <small>
                Transfer directly from your available wallet balance.
            </small>

        </div>


        <div class="info-card">

            <strong>Transfer Information</strong>

            <p>
                Minimum transfer: $50.
                Maximum transfer: $50,000.
            </p>

            <p>
                Transfers are processed immediately.
                Please confirm the receiver's username before sending money.
            </p>

        </div>


        <div class="form-card">

            <h2>Transfer Details</h2>

            <p class="form-subtitle">
                Enter the receiver's username and the amount you want to send.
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
                    value="<?php echo escape($_SESSION['transfer_csrf_token']); ?>">


                <div class="form-group">

                    <label for="receiver">Receiver Username</label>

                    <input
                        type="text"
                        id="receiver"
                        name="receiver"
                        placeholder="Enter receiver's username"
                        maxlength="100"
                        required>

                    <small class="field-hint">
                        Enter the exact username of the person receiving the money.
                    </small>

                </div>


                <div class="form-group">

                    <label for="amount">Transfer Amount ($)</label>

                    <input
                        type="number"
                        id="amount"
                        name="amount"
                        placeholder="Enter amount ($50 - $50,000)"
                        min="50"
                        max="50000"
                        step="0.01"
                        required>

                    <small class="field-hint">
                        Minimum $10 and maximum $200.
                    </small>

                </div>


                <div class="form-group">

                    <label for="transaction_pin">Transaction PIN</label>

                    <input
                        type="password"
                        id="transaction_pin"
                        name="transaction_pin"
                        placeholder="Enter your 4-digit PIN"
                        maxlength="4"
                        pattern="[0-9]{4}"
                        inputmode="numeric"
                        autocomplete="off"
                        required>

                </div>


                <button
                    type="submit"
                    name="transfer"
                    class="transfer-btn">
                    Send Money
                </button>

            </form>

        </div>


        <a href="dashboard.php" class="back-link">
            ← Back to Dashboard
        </a>

    </div>

</body>

</html>