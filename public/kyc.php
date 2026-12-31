<?php

session_start();

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/ocr.php";
require_once __DIR__ . "/ocr_parser.php";


/* CHECK LOGIN */
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$message = "";
$message_type = "";

/* CSRF TOKEN */
if (empty($_SESSION['kyc_csrf_token'])) {
    $_SESSION['kyc_csrf_token'] = bin2hex(random_bytes(32));
}

/* HANDLE FORM SUBMISSION */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['submit'])) {

    /* VERIFY CSRF */
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['kyc_csrf_token'], $_POST['csrf_token'])
    ) {
        $message = "Invalid form submission. Please refresh and try again.";
        $message_type = "error";
    } else {

        $fullname    = trim($_POST['fullname'] ?? '');
        $dob         = trim($_POST['dob'] ?? '');
        $gender      = trim($_POST['gender'] ?? '');
        $nationality = trim($_POST['nationality'] ?? '');
        $email       = trim($_POST['email'] ?? '');
        $phone       = trim($_POST['phone'] ?? '');
        $address     = trim($_POST['address'] ?? '');
        $id_type     = trim($_POST['id_type'] ?? '');
        $id_number   = trim($_POST['id_number'] ?? '');

        /* VALIDATE REQUIRED FIELDS */
        if (
            empty($fullname) || empty($dob) || empty($gender) ||
            empty($nationality) || empty($email) || empty($phone) ||
            empty($address) || empty($id_type) || empty($id_number)
        ) {
            $message = "Please fill in all required fields.";
            $message_type = "error";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";
            $message_type = "error";
        } elseif (!in_array($gender, ['Male', 'Female', 'Other'], true)) {

            $message = "Please select a valid gender.";
            $message_type = "error";
        } elseif (!in_array($id_type, [
            'National ID',
            'Driver License',
            'International Passport'
        ], true)) {

            $message = "Please select a valid identification type.";
            $message_type = "error";
        } else {

            /* VALIDATE DATE OF BIRTH */
            $date = DateTime::createFromFormat('Y-m-d', $dob);

            if (!$date || $date->format('Y-m-d') !== $dob || $dob > date('Y-m-d')) {

                $message = "Please enter a valid date of birth.";
                $message_type = "error";
            } else {

                /* UPLOAD CONFIGURATION */
                $upload_dir = __DIR__ . "/uploads/";

                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0755, true);
                }

                $allowed_types = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp'
                ];

                $max_size = 5 * 1024 * 1024; // 5MB

                $front_file = $_FILES['id_front'] ?? null;
                $back_file  = $_FILES['id_back'] ?? null;

                /* CHECK FILE UPLOADS */
                if (
                    !$front_file || !$back_file ||
                    $front_file['error'] !== UPLOAD_ERR_OK ||
                    $back_file['error'] !== UPLOAD_ERR_OK
                ) {

                    $message = "Please upload both sides of your identification document.";
                    $message_type = "error";
                } elseif (
                    $front_file['size'] > $max_size ||
                    $back_file['size'] > $max_size
                ) {

                    $message = "Each uploaded image must not exceed 5MB.";
                    $message_type = "error";
                } else {

                    /* VERIFY ACTUAL FILE TYPES */
                    $finfo = new finfo(FILEINFO_MIME_TYPE);

                    $front_mime = $finfo->file($front_file['tmp_name']);
                    $back_mime  = $finfo->file($back_file['tmp_name']);

                    if (
                        !isset($allowed_types[$front_mime]) ||
                        !isset($allowed_types[$back_mime])
                    ) {

                        $message = "Only JPG, PNG and WEBP images are allowed.";
                        $message_type = "error";
                    } else {

                        /* GENERATE UNIQUE FILE NAMES */
                        $front_name = bin2hex(random_bytes(16)) .
                            "_front." . $allowed_types[$front_mime];

                        $back_name = bin2hex(random_bytes(16)) .
                            "_back." . $allowed_types[$back_mime];

                        $front_path = $upload_dir . $front_name;
                        $back_path  = $upload_dir . $back_name;

                        /* MOVE UPLOADED FILES */
                        $front_uploaded = move_uploaded_file(
                            $front_file['tmp_name'],
                            $front_path
                        );

                        $back_uploaded = false;

                        if ($front_uploaded) {
                            $back_uploaded = move_uploaded_file(
                                $back_file['tmp_name'],
                                $back_path
                            );
                        }

                        if (!$front_uploaded || !$back_uploaded) {

                            if (file_exists($front_path)) {
                                unlink($front_path);
                            }

                            if (file_exists($back_path)) {
                                unlink($back_path);
                            }

                            $message = "File upload failed. Please try again.";
                            $message_type = "error";
                        } else {

                            /* ==================================
   OCR DOCUMENT PROCESSING
================================== */

                            // Extract text from the front ID image
                            $ocr_text = extractDocumentText($front_path);

                            // Default OCR values
                            $ocr_fullname = null;
                            $ocr_dob = null;
                            $ocr_nationality = null;
                            $ocr_id_number = null;

                            $ocr_status = "Failed";

                            if ($ocr_text !== false) {

                                // Extract individual KYC information
                                $ocr_details = extractKYCDetails($ocr_text);

                                $ocr_fullname = $ocr_details['fullname'] ?? null;

                                $ocr_nationality = $ocr_details['nationality'] ?? null;

                                $ocr_id_number = $ocr_details['id_number'] ?? null;

                                // Convert OCR date from DD/MM/YYYY to YYYY-MM-DD
                                if (!empty($ocr_details['dob'])) {

                                    $ocr_date = DateTime::createFromFormat(
                                        'd/m/Y',
                                        $ocr_details['dob']
                                    );

                                    if (
                                        $ocr_date &&
                                        $ocr_date->format('d/m/Y') === $ocr_details['dob']
                                    ) {

                                        $ocr_dob = $ocr_date->format('Y-m-d');
                                    }
                                }

                                // Check whether all required OCR information was extracted
                                if (
                                    !empty($ocr_fullname) &&
                                    !empty($ocr_dob) &&
                                    !empty($ocr_nationality) &&
                                    !empty($ocr_id_number)
                                ) {

                                    // Normalize names for comparison
                                    $user_name = strtoupper(
                                        (string) preg_replace('/\s+/', ' ', trim($fullname))
                                    );

                                    $document_name = strtoupper(
                                        (string) preg_replace('/\s+/', ' ', trim($ocr_fullname))
                                    );

                                    // Normalize nationality
                                    $user_nationality = strtoupper(trim($nationality));

                                    $document_nationality = strtoupper(
                                        trim($ocr_nationality)
                                    );

                                    // Normalize identification numbers
                                    $user_id_number = strtoupper(
                                        (string) preg_replace('/\s+/', '', $id_number)
                                    );

                                    $document_id_number = strtoupper(
                                        (string) preg_replace('/\s+/', '', $ocr_id_number)
                                    );
                                    // Compare submitted information with OCR information
                                    if (
                                        $user_name === $document_name &&
                                        $dob === $ocr_dob &&
                                        $user_nationality === $document_nationality &&
                                        $user_id_number === $document_id_number
                                    ) {

                                        $ocr_status = "Completed";
                                    } else {

                                        $ocr_status = "Review required";
                                    }
                                } else {

                                    // Some information could not be extracted
                                    $ocr_status = "Review required";
                                }
                            }

                            // Record OCR processing time
                            $ocr_checked_at = date('Y-m-d H:i:s');

                            /* INSERT KYC INFORMATION */
                            $stmt = mysqli_prepare($conn, "
    INSERT INTO kyc
    (
        user_id,
        fullname,
        dob,
        gender,
        nationality,
        email,
        phone,
        address,
        id_type,
        id_number,
        id_front,
        id_back,
        ocr_fullname,
        ocr_dob,
        ocr_nationality,
        ocr_id_number,
        ocr_status,
        ocr_checked_at,
        status
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')
");

                            if ($stmt) {

                                $types = "i" . str_repeat("s", 17);

                                mysqli_stmt_bind_param(
                                    $stmt,
                                    $types,
                                    $user_id,
                                    $fullname,
                                    $dob,
                                    $gender,
                                    $nationality,
                                    $email,
                                    $phone,
                                    $address,
                                    $id_type,
                                    $id_number,
                                    $front_name,
                                    $back_name,
                                    $ocr_fullname,
                                    $ocr_dob,
                                    $ocr_nationality,
                                    $ocr_id_number,
                                    $ocr_status,
                                    $ocr_checked_at
                                );

                                if (mysqli_stmt_execute($stmt)) {

                                    $message = "Your KYC information has been submitted successfully. Please wait for admin verification.";
                                    $message_type = "success";

                                    /* PREVENT FORM RESUBMISSION */
                                    $_SESSION['kyc_csrf_token'] = bin2hex(random_bytes(32));
                                } else {

                                    unlink($front_path);
                                    unlink($back_path);

                                    $message = "Unable to submit your KYC information. Please try again.";
                                    $message_type = "error";
                                }

                                mysqli_stmt_close($stmt);
                            } else {

                                unlink($front_path);
                                unlink($back_path);

                                $message = "A database error occurred. Please try again.";
                                $message_type = "error";
                            }
                        }
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>KYC Verification | InvestPro</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Segoe UI', Arial, sans-serif;
        }

        body {
            background: #F5F8FA;
            min-height: 100vh;
            padding: 35px 15px;
            color: #263746;
        }

        /* MAIN CONTAINER */

        .container {
            width: 100%;
            max-width: 750px;
            margin: auto;
        }

        /* HEADER */

        .header {
            text-align: center;
            margin-bottom: 25px;
        }

        .logo {
            font-size: 27px;
            font-weight: 800;
            color: #063154;
            margin-bottom: 10px;
        }

        .logo span {
            color: #2F9094;
        }

        .header h2 {
            font-size: 25px;
            color: #063154;
            margin-bottom: 8px;
        }

        .header p {
            color: #718096;
            font-size: 14px;
            line-height: 1.6;
        }

        /* CARD */

        .card {
            background: white;
            padding: 35px;
            border-radius: 14px;
            box-shadow: 0 8px 30px rgba(6, 49, 84, 0.07);
            border: 1px solid #e8eef3;
        }

        /* INFORMATION BOX */

        .info-box {
            background: #edf7f7;
            border-left: 4px solid #2F9094;
            padding: 15px;
            border-radius: 7px;
            margin-bottom: 25px;
            color: #315b61;
            font-size: 13px;
            line-height: 1.7;
        }

        /* FORM SECTIONS */

        .section-title {
            font-size: 16px;
            color: #063154;
            font-weight: 700;
            margin: 25px 0 17px;
            padding-bottom: 10px;
            border-bottom: 1px solid #edf0f2;
        }

        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 8px;
            color: #34495e;
        }

        input,
        select {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #dce3e8;
            border-radius: 7px;
            outline: none;
            font-size: 14px;
            background: #fff;
            color: #263746;
            transition: 0.2s;
        }

        input:focus,
        select:focus {
            border-color: #2F9094;
            box-shadow: 0 0 0 3px rgba(47, 144, 148, 0.10);
        }

        input[type="file"] {
            background: #f8fafb;
            padding: 11px;
        }

        small {
            display: block;
            color: #84919d;
            font-size: 11px;
            margin-top: 6px;
        }

        /* GRID */

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0 18px;
        }

        /* FILE UPLOAD */

        .upload-box {
            background: #f8fafb;
            border: 1px dashed #b9cbd4;
            border-radius: 8px;
            padding: 17px;
            margin-bottom: 18px;
        }

        .upload-box label {
            color: #063154;
        }

        /* BUTTON */

        button {
            width: 100%;
            padding: 15px;
            background: #2F9094;
            border: none;
            border-radius: 8px;
            color: white;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s;
            margin-top: 10px;
        }

        button:hover {
            background: #24777b;
            transform: translateY(-1px);
        }

        /* MESSAGES */

        .message {
            padding: 13px;
            border-radius: 7px;
            margin-bottom: 20px;
            text-align: center;
            font-size: 13px;
            line-height: 1.6;
        }

        .error {
            background: #fff0f0;
            color: #c0392b;
            border: 1px solid #f5c6c6;
        }

        .success {
            background: #eaf8ef;
            color: #218447;
            border: 1px solid #bce5c9;
        }

        /* FOOTER */

        .footer {
            text-align: center;
            margin-top: 23px;
            font-size: 13px;
        }

        .footer a {
            color: #2F9094;
            text-decoration: none;
            font-weight: 600;
        }

        .footer a:hover {
            text-decoration: underline;
        }

        /* MOBILE */

        @media(max-width: 600px) {

            body {
                padding: 20px 12px;
            }

            .card {
                padding: 23px 17px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .header h2 {
                font-size: 21px;
            }

        }
    </style>

</head>

<body>

    <div class="container">

        <div class="header">

            <div class="logo">
                Invest<span>Pro</span>
            </div>

            <h2>KYC Verification</h2>

            <p>
                Verify your identity to access all InvestPro account features.
            </p>

        </div>


        <div class="card">

            <div class="info-box">

                <strong>Important Information</strong><br>

                Please provide accurate personal information and upload
                clear images of both sides of your identification document.

                Accepted formats: JPG, PNG and WEBP. Maximum size: 5MB per image.

            </div>


            <?php if (!empty($message)): ?>

                <div class="message <?= $message_type ?>">
                    <?= htmlspecialchars($message) ?>
                </div>

            <?php endif; ?>


            <form method="POST" enctype="multipart/form-data">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['kyc_csrf_token']) ?>">


                <h3 class="section-title">
                    Personal Information
                </h3>


                <div class="form-group">

                    <label>Full Name</label>

                    <input
                        type="text"
                        name="fullname"
                        placeholder="Enter your full name"
                        maxlength="150"
                        required>

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>Date of Birth</label>

                        <input
                            type="date"
                            name="dob"
                            max="<?= date('Y-m-d') ?>"
                            required>

                    </div>


                    <div class="form-group">

                        <label>Gender</label>

                        <select name="gender" required>

                            <option value="">Select Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option>

                        </select>

                    </div>

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>Nationality</label>

                        <input
                            type="text"
                            name="nationality"
                            placeholder="e.g. Nigerian"
                            maxlength="100"
                            required>

                    </div>


                    <div class="form-group">

                        <label>Email Address</label>

                        <input
                            type="email"
                            name="email"
                            placeholder="Enter your email"
                            maxlength="150"
                            required>

                    </div>

                </div>


                <div class="form-group">

                    <label>Phone Number</label>

                    <input
                        type="tel"
                        name="phone"
                        placeholder="Enter your phone number"
                        maxlength="30"
                        required>

                </div>


                <div class="form-group">

                    <label>Residential Address</label>

                    <input
                        type="text"
                        name="address"
                        placeholder="Enter your residential address"
                        maxlength="255"
                        required>

                </div>


                <h3 class="section-title">
                    Identification Details
                </h3>


                <div class="form-group">

                    <label>Identification Type</label>

                    <select name="id_type" required>

                        <option value="">Select ID Type</option>

                        <option value="National ID">National ID</option>

                        <option value="Driver License">Driver License</option>

                        <option value="International Passport">
                            International Passport
                        </option>

                    </select>

                </div>


                <div class="form-group">

                    <label>Identification Number</label>

                    <input
                        type="text"
                        name="id_number"
                        placeholder="Enter your ID number"
                        maxlength="100"
                        required>

                </div>


                <h3 class="section-title">
                    Upload Identification Documents
                </h3>


                <div class="upload-box">

                    <label>Front Side of ID</label>

                    <input
                        type="file"
                        name="id_front"
                        accept=".jpg,.jpeg,.png,.webp"
                        required>

                    <small>
                        Upload a clear image of the front side. Maximum 5MB.
                    </small>

                </div>


                <div class="upload-box">

                    <label>Back Side of ID</label>

                    <input
                        type="file"
                        name="id_back"
                        accept=".jpg,.jpeg,.png,.webp"
                        required>

                    <small>
                        Upload a clear image of the back side. Maximum 5MB.
                    </small>

                </div>


                <button type="submit" name="submit">
                    Submit KYC Verification
                </button>

            </form>

        </div>


        <div class="footer">

            <a href="dashboard.php">← Back to Dashboard</a>

        </div>

    </div>

</body>

</html>