<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Choose Deposit Purpose | InvestPro</title>

<style>

:root {
    --primary: #063154;
    --secondary: #2F9094;
    --secondary-dark: #23777b;
    --background: #F5F8FA;
    --white: #ffffff;
    --text: #263445;
    --muted: #788797;
    --border: #e5ebf0;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* NAVIGATION */

.topbar {
    background: var(--white);
    padding: 17px 5%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-bottom: 1px solid var(--border);
}

.brand {
    color: var(--primary);
    font-size: 23px;
    font-weight: 800;
    text-decoration: none;
}

.brand span {
    color: var(--secondary);
}

.nav-button {
    background: var(--primary);
    color: white;
    padding: 11px 18px;
    border-radius: 7px;
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

/* MAIN CONTAINER */

.container {
    width: 92%;
    max-width: 950px;
    margin: 65px auto;
}

/* PAGE HEADING */

.page-heading {
    text-align: center;
    margin-bottom: 40px;
}

.page-heading h1 {
    color: var(--primary);
    font-size: 30px;
    margin-bottom: 12px;
}

.page-heading p {
    color: var(--muted);
    font-size: 15px;
    line-height: 1.7;
}

/* DEPOSIT OPTIONS */

.options {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 25px;
}

.option-card {
    background: var(--white);
    padding: 32px;
    border-radius: 14px;
    border: 1px solid var(--border);
    box-shadow: 0 5px 18px rgba(0,0,0,0.04);
    transition: 0.25s ease;
    display: flex;
    flex-direction: column;
}

.option-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 12px 28px rgba(6,49,84,0.09);
    border-color: #b7d8d9;
}

.option-icon {
    width: 60px;
    height: 60px;
    background: #eaf5f5;
    color: var(--secondary-dark);
    border-radius: 13px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
    margin-bottom: 22px;
}

.option-card h2 {
    color: var(--primary);
    font-size: 21px;
    margin-bottom: 13px;
}

.option-card p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.8;
    margin-bottom: 25px;
    flex-grow: 1;
}

/* BUTTONS */

.option-button {
    display: block;
    width: 100%;
    padding: 14px;
    background: var(--secondary);
    color: white;
    border-radius: 8px;
    text-decoration: none;
    text-align: center;
    font-size: 14px;
    font-weight: 700;
    transition: 0.2s;
}

.option-button:hover {
    background: var(--secondary-dark);
}

/* INFORMATION BOX */

.info-box {
    background: #edf5fa;
    border-left: 4px solid var(--secondary);
    padding: 17px 20px;
    border-radius: 5px;
    margin-top: 30px;
}

.info-box p {
    color: #526779;
    font-size: 13px;
    line-height: 1.7;
}

/* BACK LINK */

.back-link {
    display: block;
    text-align: center;
    margin-top: 32px;
    color: var(--primary);
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

.back-link:hover {
    color: var(--secondary);
}

/* FOOTER */

.footer {
    text-align: center;
    padding: 25px 15px;
    color: var(--muted);
    font-size: 12px;
    border-top: 1px solid var(--border);
    margin-top: 65px;
}

/* RESPONSIVE DESIGN */

@media (max-width: 650px) {

    .topbar {
        padding: 15px 4%;
    }

    .brand {
        font-size: 20px;
    }

    .container {
        margin: 40px auto;
    }

    .page-heading h1 {
        font-size: 25px;
    }

    .options {
        grid-template-columns: 1fr;
        gap: 18px;
    }

    .option-card {
        padding: 25px;
    }

}

@media (max-width: 380px) {

    .nav-button {
        padding: 10px 12px;
        font-size: 12px;
    }

}

</style>

</head>

<body>

<!-- NAVIGATION -->

<header class="topbar">

    <a href="dashboard.php" class="brand">
        Invest<span>Pro</span>
    </a>

    <a href="dashboard.php" class="nav-button">
        Dashboard
    </a>

</header>


<main class="container">

    <!-- PAGE HEADING -->

    <div class="page-heading">

        <h1>Choose Your Deposit Purpose</h1>

        <p>
            Select how you would like to use your deposit.
            You can fund your wallet or make a deposit specifically for an investment.
        </p>

    </div>


    <!-- DEPOSIT OPTIONS -->

    <div class="options">

        <!-- WALLET OPTION -->

        <div class="option-card">

            <div class="option-icon">
                💰
            </div>

            <h2>Add Money to Wallet</h2>

            <p>
                Fund your wallet and keep money available
                for future transactions and investments.
                Your wallet balance will be updated after
                your deposit is approved.
            </p>

            <a
                href="deposit.php?purpose=Wallet"
                class="option-button"
            >
                Add Money to Wallet
            </a>

        </div>


        <!-- INVESTMENT OPTION -->

        <div class="option-card">

            <div class="option-icon">
                📈
            </div>

            <h2>Deposit and Invest</h2>

            <p>
                Choose an available investment plan,
                review its requirements and make a deposit
                specifically for that investment.
            </p>

            <a
                href="choose_plan.php"
                class="option-button"
            >
                Choose Investment Plan
            </a>

        </div>

    </div>


    <!-- INFORMATION -->

    <div class="info-box">

        <p>
            <strong>Note:</strong>
            Wallet deposits and investment deposits serve different purposes.
            Choose the option that matches what you intend to do with your money.
        </p>

    </div>


    <!-- BACK TO DASHBOARD -->

    <a href="dashboard.php" class="back-link">
        ← Back to Dashboard
    </a>

</main>


<footer class="footer">

    © <?php echo date("Y"); ?> InvestPro. All rights reserved.

</footer>

</body>
</html>