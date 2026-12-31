<?php

session_start();

require_once "../public/config.php";

$errors = [];

// Redirect authenticated administrators.
if (isset($_SESSION['admin_id'])) {
    header("Location: dashboard.php");
    exit();
}

// Generate CSRF token.
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

// Handle login.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $csrf_token = $_POST['csrf_token'] ?? '';

    // Validate CSRF token.
    if (
        empty($csrf_token) ||
        !hash_equals($_SESSION['admin_csrf_token'], $csrf_token)
    ) {
        $errors[] = "Invalid request. Please refresh the page and try again.";
    }

    // Validate inputs.
    if (empty($username) || empty($password)) {
        $errors[] = "Username and password are required.";
    }

    if (empty($errors)) {

        $stmt = mysqli_prepare(
            $conn,
            "SELECT id, username, password
             FROM admin
             WHERE username = ?
             LIMIT 1"
        );

        if (!$stmt) {

            error_log("Admin login query preparation failed.");

            $errors[] = "Something went wrong. Please try again.";

        } else {

            mysqli_stmt_bind_param($stmt, "s", $username);

            if (!mysqli_stmt_execute($stmt)) {

                error_log("Admin login query execution failed.");

                $errors[] = "Something went wrong. Please try again.";

            } else {

                $result = mysqli_stmt_get_result($stmt);

                if ($result && mysqli_num_rows($result) === 1) {

                    $admin = mysqli_fetch_assoc($result);

                    if (password_verify($password, $admin['password'])) {

                        // Prevent session fixation.
                        session_regenerate_id(true);

                        $_SESSION['admin_id'] = $admin['id'];
                        $_SESSION['admin_username'] = $admin['username'];

                        // Rotate CSRF token.
                        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));

                        header("Location: dashboard.php");
                        exit();

                    } else {

                        $errors[] = "Invalid username or password.";

                    }

                } else {

                    $errors[] = "Invalid username or password.";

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

    <title>Admin Login | InvestPro</title>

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
                radial-gradient(circle at top right, rgba(47,144,148,0.18), transparent 35%),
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
            font-size: 30px;
        }

        .brand h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .brand p {
            color: rgba(255,255,255,0.75);
            font-size: 14px;
        }

        .login-card {
            background: var(--white);
            padding: 38px;
            border-radius: 16px;
            box-shadow: 0 18px 50px rgba(0,0,0,0.18);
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
            box-shadow: 0 0 0 3px rgba(47,144,148,0.12);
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

        .security-note {
            margin-top: 24px;
            padding-top: 18px;
            border-top: 1px solid var(--border);
            text-align: center;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .footer {
            text-align: center;
            margin-top: 22px;
            color: rgba(255,255,255,0.7);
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
                💰
            </div>

            <h1>InvestPro</h1>

            <p>Investment Management Platform</p>

        </div>


        <div class="login-card">

            <div class="login-heading">

                <h2>Administrator Login</h2>

                <p>
                    Welcome back. Sign in to access your administration dashboard.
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
                    value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>"
                >


                <div class="form-group">

                    <label for="username">Username</label>

                    <input
                        type="text"
                        id="username"
                        name="username"
                        placeholder="Enter your username"
                        autocomplete="username"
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
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword()"
                        >
                            Show
                        </button>

                    </div>

                </div>


                <button
                    type="submit"
                    name="login"
                    class="login-button"
                >
                    Sign In to Dashboard
                </button>

            </form>


            <div class="security-note">

                🔒 Secure administrator access.

                <br>

                Authorized personnel only.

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

