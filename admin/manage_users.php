<?php
session_start();
require_once "../public/config.php";

/* ================= SECURITY CHECK ================= */

if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

/* ================= CSRF TOKEN ================= */

if (empty($_SESSION['manage_users_csrf'])) {
    $_SESSION['manage_users_csrf'] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "";

/* ================= HANDLE USER ACTIONS ================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        empty($csrfToken) ||
        !hash_equals($_SESSION['manage_users_csrf'], $csrfToken)
    ) {
        $message = "Invalid request. Please refresh the page.";
        $messageType = "error";

    } else {

        $action = $_POST['action'] ?? '';
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

        if (!$userId || $userId <= 0) {

            $message = "Invalid user selected.";
            $messageType = "error";

        } elseif ($action === 'block' || $action === 'unblock') {

            $newStatus = ($action === 'block') ? 'Blocked' : 'Active';

            $stmt = mysqli_prepare(
                $conn,
                "UPDATE users SET status = ? WHERE id = ?"
            );

            if ($stmt) {
                mysqli_stmt_bind_param($stmt, "si", $newStatus, $userId);
                mysqli_stmt_execute($stmt);

                if (mysqli_stmt_affected_rows($stmt) > 0) {
                    $message = "User status updated successfully.";
                    $messageType = "success";
                } else {
                    $message = "No changes were made. The user may already have this status.";
                    $messageType = "info";
                }

                mysqli_stmt_close($stmt);

            } else {
                $message = "Unable to update user status.";
                $messageType = "error";
            }

        } elseif ($action === 'delete') {

            mysqli_begin_transaction($conn);

            try {

                // Lock and confirm that the user exists.
                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id FROM users WHERE id = ? FOR UPDATE"
                );

                if (!$stmt) {
                    throw new Exception("Unable to check user.");
                }

                mysqli_stmt_bind_param($stmt, "i", $userId);
                mysqli_stmt_execute($stmt);

                $result = mysqli_stmt_get_result($stmt);
                $userExists = mysqli_fetch_assoc($result);

                mysqli_stmt_close($stmt);

                if (!$userExists) {
                    throw new Exception("User not found.");
                }

                /*
                 * Delete related records.
                 * Optional tables are checked before deletion.
                 */

                $relatedTables = [
                    'transactions',
                    'kyc',
                    'wallet',
                    'user_investments'
                ];

                foreach ($relatedTables as $table) {

                    $tableCheck = mysqli_query(
                        $conn,
                        "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'"
                    );

                    if ($tableCheck && mysqli_num_rows($tableCheck) > 0) {

                        $deleteStmt = mysqli_prepare(
                            $conn,
                            "DELETE FROM `$table` WHERE user_id = ?"
                        );

                        if (!$deleteStmt) {
                            throw new Exception("Unable to prepare related record deletion.");
                        }

                        mysqli_stmt_bind_param($deleteStmt, "i", $userId);

                        if (!mysqli_stmt_execute($deleteStmt)) {
                            mysqli_stmt_close($deleteStmt);
                            throw new Exception("Unable to delete related user records.");
                        }

                        mysqli_stmt_close($deleteStmt);
                    }
                }

                // Delete the user after related records.
                $deleteUser = mysqli_prepare(
                    $conn,
                    "DELETE FROM users WHERE id = ?"
                );

                if (!$deleteUser) {
                    throw new Exception("Unable to prepare user deletion.");
                }

                mysqli_stmt_bind_param($deleteUser, "i", $userId);

                if (!mysqli_stmt_execute($deleteUser)) {
                    mysqli_stmt_close($deleteUser);
                    throw new Exception("Unable to delete user.");
                }

                mysqli_stmt_close($deleteUser);

                mysqli_commit($conn);

                $message = "User and related records deleted successfully.";
                $messageType = "success";

            } catch (Exception $e) {

                mysqli_rollback($conn);

                error_log("User deletion error: " . $e->getMessage());

                $message = "Unable to delete this user. Check related database records.";
                $messageType = "error";
            }

        } else {

            $message = "Invalid action.";
            $messageType = "error";
        }

        // Generate a fresh token after processing a valid request.
        $_SESSION['manage_users_csrf'] = bin2hex(random_bytes(32));
    }
}

/* ================= FETCH USERS ================= */

$users = mysqli_query(
    $conn,
    "SELECT id, username, email, balance, total_deposit,
            total_withdraw, status
     FROM users
     ORDER BY id DESC"
);

if (!$users) {
    error_log("Manage users query error: " . mysqli_error($conn));
}

$totalUsers = $users ? mysqli_num_rows($users) : 0;

$activeUsers = 0;
$blockedUsers = 0;

if ($users) {
    while ($row = mysqli_fetch_assoc($users)) {
        if (($row['status'] ?? 'Active') === 'Blocked') {
            $blockedUsers++;
        } else {
            $activeUsers++;
        }
    }

    mysqli_data_seek($users, 0);
}

/* ================= ADMIN DETAILS ================= */

$adminUsername = htmlspecialchars(
    $_SESSION['admin_username'] ?? 'Administrator',
    ENT_QUOTES,
    'UTF-8'
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Users | InvestPro Admin</title>

<style>

:root {
    --primary: #063154;
    --secondary: #2F9094;
    --background: #F5F8FA;
    --white: #ffffff;
    --text: #263746;
    --muted: #718096;
    --border: #e5edf2;
    --danger: #dc3545;
    --success: #198754;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* ================= SIDEBAR ================= */

.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    width: 250px;
    height: 100vh;
    background: var(--primary);
    color: white;
    padding: 25px 15px;
    z-index: 1000;
    transition: transform 0.3s ease;
}

.logo {
    font-size: 23px;
    font-weight: bold;
    padding: 0 15px 30px;
}

.logo span {
    color: #54c4c4;
}

.sidebar a {
    display: block;
    color: #d5e3ed;
    text-decoration: none;
    padding: 13px 15px;
    margin-bottom: 6px;
    border-radius: 7px;
    font-size: 14px;
}

.sidebar a:hover,
.sidebar a.active {
    background: var(--secondary);
    color: white;
}

/* ================= OVERLAY ================= */

.overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.45);
    z-index: 999;
}

/* ================= MAIN ================= */

.main {
    margin-left: 250px;
    padding: 25px;
}

/* ================= TOPBAR ================= */

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: white;
    padding: 18px 22px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}

.topbar h2 {
    color: var(--primary);
    font-size: 21px;
}

.admin-info {
    color: var(--muted);
    font-size: 14px;
}

.logout {
    color: var(--danger);
    text-decoration: none;
    margin-left: 12px;
    font-weight: bold;
}

.menu-toggle {
    display: none;
    border: none;
    background: var(--primary);
    color: white;
    padding: 9px 12px;
    font-size: 20px;
    border-radius: 6px;
    cursor: pointer;
}

/* ================= PAGE HEADER ================= */

.page-header {
    margin-bottom: 22px;
}

.page-header h1 {
    color: var(--primary);
    font-size: 25px;
    margin-bottom: 7px;
}

.page-header p {
    color: var(--muted);
    font-size: 14px;
}

/* ================= STATISTICS ================= */

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
    border-left: 4px solid var(--secondary);
}

.stat-card p {
    color: var(--muted);
    font-size: 14px;
    margin-bottom: 12px;
}

.stat-card h2 {
    color: var(--primary);
    font-size: 27px;
}

/* ================= MESSAGE ================= */

.message {
    padding: 13px 16px;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

.message.success {
    background: #d1e7dd;
    color: #0f5132;
}

.message.error {
    background: #f8d7da;
    color: #842029;
}

.message.info {
    background: #cff4fc;
    color: #055160;
}

/* ================= USERS SECTION ================= */

.users-card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}

.users-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.users-heading h3 {
    color: var(--primary);
}

.search-box {
    width: 280px;
    max-width: 100%;
    padding: 11px 14px;
    border: 1px solid var(--border);
    border-radius: 7px;
    outline: none;
    font-size: 14px;
}

.search-box:focus {
    border-color: var(--secondary);
}

/* ================= TABLE ================= */

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 950px;
}

th, td {
    padding: 15px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
    white-space: nowrap;
}

th {
    background: #f5f8fa;
    color: var(--primary);
    font-weight: bold;
}

td {
    color: #465565;
}

tbody tr:hover {
    background: #f8fbfc;
}

/* ================= STATUS ================= */

.badge {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.badge.active {
    background: #d1e7dd;
    color: #146c43;
}

.badge.blocked {
    background: #f8d7da;
    color: #b02a37;
}

/* ================= ACTIONS ================= */

.actions {
    display: flex;
    gap: 7px;
}

.action-btn {
    border: none;
    padding: 8px 11px;
    border-radius: 5px;
    color: white;
    font-size: 12px;
    cursor: pointer;
    font-weight: bold;
}

.block-btn {
    background: #dc3545;
}

.unblock-btn {
    background: #198754;
}

.delete-btn {
    background: #6c757d;
}

.action-btn:hover {
    opacity: 0.85;
}

.empty {
    text-align: center;
    padding: 30px;
    color: var(--muted);
}

/* ================= RESPONSIVE ================= */

@media(max-width: 1000px) {

    .sidebar {
        transform: translateX(-100%);
    }

    .sidebar.show {
        transform: translateX(0);
    }

    .overlay.show {
        display: block;
    }

    .main {
        margin-left: 0;
        padding: 18px;
    }

    .menu-toggle {
        display: block;
    }

    .topbar {
        gap: 15px;
    }

}

@media(max-width: 650px) {

    .stats {
        grid-template-columns: 1fr;
    }

    .topbar {
        flex-wrap: wrap;
    }

    .topbar h2 {
        font-size: 17px;
    }

    .admin-info {
        width: 100%;
        font-size: 12px;
    }

    .users-heading {
        flex-direction: column;
        align-items: stretch;
    }

    .search-box {
        width: 100%;
    }

    .users-card {
        padding: 15px;
    }

    .page-header h1 {
        font-size: 21px;
    }

}

</style>

</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar" id="sidebar">

    <div class="logo">Invest<span>Pro</span></div>

    <a href="dashboard.php">Dashboard</a>

    <a href="manage_users.php" class="active">Manage Users</a>

    <a href="manage_deposits.php">Manage Deposits</a>

    <a href="manage_withdrawals.php">Manage Withdrawals</a>

    <a href="kyc_approval.php">KYC Approval</a>

    <a href="manage_plans.php">Manage Plans</a>

    <a href="manage_transfers.php">Transfers</a>

    <a href="mnage_cards.php">Manage Cards</a>

    <a href="logout.php">Logout</a>

</aside>

<div class="overlay" id="overlay"></div>

<!-- MAIN CONTENT -->

<main class="main">

    <!-- TOPBAR -->

    <div class="topbar">

        <button class="menu-toggle" id="menuToggle">☰</button>

        <h2>Manage Users</h2>

        <div class="admin-info">
            Welcome, <?php echo $adminUsername; ?>

            <a href="logout.php" class="logout">Logout</a>
        </div>

    </div>

    <!-- PAGE HEADER -->

    <div class="page-header">

        <h1>User Management</h1>

        <p>View, manage and monitor registered users on InvestPro.</p>

    </div>

    <!-- STATISTICS -->

    <section class="stats">

        <div class="stat-card">
            <p>Total Registered Users</p>
            <h2><?php echo number_format($totalUsers); ?></h2>
        </div>

        <div class="stat-card">
            <p>Active Users</p>
            <h2><?php echo number_format($activeUsers); ?></h2>
        </div>

        <div class="stat-card">
            <p>Blocked Users</p>
            <h2><?php echo number_format($blockedUsers); ?></h2>
        </div>

    </section>

    <!-- MESSAGE -->

    <?php if (!empty($message)) { ?>

        <div class="message <?php echo $messageType; ?>">
            <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
        </div>

    <?php } ?>

    <!-- USERS TABLE -->

    <section class="users-card">

        <div class="users-heading">

            <h3>Registered Users</h3>

            <input
                type="text"
                id="userSearch"
                class="search-box"
                placeholder="Search username, email or ID..."
            >

        </div>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Balance</th>
                        <th>Total Deposit</th>
                        <th>Total Withdrawal</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>

                </thead>

                <tbody id="usersTable">

                    <?php if ($users && mysqli_num_rows($users) > 0) { ?>

                        <?php while ($user = mysqli_fetch_assoc($users)) {

                            $status = $user['status'] ?? 'Active';

                            $username = htmlspecialchars(
                                $user['username'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            );

                            $email = htmlspecialchars(
                                $user['email'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            );

                            $userId = (int)$user['id'];

                        ?>

                            <tr>

                                <td><?php echo $userId; ?></td>

                                <td><?php echo $username; ?></td>

                                <td><?php echo $email; ?></td>

                                <td>
                                    $<?php echo number_format((float)$user['balance'], 2); ?>
                                </td>

                                <td>
                                    $<?php echo number_format((float)$user['total_deposit'], 2); ?>
                                </td>

                                <td>
                                    $<?php echo number_format((float)$user['total_withdraw'], 2); ?>
                                </td>

                                <td>

                                    <?php if ($status === 'Blocked') { ?>

                                        <span class="badge blocked">Blocked</span>

                                    <?php } else { ?>

                                        <span class="badge active">Active</span>

                                    <?php } ?>

                                </td>

                                <td>

                                    <div class="actions">

                                        <?php if ($status === 'Blocked') { ?>

                                            <form method="POST">

                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo $_SESSION['manage_users_csrf']; ?>">

                                                <input type="hidden" name="user_id"
                                                    value="<?php echo $userId; ?>">

                                                <input type="hidden" name="action"
                                                    value="unblock">

                                                <button type="submit"
                                                    class="action-btn unblock-btn">
                                                    Unblock
                                                </button>

                                            </form>

                                        <?php } else { ?>

                                            <form method="POST">

                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo $_SESSION['manage_users_csrf']; ?>">

                                                <input type="hidden" name="user_id"
                                                    value="<?php echo $userId; ?>">

                                                <input type="hidden" name="action"
                                                    value="block">

                                                <button type="submit"
                                                    class="action-btn block-btn">
                                                    Block
                                                </button>

                                            </form>

                                        <?php } ?>

                                        <form method="POST"
                                            onsubmit="return confirm('Are you sure you want to delete this user and related records? This action cannot be undone.');">

                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo $_SESSION['manage_users_csrf']; ?>">

                                            <input type="hidden" name="user_id"
                                                value="<?php echo $userId; ?>">

                                            <input type="hidden" name="action"
                                                value="delete">

                                            <button type="submit"
                                                class="action-btn delete-btn">
                                                Delete
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php } ?>

                    <?php } else { ?>

                        <tr>
                            <td colspan="8" class="empty">
                                No registered users found.
                            </td>
                        </tr>

                    <?php } ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<script>

/* ================= MOBILE SIDEBAR ================= */

const sidebar = document.getElementById('sidebar');
const overlay = document.getElementById('overlay');
const menuToggle = document.getElementById('menuToggle');

menuToggle.addEventListener('click', function () {
    sidebar.classList.toggle('show');
    overlay.classList.toggle('show');
});

overlay.addEventListener('click', function () {
    sidebar.classList.remove('show');
    overlay.classList.remove('show');
});

/* ================= USER SEARCH ================= */

const userSearch = document.getElementById('userSearch');

userSearch.addEventListener('keyup', function () {

    const searchValue = this.value.toLowerCase();

    const rows = document.querySelectorAll('#usersTable tr');

    rows.forEach(function (row) {

        const rowText = row.textContent.toLowerCase();

        row.style.display = rowText.includes(searchValue) ? '' : 'none';

    });

});

</script>

</body>
</html>