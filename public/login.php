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
if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

// Handle login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    // Validate CSRF token
    if (
        empty($csrf_token) ||
        !hash_equals($_SESSION['login_csrf'], $csrf_token)
    ) {
        $errors[] = "Invalid request. Please refresh the page and try again.";
    }

    // Validate fields
    if (empty($email) || empty($password)) {
        $errors[] = "Email and password are required.";
    }

    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if (empty($errors)) {

        $stmt = mysqli_prepare(
            $conn,
            "SELECT id, username, email, password, status
             FROM users
             WHERE email = ?
             LIMIT 1"
        );

        if (!$stmt) {

            error_log("User login query preparation failed.");
            $errors[] = "Something went wrong. Please try again.";
        } else {

            mysqli_stmt_bind_param($stmt, "s", $email);

            if (!mysqli_stmt_execute($stmt)) {

                error_log("User login query execution failed.");
                $errors[] = "Something went wrong. Please try again.";
            } else {

                $result = mysqli_stmt_get_result($stmt);

                if ($result && mysqli_num_rows($result) === 1) {

                    $user = mysqli_fetch_assoc($result);

                    if (password_verify($password, $user['password'])) {

                        if (strtolower(trim($user['status'])) !== 'active') {

                            $errors[] = "Your account has been blocked. Please contact support.";
                        } else {

                            // Regenerate session ID
                            session_regenerate_id(true);

                            // Store user session
                            $_SESSION['user_id'] = $user['id'];
                            $_SESSION['username'] = $user['username'];
                            $_SESSION['email'] = $user['email'];

                            // Rotate CSRF token
                            unset($_SESSION['login_csrf']);

                            header("Location: dashboard.php");
                            exit();
                        }
                    } else {

                        $errors[] = "Invalid email or password.";
                    }
                } else {

                    $errors[] = "Invalid email or password.";
                }
            }

            mysqli_stmt_close($stmt);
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

    <title>Login | InvestPro</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #063154;
            --secondary: #2F9094;
            --background: #F5F8FA;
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
            padding: 25px;
            font-family: Arial, Helvetica, sans-serif;

            background:
                radial-gradient(circle at top right, rgba(47, 144, 148, 0.18), transparent 35%),
                linear-gradient(135deg, #063154, #0B4568);
        }

        .login-container {
            width: 100%;
            max-width: 440px;
        }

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
            color: rgba(255, 255, 255, 0.75);
            font-size: 14px;
        }

        .login-card {
            background: var(--white);
            padding: 38px;
            border-radius: 16px;
            box-shadow: 0 18px 50px rgba(0, 0, 0, 0.18);
        }

        .login-heading {
            margin-bottom: 28px;
        }

        .login-heading h2 {
            color: var(--primary);
            font-size: 23px;
            margin-bottom: 8px;
        }

        .login-heading p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .form-group {
            margin-bottom: 21px;
        }

        .form-group label {
            display: block;
            margin-bottom: 9px;
            color: var(--text);
            font-size: 14px;
            font-weight: 600;
        }

        .input-wrapper {
            position: relative;
        }

        .form-group input {
            width: 100%;
            height: 49px;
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
            box-shadow: 0 0 0 3px rgba(47, 144, 148, 0.12);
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

        .forgot-password {
            text-align: right;
            margin: 0 0 22px;
        }

        .forgot-password a {
            color: var(--secondary);
            font-size: 13px;
            text-decoration: none;
            font-weight: 600;
        }

        .forgot-password a:hover {
            text-decoration: underline;
        }

        .login-button {
            width: 100%;
            height: 50px;
            border: none;
            border-radius: 8px;
            background: var(--primary);
            color: var(--white);
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.25s;
        }

        .login-button:hover {
            background: var(--secondary);
            transform: translateY(-1px);
        }

        .error-message {
            padding: 12px;
            margin-bottom: 20px;
            border-radius: 7px;
            background: #FDECEC;
            border: 1px solid #F5C6C6;
            color: var(--danger);
            font-size: 13px;
            line-height: 1.5;
        }

        .signup-link {
            text-align: center;
            margin-top: 23px;
            color: var(--muted);
            font-size: 13px;
        }

        .signup-link a {
            color: var(--secondary);
            font-weight: 600;
            text-decoration: none;
        }

        .signup-link a:hover {
            text-decoration: underline;
        }

        .security-note {
            margin-top: 24px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
            text-align: center;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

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

        .footer {
            text-align: center;
            margin-top: 22px;
            color: rgba(255, 255, 255, 0.7);
            font-size: 12px;
        }

        @media(max-width: 480px) {

            body {
                padding: 18px;
            }

            .login-card {
                padding: 27px 21px;
            }

            .brand h1 {
                font-size: 24px;
            }

            .login-heading h2 {
                font-size: 21px;
            }

        }
    </style>

</head>

<body>

    <div class="login-container">

        <div class="brand">

            <div class="brand-icon">
                IP
            </div>

            <h1>InvestPro</h1>

            <p>Your Trusted Investment Platform</p>

        </div>


        <div class="login-card">

            <div class="login-heading">

                <h2>Welcome Back</h2>

                <p>
                    Sign in to your account to manage your investments
                    and access your dashboard.
                </p>

            </div>


            <?php foreach ($errors as $error): ?>

                <div class="error-message">
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>

            <?php endforeach; ?>


            <form method="POST" action="" autocomplete="on">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($_SESSION['login_csrf'], ENT_QUOTES, 'UTF-8'); ?>">


                <div class="form-group">

                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        autocomplete="email"
                        required>

                </div>


                <div class="form-group">

                    <label for="password">Password</label>

                    <div class="input-wrapper">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="password-input"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required>

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword()">
                            Show
                        </button>

                    </div>

                </div>


                <div class="forgot-password">

                    <a href="forgot-password.php">
                        Forgot password?
                    </a>

                </div>


                <button
                    type="submit"
                    name="login"
                    class="login-button">
                    Sign In to Your Account
                </button>

            </form>


            <div class="signup-link">

                Don't have an account?

                <a href="signup.php">Create an account</a>

            </div>


            <div class="security-note">

                🔒 Your account security matters to us.

                <br>

                Secure access to your InvestPro account.

            </div>


            <div class="bottom-links">

                <a href="index.html">← Back to Home</a>

            </div>

        </div>


        <div class="footer">

            &copy; <?php echo date('Y'); ?> InvestPro. All rights reserved.

        </div>

    </div>


    <script>
        function togglePassword() {

            const passwordInput = document.getElementById("password");

            const toggleButton = document.querySelector(".toggle-password");

            if (passwordInput.type === "password") {

                passwordInput.type = "text";

                toggleButton.textContent = "Hide";

            } else {

                passwordInput.type = "password";

                toggleButton.textContent = "Show";

            }

        }
    </script>

</body>

</html>