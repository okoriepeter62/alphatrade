<?php

// Identify the current page.
$currentPage = basename($_SERVER['PHP_SELF']);

// Page titles.
$pageTitles = [
    'dashboard.php' => 'Dashboard',
    'manage_users.php' => 'Manage Users',
    'kyc_approval.php' => 'KYC Verification',
    'manage_deposits.php' => 'Manage Deposits',
    'manage_withdrawals.php' => 'Manage Withdrawals',
    'manage_transfers.php' => 'Manage Transfers',
    'manage_plans.php' => 'Investment Plans',
    'manage_cards.php' => 'Manage Cards'
];

// Display the appropriate title.
$pageTitle = $pageTitles[$currentPage] ?? 'Admin Panel';

// Get administrator username safely.
$adminUsername = htmlspecialchars(
    $_SESSION['admin_username'] ?? 'Administrator',
    ENT_QUOTES,
    'UTF-8'
);

?>

<header class="admin-header">

    <!-- Left Section -->
    <div class="header-left">

        <button
            type="button"
            class="sidebar-toggle"
            id="sidebarToggle"
            aria-label="Toggle navigation"
            aria-controls="adminSidebar"
            aria-expanded="false"
        >
            <span></span>
            <span></span>
            <span></span>
        </button>

        <div class="header-page-title">
            <h1><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>Welcome to your administration panel.</p>
        </div>

    </div>


    <!-- Right Section -->
    <div class="header-right">

        <button
            type="button"
            class="notification-button"
            aria-label="Notifications"
            title="Notifications"
        >
            🔔
        </button>

        <div class="header-profile">

            <div class="profile-avatar">
                <?php echo strtoupper(substr($adminUsername, 0, 1)); ?>
            </div>

            <div class="profile-info">
                <strong><?php echo $adminUsername; ?></strong>
                <span>Administrator</span>
            </div>

        </div>

    </div>

</header>