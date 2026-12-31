<?php
session_start();

// Generate CSRF token
if (empty($_SESSION['logout_csrf'])) {
    $_SESSION['logout_csrf'] = bin2hex(random_bytes(32));
}

// Process logout confirmation
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['logout_csrf'], $_POST['csrf_token'])
    ) {
        die("Invalid request. Please go back and try again.");
    }

    // Destroy admin session
    $_SESSION = [];
    session_destroy();

    header("Location: login.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm Logout | InvestPro</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, sans-serif;
        }

        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #F5F8FA;
            padding: 20px;
        }

        .logout-card {
            background: #ffffff;
            width: 100%;
            max-width: 420px;
            padding: 40px 30px;
            border-radius: 15px;
            text-align: center;
            box-shadow: 0 8px 30px rgba(0,0,0,0.08);
        }

        .logout-icon {
            width: 75px;
            height: 75px;
            background: #fff1f0;
            color: #dc3545;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 35px;
            margin: 0 auto 20px;
        }

        h2 {
            color: #063154;
            margin-bottom: 12px;
        }

        p {
            color: #64748b;
            line-height: 1.6;
            margin-bottom: 25px;
        }

        .buttons {
            display: flex;
            gap: 12px;
        }

        button, .cancel-btn {
            flex: 1;
            padding: 13px;
            border-radius: 8px;
            border: none;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
            text-decoration: none;
        }

        .logout-btn {
            background: #dc3545;
            color: white;
        }

        .logout-btn:hover {
            background: #bd2130;
        }

        .cancel-btn {
            background: #063154;
            color: white;
        }

        .cancel-btn:hover {
            background: #0a456f;
        }

        @media(max-width: 400px) {
            .logout-card {
                padding: 30px 20px;
            }
        }
    </style>
</head>

<body>

<div class="logout-card">

    <div class="logout-icon">!</div>

    <h2>Confirm Logout</h2>

    <p>
        Are you sure you want to log out of your InvestPro admin account?
        You will need to log in again to access the admin dashboard.
    </p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?php echo htmlspecialchars($_SESSION['logout_csrf']); ?>"
        >

        <div class="buttons">

            <a href="dashboard.php" class="cancel-btn">
                Cancel
            </a>

            <button type="submit" class="logout-btn">
                Yes, Logout
            </button>

        </div>

    </form>

</div>

</body>
</html>