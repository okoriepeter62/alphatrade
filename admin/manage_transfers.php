<?php
session_start();
require_once "../public/config.php";

// ADMIN AUTHENTICATION
if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

// HTML ESCAPING
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// FETCH TRANSFER STATISTICS
$statsQuery = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'Pending') AS pending,
        SUM(status = 'Completed') AS completed,
        SUM(status = 'Rejected') AS rejected,
        COALESCE(SUM(amount), 0) AS total_amount
     FROM transfers"
);

$stats = $statsQuery
    ? mysqli_fetch_assoc($statsQuery)
    : [
        'total' => 0,
        'pending' => 0,
        'completed' => 0,
        'rejected' => 0,
        'total_amount' => 0
    ];

$error = "";

if (!$statsQuery) {
    error_log("Transfer statistics error: " . mysqli_error($conn));
    $error = "Unable to load transfer statistics.";
}

// FETCH ALL TRANSFERS
$transfers = mysqli_query(
    $conn,
    "SELECT
        t.*,
        u1.username AS sender_name,
        u2.username AS receiver_name
     FROM transfers t
     INNER JOIN users u1 ON t.sender_id = u1.id
     INNER JOIN users u2 ON t.receiver_id = u2.id
     ORDER BY t.id DESC"
);

if (!$transfers) {
    error_log("Transfer list error: " . mysqli_error($conn));
    $error = "Unable to load transfer records.";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Transfers | InvestPro Admin</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #F5F8FA;
    color: #263746;
}

/* SIDEBAR */

.sidebar {
    width: 250px;
    height: 100vh;
    background: #063154;
    color: white;
    position: fixed;
    top: 0;
    left: 0;
    padding: 25px 15px;
    z-index: 1000;
    transition: 0.3s;
    overflow-y: auto;
}

.logo {
    font-size: 23px;
    font-weight: bold;
    margin-bottom: 35px;
    padding-left: 12px;
}

.logo span {
    color: #2F9094;
}

.sidebar-label {
    font-size: 11px;
    color: #9bb5c9;
    margin: 20px 12px 10px;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.sidebar a {
    display: block;
    padding: 13px 14px;
    color: #dce8f0;
    text-decoration: none;
    border-radius: 7px;
    margin-bottom: 5px;
    font-size: 14px;
    transition: 0.3s;
}

.sidebar a:hover,
.sidebar a.active {
    background: #2F9094;
    color: white;
}

.sidebar a.logout {
    margin-top: 35px;
    color: #ffb8b8;
}

/* MAIN CONTENT */

.main {
    margin-left: 250px;
    min-height: 100vh;
}

/* TOPBAR */

.topbar {
    background: white;
    padding: 20px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 2px 10px rgba(0,0,0,0.04);
}

.topbar h2 {
    color: #063154;
    font-size: 21px;
}

.admin-profile {
    font-size: 14px;
    color: #64748b;
}

.menu-btn {
    display: none;
    border: none;
    background: #063154;
    color: white;
    padding: 9px 12px;
    border-radius: 6px;
    font-size: 20px;
    cursor: pointer;
}

/* CONTENT */

.container {
    padding: 30px;
}

.page-heading {
    margin-bottom: 25px;
}

.page-heading h1 {
    color: #063154;
    font-size: 25px;
    margin-bottom: 8px;
}

.page-heading p {
    color: #718096;
    font-size: 14px;
    line-height: 1.6;
}

/* ALERT */

.alert {
    padding: 14px 16px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 14px;
}

.error {
    background: #fdecec;
    color: #b42318;
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: white;
    padding: 22px;
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.04);
    border-left: 4px solid #2F9094;
}

.stat-card h3 {
    font-size: 13px;
    color: #718096;
    margin-bottom: 12px;
}

.stat-card h2 {
    color: #063154;
    font-size: 25px;
}

.stat-card.pending {
    border-left-color: #e9a23b;
}

.stat-card.completed {
    border-left-color: #20a464;
}

.stat-card.rejected {
    border-left-color: #d9534f;
}

.stat-card small {
    display: block;
    margin-top: 7px;
    color: #718096;
}

/* TABLE SECTION */

.table-section {
    background: white;
    border-radius: 12px;
    padding: 22px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.04);
}

.table-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.table-header h3 {
    color: #063154;
    font-size: 17px;
}

.search-box {
    width: 300px;
    max-width: 100%;
    padding: 11px 13px;
    border: 1px solid #dce3e9;
    border-radius: 7px;
    outline: none;
    font-size: 13px;
}

.search-box:focus {
    border-color: #2F9094;
}

/* TABLE */

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 750px;
    border-collapse: collapse;
}

th {
    background: #f5f8fa;
    color: #64748b;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    padding: 15px 12px;
    text-align: left;
}

td {
    padding: 16px 12px;
    border-bottom: 1px solid #edf0f3;
    font-size: 13px;
    color: #475569;
    vertical-align: middle;
}

tbody tr:hover {
    background: #f9fbfc;
}

.username {
    font-weight: bold;
    color: #063154;
}

.transfer-id {
    color: #2F9094;
    font-weight: bold;
}

.amount {
    color: #063154;
    font-weight: bold;
    white-space: nowrap;
}

.date {
    white-space: nowrap;
    color: #64748b;
}

/* STATUS BADGES */

.badge {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.badge.pending {
    background: #fff4dc;
    color: #a36b00;
}

.badge.completed,
.badge.approved,
.badge.success {
    background: #e4f7ec;
    color: #16834b;
}

.badge.rejected,
.badge.failed {
    background: #fde9e9;
    color: #bd3434;
}

.badge.processing {
    background: #e8f0ff;
    color: #315a9e;
}

.badge.unknown {
    background: #edf0f3;
    color: #64748b;
}

/* EMPTY STATE */

.empty-state {
    text-align: center;
    padding: 45px 20px;
    color: #718096;
}

.empty-state h3 {
    color: #063154;
    margin-bottom: 8px;
}

.no-results {
    display: none;
    text-align: center;
    padding: 25px;
    color: #718096;
}

/* MOBILE OVERLAY */

.overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.4);
    z-index: 999;
}

/* RESPONSIVE */

@media(max-width: 1100px) {

    .stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }

}

@media(max-width: 768px) {

    .sidebar {
        left: -260px;
    }

    .sidebar.show {
        left: 0;
    }

    .main {
        margin-left: 0;
    }

    .menu-btn {
        display: block;
    }

    .topbar {
        padding: 16px 18px;
    }

    .topbar h2 {
        font-size: 17px;
    }

    .admin-profile {
        display: none;
    }

    .container {
        padding: 20px 15px;
    }

    .table-header {
        flex-direction: column;
        align-items: stretch;
    }

    .search-box {
        width: 100%;
    }

}

@media(max-width: 480px) {

    .stats-grid {
        grid-template-columns: 1fr;
    }

    .page-heading h1 {
        font-size: 21px;
    }

    .table-section {
        padding: 15px;
    }

}

</style>

</head>

<body>

<!-- SIDEBAR -->

<aside class="sidebar" id="sidebar">

    <div class="logo">
        Invest<span>Pro</span>
    </div>

    <div class="sidebar-label">Main Menu</div>

    <a href="dashboard.php">Dashboard</a>

    <div class="sidebar-label">Management</div>

    <a href="manage_users.php">Manage Users</a>

    <a href="manage_deposits.php">Manage Deposits</a>

    <a href="manage_withdrawals.php">Manage Withdrawals</a>

    <a href="kyc_approval.php">KYC Verification</a>

    <a href="manage_transfers.php" class="active">Manage Transfers</a>

    <div class="sidebar-label">Investment</div>

    <a href="manage_plans.php">Investment Plans</a>

    <a href="mnage_cards.php">Manage Cards</a>

    <a href="logout.php" class="logout">Logout</a>

</aside>

<div class="overlay" id="overlay"></div>

<!-- MAIN CONTENT -->

<main class="main">

    <header class="topbar">

        <div style="display:flex;align-items:center;gap:15px;">

            <button class="menu-btn" id="menuBtn" type="button">
                ☰
            </button>

            <h2>Transfer Management</h2>

        </div>

        <div class="admin-profile">
            Administrator
        </div>

    </header>

    <div class="container">

        <div class="page-heading">

            <h1>All Transfers</h1>

            <p>Monitor and review transfers between InvestPro users.</p>

        </div>

        <?php if ($error !== ""): ?>

            <div class="alert error">
                <?php echo e($error); ?>
            </div>

        <?php endif; ?>

        <!-- STATISTICS -->

        <section class="stats-grid">

            <div class="stat-card">

                <h3>Total Transfers</h3>

                <h2>
                    <?php echo number_format((int)$stats['total']); ?>
                </h2>

            </div>

            <div class="stat-card pending">

                <h3>Pending Transfers</h3>

                <h2>
                    <?php echo number_format((int)$stats['pending']); ?>
                </h2>

            </div>

            <div class="stat-card completed">

                <h3>Completed Transfers</h3>

                <h2>
                    <?php echo number_format((int)$stats['completed']); ?>
                </h2>

            </div>

            <div class="stat-card rejected">

                <h3>Rejected Transfers</h3>

                <h2>
                    <?php echo number_format((int)$stats['rejected']); ?>
                </h2>

                <small>
                    Total transfer volume:
                    $<?php echo number_format((float)$stats['total_amount'], 2); ?>
                </small>

            </div>

        </section>

        <!-- TRANSFER TABLE -->

        <section class="table-section">

            <div class="table-header">

                <h3>Transfer History</h3>

                <input
                    type="text"
                    id="searchInput"
                    class="search-box"
                    placeholder="Search sender, receiver or ID..."
                >

            </div>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Transfer ID</th>
                            <th>Sender</th>
                            <th>Receiver</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>

                    </thead>

                    <tbody id="transferTable">

                        <?php if ($transfers && mysqli_num_rows($transfers) > 0): ?>

                            <?php while ($row = mysqli_fetch_assoc($transfers)): ?>

                                <?php
                                    $status = strtolower(trim($row['status'] ?? ''));

                                    $knownStatuses = [
                                        'pending',
                                        'completed',
                                        'approved',
                                        'rejected',
                                        'success',
                                        'failed',
                                        'processing'
                                    ];

                                    $badgeClass = in_array(
                                        $status,
                                        $knownStatuses,
                                        true
                                    ) ? $status : 'unknown';

                                    $date = !empty($row['created_at'])
                                        ? strtotime($row['created_at'])
                                        : false;
                                ?>

                                <tr>

                                    <td class="transfer-id">
                                        #<?php echo (int)$row['id']; ?>
                                    </td>

                                    <td class="username">
                                        <?php echo e($row['sender_name']); ?>
                                    </td>

                                    <td class="username">
                                        <?php echo e($row['receiver_name']); ?>
                                    </td>

                                    <td class="amount">
                                        $<?php echo number_format((float)$row['amount'], 2); ?>
                                    </td>

                                    <td>

                                        <span class="badge <?php echo e($badgeClass); ?>">
                                            <?php echo e(ucfirst($status ?: 'Unknown')); ?>
                                        </span>

                                    </td>

                                    <td class="date">

                                        <?php if ($date !== false): ?>

                                            <?php echo date('M d, Y - h:i A', $date); ?>

                                        <?php else: ?>

                                            Not available

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endwhile; ?>

                        <?php else: ?>

                            <tr>

                                <td colspan="6">

                                    <div class="empty-state">

                                        <h3>No Transfers Found</h3>

                                        <p>
                                            User transfers will appear here when transactions are made.
                                        </p>

                                    </div>

                                </td>

                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

                <div class="no-results" id="noResults">
                    No matching transfers found.
                </div>

            </div>

        </section>

    </div>

</main>

<script>

// MOBILE SIDEBAR

const sidebar = document.getElementById("sidebar");
const menuBtn = document.getElementById("menuBtn");
const overlay = document.getElementById("overlay");

menuBtn.addEventListener("click", function() {

    sidebar.classList.toggle("show");

    overlay.style.display = sidebar.classList.contains("show")
        ? "block"
        : "none";

});

overlay.addEventListener("click", function() {

    sidebar.classList.remove("show");
    overlay.style.display = "none";

});

// SEARCH TRANSFERS

const searchInput = document.getElementById("searchInput");
const table = document.getElementById("transferTable");
const noResults = document.getElementById("noResults");

searchInput.addEventListener("input", function() {

    const searchValue = this.value.toLowerCase().trim();

    const rows = table.querySelectorAll("tr");

    let visibleCount = 0;

    rows.forEach(function(row) {

        const text = row.textContent.toLowerCase();

        if (text.includes(searchValue)) {

            row.style.display = "";
            visibleCount++;

        } else {

            row.style.display = "none";

        }

    });

    noResults.style.display =
        visibleCount === 0 ? "block" : "none";

});

</script>

</body>
</html>