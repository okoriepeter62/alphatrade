<?php
session_start();
require_once "config.php";

$errors = [];

// Redirect logged-in users
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit();
}

// Generate CSRF token
if (empty($_SESSION['signup_csrf'])) {
    $_SESSION['signup_csrf'] = bin2hex(random_bytes(32));
}

// Handle signup
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['signup'])) {

    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $repassword = $_POST['repassword'] ?? '';
    $referral = trim($_POST['referral'] ?? '');
    $csrf_token = $_POST['csrf_token'] ?? '';

    // Validate CSRF token
    if (
        empty($csrf_token) ||
        !hash_equals($_SESSION['signup_csrf'], $csrf_token)
    ) {
        $errors[] = "Invalid request. Please refresh the page and try again.";
    }

    // Validate required fields
    if (
        empty($username) ||
        empty($email) ||
        empty($password) ||
        empty($repassword)
    ) {
        $errors[] = "All required fields must be filled.";
    }

    // Validate email
    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    // Validate password length
    if (!empty($password) && strlen($password) < 6) {
        $errors[] = "Password must be at least 6 characters.";
    }

    // Confirm passwords
    if ($password !== $repassword) {
        $errors[] = "Passwords do not match.";
    }

    // Check if username or email already exists
    if (empty($errors)) {

        $check = mysqli_prepare(
            $conn,
            "SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1"
        );

        if (!$check) {

            error_log("Signup duplicate check preparation failed.");
            $errors[] = "Something went wrong. Please try again.";

        } else {

            mysqli_stmt_bind_param($check, "ss", $username, $email);
            mysqli_stmt_execute($check);

            $result = mysqli_stmt_get_result($check);

            if ($result && mysqli_num_rows($result) > 0) {
                $errors[] = "Username or email already exists.";
            }

            mysqli_stmt_close($check);
        }
    }

    // Register user
    if (empty($errors)) {

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        // Generate a unique six-character referral code
        do {

            $referral_code = strtoupper(bin2hex(random_bytes(3)));

            $codeCheck = mysqli_prepare(
                $conn,
                "SELECT id FROM users WHERE referral_code = ? LIMIT 1"
            );

            if (!$codeCheck) {
                error_log("Referral code check preparation failed.");
                $errors[] = "Something went wrong. Please try again.";
                break;
            }

            mysqli_stmt_bind_param($codeCheck, "s", $referral_code);
            mysqli_stmt_execute($codeCheck);

            $codeResult = mysqli_stmt_get_result($codeCheck);
            $codeExists = $codeResult && mysqli_num_rows($codeResult) > 0;

            mysqli_stmt_close($codeCheck);

        } while ($codeExists);

        // Insert user if no errors
        if (empty($errors)) {

            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO users
                (username, email, password, referral_code, referred_by)
                VALUES (?, ?, ?, ?, ?)"
            );

            if (!$stmt) {

                error_log("User registration preparation failed.");
                $errors[] = "Registration failed. Please try again.";

            } else {

                mysqli_stmt_bind_param(
                    $stmt,
                    "sssss",
                    $username,
                    $email,
                    $hashedPassword,
                    $referral_code,
                    $referral
                );

                if (mysqli_stmt_execute($stmt)) {

                    mysqli_stmt_close($stmt);

                    // Clear signup CSRF token
                    unset($_SESSION['signup_csrf']);

                    // Redirect to login
                    header("Location: login.php");
                    exit();

                } else {

                    error_log("User registration execution failed.");

                    $errors[] = "Registration failed. Please try again.";

                    mysqli_stmt_close($stmt);
                }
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

    <meta name="theme-color" content="#063154">

    <title>Create Account | InvestPro</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #063154;
            --secondary: #2F9094;
            --white: #FFFFFF;
            --text: #253746;
            --muted: #788895;
            --border: #DFE7EC;
            --danger: #C62828;
        }

        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 30px 20px;
            font-family: Arial, Helvetica, sans-serif;

            background:
                radial-gradient(circle at top right, rgba(47,144,148,0.18), transparent 35%),
                linear-gradient(135deg, #063154, #0B4568);
        }

        .signup-container {
            width: 100%;
            max-width: 480px;
        }

        /* BRAND */

        .brand {
            text-align: center;
            margin-bottom: 25px;
            color: var(--white);
        }

        .brand-icon {
            width: 65px;
            height: 65px;
            margin: 0 auto 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--secondary);
            border-radius: 18px;
            font-size: 28px;
            font-weight: bold;
            color: white;
        }

        .brand h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .brand p {
            color: rgba(255,255,255,0.75);
            font-size: 14px;
        }

        /* SIGNUP CARD */

        .signup-card {
            background: var(--white);
            padding: 38px;
            border-radius: 16px;
            box-shadow: 0 18px 50px rgba(0,0,0,0.18);
        }

        .signup-heading {
            margin-bottom: 26px;
        }

        .signup-heading h2 {
            color: var(--primary);
            font-size: 23px;
            margin-bottom: 8px;
        }

        .signup-heading p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        /* FORM */

        .form-group {
            margin-bottom: 18px;
        }

        .form-group label {
            display: block;
            margin-bottom: 9px;
            color: var(--text);
            font-size: 14px;
            font-weight: 600;
        }

        .form-group input {
            width: 100%;
            height: 48px;
            padding: 0 14px;
            border: 1px solid var(--border);
            border-radius: 8px;
            outline: none;
            font-size: 14px;
            color: var(--text);
            background: #FAFCFD;
            transition: 0.2s;
        }

        .form-group input:focus {
            border-color: var(--secondary);
            background: var(--white);
            box-shadow: 0 0 0 3px rgba(47,144,148,0.12);
        }

        /* PASSWORD */

        .input-wrapper {
            position: relative;
        }

        .password-input {
            padding-right: 75px !important;
        }

        .toggle-password {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: var(--secondary);
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }

        /* OPTIONAL REFERRAL */

        .optional-label {
            color: var(--muted);
            font-weight: normal;
            font-size: 12px;
        }

        /* BUTTON */

        .signup-button {
            width: 100%;
            height: 50px;
            margin-top: 7px;
            border: none;
            border-radius: 8px;
            background: var(--primary);
            color: var(--white);
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.25s;
        }

        .signup-button:hover {
            background: var(--secondary);
            transform: translateY(-1px);
        }

        /* ERROR */

        .error-message {
            padding: 12px;
            margin-bottom: 18px;
            border-radius: 7px;
            background: #FDECEC;
            border: 1px solid #F5C6C6;
            color: var(--danger);
            font-size: 13px;
            line-height: 1.5;
        }

        /* LOGIN LINK */

        .login-link {
            text-align: center;
            margin-top: 23px;
            color: var(--muted);
            font-size: 13px;
        }

        .login-link a {
            color: var(--secondary);
            font-weight: 600;
            text-decoration: none;
        }

        .login-link a:hover {
            text-decoration: underline;
        }

        /* SECURITY NOTE */

        .security-note {
            margin-top: 24px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
            text-align: center;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        /* BOTTOM LINK */

        .bottom-links {
            text-align: center;
            margin-top: 18px;
        }

        .bottom-links a {
            color: var(--primary);
            font-size: 13px;
            text-decoration: none;
        }

        .bottom-links a:hover {
            color: var(--secondary);
        }

        /* FOOTER */

        .footer {
            text-align: center;
            margin-top: 22px;
            color: rgba(255,255,255,0.7);
            font-size: 12px;
        }

        /* RESPONSIVE */

        @media(max-width: 480px) {

            body {
                padding: 20px 15px;
            }

            .signup-card {
                padding: 28px 21px;
            }

            .brand h1 {
                font-size: 24px;
            }

            .signup-heading h2 {
                font-size: 21px;
            }

        }

    </style>

</head>

<body>

    <div class="signup-container">

        <!-- BRAND -->

        <div class="brand">

            <div class="brand-icon">
                IP
            </div>

            <h1>InvestPro</h1>

            <p>Your Trusted Investment Platform</p>

        </div>


        <!-- SIGNUP CARD -->

        <div class="signup-card">

            <div class="signup-heading">

                <h2>Create Your Account</h2>

                <p>
                    Join InvestPro today and get started with managing
                    your investments.
                </p>

            </div>


            <!-- ERROR MESSAGES -->

            <?php foreach ($errors as $error): ?>

                <div class="error-message">
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>

            <?php endforeach; ?>


            <!-- SIGNUP FORM -->

            <form method="POST" action="" autocomplete="on">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($_SESSION['signup_csrf'], ENT_QUOTES, 'UTF-8'); ?>"
                >


                <div class="form-group">

                    <label for="username">Username</label>

                    <input
                        type="text"
                        id="username"
                        name="username"
                        placeholder="Choose a username"
                        value="<?php echo htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        autocomplete="username"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        autocomplete="email"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="password">Password</label>

                    <div class="input-wrapper">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="password-input"
                            placeholder="Create a password"
                            autocomplete="new-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('password', this)"
                        >
                            Show
                        </button>

                    </div>

                </div>


                <div class="form-group">

                    <label for="repassword">Confirm Password</label>

                    <div class="input-wrapper">

                        <input
                            type="password"
                            id="repassword"
                            name="repassword"
                            class="password-input"
                            placeholder="Repeat your password"
                            autocomplete="new-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('repassword', this)"
                        >
                            Show
                        </button>

                    </div>

                </div>


                <div class="form-group">

                    <label for="referral">
                        Referral Code
                        <span class="optional-label">(Optional)</span>
                    </label>

                    <input
                        type="text"
                        id="referral"
                        name="referral"
                        placeholder="Enter referral code if you have one"
                        value="<?php echo htmlspecialchars($_POST['referral'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                    >

                </div>


                <button
                    type="submit"
                    name="signup"
                    class="signup-button"
                >
                    Create Account
                </button>

            </form>


            <!-- LOGIN LINK -->

            <div class="login-link">

                Already have an account?

                <a href="login.php">Sign In</a>

            </div>


            <!-- SECURITY NOTE -->

            <div class="security-note">

                🔒 Your account security matters to us.

                <br>

                Join InvestPro and manage your account securely.

            </div>


            <div class="bottom-links">

                <a href="index.html">← Back to Home</a>

            </div>

        </div>


        <!-- FOOTER -->

        <div class="footer">

            &copy; <?php echo date('Y'); ?> InvestPro. All rights reserved.

        </div>

    </div>


    <script>

        function togglePassword(inputId, button) {

            const passwordInput = document.getElementById(inputId);

            if (passwordInput.type === "password") {

                passwordInput.type = "text";

                button.textContent = "Hide";

            } else {

                passwordInput.type = "password";

                button.textContent = "Show";

            }

        }

    </script>

</body>

</html>