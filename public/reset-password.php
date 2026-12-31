<?php

session_start();

require_once __DIR__ . '/config.php';

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "";
$passwordReset = false;

// Get token from URL or submitted form
$token = trim($_POST['token'] ?? $_GET['token'] ?? '');

$validToken = false;
$userId = null;

// Validate token format
if (preg_match('/^[a-f0-9]{64}$/', $token)) {

    $tokenHash = hash('sha256', $token);

    $currentTime = date('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "SELECT user_id
         FROM password_resets
         WHERE token_hash = ?
         AND expires_at > ?
         LIMIT 1"
    );

    $stmt->bind_param("ss", $tokenHash, $currentTime);
    $stmt->execute();

    $result = $stmt->get_result();
    $resetRecord = $result->fetch_assoc();

    $stmt->close();

    if ($resetRecord) {
        $validToken = true;
        $userId = (int) $resetRecord['user_id'];
    }
}

// Handle password submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Verify CSRF token
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {

        $message = "Your request could not be verified. Please refresh the page.";
        $messageType = "error";

    } elseif (!$validToken) {

        $message = "This password reset link is invalid or has expired. Please request another link.";
        $messageType = "error";

    } else {

        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (strlen($password) < 8) {

            $message = "Your password must contain at least 8 characters.";
            $messageType = "error";

        } elseif ($password !== $confirmPassword) {

            $message = "Your passwords do not match.";
            $messageType = "error";

        } else {

            // Hash the new password
            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            try {

                $conn->begin_transaction();

                // Update user's password
                $updateStmt = $conn->prepare(
                    "UPDATE users SET password = ? WHERE id = ?"
                );

                $updateStmt->bind_param(
                    "si",
                    $hashedPassword,
                    $userId
                );

                $updateStmt->execute();

                if ($updateStmt->affected_rows !== 1) {
                    throw new Exception("Password update failed.");
                }

                $updateStmt->close();

                // Delete all reset tokens belonging to the user
                $deleteStmt = $conn->prepare(
                    "DELETE FROM password_resets WHERE user_id = ?"
                );

                $deleteStmt->bind_param("i", $userId);
                $deleteStmt->execute();
                $deleteStmt->close();

                $conn->commit();

                $passwordReset = true;

                // Prevent the form from being submitted again
                $validToken = false;

                // Generate a new CSRF token
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            } catch (Throwable $e) {

                $conn->rollback();

                error_log(
                    "InvestPro password reset error: " . $e->getMessage()
                );

                $message = "Something went wrong. Please try again.";
                $messageType = "error";
            }
        }
    }
}

// Display invalid-link message
if (!$validToken && !$passwordReset && empty($message)) {

    $message = "This password reset link is invalid or has expired. Please request a new one.";
    $messageType = "error";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reset Password | InvestPro</title>

    <link rel="stylesheet" href="login.css">

</head>

<body>

    <div class="login-container">

        <div class="login-box">

            <div class="logo">

                <div class="logo-icon">I</div>

                <h2>Invest<span>Pro</span></h2>

            </div>

            <?php if ($passwordReset): ?>

                <div class="welcome-text">

                    <h1>Password Reset Successful!</h1>

                    <p>
                        Your password has been changed successfully.
                        You can now log in using your new password.
                    </p>

                </div>

                <div class="success-box">

                    <p>Your account password has been updated.</p>

                </div>

                <button
                    type="button"
                    onclick="window.location.href='login.php'">

                    Continue to Login

                </button>

            <?php elseif (!$validToken): ?>

                <div class="welcome-text">

                    <h1>Reset Link Expired</h1>

                    <p>
                        Your password reset link is invalid or has expired.
                    </p>

                </div>

                <div class="error-box">

                    <p>
                        <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
                    </p>

                </div>

                <button
                    type="button"
                    onclick="window.location.href='forgot-password.php'">

                    Request New Reset Link

                </button>

            <?php else: ?>

                <div class="welcome-text">

                    <h1>Create New Password</h1>

                    <p>
                        Choose a strong password for your InvestPro account.
                        Your new password must contain at least 8 characters.
                    </p>

                </div>

                <?php if (!empty($message)): ?>

                    <div class="error-box">

                        <p>
                            <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
                        </p>

                    </div>

                <?php endif; ?>

                <form method="POST" action="">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                    >

                    <input
                        type="hidden"
                        name="token"
                        value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <div class="form-group">

                        <label for="password">New Password</label>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your new password"
                            minlength="8"
                            autocomplete="new-password"
                            required
                        >

                    </div>

                    <div class="form-group">

                        <label for="confirm_password">Confirm New Password</label>

                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            placeholder="Confirm your new password"
                            minlength="8"
                            autocomplete="new-password"
                            required
                        >

                    </div>

                    <button type="submit">
                        Reset Password
                    </button>

                </form>

            <?php endif; ?>

            <div class="bottom-links">

                <a href="login.php">
                    &larr; Back to Login
                </a>

            </div>

        </div>

        <div class="login-footer">

            &copy; <?= date('Y') ?> InvestPro. All rights reserved.

        </div>

    </div>

</body>

</html>
