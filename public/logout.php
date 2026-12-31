<?php
session_start();

// Check whether the user confirmed logout
if (isset($_POST['confirm_logout'])) {

    // Clear session data
    $_SESSION = [];

    // Delete session cookie
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    // Destroy session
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
    <title>Confirm Logout | AlphaTrade</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #F5F8FA;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .logout-box {
            background: #FFFFFF;
            width: 100%;
            max-width: 420px;
            padding: 40px 30px;
            text-align: center;
            border-radius: 12px;
            box-shadow: 0 8px 30px rgba(6, 49, 84, 0.1);
        }

        .logout-icon {
            width: 65px;
            height: 65px;
            margin: 0 auto 20px;
            background: #E8F3F4;
            color: #2F9094;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 30px;
        }

        h2 {
            color: #063154;
            margin-bottom: 12px;
        }

        p {
            color: #718096;
            font-size: 14px;
            line-height: 1.7;
            margin-bottom: 25px;
        }

        .buttons {
            display: flex;
            gap: 12px;
        }

        button,
        .cancel-btn {
            flex: 1;
            padding: 13px;
            border: none;
            border-radius: 6px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
            text-decoration: none;
            transition: 0.3s;
        }

        .logout-btn {
            background: #063154;
            color: #FFFFFF;
        }

        .logout-btn:hover {
            background: #2F9094;
        }

        .cancel-btn {
            background: #E8EEF2;
            color: #063154;
        }

        .cancel-btn:hover {
            background: #D5E0E7;
        }

        @media (max-width: 400px) {
            .logout-box {
                padding: 30px 20px;
            }

            .buttons {
                flex-direction: column;
            }
        }
    </style>
</head>

<body>

    <div class="logout-box">

        <div class="logout-icon">↪</div>

        <h2>Confirm Logout</h2>

        <p>
            Are you sure you want to log out of your AlphaTrade account?
            You will need to sign in again to access your dashboard.
        </p>

        <div class="buttons">

            <a href="javascript:history.back()" class="cancel-btn">
                Cancel
            </a>

            <form method="POST" style="flex: 1;">
                <button type="submit" name="confirm_logout" class="logout-btn">
                    Yes, Logout
                </button>
            </form>

        </div>

    </div>

</body>
</html>