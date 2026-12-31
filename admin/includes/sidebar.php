<?php
// Identify the current admin page.
$currentPage = basename($_SERVER['PHP_SELF']);

// Get the administrator's username safely.
$adminUsername = htmlspecialchars(
    $_SESSION['admin_username'] ?? 'Administrator',
    ENT_QUOTES,
    'UTF-8'
);
?>

<aside class="admin-sidebar" id="adminSidebar">

    <!-- Brand -->
    <div class="sidebar-brand">
        <div class="brand-icon">💰</div>

        <div class="brand-text">
            <h2>InvestPro</h2>
            <span>Admin Panel</span>
        </div>
    </div>

    <!-- Administrator Information -->
    <div class="sidebar-admin">
        <div class="admin-avatar">
            <?php echo strtoupper(substr($adminUsername, 0, 1)); ?>
        </div>

        <div class="admin-details">
            <strong><?php echo $adminUsername; ?></strong>
            <span>Administrator</span>
        </div>
    </div>

    <!-- Navigation -->
    <nav class="sidebar-navigation">

        <p class="nav-heading">MAIN MENU</p>

        <a href="dashboard.php"
           class="nav-link <?php echo ($currentPage === 'dashboard.php') ? 'active' : ''; ?>">
            <span class="nav-icon">▦</span>
            <span>Dashboard</span>
        </a>

        <p class="nav-heading">USER MANAGEMENT</p>

        <a href="manage_users.php"
           class="nav-link <?php echo ($currentPage === 'manage_users.php') ? 'active' : ''; ?>">
            <span class="nav-icon">👥</span>
            <span>Manage Users</span>
        </a>

        <a href="kyc_approval.php"
           class="nav-link <?php echo ($currentPage === 'kyc_approval.php') ? 'active' : ''; ?>">
            <span class="nav-icon">🛡️</span>
            <span>KYC Verification</span>
        </a>

        <p class="nav-heading">FINANCIAL MANAGEMENT</p>

        <a href="manage_deposits.php"
           class="nav-link <?php echo ($currentPage === 'manage_deposits.php') ? 'active' : ''; ?>">
            <span class="nav-icon">💳</span>
            <span>Manage Deposits</span>
        </a>

        <a href="manage_withdrawals.php"
           class="nav-link <?php echo ($currentPage === 'manage_withdrawals.php') ? 'active' : ''; ?>">
            <span class="nav-icon">💸</span>
            <span>Manage Withdrawals</span>
        </a>

        <a href="manage_transfers.php"
           class="nav-link <?php echo ($currentPage === 'manage_transfers.php') ? 'active' : ''; ?>">
            <span class="nav-icon">🔄</span>
            <span>Manage Transfers</span>
        </a>

        <p class="nav-heading">INVESTMENT SETTINGS</p>

        <a href="manage_plans.php"
           class="nav-link <?php echo ($currentPage === 'manage_plans.php') ? 'active' : ''; ?>">
            <span class="nav-icon">📈</span>
            <span>Investment Plans</span>
        </a>

        <a href="manage_cards.php"
           class="nav-link <?php echo ($currentPage === 'manage_cards.php') ? 'active' : ''; ?>">
            <span class="nav-icon">💳</span>
            <span>Manage Cards</span>
        </a>

    </nav>

    <!-- Logout -->
    <div class="sidebar-bottom">

        <a href="logout.php" class="nav-link logout-link">
            <span class="nav-icon">↪</span>
            <span>Logout</span>
        </a>

        <div class="sidebar-version">
            InvestPro Admin
            <span>Management System</span>
        </div>

    </div>

</aside>