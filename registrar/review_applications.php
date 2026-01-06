<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '../PHPMailer/src/Exception.php';
require '../PHPMailer/src/PHPMailer.php';
require '../PHPMailer/src/SMTP.php';

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Fetch active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Handle single application status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $appId = (int)$_POST['application_id'];
    $newStatus = sanitize($_POST['new_status']);

    $updateSql = "UPDATE student_applications 
                  SET application_status = ?, reviewed_by = ?, reviewed_at = NOW() 
                  WHERE id = ?";
    $stmt = $conn->prepare($updateSql);
    $stmt->bind_param("sii", $newStatus, $_SESSION['user_id'], $appId);

    if ($stmt->execute()) {
        logAudit($conn, $_SESSION['user_id'], 'Updated Application Status', 'student_applications', $appId, null, json_encode(['new_status' => $newStatus]));
        $message = "Application status updated successfully.";
        $messageType = "success";
    } else {
        $message = "Failed to update status: " . $stmt->error;
        $messageType = "error";
    }
    $stmt->close();
}

// Handle batch exam scheduling
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['schedule_exam_batch'])) {
    $conn->begin_transaction();

    try {
        $selectedApps = $_POST['selected_applications'] ?? [];
        $examDate = sanitize($_POST['exam_date']);
        $examTime = sanitize($_POST['exam_time']);
        $examRoom = sanitize($_POST['exam_room']);
        $examBatch = sanitize($_POST['exam_batch']);

        if (empty($selectedApps)) {
            throw new Exception("No applications selected for scheduling.");
        }
        if (!DateTime::createFromFormat('Y-m-d', $examDate)) {
            throw new Exception("Invalid exam date format.");
        }
        if (!DateTime::createFromFormat('H:i', $examTime)) {
            throw new Exception("Invalid exam time format.");
        }
        if (empty($examRoom) || empty($examBatch)) {
            throw new Exception("Exam room and batch are required.");
        }

        $updateSql = "UPDATE student_applications 
                      SET exam_scheduled = 1, 
                          exam_date = ?, 
                          exam_time = ?, 
                          exam_room = ?, 
                          exam_batch = ?, 
                          exam_status = 'scheduled',
                          application_status = 'under_review'
                      WHERE id = ?";
        $updateStmt = $conn->prepare($updateSql);

        $selectStmt = $conn->prepare("SELECT id, email, first_name, last_name, application_number FROM student_applications WHERE id = ?");

        $logStmt = $conn->prepare("INSERT INTO email_logs 
            (recipient_email, recipient_name, subject, body, email_type, application_id, sent_by, status)
            VALUES (?, ?, ?, ?, 'exam_schedule', ?, ?, ?)");

        $updatedCount = 0;

        foreach ($selectedApps as $appId) {
            $appId = (int)$appId;

            $updateStmt->bind_param("ssssi", $examDate, $examTime, $examRoom, $examBatch, $appId);
            if (!$updateStmt->execute()) {
                throw new Exception("Failed to update application ID {$appId}: " . $updateStmt->error);
            }
            $updatedCount++;

            $selectStmt->bind_param("i", $appId);
            $selectStmt->execute();
            $applicant = $selectStmt->get_result()->fetch_assoc();

            if (!$applicant) continue;

            $emailSubject = "Entrance Examination Schedule - " . SITE_NAME;
            $emailBody = "
                <html><body style='font-family: Arial, sans-serif;'>
                    <h2 style='color: #007bff;'>Entrance Examination Scheduled</h2>
                    <p>Dear <strong>{$applicant['first_name']} {$applicant['last_name']}</strong>,</p>
                    <p>Your application has been reviewed and you are scheduled for the entrance examination.</p>
                    <div style='background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; margin: 20px 0;'>
                        <h3 style='margin-top: 0; color: #856404;'>Examination Details:</h3>
                        <p><strong>Application Number:</strong> {$applicant['application_number']}</p>
                        <p><strong>Exam Date:</strong> " . date('F d, Y', strtotime($examDate)) . "</p>
                        <p><strong>Exam Time:</strong> " . date('h:i A', strtotime($examTime)) . "</p>
                        <p><strong>Room:</strong> {$examRoom}</p>
                        <p><strong>Batch:</strong> {$examBatch}</p>
                    </div>
                    <p>Best regards,<br><strong>" . SITE_NAME . " Registrar's Office</strong></p>
                </body></html>";

            $mail = new PHPMailer(true);
            $emailStatus = 'failed'; 

            try {
                $mail->isSMTP();
                $mail->Host       = MAIL_HOST;       
                $mail->SMTPAuth   = true;            
                $mail->Username   = MAIL_USER;      
                $mail->Password   = MAIL_PASS;       
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                $mail->Port       = 465;             

                $mail->setFrom(MAIL_USER, SITE_NAME . ' Registrar\'s Office');
                $mail->addAddress($applicant['email'], $applicant['first_name'] . ' ' . $applicant['last_name']); 

                $mail->isHTML(true);
                $mail->Subject = $emailSubject;
                $mail->Body    = $emailBody;
                $mail->AltBody = strip_tags($emailBody); 

                $mail->send();
                $emailStatus = 'sent';
            } catch (Exception $e) {
                error_log("PHPMailer Error (Batch Exam) for application {$applicant['application_number']}: {$mail->ErrorInfo}");
                $emailStatus = 'failed';
            }

            $recipientName = $applicant['first_name'] . ' ' . $applicant['last_name'];
            $logStmt->bind_param("sssiiss", 
                $applicant['email'], 
                $recipientName, 
                $emailSubject, 
                $emailBody, 
                $applicant['id'], 
                $_SESSION['user_id'], 
                $emailStatus
            );
            $logStmt->execute();
        }

        logAudit($conn, $_SESSION['user_id'], 'Batch Exam Scheduling', 'student_applications', null, null, json_encode(['count' => $updatedCount, 'batch' => $examBatch]));
        $conn->commit();

        $message = "Examination successfully scheduled for {$updatedCount} applicant(s). Email notifications sent.";
        $messageType = "success";
    } catch (Exception $e) {
        $conn->rollback();
        $message = "Failed to schedule examination: " . $e->getMessage();
        $messageType = "error";
    }
}

// Handle individual exam scheduling
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['schedule_individual_exam'])) {
    $conn->begin_transaction();
    
    try {
        $appId = (int)$_POST['application_id'];
        $examDate = sanitize($_POST['exam_date']);
        $examTime = sanitize($_POST['exam_time']);
        $examRoom = sanitize($_POST['exam_room']);
        $examBatch = sanitize($_POST['exam_batch']);

        if (!$appId) {
            throw new Exception("Invalid application ID.");
        }

        $applicantQuery = "SELECT * FROM student_applications WHERE id = ?";
        $stmt = $conn->prepare($applicantQuery);
        $stmt->bind_param("i", $appId);
        $stmt->execute();
        $applicant = $stmt->get_result()->fetch_assoc();

        if (!$applicant) {
            throw new Exception("Application not found.");
        }

        $updateSql = "UPDATE student_applications 
                      SET exam_scheduled = 1, 
                          exam_date = ?, 
                          exam_time = ?, 
                          exam_room = ?, 
                          exam_batch = ?, 
                          exam_status = 'scheduled',
                          application_status = 'under_review'
                      WHERE id = ?";
        
        $stmt = $conn->prepare($updateSql);
        $stmt->bind_param("ssssi", $examDate, $examTime, $examRoom, $examBatch, $appId);
        
        if (!$stmt->execute()) {
            throw new Exception("Failed to schedule examination.");
        }

        $emailSubject = "Entrance Examination Schedule - " . SITE_NAME;
        $emailBody = "
            <html><body style='font-family: Arial, sans-serif;'>
                <h2>Entrance Examination Schedule</h2>
                <p>Dear <strong>{$applicant['first_name']} {$applicant['last_name']}</strong>,</p>
                <p><strong>Date:</strong> " . date('F d, Y', strtotime($examDate)) . "</p>
                <p><strong>Time:</strong> " . date('h:i A', strtotime($examTime)) . "</p>
                <p><strong>Room:</strong> {$examRoom}</p>
                <p><strong>Batch:</strong> {$examBatch}</p>
                <p>Best regards,<br><strong>" . SITE_NAME . "</strong></p>
            </body></html>";

        $mail = new PHPMailer(true);
        $emailSent = false; 
        $emailStatus = 'failed'; 

        try {
            $mail->isSMTP();
            $mail->Host       = MAIL_HOST;       
            $mail->SMTPAuth   = true;            
            $mail->Username   = MAIL_USER;      
            $mail->Password   = MAIL_PASS;       
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $mail->Port       = 465;             

            $mail->setFrom(MAIL_USER, SITE_NAME . ' Registrar\'s Office');
            $mail->addAddress($applicant['email'], $applicant['first_name'] . ' ' . $applicant['last_name']); 

            $mail->isHTML(true);
            $mail->Subject = $emailSubject;
            $mail->Body    = $emailBody;
            $mail->AltBody = strip_tags($emailBody); 

            $mail->send();
            $emailSent = true;
            $emailStatus = 'sent';
        } catch (Exception $e) {
            error_log("PHPMailer Error (Individual Exam): {$mail->ErrorInfo}");
            $emailSent = false;
            $emailStatus = 'failed';
        }

        $logQuery = "INSERT INTO email_logs (
            recipient_email, recipient_name, subject, body, 
            email_type, application_id, sent_by, status
        ) VALUES (?, ?, ?, ?, 'exam_schedule', ?, ?, ?)";
        
        $stmt = $conn->prepare($logQuery);
        $recipientName = $applicant['first_name'] . ' ' . $applicant['last_name'];
        $stmt->bind_param(
            "ssssiss",
            $applicant['email'],
            $recipientName,
            $emailSubject,
            $emailBody,
            $appId,
            $_SESSION['user_id'],
            $emailStatus
        );
        $stmt->execute();

        logAudit($conn, $_SESSION['user_id'], 'Individual Exam Scheduled', 'student_applications', $appId, null, 
                json_encode(['date' => $examDate, 'time' => $examTime, 'batch' => $examBatch]));

        $conn->commit();
        $message = "Examination scheduled successfully for " . $applicant['first_name'] . " " . $applicant['last_name'] . 
                  ". Email notification " . ($emailSent ? "sent." : "failed to send.");
        $messageType = "success";

    } catch (Exception $e) {
        $conn->rollback();
        $message = "Failed to schedule examination: " . $e->getMessage();
        $messageType = "error";
    }
}

// Application filters
$filterStatus = isset($_GET['status']) ? sanitize($_GET['status']) : 'all';
$filterCollege = isset($_GET['college']) ? (int)$_GET['college'] : 0;
$searchTerm = isset($_GET['search']) ? sanitize($_GET['search']) : '';

$sql = "SELECT sa.*, 
        col.college_name, col.college_code,
        c.course_name, c.course_code,
        CONCAT(u.first_name, ' ', u.last_name) AS reviewer_name
        FROM student_applications sa
        LEFT JOIN colleges col ON sa.selected_college_id = col.id
        LEFT JOIN courses c ON sa.first_choice_course_id = c.id
        LEFT JOIN users u ON sa.reviewed_by = u.id
        WHERE sa.application_status IN ('pending', 'under_review')
        AND sa.exam_status IN ('not_scheduled', 'scheduled')";

if ($filterStatus !== 'all') {
    $sql .= " AND sa.application_status = '" . $conn->real_escape_string($filterStatus) . "'";
}
if ($filterCollege > 0) {
    $sql .= " AND sa.selected_college_id = " . $filterCollege;
}
if (!empty($searchTerm)) {
    $safe = $conn->real_escape_string($searchTerm);
    $sql .= " AND (sa.application_number LIKE '%{$safe}%' 
              OR sa.first_name LIKE '%{$safe}%'
              OR sa.last_name LIKE '%{$safe}%'
              OR sa.email LIKE '%{$safe}%')";
}
$sql .= " ORDER BY sa.application_date DESC";

$applications = $db->query($sql);

// Fetch colleges for filter dropdown
$colleges = $db->query("SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name");

// Stats summary
$statsQuery = "SELECT 
    COUNT(*) AS total,
    SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) AS pending,
    SUM(CASE WHEN application_status = 'under_review' AND exam_scheduled = 1 THEN 1 ELSE 0 END) AS under_review,
    SUM(CASE WHEN exam_scheduled = 1 AND exam_status = 'scheduled' THEN 1 ELSE 0 END) AS exam_scheduled
    FROM student_applications
    WHERE application_status IN ('pending', 'under_review')";
$stats = $db->query($statsQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Applications - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085;
            --primary-dark: #138d75;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            overflow-x: hidden;
        }

        /* Navbar */
        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .logout-link { color: #e74c3c; text-decoration: none; font-weight: 500; }

        /* Sidebar */
        .sidebar-container {
            position: fixed;
            left: 0;
            top: 60px;
            bottom: 0;
            width: 15px;
            z-index: 2000;
            transition: width 0.3s ease;
        }
        
        .sidebar-content {
            background: var(--text-dark);
            height: 100%;
            width: 250px;
            position: absolute;
            left: -250px;
            transition: left 0.3s ease;
            padding: 20px 0;
            overflow-y: auto;
            box-shadow: 5px 0 15px rgba(0,0,0,0.1);
        }

        .sidebar-header {
            color: #bdc3c7;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 1px;
            padding: 10px 25px;
            margin-bottom: 10px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }

        .sidebar-container:hover {
            width: 250px;
        }
        .sidebar-container:hover .sidebar-content {
            left: 0;
        }
        
        .body-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.6);
            z-index: 1500;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s ease;
        }

        .sidebar-container:hover ~ .body-overlay {
            opacity: 1;
            pointer-events: auto;
        }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
            position: relative;
        }
        .side-link:hover {
            background: rgba(255,255,255,0.05);
            border-left-color: var(--primary);
        }
        .side-icon { width: 25px; margin-right: 10px; text-align: center; }
        .side-badge {
            position: absolute;
            right: 15px;
            background: #e74c3c;
            color: white;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: 600;
        }

        .sidebar-trigger-cue {
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 40px;
            background: var(--primary);
            border-radius: 0 4px 4px 0;
            opacity: 0.6;
        }

        /* Main Content */
        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
            transition: filter 0.3s;
        }

        .welcome-section {
            text-align: center;
            margin-bottom: 50px;
        }
        .welcome-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .welcome-meta {
            font-size: 13px;
            color: var(--text-light);
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }
        .welcome-meta strong { color: var(--primary); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 50px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.03);
            border-color: var(--primary);
        }
        .stat-value {
            font-size: 32px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 5px;
            line-height: 1;
        }
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        /* Cards */
        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
            overflow: hidden;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }

        /* Filter Bar */
        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .filter-bar select, .filter-bar input {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 140px;
        }
        .filter-bar input[type="text"] {
            flex: 1;
            min-width: 200px;
        }

        /* Batch Panel */
        .batch-panel {
            padding: 20px 25px;
            background: #fff8e1;
            border-bottom: 1px solid #ffe0b2;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .batch-label {
            font-size: 13px;
            font-weight: 600;
            color: #d35400;
        }

        /* Table */
        .table-container {
            overflow-x: auto;
        }
        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .table th {
            text-align: left;
            padding: 12px 20px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
        }
        .table td {
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td {
            border-bottom: none;
        }
        .table tbody tr:hover {
            background: #f8f9ff;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-pending { background: #fff3cd; color: #856404; }
        .badge-under_review { background: #d1ecf1; color: #0c5460; }
        .badge-scheduled { background: #d4edda; color: #155724; }
        .badge-not_scheduled { background: #f8d7da; color: #721c24; }

        /* Buttons */
        .btn {
            padding: 8px 16px;
            border-radius: 5px;
            border: none;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s;
        }
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        .btn-primary:hover {
            background: var(--primary-dark);
        }
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        /* Alert */
        .alert {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-success {
            background: #d4edda;
            border-left-color: #27ae60;
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            border-left-color: #e74c3c;
            color: #721c24;
        }

        /* Modal */
        .modal {
            display: none;
            position: fixed;
            z-index: 3000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            backdrop-filter: blur(2px);
        }
        .modal-content {
            background: white;
            margin: 5% auto;
            padding: 0;
            width: 90%;
            max-width: 600px;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
            overflow: hidden;
        }
        .modal-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #fafafa;
        }
        .modal-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .close-btn {
            font-size: 24px;
            color: var(--text-light);
            cursor: pointer;
            border: none;
            background: none;
        }
        .modal-body {
            padding: 25px;
            max-height: 70vh;
            overflow-y: auto;
        }
        .form-group {
            margin-bottom: 15px;
        }
        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: var(--text-light);
            margin-bottom: 5px;
            text-transform: uppercase;
        }
        .form-input {
            width: 100%;
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 14px;
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .applicant-summary {
            background: #f0f0f0;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.6;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .filter-bar, .batch-panel {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select, .filter-bar input, .batch-panel input, .batch-panel button {
                width: 100%;
            }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Registrar Portal
        </div>
        <div class="user-menu">
            <span><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>

        <div class="sidebar-content">
            <div class="sidebar-header">Quick Actions</div>
            
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
            <a href="review_applications.php" class="side-link">
                <span class="side-icon">📋</span> Review Applications
                <?php if ($stats['pending'] > 0): ?>
                    <span class="side-badge"><?php echo $stats['pending']; ?></span>
                <?php endif; ?>
            </a>
            <a href="exam_management.php" class="side-link">
                <span class="side-icon">📝</span> Exam Management
            </a>
            <a href="migrate_students.php" class="side-link">
                <span class="side-icon">🎓</span> Migrate Students
            </a>
            <a href="batch_promotion.php" class="side-link">
                <span class="side-icon">📈</span> Batch Promotion
            </a>
            <a href="section_management.php" class="side-link">
                <span class="side-icon">📚</span> Section Management
            </a>
            <a href="student_records.php" class="side-link">
                <span class="side-icon">📋</span> Student Records
            </a>
            <a href="generate_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Generate COR
            </a>
            <a href="reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Review Applications</h1>
            <div class="welcome-meta">
                <strong><?php echo htmlspecialchars($activeYear['year_name']); ?></strong>
                <?php if ($activeYear['semester']): ?>
                    &nbsp;&bull;&nbsp; <?php echo htmlspecialchars($activeYear['semester']); ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total']); ?></div>
                <div class="stat-label">Total Applications</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['pending']); ?></div>
                <div class="stat-label">Pending Review</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['under_review']); ?></div>
                <div class="stat-label">Under Review</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['exam_scheduled']); ?></div>
                <div class="stat-label">Exam Scheduled</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Application Management</div>
            </div>
            
            <form method="GET" action="" class="filter-bar">
                <select name="status" onchange="this.form.submit()">
                    <option value="all" <?php echo ($filterStatus === 'all') ? 'selected' : ''; ?>>All Status</option>
                    <option value="pending" <?php echo ($filterStatus === 'pending') ? 'selected' : ''; ?>>Pending</option>
                    <option value="under_review" <?php echo ($filterStatus === 'under_review') ? 'selected' : ''; ?>>Under Review</option>
                </select>
                <select name="college" onchange="this.form.submit()">
                    <option value="0">All Colleges</option>
                    <?php 
                    $colleges->data_seek(0);
                    while ($college = $colleges->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $college['id']; ?>" <?php echo ($filterCollege == $college['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($college['college_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                <input type="text" name="search" placeholder="Search applicant..." value="<?php echo htmlspecialchars($searchTerm); ?>">
                <button type="submit" class="btn btn-primary">Filter</button>
            </form>

            <form method="POST" action="" id="batchExamForm" class="batch-panel">
                <span class="batch-label">Batch Schedule:</span>
                <input type="date" name="exam_date" required min="<?php echo date('Y-m-d'); ?>" style="padding: 8px; border: 1px solid var(--border); border-radius: 5px; font-size: 13px;">
                <input type="time" name="exam_time" required style="padding: 8px; border: 1px solid var(--border); border-radius: 5px; font-size: 13px;">
                <input type="text" name="exam_room" placeholder="Room" required style="padding: 8px; width: 100px; border: 1px solid var(--border); border-radius: 5px; font-size: 13px;">
                <input type="text" name="exam_batch" placeholder="Batch Name" required style="padding: 8px; width: 120px; border: 1px solid var(--border); border-radius: 5px; font-size: 13px;">
                <button type="submit" name="schedule_exam_batch" class="btn btn-primary" onclick="return validateBatchSelection()">
                    Schedule Selected
                </button>
            </form>
            
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 40px;"><input type="checkbox" id="selectAll" onclick="toggleSelectAll()"></th>
                            <th>App ID</th>
                            <th>Name</th>
                            <th>College</th>
                            <th>Program</th>
                            <th>Status</th>
                            <th>Exam</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($applications->num_rows > 0): ?>
                            <?php while ($app = $applications->fetch_assoc()): ?>
                                <tr>
                                    <td>
                                        <?php if ($app['exam_status'] === 'not_scheduled'): ?>
                                            <input type="checkbox" name="selected_applications[]" form="batchExamForm" value="<?php echo $app['id']; ?>" class="app-checkbox">
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo htmlspecialchars($app['application_number']); ?></code></td>
                                    <td><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?></td>
                                    <td><?php echo htmlspecialchars($app['college_code']); ?></td>
                                    <td><?php echo htmlspecialchars($app['course_code']); ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $app['application_status']; ?>">
                                            <?php echo ucwords(str_replace('_', ' ', $app['application_status'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $app['exam_status']; ?>">
                                            <?php echo ucwords(str_replace('_', ' ', $app['exam_status'])); ?>
                                        </span>
                                    </td>
                                    <td><small><?php echo date('M d', strtotime($app['application_date'])); ?></small></td>
                                    <td>
                                        <button onclick="viewApplication(<?php echo $app['id']; ?>)" class="btn btn-primary btn-sm">View</button>
                                        <?php if ($app['exam_status'] === 'not_scheduled'): ?>
                                            <button onclick="scheduleIndividualExam(<?php echo $app['id']; ?>)" class="btn btn-secondary btn-sm">Schedule</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="9" class="empty-state">No applications found</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- View Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Application Details</div>
                <button class="close-btn" onclick="closeModal('viewModal')">&times;</button>
            </div>
            <div class="modal-body" id="viewModalBody">
                <div style="text-align:center; padding:20px; color: #999;">Loading...</div>
            </div>
        </div>
    </div>

    <!-- Schedule Modal -->
    <div id="scheduleModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Schedule Examination</div>
                <button class="close-btn" onclick="closeModal('scheduleModal')">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" action="">
                    <input type="hidden" name="application_id" id="scheduleAppId">
                    
                    <div id="applicantSummary" class="applicant-summary"></div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Exam Date</label>
                            <input type="date" name="exam_date" class="form-input" required min="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="form-group">
                            <label>Exam Time</label>
                            <input type="time" name="exam_time" class="form-input" required>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Room</label>
                            <input type="text" name="exam_room" class="form-input" placeholder="e.g. Room 101" required>
                        </div>
                        <div class="form-group">
                            <label>Batch Name</label>
                            <input type="text" name="exam_batch" class="form-input" placeholder="e.g. Batch A" required>
                        </div>
                    </div>
                    
                    <div style="text-align:right; margin-top:20px;">
                        <button type="button" onclick="closeModal('scheduleModal')" class="btn btn-secondary">Cancel</button>
                        <button type="submit" name="schedule_individual_exam" class="btn btn-primary">Confirm Schedule</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function toggleSelectAll() {
            const checkboxes = document.querySelectorAll('.app-checkbox');
            const master = document.getElementById('selectAll');
            checkboxes.forEach(cb => cb.checked = master.checked);
        }

        function validateBatchSelection() {
            const selected = document.querySelectorAll('.app-checkbox:checked').length;
            if (selected === 0) {
                alert('Please select at least one application.');
                return false;
            }
            return confirm(`Schedule exam for ${selected} applicant(s)?`);
        }

        function viewApplication(id) {
            document.getElementById('viewModal').style.display = 'block';
            fetch('get_application_details.php?id=' + id)
                .then(r => r.text())
                .then(html => {
                    document.getElementById('viewModalBody').innerHTML = html;
                })
                .catch(() => {
                    document.getElementById('viewModalBody').innerHTML = '<div style="text-align:center; padding:20px; color: #e74c3c;">Failed to load details</div>';
                });
        }

        function scheduleIndividualExam(id) {
            fetch('get_application_details.php?id=' + id + '&basic=1')
                .then(r => r.json())
                .then(data => {
                    document.getElementById('scheduleAppId').value = id;
                    document.getElementById('applicantSummary').innerHTML = `
                        <strong>Applicant:</strong> ${data.first_name} ${data.last_name}<br>
                        <strong>App Number:</strong> ${data.application_number}<br>
                        <strong>Course:</strong> ${data.course_code}
                    `;
                    document.getElementById('scheduleModal').style.display = 'block';
                })
                .catch(() => {
                    alert('Failed to load applicant details');
                });
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }

        window.onclick = function(e) {
            if (e.target.classList.contains('modal')) {
                e.target.style.display = 'none';
            }
        }
    </script>

</body>
</html>