<?php
session_start();
require_once "config.php";

/* ==============================
   USER AUTHENTICATION
============================== */

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$error = "";
$success = "";

/* ==============================
   HTML ESCAPING
============================== */

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* ==============================
   CSRF TOKEN
============================== */

if (empty($_SESSION['wallet_csrf_token'])) {
    $_SESSION['wallet_csrf_token'] = bin2hex(random_bytes(32));
}

/* ==============================
   HANDLE WALLET SUBMISSION
============================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['wallet_csrf_token'], $token)
    ) {

        $error = "Invalid request. Please refresh the page.";

    } else {

        $action = $_POST['action'] ?? '';

        /* ==============================
           ADD NEW WALLET
        ============================== */

        if ($action === 'add') {

            $currency = $_POST['currency'] ?? '';
            $network = $_POST['network'] ?? '';
            $provider = $_POST['provider'] ?? '';
            $address = trim($_POST['wallet_address'] ?? '');

            $validOptions = [
                'USDT' => ['TRC20', 'ERC20'],
                'BTC' => ['Bitcoin']
            ];

            $validProviders = [
                'Personal Wallet',
                'Bybit',
                'Bitget'
            ];

            if (
                !isset($validOptions[$currency]) ||
                !in_array($network, $validOptions[$currency], true) ||
                !in_array($provider, $validProviders, true)
            ) {

                $error = "Invalid cryptocurrency, network or provider.";

            } elseif ($currency === 'BTC' && $provider !== 'Personal Wallet') {

                $error = "For now, Bitcoin wallets can only use Personal Wallet.";

            } elseif ($address === '') {

                $error = "Please enter your wallet address.";

            } elseif (strlen($address) > 255) {

                $error = "Wallet address is too long.";

            } elseif (preg_match('/\s/', $address)) {

                $error = "Wallet address cannot contain spaces.";

            } else {

                // Check for an existing identical wallet
                $check = mysqli_prepare(
                    $conn,
                    "SELECT id FROM user_wallets
                     WHERE user_id = ?
                     AND currency = ?
                     AND network = ?
                     AND wallet_address = ?"
                );

                mysqli_stmt_bind_param(
                    $check,
                    "isss",
                    $user_id,
                    $currency,
                    $network,
                    $address
                );

                mysqli_stmt_execute($check);

                $duplicate = mysqli_stmt_get_result($check);

                if (mysqli_num_rows($duplicate) > 0) {

                    $error = "This wallet address has already been added.";

                } else {

                    $stmt = mysqli_prepare(
                        $conn,
                        "INSERT INTO user_wallets
                        (
                            user_id,
                            currency,
                            network,
                            wallet_provider,
                            wallet_address,
                            status
                        )
                        VALUES (?, ?, ?, ?, ?, 'Pending')"
                    );

                    if ($stmt) {

                        mysqli_stmt_bind_param(
                            $stmt,
                            "issss",
                            $user_id,
                            $currency,
                            $network,
                            $provider,
                            $address
                        );

                        if (mysqli_stmt_execute($stmt)) {

                            $success = "Withdrawal wallet added successfully.";

                            $_SESSION['wallet_csrf_token'] =
                                bin2hex(random_bytes(32));

                        } else {

                            error_log(mysqli_stmt_error($stmt));

                            $error = "Unable to save wallet. Please try again.";
                        }

                        mysqli_stmt_close($stmt);

                    } else {

                        $error = "Unable to prepare wallet request.";
                    }
                }

                mysqli_stmt_close($check);
            }

        }

        /* ==============================
           DELETE WALLET
        ============================== */

        elseif ($action === 'delete') {

            $wallet_id = filter_input(
                INPUT_POST,
                'wallet_id',
                FILTER_VALIDATE_INT
            );

            if (!$wallet_id) {

                $error = "Invalid wallet selected.";

            } else {

                $stmt = mysqli_prepare(
                    $conn,
                    "DELETE FROM user_wallets
                     WHERE id = ?
                     AND user_id = ?"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "ii",
                    $wallet_id,
                    $user_id
                );

                if (mysqli_stmt_execute($stmt)) {

                    if (mysqli_stmt_affected_rows($stmt) === 1) {
                        $success = "Wallet deleted successfully.";
                    } else {
                        $error = "Wallet not found.";
                    }

                    $_SESSION['wallet_csrf_token'] =
                        bin2hex(random_bytes(32));

                } else {

                    $error = "Unable to delete wallet.";
                }

                mysqli_stmt_close($stmt);
            }
        }
    }
}

/* ==============================
   FETCH USER WALLETS
============================== */

$stmt = mysqli_prepare(
    $conn,
    "SELECT * FROM user_wallets
     WHERE user_id = ?
     ORDER BY id DESC"
);

mysqli_stmt_bind_param($stmt, "i", $user_id);

mysqli_stmt_execute($stmt);

$wallets = mysqli_stmt_get_result($stmt);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Withdrawal Wallets | InvestPro</title>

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

.container {
    max-width: 900px;
    margin: 40px auto;
    padding: 20px;
}

.header {
    margin-bottom: 25px;
}

.header h2 {
    color: #063154;
    margin-bottom: 8px;
}

.header p {
    color: #718096;
    font-size: 14px;
    line-height: 1.6;
}

.card {
    background: white;
    padding: 28px;
    border-radius: 12px;
    box-shadow: 0 3px 15px rgba(0,0,0,0.04);
    margin-bottom: 25px;
}

.card h3 {
    color: #063154;
    margin-bottom: 22px;
}

.form-group {
    margin-bottom: 18px;
}

label {
    display: block;
    font-size: 13px;
    font-weight: bold;
    color: #063154;
    margin-bottom: 9px;
}

input, select {
    width: 100%;
    padding: 13px;
    border: 1px solid #dce3e9;
    border-radius: 7px;
    outline: none;
    font-size: 14px;
    background: white;
}

input:focus, select:focus {
    border-color: #2F9094;
}

.btn {
    border: none;
    padding: 12px 18px;
    border-radius: 7px;
    color: white;
    font-weight: bold;
    cursor: pointer;
}

.add-btn {
    background: #2F9094;
    width: 100%;
}

.add-btn:hover {
    background: #24777b;
}

.delete-btn {
    background: #d9534f;
    font-size: 12px;
}

.delete-btn:hover {
    background: #bd3434;
}

.alert {
    padding: 13px;
    border-radius: 7px;
    margin-bottom: 18px;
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

.wallet-item {
    border: 1px solid #e2e8f0;
    padding: 20px;
    border-radius: 9px;
    margin-bottom: 15px;
}

.wallet-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 15px;
}

.wallet-top h4 {
    color: #063154;
}

.wallet-details {
    font-size: 13px;
    line-height: 1.9;
    color: #64748b;
    overflow-wrap: anywhere;
}

.wallet-address {
    color: #063154;
    font-weight: bold;
}

.badge {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.pending {
    background: #fff4dc;
    color: #a36b00;
}

.verified {
    background: #e4f7ec;
    color: #16834b;
}

.rejected {
    background: #fde9e9;
    color: #bd3434;
}

.empty {
    text-align: center;
    color: #718096;
    padding: 25px;
}

.warning {
    background: #fff8e6;
    color: #8a6400;
    padding: 14px;
    border-radius: 7px;
    font-size: 12px;
    line-height: 1.7;
    margin-bottom: 20px;
}

.back-link {
    display: inline-block;
    color: #2F9094;
    text-decoration: none;
    margin-top: 15px;
}

@media(max-width: 600px) {

    .container {
        margin: 15px auto;
    }

    .card {
        padding: 20px;
    }

    .wallet-top {
        align-items: flex-start;
        flex-direction: column;
    }
}

</style>

</head>

<body>

<div class="container">

    <div class="header">

        <h2>My Withdrawal Wallets</h2>

        <p>
            Manage the cryptocurrency addresses where you want to receive
            withdrawals from InvestPro.
        </p>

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

    <!-- ADD WALLET -->

    <div class="card">

        <h3>Add New Withdrawal Wallet</h3>

        <div class="warning">
            Always confirm that the selected network matches your receiving
            wallet. Cryptocurrency transfers sent to an incorrect network
            or address may be permanently lost. Never share your private key
            or recovery phrase.
        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo e($_SESSION['wallet_csrf_token']); ?>"
            >

            <input type="hidden" name="action" value="add">

            <div class="form-group">

                <label>Cryptocurrency</label>

                <select name="currency" id="currency" required>

                    <option value="">Select cryptocurrency</option>

                    <option value="USDT">USDT</option>

                    <option value="BTC">Bitcoin (BTC)</option>

                </select>

            </div>

            <div class="form-group">

                <label>Network</label>

                <select name="network" id="network" required>

                    <option value="">Select network</option>

                </select>

            </div>

            <div class="form-group">

                <label>Wallet Provider</label>

                <select name="provider" id="provider" required>

                    <option value="Personal Wallet">Personal Wallet</option>

                    <option value="Bybit">Bybit</option>

                    <option value="Bitget">Bitget</option>

                </select>

            </div>

            <div class="form-group">

                <label>Wallet Address</label>

                <input
                    type="text"
                    name="wallet_address"
                    placeholder="Enter your wallet address"
                    maxlength="255"
                    autocomplete="off"
                    spellcheck="false"
                    required
                >

            </div>

            <button type="submit" class="btn add-btn">
                Save Withdrawal Wallet
            </button>

        </form>

    </div>

    <!-- SAVED WALLETS -->

    <div class="card">

        <h3>My Saved Wallets</h3>

        <?php if (mysqli_num_rows($wallets) > 0): ?>

            <?php while ($wallet = mysqli_fetch_assoc($wallets)): ?>

                <?php
                    $status = strtolower($wallet['status'] ?? 'pending');

                    $badge = in_array(
                        $status,
                        ['pending', 'verified', 'rejected'],
                        true
                    ) ? $status : 'pending';
                ?>

                <div class="wallet-item">

                    <div class="wallet-top">

                        <h4>
                            <?php echo e($wallet['currency']); ?>
                            (<?php echo e($wallet['network']); ?>)
                        </h4>

                        <span class="badge <?php echo e($badge); ?>">
                            <?php echo e($wallet['status']); ?>
                        </span>

                    </div>

                    <div class="wallet-details">

                        <p>
                            <strong>Provider:</strong>
                            <?php echo e($wallet['wallet_provider']); ?>
                        </p>

                        <p>
                            <strong>Network:</strong>
                            <?php echo e($wallet['network']); ?>
                        </p>

                        <p>
                            <strong>Address:</strong>
                        </p>

                        <p class="wallet-address">
                            <?php echo e($wallet['wallet_address']); ?>
                        </p>

                        <p>
                            <strong>Added:</strong>
                            <?php echo e($wallet['created_at']); ?>
                        </p>

                    </div>

                    <br>

                    <form method="POST"
                          onsubmit="return confirm('Are you sure you want to delete this wallet?');">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?php echo e($_SESSION['wallet_csrf_token']); ?>"
                        >

                        <input type="hidden" name="action" value="delete">

                        <input
                            type="hidden"
                            name="wallet_id"
                            value="<?php echo (int)$wallet['id']; ?>"
                        >

                        <button type="submit" class="btn delete-btn">
                            Delete Wallet
                        </button>

                    </form>

                </div>

            <?php endwhile; ?>

        <?php else: ?>

            <div class="empty">
                You have not added any withdrawal wallets yet.
            </div>

        <?php endif; ?>

    </div>

    <a href="dashboard.php" class="back-link">
        ← Back to Dashboard
    </a>

</div>

<script>

// CRYPTOCURRENCY NETWORK SELECTION

const currency = document.getElementById("currency");
const network = document.getElementById("network");
const provider = document.getElementById("provider");

function updateWalletOptions() {

    network.innerHTML = '<option value="">Select network</option>';

    if (currency.value === "USDT") {

        network.innerHTML += `
            <option value="TRC20">TRC20</option>
            <option value="ERC20">ERC20</option>
        `;

        provider.disabled = false;

        provider.querySelector('option[value="Bybit"]').disabled = false;
        provider.querySelector('option[value="Bitget"]').disabled = false;

    } else if (currency.value === "BTC") {

        network.innerHTML += `
            <option value="Bitcoin">Bitcoin Network</option>
        `;

        provider.value = "Personal Wallet";

        provider.querySelector('option[value="Bybit"]').disabled = true;
        provider.querySelector('option[value="Bitget"]').disabled = true;

    }

}

currency.addEventListener("change", updateWalletOptions);

</script>

</body>
</html>