<?php
session_start();
require_once "../public/config.php";

// ADMIN AUTHENTICATION
if (!isset($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$error = "";
$success = "";

// HTML ESCAPING
function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// GENERATE CSRF TOKEN
if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

// HANDLE KYC APPROVAL AND REJECTION
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($csrfToken) ||
        !hash_equals($_SESSION['admin_csrf_token'], $csrfToken)
    ) {
        $error = "Invalid or expired request. Please refresh the page.";
    } else {

        $kyc_id = filter_input(
            INPUT_POST,
            'kyc_id',
            FILTER_VALIDATE_INT
        );

        $action = $_POST['action'] ?? '';

        if (
            !$kyc_id ||
            !in_array($action, ['approve', 'reject'], true)
        ) {
            $error = "Invalid KYC request.";
        } else {

            $newStatus = ($action === 'approve')
                ? 'Approved'
                : 'Rejected';

            $stmt = mysqli_prepare(
                $conn,
                "UPDATE kyc
                 SET status = ?
                 WHERE id = ?
                 AND status = 'Pending'"
            );

            if (!$stmt) {

                error_log("KYC update preparation failed: " . mysqli_error($conn));
                $error = "Unable to process this KYC request.";
            } else {

                mysqli_stmt_bind_param(
                    $stmt,
                    "si",
                    $newStatus,
                    $kyc_id
                );

                if (mysqli_stmt_execute($stmt)) {

                    if (mysqli_stmt_affected_rows($stmt) === 1) {

                        $success = ($action === 'approve')
                            ? "KYC application approved successfully."
                            : "KYC application rejected successfully.";

                        // Rotate token after successful processing
                        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
                    } else {

                        $error = "This KYC application was not found or has already been processed.";
                    }
                } else {

                    error_log("KYC update failed: " . mysqli_stmt_error($stmt));
                    $error = "Unable to update KYC status. Please try again.";
                }

                mysqli_stmt_close($stmt);
            }
        }
    }
}

// FETCH KYC STATISTICS
$statsQuery = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'Pending') AS pending,
        SUM(status = 'Approved') AS approved,
        SUM(status = 'Rejected') AS rejected
     FROM kyc"
);

$stats = $statsQuery
    ? mysqli_fetch_assoc($statsQuery)
    : [
        'total' => 0,
        'pending' => 0,
        'approved' => 0,
        'rejected' => 0
    ];

if (!$statsQuery) {
    error_log("KYC statistics query failed: " . mysqli_error($conn));
    $error = "Unable to load KYC statistics.";
}

// FETCH KYC APPLICATIONS
$kycs = mysqli_query(
    $conn,
    "SELECT kyc.*, users.username
     FROM kyc
     INNER JOIN users ON users.id = kyc.user_id
     ORDER BY kyc.id DESC"
);

if (!$kycs) {
    error_log("KYC list query failed: " . mysqli_error($conn));
    $error = "Unable to load KYC applications.";
}

// CHECK ID DOCUMENT FILES
function getKycDocument($filename)
{

    if (empty($filename) || !is_string($filename)) {
        return null;
    }

    // Prevent directory traversal
    $safeFilename = basename($filename);

    if ($safeFilename !== $filename) {
        return null;
    }

    $filePath = __DIR__ . "/../public/uploads/" . $safeFilename;

    if (!is_file($filePath)) {
        return null;
    }

    return "../public/uploads/" . rawurlencode($safeFilename);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>KYC Verification | InvestPro Admin</title>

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
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.04);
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

        /* ALERTS */

        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #e7f7ed;
            color: #187443;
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
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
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

        .stat-card.approved {
            border-left-color: #20a464;
        }

        .stat-card.rejected {
            border-left-color: #d9534f;
        }

        /* TABLE SECTION */

        .table-section {
            background: white;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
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
            min-width: 1450px;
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
            padding: 14px 12px;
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

        .personal-info {
            max-width: 170px;
            overflow-wrap: anywhere;
            line-height: 1.5;
        }

        /* DOCUMENT PREVIEW */

        .document-link {
            display: inline-block;
            text-decoration: none;
        }

        .document-link img {
            width: 65px;
            height: 65px;
            object-fit: cover;
            border-radius: 7px;
            border: 1px solid #dce3e9;
            transition: 0.2s;
        }

        .document-link img:hover {
            transform: scale(1.08);
            border-color: #2F9094;
        }

        .no-document {
            color: #94a3b8;
            font-size: 12px;
        }

        /* STATUS */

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

        .badge.approved {
            background: #e4f7ec;
            color: #16834b;
        }

        .badge.rejected {
            background: #fde9e9;
            color: #bd3434;
        }

        /* OCR STATUS */

        .badge.completed {
            background: #e4f7ec;
            color: #16834b;
        }

        .badge.review {
            background: #fff4dc;
            color: #a36b00;
        }

        .badge.failed {
            background: #fde9e9;
            color: #bd3434;
        }

        .ocr-info {
            max-width: 160px;
            overflow-wrap: anywhere;
            line-height: 1.5;
        }

        /* ACTION BUTTONS */

        .action-form {
            display: flex;
            gap: 5px;
        }

        .btn {
            border: none;
            padding: 8px 10px;
            border-radius: 6px;
            color: white;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
        }

        .green {
            background: #20a464;
        }

        .green:hover {
            background: #16834b;
        }

        .red {
            background: #d9534f;
        }

        .red:hover {
            background: #bd3434;
        }

        .gray {
            background: #94a3b8;
            display: inline-block;
            padding: 7px 12px;
            border-radius: 6px;
            color: white;
            font-size: 12px;
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 40px 20px;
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
            background: rgba(0, 0, 0, 0.4);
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

        <a href="kyc_approval.php" class="active">KYC Verification</a>

        <a href="manage_transfers.php">Manage Transfers</a>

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

                <h2>KYC Verification</h2>

            </div>

            <div class="admin-profile">
                Administrator
            </div>

        </header>

        <div class="container">

            <div class="page-heading">

                <h1>KYC Applications</h1>

                <p>Review users' identity information and verify submitted documents.</p>

            </div>

            <?php if ($success !== ""): ?>

                <div class="alert success">
                    <?php echo e($success); ?>
                </div>

            <?php endif; ?>

            <?php if ($error !== ""): ?>

                <div class="alert error">
                    <?php echo e($error); ?>
                </div>

            <?php endif; ?>

            <!-- STATISTICS -->

            <section class="stats-grid">

                <div class="stat-card">
                    <h3>Total Applications</h3>
                    <h2><?php echo number_format((int)$stats['total']); ?></h2>
                </div>

                <div class="stat-card pending">
                    <h3>Pending Applications</h3>
                    <h2><?php echo number_format((int)$stats['pending']); ?></h2>
                </div>

                <div class="stat-card approved">
                    <h3>Approved Applications</h3>
                    <h2><?php echo number_format((int)$stats['approved']); ?></h2>
                </div>

                <div class="stat-card rejected">
                    <h3>Rejected Applications</h3>
                    <h2><?php echo number_format((int)$stats['rejected']); ?></h2>
                </div>

            </section>

            <!-- KYC TABLE -->

            <section class="table-section">

                <div class="table-header">

                    <h3>Submitted KYC Documents</h3>

                    <input
                        type="text"
                        id="searchInput"
                        class="search-box"
                        placeholder="Search username, name, email or ID...">

                </div>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>
                                <th>Application ID</th>
                                <th>Username</th>
                                <th>Full Name</th>
                                <th>Date of Birth</th>
                                <th>Gender</th>
                                <th>Nationality</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Address</th>
                                <th>ID Type</th>
                                <th>ID Number</th>

                                <!-- OCR RESULTS -->
                                <th>OCR Full Name</th>
                                <th>OCR Date of Birth</th>
                                <th>OCR Nationality</th>
                                <th>OCR ID Number</th>
                                <th>OCR Status</th>

                                <th>Front ID</th>
                                <th>Back ID</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>

                        </thead>

                        <tbody id="kycTable">

                            <?php if ($kycs && mysqli_num_rows($kycs) > 0): ?>

                                <?php while ($row = mysqli_fetch_assoc($kycs)): ?>

                                    <?php
                                    $status = strtolower($row['status'] ?? 'pending');

                                    $badgeClass = in_array(
                                        $status,
                                        ['pending', 'approved', 'rejected'],
                                        true
                                    ) ? $status : 'pending';

                                    $frontDocument = getKycDocument($row['id_front'] ?? '');
                                    $backDocument = getKycDocument($row['id_back'] ?? '');
                                    ?>

                                    <tr>

                                        <td>
                                            #<?php echo (int)$row['id']; ?>
                                        </td>

                                        <td class="username">
                                            <?php echo e($row['username'] ?? 'Unknown User'); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['fullname'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['dob'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['gender'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['nationality'] ?? ''); ?>
                                        </td>

                                        <td class="personal-info">
                                            <?php echo e($row['email'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['phone'] ?? ''); ?>
                                        </td>

                                        <td class="personal-info">
                                            <?php echo e($row['address'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['id_type'] ?? ''); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['id_number'] ?? ''); ?>
                                        </td>

                                        <!-- OCR EXTRACTED INFORMATION -->

                                        <td class="ocr-info">
                                            <?php echo e($row['ocr_fullname'] ?? 'Not extracted'); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['ocr_dob'] ?? 'Not extracted'); ?>
                                        </td>

                                        <td>
                                            <?php echo e($row['ocr_nationality'] ?? 'Not extracted'); ?>
                                        </td>

                                        <td class="ocr-info">
                                            <?php echo e($row['ocr_id_number'] ?? 'Not extracted'); ?>
                                        </td>

                                        <!-- OCR STATUS -->

                                        <td>

                                            <?php
                                            $ocrStatus = $row['ocr_status'] ?? 'Not processed';

                                            $ocrBadgeClass = 'pending';

                                            if ($ocrStatus === 'Completed') {
                                                $ocrBadgeClass = 'completed';
                                            } elseif ($ocrStatus === 'Review required') {
                                                $ocrBadgeClass = 'review';
                                            } elseif ($ocrStatus === 'Failed') {
                                                $ocrBadgeClass = 'failed';
                                            }
                                            ?>

                                            <span class="badge <?php echo e($ocrBadgeClass); ?>">
                                                <?php echo e($ocrStatus); ?>
                                            </span>

                                        </td>

                                        <!-- FRONT ID -->

                                        <td>

                                            <?php if ($frontDocument): ?>

                                                <a
                                                    href="<?php echo e($frontDocument); ?>"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="document-link">

                                                    <img
                                                        src="<?php echo e($frontDocument); ?>"
                                                        alt="Front ID document">

                                                </a>

                                            <?php else: ?>

                                                <span class="no-document">Not available</span>

                                            <?php endif; ?>

                                        </td>

                                        <!-- BACK ID -->

                                        <td>

                                            <?php if ($backDocument): ?>

                                                <a
                                                    href="<?php echo e($backDocument); ?>"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="document-link">

                                                    <img
                                                        src="<?php echo e($backDocument); ?>"
                                                        alt="Back ID document">

                                                </a>

                                            <?php else: ?>

                                                <span class="no-document">Not available</span>

                                            <?php endif; ?>

                                        </td>

                                        <!-- STATUS -->

                                        <td>

                                            <span class="badge <?php echo e($badgeClass); ?>">
                                                <?php echo e(ucfirst($status)); ?>
                                            </span>

                                        </td>

                                        <!-- ACTION -->

                                        <td>

                                            <?php if ($status === 'pending'): ?>

                                                <form method="POST" class="action-form">

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?php echo e($_SESSION['admin_csrf_token']); ?>">

                                                    <input
                                                        type="hidden"
                                                        name="kyc_id"
                                                        value="<?php echo (int)$row['id']; ?>">

                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="approve"
                                                        class="btn green"
                                                        onclick="return confirm('Approve this KYC application?');">
                                                        Approve
                                                    </button>

                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="reject"
                                                        class="btn red"
                                                        onclick="return confirm('Reject this KYC application?');">
                                                        Reject
                                                    </button>

                                                </form>

                                            <?php else: ?>

                                                <span class="gray">Processed</span>

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endwhile; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="20">

                                        <div class="empty-state">

                                            <h3>No KYC Applications</h3>

                                            <p>
                                                User KYC submissions will appear here.
                                            </p>

                                        </div>

                                    </td>

                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                    <div class="no-results" id="noResults">
                        No matching KYC applications found.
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

            overlay.style.display = sidebar.classList.contains("show") ?
                "block" :
                "none";

        });

        overlay.addEventListener("click", function() {

            sidebar.classList.remove("show");
            overlay.style.display = "none";

        });

        // SEARCH KYC APPLICATIONS

        const searchInput = document.getElementById("searchInput");
        const table = document.getElementById("kycTable");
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