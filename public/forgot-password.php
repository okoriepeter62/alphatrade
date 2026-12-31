<?php

session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../includes/mailer.php';

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Verify CSRF token
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $message = "Your request could not be verified. Please refresh and try again.";
        $messageType = "error";

    } else {

        $email = trim($_POST['email'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";
            $messageType = "error";

        } else {

            $message = "If an account exists with that email address, a password reset link will be sent shortly.";
            $messageType = "success";

            $stmt = $conn->prepare(
                "SELECT id, username, email FROM users WHERE email = ? LIMIT 1"
            );

            $stmt->bind_param("s", $email);
            $stmt->execute();

            $result = $stmt->get_result();
            $user = $result->fetch_assoc();

            $stmt->close();

            if ($user) {

                // Generate secure reset token
                $token = bin2hex(random_bytes(32));

                // Hash token before storing it
                $tokenHash = hash('sha256', $token);

                // Token expires after one hour
                $expiresAt = date('Y-m-d H:i:s', time() + 3600);

                // Delete previous reset tokens
                $deleteStmt = $conn->prepare(
                    "DELETE FROM password_resets WHERE user_id = ?"
                );

                $deleteStmt->bind_param("i", $user['id']);
                $deleteStmt->execute();
                $deleteStmt->close();

                // Store new reset token
                $insertStmt = $conn->prepare(
                    "INSERT INTO password_resets (user_id, token_hash, expires_at)
                     VALUES (?, ?, ?)"
                );

                $insertStmt->bind_param(
                    "iss",
                    $user['id'],
                    $tokenHash,
                    $expiresAt
                );

                if ($insertStmt->execute()) {

                    $mailConfig = require __DIR__ . '/../includes/mail-config.php';

                    $resetLink = rtrim(
                        $mailConfig['reset_base_url'],
                        '/'
                    ) . '/reset-password.php?token=' . urlencode($token);

                    $safeUsername = htmlspecialchars(
                        $user['username'],
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $htmlBody = "
                        <div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:30px;border:1px solid #e5e7eb;border-radius:12px;'>
                            <h2 style='color:#063154;'>InvestPro</h2>

                            <h3 style='color:#063154;'>Password Reset Request</h3>

                            <p>Hello {$safeUsername},</p>

                            <p>We received a request to reset your InvestPro account password.</p>

                            <p>Click the button below to create a new password:</p>

                            <p style='text-align:center;margin:30px 0;'>
                                <a href='{$resetLink}'
                                   style='background:#063154;color:white;padding:14px 25px;text-decoration:none;border-radius:7px;display:inline-block;'>
                                    Reset My Password
                                </a>
                            </p>

                            <p>This link expires in one hour.</p>

                            <p>If you did not request this change, you can safely ignore this email.</p>

                            <hr style='border:none;border-top:1px solid #eee;margin:25px 0;'>

                            <p style='color:#777;font-size:12px;'>InvestPro Support</p>
                        </div>
                    ";

                    $plainBody = "
Hello {$user['username']},

We received a request to reset your InvestPro password.

Use this link to reset your password:

{$resetLink}

This link expires in one hour.

If you did not request this change, ignore this email.

InvestPro Support
                    ";

                    $sent = sendInvestProEmail(
                        $user['email'],
                        'Reset Your InvestPro Password',
                        $htmlBody,
                        $plainBody
                    );

                    if (!$sent) {

                        $removeStmt = $conn->prepare(
                            "DELETE FROM password_resets WHERE token_hash = ?"
                        );

                        $removeStmt->bind_param("s", $tokenHash);
                        $removeStmt->execute();
                        $removeStmt->close();

                        error_log("InvestPro: Password reset email failed.");
                    }

                } else {

                    error_log("InvestPro: Could not save password reset token.");
                }

                $insertStmt->close();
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

    <title>Forgot Password | InvestPro</title>

    <link rel="stylesheet" href="login.css">

</head>

<body>

    <div class="login-container">

        <div class="login-box">

            <div class="logo">

                <div class="logo-icon">I</div>

                <h2>Invest<span>Pro</span></h2>

            </div>

            <div class="welcome-text">

                <h1>Forgot Password?</h1>

                <p>
                    Don't worry. Enter the email address associated
                    with your account and we'll send you a link to
                    reset your password.
                </p>

            </div>

            <?php if (!empty($message)): ?>

                <div class="<?= $messageType === 'success' ? 'success-box' : 'error-box' ?>">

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

                <div class="form-group">

                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your registered email"
                        autocomplete="email"
                        required
                    >

                </div>

                <button type="submit">
                    Send Reset Link
                </button>

            </form>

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