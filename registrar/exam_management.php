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
$user = getCurrentUser();
$conn = $db->getConnection();

$message = '';
$messageType = '';

// Fetch active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Handle passing score configuration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_passing_score'])) {
    $passingScore = (float)sanitize($_POST['passing_score']);
    $totalScore = (float)sanitize($_POST['total_score']);
    $collegeId = !empty($_POST['college_id']) ? (int)$_POST['college_id'] : null;
    $isEnabled = isset($_POST['is_enabled']) ? 1 : 0;

    $checkSql = "SELECT id FROM exam_configuration WHERE school_year_id = ? AND college_id " . ($collegeId ? "= ?" : "IS NULL");
    $checkStmt = $conn->prepare($checkSql);
    $collegeId ? $checkStmt->bind_param("ii", $activeYear['id'], $collegeId) : $checkStmt->bind_param("i", $activeYear['id']);
    $checkStmt->execute();
    $exists = $checkStmt->get_result()->num_rows > 0;

    if ($exists) {
        $updateSql = "UPDATE exam_configuration 
                      SET passing_score = ?, total_score = ?, is_enabled = ?, configured_by = ?, updated_at = NOW() 
                      WHERE school_year_id = ? AND college_id " . ($collegeId ? "= ?" : "IS NULL");
        $stmt = $conn->prepare($updateSql);
        $collegeId
            ? $stmt->bind_param("ddiiii", $passingScore, $totalScore, $isEnabled, $_SESSION['user_id'], $activeYear['id'], $collegeId)
            : $stmt->bind_param("ddiii", $passingScore, $totalScore, $isEnabled, $_SESSION['user_id'], $activeYear['id']);
    } else {
        $insertSql = "INSERT INTO exam_configuration (school_year_id, college_id, passing_score, total_score, is_enabled, configured_by)
                      VALUES (?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($insertSql);
        $stmt->bind_param("iiddii", $activeYear['id'], $collegeId, $passingScore, $totalScore, $isEnabled, $_SESSION['user_id']);
    }

    $stmt->execute();
    logAudit($conn, $_SESSION['user_id'], 'Updated Exam Config', 'exam_configuration', null, null, json_encode(['passing_score' => $passingScore]));
    $message = "Exam configuration saved successfully.";
    $messageType = "success";
}

// Handle individual score entry with approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_exam_score'])) {
    $conn->begin_transaction();
    try {
        $appId = (int)$_POST['application_id'];
        $examScore = (float)$_POST['exam_score'];
        $totalScore = (float)$_POST['exam_total_score'];
        $passingScore = (float)$_POST['exam_passing_score'];
        $examStatus = ($examScore >= $passingScore) ? 'passed' : 'failed';
        
        // CRITICAL: If passed, set application_status to 'approved' for migration
        $newApplicationStatus = ($examStatus === 'passed') ? 'approved' : 'under_review';

        $updateSql = "UPDATE student_applications
                      SET exam_score = ?, 
                          exam_total_score = ?, 
                          exam_passing_score = ?, 
                          exam_status = ?,
                          application_status = ?,
                          exam_graded_by = ?, 
                          exam_graded_at = NOW()
                      WHERE id = ?";
        $stmt = $conn->prepare($updateSql);
        $stmt->bind_param("dddssii", $examScore, $totalScore, $passingScore, $examStatus, $newApplicationStatus, $_SESSION['user_id'], $appId);
        $stmt->execute();

        // Fetch applicant
        $appQuery = $conn->prepare("SELECT email, first_name, last_name, application_number FROM student_applications WHERE id = ?");
        $appQuery->bind_param("i", $appId);
        $appQuery->execute();
        $app = $appQuery->get_result()->fetch_assoc();

        // Send Email
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = MAIL_HOST;
            $mail->SMTPAuth = true;
            $mail->Username = MAIL_USER;
            $mail->Password = MAIL_PASS;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            $mail->Port = 465;

            $mail->setFrom(MAIL_USER, SITE_NAME . ' Registrar Office');
            $mail->addAddress($app['email'], $app['first_name'] . ' ' . $app['last_name']);
            $mail->isHTML(true);

            $statusText = strtoupper($examStatus);
            $statusColor = ($examStatus === 'passed') ? '#28a745' : '#dc3545';
            $statusIcon = ($examStatus === 'passed') ? '✅' : '❌';

            $mail->Subject = ($examStatus === 'passed') ? 'Congratulations! You Passed the Entrance Exam' : 'Entrance Exam Result';
            $mail->Body = "
                <html><body style='font-family: Arial, sans-serif;'>
                <div style='background: linear-gradient(135deg, " . ($examStatus === 'passed' ? '#28a745' : '#dc3545') . " 0%, " . ($examStatus === 'passed' ? '#218838' : '#c82333') . " 100%); padding: 20px; text-align: center;'>
                    <h1 style='color: white; margin: 0;'>{$statusIcon} Entrance Examination Result</h1>
                </div>
                
                <div style='padding: 20px; background: #f8f9fa;'>
                    <p>Dear <strong>{$app['first_name']} {$app['last_name']}</strong>,</p>
                    
                    <div style='background: white; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid {$statusColor};'>
                        <h3 style='color: {$statusColor}; margin-top: 0;'>Your Exam Result</h3>
                        <p><strong>Application Number:</strong> {$app['application_number']}</p>
                        <p><strong>Your Score:</strong> <span style='font-size: 24px; color: {$statusColor};'>{$examScore}</span> / {$totalScore}</p>
                        <p><strong>Passing Score:</strong> {$passingScore}</p>
                        <h2 style='color: {$statusColor};'>Result: {$statusText}</h2>
                    </div>
                    
                    " . ($examStatus === 'passed' 
                        ? "<div style='background: #d4edda; padding: 20px; border-radius: 8px; margin: 20px 0;'>
                            <h3 style='color: #155724; margin-top: 0;'>🎉 Congratulations!</h3>
                            <p style='color: #155724;'>You have successfully passed the entrance examination. Please await further instructions from the Registrar's Office regarding your enrollment.</p>
                            <p style='color: #155724;'><strong>Next Steps:</strong></p>
                            <ul style='color: #155724;'>
                                <li>You will receive enrollment instructions via email</li>
                                <li>Prepare required documents for enrollment</li>
                                <li>Wait for your student account credentials</li>
                            </ul>
                        </div>"
                        : "<div style='background: #f8d7da; padding: 20px; border-radius: 8px; margin: 20px 0;'>
                            <h3 style='color: #721c24; margin-top: 0;'>We're Sorry</h3>
                            <p style='color: #721c24;'>Unfortunately, you did not meet the passing score for this examination period.</p>
                            <p style='color: #721c24;'>You may reapply in the next admission period. Please contact the Registrar's Office for more information.</p>
                        </div>") . "
                    
                    <p>If you have any questions, please contact the Registrar's Office.</p>
                    <p>Best regards,<br><strong>" . SITE_NAME . " Registrar's Office</strong></p>
                </div>
                </body></html>";

            $mail->send();
            $emailStatus = 'sent';
        } catch (Exception $e) {
            $emailStatus = 'failed';
            error_log("Email error: " . $mail->ErrorInfo);
        }

        // Log email
        $logStmt = $conn->prepare("INSERT INTO email_logs 
            (recipient_email, recipient_name, subject, body, email_type, application_id, sent_by, status)
            VALUES (?, ?, ?, ?, 'exam_result', ?, ?, ?)");
        $recipientName = $app['first_name'] . ' ' . $app['last_name'];
        $logStmt->bind_param("ssssiis", $app['email'], $recipientName, $mail->Subject, $mail->Body, $appId, $_SESSION['user_id'], $emailStatus);
        $logStmt->execute();

        logAudit($conn, $_SESSION['user_id'], 'Entered Exam Score', 'student_applications', $appId, null, 
                json_encode(['score' => $examScore, 'status' => $examStatus, 'approved_for_migration' => ($examStatus === 'passed')]));
        $conn->commit();
        
        $migrationMessage = ($examStatus === 'passed') ? " Student approved for migration." : "";
        $message = "Exam score saved and email notification {$emailStatus}.{$migrationMessage}";
        $messageType = "success";
    } catch (Exception $e) {
        $conn->rollback();
        $message = "Failed to save exam score: " . $e->getMessage();
        $messageType = "error";
    }
}

// Handle batch score entry with approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_batch_scores'])) {
    $conn->begin_transaction();
    try {
        $applicationIds = $_POST['application_ids'] ?? [];
        $examScores = $_POST['exam_scores'] ?? [];
        $batchTotalScore = (float)$_POST['batch_total_score'];
        $batchPassingScore = (float)$_POST['batch_passing_score'];

        if (empty($applicationIds) || empty($examScores)) {
            throw new Exception("No scores to save.");
        }

        $savedCount = 0;
        $passedCount = 0;
        $failedCount = 0;
        $errors = [];

        $updateStmt = $conn->prepare("UPDATE student_applications
                                       SET exam_score = ?, 
                                           exam_total_score = ?, 
                                           exam_passing_score = ?, 
                                           exam_status = ?,
                                           application_status = ?,
                                           exam_graded_by = ?, 
                                           exam_graded_at = NOW()
                                       WHERE id = ?");

        $selectStmt = $conn->prepare("SELECT email, first_name, last_name, application_number 
                                       FROM student_applications WHERE id = ?");

        $logStmt = $conn->prepare("INSERT INTO email_logs 
                                    (recipient_email, recipient_name, subject, body, email_type, application_id, sent_by, status)
                                    VALUES (?, ?, ?, ?, 'exam_result', ?, ?, ?)");

        foreach ($applicationIds as $index => $appId) {
            $examScore = isset($examScores[$index]) ? (float)$examScores[$index] : null;
            
            if ($examScore === null || $examScore === 0.0) {
                continue;
            }

            $examStatus = ($examScore >= $batchPassingScore) ? 'passed' : 'failed';
            $newApplicationStatus = ($examStatus === 'passed') ? 'approved' : 'under_review';

            $updateStmt->bind_param("dddssii", $examScore, $batchTotalScore, $batchPassingScore, 
                                    $examStatus, $newApplicationStatus, $_SESSION['user_id'], $appId);
            $updateStmt->execute();

            if ($examStatus === 'passed') {
                $passedCount++;
            } else {
                $failedCount++;
            }

            $selectStmt->bind_param("i", $appId);
            $selectStmt->execute();
            $app = $selectStmt->get_result()->fetch_assoc();

            if (!$app) {
                $errors[] = "Application ID $appId not found";
                continue;
            }

            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host = MAIL_HOST;
                $mail->SMTPAuth = true;
                $mail->Username = MAIL_USER;
                $mail->Password = MAIL_PASS;
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                $mail->Port = 465;

                $mail->setFrom(MAIL_USER, SITE_NAME . ' Registrar Office');
                $mail->addAddress($app['email'], $app['first_name'] . ' ' . $app['last_name']);
                $mail->isHTML(true);

                $statusText = strtoupper($examStatus);
                $statusColor = ($examStatus === 'passed') ? '#28a745' : '#dc3545';
                $statusIcon = ($examStatus === 'passed') ? '✅' : '❌';

                $mail->Subject = ($examStatus === 'passed') ? 'Congratulations! You Passed' : 'Exam Result';
                $mail->Body = "
                    <html><body style='font-family: Arial, sans-serif;'>
                    <div style='background: {$statusColor}; padding: 20px; text-align: center;'>
                        <h1 style='color: white;'>{$statusIcon} Entrance Examination Result</h1>
                    </div>
                    <div style='padding: 20px;'>
                        <p>Dear <strong>{$app['first_name']} {$app['last_name']}</strong>,</p>
                        <p><strong>Score:</strong> {$examScore} / {$batchTotalScore}<br>
                        <strong>Passing:</strong> {$batchPassingScore}</p>
                        <h3 style='color: {$statusColor};'>Result: {$statusText}</h3>
                        " . ($examStatus === 'passed' 
                            ? "<p style='color: #155724;'>Congratulations! You passed. Please await enrollment instructions.</p>"
                            : "<p style='color: #721c24;'>You did not pass. You may reapply in the next intake.</p>") . "
                        <p>Best regards,<br><strong>" . SITE_NAME . " Registrar's Office</strong></p>
                    </div>
                    </body></html>";

                $mail->send();
                $emailStatus = 'sent';
            } catch (Exception $e) {
                $emailStatus = 'failed';
                error_log("Email error: " . $mail->ErrorInfo);
            }

            $recipientName = $app['first_name'] . ' ' . $app['last_name'];
            $logStmt->bind_param("ssssiis", $app['email'], $recipientName, $mail->Subject, 
                                 $mail->Body, $appId, $_SESSION['user_id'], $emailStatus);
            $logStmt->execute();

            $savedCount++;
        }

        logAudit($conn, $_SESSION['user_id'], 'Batch Exam Scores Saved', 'student_applications', 
                 null, null, json_encode(['count' => $savedCount, 'passed' => $passedCount, 'failed' => $failedCount]));
        $conn->commit();

        $message = "Successfully saved {$savedCount} exam score(s). {$passedCount} passed (approved for migration), {$failedCount} failed.";
        if (count($errors) > 0) {
            $message .= " Errors: " . implode('; ', $errors);
        }
        $messageType = "success";
    } catch (Exception $e) {
        $conn->rollback();
        $message = "Batch save failed: " . $e->getMessage();
        $messageType = "error";
    }
}

// Fetch global exam config
$configQuery = "SELECT * FROM exam_configuration WHERE school_year_id = ? AND is_enabled = 1 ORDER BY id DESC LIMIT 1";
$configStmt = $conn->prepare($configQuery);
$configStmt->bind_param("i", $activeYear['id']);
$configStmt->execute();
$currentConfig = $configStmt->get_result()->fetch_assoc();

// Fetch scheduled exams
$filterBatch = isset($_GET['batch']) ? sanitize($_GET['batch']) : 'all';
$filterStatus = isset($_GET['exam_status']) ? sanitize($_GET['exam_status']) : 'all';

$sql = "SELECT sa.*, col.college_code, c.course_code 
        FROM student_applications sa
        LEFT JOIN colleges col ON sa.selected_college_id = col.id
        LEFT JOIN courses c ON sa.first_choice_course_id = c.id
        WHERE sa.exam_scheduled = 1 
        AND sa.application_status IN ('under_review', 'approved')";
        
if ($filterBatch !== 'all') $sql .= " AND sa.exam_batch = '" . $conn->real_escape_string($filterBatch) . "'";
if ($filterStatus !== 'all') $sql .= " AND sa.exam_status = '" . $conn->real_escape_string($filterStatus) . "'";
$sql .= " ORDER BY sa.exam_date DESC, sa.exam_time ASC";
$examApplications = $db->query($sql);

$batchQuery = "SELECT DISTINCT exam_batch FROM student_applications WHERE exam_scheduled = 1 AND exam_batch IS NOT NULL ORDER BY exam_batch";
$batches = $db->query($batchQuery);

// Stats
$examStatsQuery = "SELECT 
    COUNT(*) as total_scheduled,
    SUM(CASE WHEN exam_status='scheduled' THEN 1 ELSE 0 END) as awaiting_grading,
    SUM(CASE WHEN exam_status='passed' AND application_status='approved' THEN 1 ELSE 0 END) as total_passed_approved,
    SUM(CASE WHEN exam_status='passed' THEN 1 ELSE 0 END) as total_passed,
    SUM(CASE WHEN exam_status='failed' THEN 1 ELSE 0 END) as total_failed,
    ROUND(AVG(exam_score),2) as average_score
    FROM student_applications WHERE exam_scheduled=1";
$examStats = $db->query($examStatsQuery)->fetch_assoc();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Management - Registrar Portal</title>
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

        /* Minimal Navbar */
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

        /* Sidebar & Overlay Logic */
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

        .sidebar-container:hover { width: 250px; }
        .sidebar-container:hover .sidebar-content { left: 0; }
        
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

        .sidebar-container:hover ~ .body-overlay { opacity: 1; pointer-events: auto; }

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

        /* Main Content Layout */
        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Page Header */
        .page-header {
            margin-bottom: 30px;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 5px;
        }
        .page-subtitle {
            font-size: 13px;
            color: var(--text-light);
        }

        /* Minimal Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 25px;
            margin-bottom: 30px;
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

        /* Standard Card Container */
        .section-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
            overflow: hidden;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .card-body {
            padding: 25px;
        }

        /* Action Bar */
        .action-bar {
            background: var(--white);
            padding: 15px 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            margin-bottom: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: center;
            justify-content: space-between;
        }
        .filter-group { display: flex; gap: 10px; flex: 1; min-width: 300px; }
        .filter-input { 
            padding: 8px 12px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            font-size: 14px; 
            flex: 1; 
        }

        /* Minimal Table */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .table th { 
            text-align: left; 
            padding: 15px 25px; 
            color: var(--text-light); 
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
        }
        .table td { 
            padding: 15px 25px; 
            color: var(--text-dark);
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }
        .table tr:last-child td { border-bottom: none; }
        
        /* Badges */
        .live-status {
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }
        .live-status.pass { background: #d4edda; color: #155724; }
        .live-status.fail { background: #f8d7da; color: #721c24; }
        
        /* Buttons */
        .btn { 
            padding: 8px 16px; 
            border-radius: 4px; 
            border: none; 
            font-size: 13px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex; 
            align-items: center; 
            gap: 5px; 
            transition: all 0.2s; 
        }
        .btn-primary { background-color: var(--text-dark); color: white; }
        .btn-primary:hover { background-color: var(--text-light); }
        .btn-success { background-color: var(--primary); color: white; }
        .btn-info { background-color: #3498db; color: white; }
        .btn-warning { background-color: #f39c12; color: white; }

        /* Form Elements */
        .form-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; align-items: end; }
        .form-group label { display: block; font-size: 12px; font-weight: 600; color: var(--text-light); margin-bottom: 5px; text-transform: uppercase; }
        .form-input { 
            width: 100%; 
            padding: 10px 12px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            font-size: 14px; 
        }
        .score-input {
            width: 80px;
            padding: 8px;
            border: 1px solid var(--border);
            border-radius: 4px;
            text-align: center;
            font-weight: bold;
        }

        /* Alerts */
        .alert { padding: 15px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #e6f7ef; border: 1px solid #27ae60; color: #27ae60; }
        .alert-error { background: #fbe9e7; border: 1px solid #c0392b; color: #c0392b; }

        /* Modal */
        .modal { display: none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); backdrop-filter: blur(2px); }
        .modal-content { background: white; margin: 10% auto; padding: 0; width: 90%; max-width: 500px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); overflow: hidden; }
        .modal-header { padding: 15px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: #f8f9fa; }
        .modal-body { padding: 25px; }

        @media (max-width: 1000px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .action-bar { flex-direction: column; align-items: stretch; }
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
            <a href="review_applications.php" class="side-link"><span class="side-icon">📋</span> Review Applications</a>
            <a href="exam_management.php" class="side-link"><span class="side-icon">📝</span> Exam Management</a>
            <a href="migrate_students.php" class="side-link"><span class="side-icon">🎓</span> Migrate Students</a>
            <a href="batch_promotion.php" class="side-link"><span class="side-icon">📈</span> Batch Promotion</a>
            <a href="section_management.php" class="side-link"><span class="side-icon">📚</span> Section Management</a>
            <a href="student_records.php" class="side-link"><span class="side-icon">📋</span> Student Records</a>
            <a href="generate_cor.php" class="side-link"><span class="side-icon">🖨️</span> Generate COR</a>
            <a href="reports.php" class="side-link"><span class="side-icon">📊</span> Reports</a> 
            <a href="dashboard.php" class="side-link"><span class="side-icon">🏠</span> Dashboard</a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <h1 class="page-title">Exam Management</h1>
            <div class="page-subtitle">Manage scores and settings for entrance examinations</div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : '⚠️'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($examStats['total_scheduled'] ?? 0); ?></div>
                <div class="stat-label">Total Scheduled</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($examStats['awaiting_grading'] ?? 0); ?></div>
                <div class="stat-label">Pending Grading</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($examStats['total_passed_approved'] ?? 0); ?></div>
                <div class="stat-label">Passed & Approved</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($examStats['total_failed'] ?? 0); ?></div>
                <div class="stat-label">Failed</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo $examStats['average_score'] ?? 'N/A'; ?></div>
                <div class="stat-label">Average Score</div>
            </div>
        </div>

        <div class="section-card">
            <div class="card-header">
                <div class="card-title">⚙️ Exam Configuration</div>
            </div>
            <div class="card-body">
                <form method="POST" action="exam_management.php">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Passing Score</label>
                            <input type="number" name="passing_score" class="form-input" step="0.01" min="0" 
                                   value="<?php echo $currentConfig['passing_score'] ?? 80; ?>" required>
                        </div>
                        <div class="form-group">
                            <label>Total Score</label>
                            <input type="number" name="total_score" class="form-input" step="0.01" min="0" 
                                   value="<?php echo $currentConfig['total_score'] ?? 100; ?>" required>
                        </div>
                        <div class="form-group" style="display:flex; align-items:center; height:100%;">
                            <label style="display:flex; align-items:center; cursor:pointer;">
                                <input type="checkbox" name="is_enabled" style="margin-right:10px;" 
                                       <?php echo ($currentConfig && $currentConfig['is_enabled']) ? 'checked' : ''; ?>>
                                Enable Configuration
                            </label>
                        </div>
                        <div class="form-group">
                            <button type="submit" name="set_passing_score" class="btn btn-primary" style="width:100%;">
                                Save Settings
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="section-card">
            <div class="card-header">
                <div class="card-title">📊 Batch Score Entry</div>
            </div>
            <div class="card-body">
                <p style="font-size:13px; color:var(--text-light); margin-bottom:15px;">
                    Enter scores below. Passing scores will automatically approve the applicant for migration.
                </p>
                <form method="POST" action="exam_management.php" id="batchScoreForm">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Batch Total Score</label>
                            <input type="number" name="batch_total_score" class="form-input" step="0.01" 
                                   value="<?php echo $currentConfig['total_score'] ?? 100; ?>" required id="batchTotalScore">
                        </div>
                        <div class="form-group">
                            <label>Batch Passing Score</label>
                            <input type="number" name="batch_passing_score" class="form-input" step="0.01" 
                                   value="<?php echo $currentConfig['passing_score'] ?? 80; ?>" required id="batchPassingScore">
                        </div>
                        <div class="form-group">
                            <button type="submit" name="save_batch_scores" class="btn btn-success" style="width:100%;"
                                    onclick="return confirm('Save all entered scores? This will send emails and approve passing students.')">
                                💾 Save All Scores
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="action-bar">
            <form method="GET" action="exam_management.php" style="display:contents;">
                <div class="filter-group">
                    <select name="batch" class="filter-input" onchange="this.form.submit()">
                        <option value="all">All Batches</option>
                        <?php while ($batch = $batches->fetch_assoc()): ?>
                            <option value="<?php echo htmlspecialchars($batch['exam_batch']); ?>" 
                                    <?php echo ($filterBatch === $batch['exam_batch']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($batch['exam_batch']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                    <select name="exam_status" class="filter-input" onchange="this.form.submit()">
                        <option value="all">All Status</option>
                        <option value="scheduled" <?php echo ($filterStatus === 'scheduled') ? 'selected' : ''; ?>>Scheduled</option>
                        <option value="passed" <?php echo ($filterStatus === 'passed') ? 'selected' : ''; ?>>Passed</option>
                        <option value="failed" <?php echo ($filterStatus === 'failed') ? 'selected' : ''; ?>>Failed</option>
                    </select>
                </div>
            </form>
        </div>

        <div class="section-card">
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>App #</th>
                            <th>Student Name</th>
                            <th>Date / Time</th>
                            <th>Batch</th>
                            <th>Score Entry</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($examApplications->num_rows > 0): ?>
                            <?php while ($app = $examApplications->fetch_assoc()): ?>
                            <tr>
                                <td style="font-weight:600; font-family:monospace;"><?php echo htmlspecialchars($app['application_number']); ?></td>
                                <td>
                                    <?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?>
                                    <div style="font-size:11px; color:var(--text-light);"><?php echo htmlspecialchars($app['course_code']); ?></div>
                                </td>
                                <td>
                                    <?php echo date('M d', strtotime($app['exam_date'])); ?>
                                    <div style="font-size:11px; color:var(--text-light);"><?php echo date('h:i A', strtotime($app['exam_time'])); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($app['exam_batch']); ?></td>
                                <td>
                                    <?php if ($app['exam_status'] === 'scheduled'): ?>
                                        <input type="number" class="score-input" step="0.01" min="0" 
                                               max="<?php echo $currentConfig['total_score'] ?? 100; ?>"
                                               placeholder="Score" data-app-id="<?php echo $app['id']; ?>"
                                               data-passing="<?php echo $currentConfig['passing_score'] ?? 80; ?>"
                                               onkeyup="updateLiveStatus(this)" form="batchScoreForm" name="exam_scores[]">
                                        <input type="hidden" name="application_ids[]" value="<?php echo $app['id']; ?>" form="batchScoreForm">
                                    <?php else: ?>
                                        <strong><?php echo number_format($app['exam_score'], 2); ?></strong>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="live-status <?php echo ($app['exam_status'] === 'passed') ? 'pass' : (($app['exam_status'] === 'failed') ? 'fail' : ''); ?>" id="status-<?php echo $app['id']; ?>">
                                        <?php echo ($app['exam_status'] === 'scheduled') ? '-' : ucfirst($app['exam_status']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($app['exam_status'] === 'scheduled'): ?>
                                        <button onclick="saveIndividualScore(<?php echo $app['id']; ?>)" class="btn btn-primary">Save</button>
                                    <?php elseif ($app['exam_status'] === 'passed' && $app['application_status'] === 'approved'): ?>
                                        <a href="migrate_students.php" class="btn btn-success">Migrate</a>
                                    <?php else: ?>
                                        <button onclick="viewExamResult(<?php echo $app['id']; ?>)" class="btn btn-info">View</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align:center; padding:30px; color:#999;">No scheduled exams found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <div id="scoreModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span style="font-weight:600;">📝 Enter Exam Score</span>
                <span onclick="closeScoreModal()" style="cursor:pointer; font-size:20px;">&times;</span>
            </div>
            <div class="modal-body">
                <form method="POST" action="exam_management.php" id="individualScoreForm">
                    <input type="hidden" name="application_id" id="modal_app_id">
                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Exam Score</label>
                        <input type="number" name="exam_score" id="modal_score" step="0.01" min="0" required class="form-input">
                    </div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Total Score</label>
                        <input type="number" name="exam_total_score" id="modal_total" step="0.01" min="0" 
                               value="<?php echo $currentConfig['total_score'] ?? 100; ?>" required class="form-input">
                    </div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Passing Score</label>
                        <input type="number" name="exam_passing_score" id="modal_passing" step="0.01" min="0" 
                               value="<?php echo $currentConfig['passing_score'] ?? 80; ?>" required class="form-input">
                    </div>
                    <div style="text-align:right;">
                        <button type="button" onclick="closeScoreModal()" class="btn btn-primary" style="background:#ddd; color:#333;">Cancel</button>
                        <button type="submit" name="save_exam_score" class="btn btn-success">Save Score</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function updateLiveStatus(input) {
            const score = parseFloat(input.value);
            const passingScore = parseFloat(input.getAttribute('data-passing'));
            const appId = input.getAttribute('data-app-id');
            const statusSpan = document.getElementById('status-' + appId);
            
            if (isNaN(score) || input.value === '') {
                statusSpan.textContent = '-';
                statusSpan.className = 'live-status';
                return;
            }
            
            if (score >= passingScore) {
                statusSpan.textContent = 'Pass';
                statusSpan.className = 'live-status pass';
            } else {
                statusSpan.textContent = 'Fail';
                statusSpan.className = 'live-status fail';
            }
        }
        
        function saveIndividualScore(appId) {
            const scoreInput = document.querySelector(`input[data-app-id="${appId}"]`);
            const score = scoreInput.value;
            if (!score || isNaN(score)) { alert('Please enter a valid score.'); return; }
            document.getElementById('modal_app_id').value = appId;
            document.getElementById('modal_score').value = score;
            document.getElementById('scoreModal').style.display = 'block';
        }
        
        function closeScoreModal() {
            document.getElementById('scoreModal').style.display = 'none';
        }
        
        function viewExamResult(appId) {
            window.open('get_application_details.php?id=' + appId, '_blank', 'width=800,height=600');
        }
        
        window.onclick = function(event) {
            const modal = document.getElementById('scoreModal');
            if (event.target == modal) { modal.style.display = 'none'; }
        }
    </script>

</body>
</html>