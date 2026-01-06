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
$message = '';
$messageType = '';

// Get active school year
$activeYear = $db->query("SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1")->fetch_assoc();

if (!$activeYear) {
    $message = "⚠️ No active school year found. Please configure school years in admin settings.";
    $messageType = "error";
}

// Function to generate school email
function generateSchoolEmail($firstName, $middleName, $lastName, $suffix, $studentNumber) {
    $localPart = '';
    
    // Initials of all First Names
    $firstNameWords = explode(' ', $firstName);
    foreach ($firstNameWords as $word) {
        if (!empty($word)) {
            $localPart .= strtolower(substr($word, 0, 1));
        }
    }
    
    // Initial of Middle Name
    if (!empty($middleName)) {
        $localPart .= strtolower(substr($middleName, 0, 1));
    }
    
    // Full Last Name
    $cleanLastName = preg_replace('/[^a-zA-Z]/', '', $lastName);
    $localPart .= strtolower($cleanLastName);
    
    // Suffix
    if (!empty($suffix)) {
        $cleanSuffix = preg_replace('/[^a-zA-Z]/', '', $suffix);
        $localPart .= strtolower($cleanSuffix);
    }
    
    // Student Number
    $cleanStudentNumber = str_replace('-', '', $studentNumber);
    $localPart .= $cleanStudentNumber;
    
    return $localPart . '@university.edu';
}

// Main Migration Logic
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['migrate_student'])) {
        if (!isset($_POST['final_course_id']) || (int)$_POST['final_course_id'] <= 0) {
            throw new Exception("⚠️ No valid course selected — check the course dropdown in the modal.");
        }
        $result = migrateSingleStudent($conn, (int)$_POST['application_id'], (int)$_POST['final_course_id'], $activeYear);
        $message = $result['message'];
        $messageType = $result['type'];
    }

    // Batch migration
    if (isset($_POST['migrate_batch'])) {
        $selectedApps = $_POST['selected_applications'] ?? [];
        if (empty($selectedApps)) {
            $message = "No applications selected.";
            $messageType = "error";
        } else {
            // Validate same college AND course
            $collegeIds = [];
            $courseIds = [];
            foreach ($selectedApps as $appId) {
                $row = $conn->query("SELECT selected_college_id, first_choice_course_id 
                                     FROM student_applications WHERE id=" . (int)$appId)->fetch_assoc();
                if ($row) {
                    $collegeIds[$row['selected_college_id']] = true;
                    $courseIds[$row['first_choice_course_id']] = true;
                }
            }
            
            if (count($collegeIds) > 1) {
                $message = "❌ Batch migration only allowed for students from the same college department.";
                $messageType = "error";
            } elseif (count($courseIds) > 1) {
                $message = "❌ Batch migration only allowed for students with the same course selection.";
                $messageType = "error";
            } else {
                $success = 0; 
                $errors = [];
                // In batch, we assume they will use their first choice course (finalCourseId = null)
                $firstCourseId = array_key_first($courseIds); 
                foreach ($selectedApps as $appId) {
                    $result = migrateSingleStudent($conn, (int)$appId, $firstCourseId, $activeYear);
                    if ($result['type'] === 'success') $success++; 
                    else $errors[] = $result['message'];
                }
                $message = "✅ Batch migration completed. {$success} student(s) successfully migrated.";
                if ($errors) $message .= " Errors: " . implode('; ', $errors);
                $messageType = "success";
            }
        }
    }
}
/* --------------------------------------------------------------------------
    🧩 MIGRATION FUNCTION
-------------------------------------------------------------------------- */
function migrateSingleStudent($conn, $appId, $finalCourseId = null, $activeYear) {
    try {
        $conn->begin_transaction();

        // Get applicant with college info
        $stmt = $conn->prepare("SELECT sa.*, c.id AS course_id, c.course_code, c.course_name, col.id AS college_id, col.college_code
            FROM student_applications sa
            INNER JOIN courses c ON sa.first_choice_course_id = c.id
            INNER JOIN colleges col ON c.college_id = col.id
            WHERE sa.id = ? AND sa.exam_status = 'passed' AND sa.application_status = 'approved'");
        $stmt->bind_param("i", $appId);
        $stmt->execute();
        $app = $stmt->get_result()->fetch_assoc();
        
        if (!$app) {
            throw new Exception("Application not found or not approved for migration.");
        }

        // Use selected course or override if registrar changed
        if ($finalCourseId && $finalCourseId !== (int)$app['course_id']) {
            $courseStmt = $conn->prepare("SELECT c.*, col.id AS college_id FROM courses c 
                                         INNER JOIN colleges col ON c.college_id = col.id WHERE c.id = ?");
            $courseStmt->bind_param("i", $finalCourseId);
            $courseStmt->execute();
            $finalCourse = $courseStmt->get_result()->fetch_assoc();
            
            if (!$finalCourse) {
                throw new Exception("Final course selected not found.");
            }
        } else {
            $finalCourse = [
                'id' => $app['course_id'],       
                'college_id' => $app['college_id'], 
                'course_name' => $app['course_name'] 
            ];
        }

        // Generate student number
        $applicationNumber = $app['application_number'];
        $studentNumber = rtrim($applicationNumber, 'A');

        if (empty($studentNumber)) {
            throw new Exception("Error: Generated student number is empty.");
        }

        // Prevent duplicates
        $check = $conn->prepare("SELECT id FROM users WHERE student_number = ? OR user_id = ?");
        $check->bind_param("ss", $studentNumber, $studentNumber);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            throw new Exception("Student number/User ID {$studentNumber} already exists.");
        }
        
        if (empty($activeYear) || !isset($activeYear['id'])) {
            throw new Exception("No active school year found.");
        }

        // Prepare credentials
        $currentYear = date('Y');
        $cleanLastName = strtolower(preg_replace('/[^a-zA-Z]/', '', $app['last_name']));
        $defaultPortalPassword = $cleanLastName . $currentYear;
        $defaultEmailPassword = $cleanLastName . $currentYear;
        $hashedPassword = password_hash($defaultPortalPassword, PASSWORD_DEFAULT);
        
        $schoolEmail = generateSchoolEmail(
            $app['first_name'], 
            $app['middle_name'], 
            $app['last_name'], 
            $app['suffix'], 
            $studentNumber
        );

        $sectionCode = null;

        // Insert user record
        $insert = $conn->prepare("INSERT INTO users 
            (user_id, student_number, email, school_email, password, first_name, last_name, role, 
             college_id, course_id, year_level, semester, academic_status, admission_year, 
             contact_number, address, date_of_birth, course_section, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'student', ?, ?, 1, 1, 'regular', ?, ?, ?, ?, ?, 1)");

        $admissionYear = date('Y');

        $insert->bind_param("sssssssiisssss",
            $studentNumber,
            $studentNumber,
            $app['email'],
            $schoolEmail,
            $hashedPassword,
            $app['first_name'],
            $app['last_name'],
            $finalCourse['college_id'],
            $finalCourse['id'],
            $admissionYear,
            $app['mobile_number'],
            $app['current_address'],
            $app['date_of_birth'],
            $sectionCode
        );
        $insert->execute();
        $userId = $conn->insert_id;

        // Auto-assign curriculum
        $curriculumAssigned = autoAssignCurriculum($conn, $userId, $finalCourse['id']);

        // Insert academic status
        $status = $conn->prepare("INSERT INTO student_academic_status 
            (student_id, current_year_level, current_semester, academic_status, school_year_id, 
             is_enrolled, curriculum_assigned, curriculum_assigned_at, course_section)
            VALUES (?, 1, 1, 'regular', ?, 0, 1, NOW(), ?)");
        $status->bind_param("iis", $userId, $activeYear['id'], $sectionCode);
        $status->execute();

        // Update application record
        $update = $conn->prepare("UPDATE student_applications 
            SET application_status = 'enrolled', 
                student_number = ?, 
                assigned_course_id = ?, 
                assigned_college_id = ?, 
                assigned_section = ?, 
                section_assigned_at = NULL, 
                enrollment_date = NOW(),
                school_email = ?
            WHERE id = ?");
        $update->bind_param("siissi", $studentNumber, $finalCourse['id'], $finalCourse['college_id'], 
                             $sectionCode, $schoolEmail, $appId);
        $update->execute();

        // Send credentials email
        $emailSent = sendCredentialsEmail($conn, $app['email'], "{$app['first_name']} {$app['last_name']}", 
                                         $studentNumber, $schoolEmail, $defaultPortalPassword, 
                                         $defaultEmailPassword, $finalCourse['course_name'], 
                                         $sectionCode, $appId, $curriculumAssigned);

        logAudit($conn, $_SESSION['user_id'], 'Student Migrated', 'users', $userId, null, 
                  json_encode(['student_number' => $studentNumber, 'section' => 'Not Assigned', 'curriculum_assigned' => $curriculumAssigned]));
        $conn->commit();
        
        return ['type' => 'success', 'message' => "✅ Migrated {$app['first_name']} {$app['last_name']} ({$studentNumber}). Section assignment pending."];
    } catch (Exception $e) {
        $conn->rollback();
        return ['type' => 'error', 'message' => $e->getMessage()];
    }
}

function autoAssignCurriculum($conn, $userId, $courseId) {
    $currQuery = "SELECT subject_id FROM curriculum 
                  WHERE course_id = ? AND year_level = 1 AND semester = 1 AND is_active = 1";
    $stmt = $conn->prepare($currQuery);
    $stmt->bind_param("i", $courseId);
    $stmt->execute();
    $result = $stmt->get_result();
    return $result->num_rows;
}

function sendCredentialsEmail($conn, $email, $name, $studentNumber, $schoolEmail, $portalPassword, $emailPassword, $courseName, $section, $appId, $curriculumCount) {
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
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = '🎓 Welcome to ' . SITE_NAME . ' - Student Portal Access';
        
        $studentNumberWithoutDash = str_replace('-', '', $studentNumber);
        $curriculumInfo = $curriculumCount > 0 
            ? "✅ <strong>{$curriculumCount} subjects</strong> have been automatically assigned to your curriculum (1st Year, 1st Semester)" 
            : "⚠️ No curriculum found - please contact the registrar";
        
        $sectionInfo = $section 
            ? "<p><strong>Section:</strong> {$section}</p>"
            : "<p><strong>Section:</strong> <span style='color: #ffc107;'>Pending Assignment by Registrar</span></p>";
        
        $mail->Body = "
            <html>
            <body style='font-family: Arial, sans-serif;'>
                <div style='background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); padding: 30px; text-align: center;'>
                    <h1 style='color: white; margin: 0;'>🎉 Congratulations!</h1>
                    <p style='color: white; font-size: 18px;'>You are now officially enrolled at " . SITE_NAME . "</p>
                </div>
                <div style='padding: 30px; background: #f8f9fa;'>
                    <p>Dear <strong>{$name}</strong>,</p>
                    <p>Welcome to " . SITE_NAME . "! Your application has been approved and you have been successfully enrolled.</p>
                    
                    <div style='background: white; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #28a745;'>
                        <h3 style='color: #28a745; margin-top: 0;'>📋 Your Student Information</h3>
                        <p><strong>Student Number:</strong> <span style='font-size: 18px; color: #007bff;'>{$studentNumber}</span></p>
                        <p><strong>Course:</strong> {$courseName}</p>
                        {$sectionInfo}
                        <p><strong>Year Level:</strong> 1st Year</p>
                        <p><strong>Semester:</strong> 1st Semester</p>
                    </div>
                    
                    <div style='background: #fff3cd; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #ffc107;'>
                        <h3 style='color: #856404; margin-top: 0;'>🔐 Student Portal Access</h3>
                        <p><strong>Portal URL:</strong> <a href='" . SITE_URL . "'>" . SITE_URL . "</a></p>
                        <p><strong>Username/Student ID:</strong> {$studentNumber}</p>
                        <p><strong>Temporary Password:</strong> <span style='background: #f8f9fa; padding: 5px 10px; border-radius: 3px; font-family: monospace;'>{$portalPassword}</span></p>
                        <p style='color: #856404; font-size: 13px;'><em>Note: You can login with or without the dash (e.g., {$studentNumberWithoutDash})</em></p>
                    </div>
                    
                    <div style='background: #e7f3ff; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #007bff;'>
                        <h3 style='color: #004085; margin-top: 0;'>📧 School Email Access</h3>
                        <p><strong>Email Address:</strong> {$schoolEmail}</p>
                        <p><strong>Email Password:</strong> <span style='background: #f8f9fa; padding: 5px 10px; border-radius: 3px; font-family: monospace;'>{$emailPassword}</span></p>
                    </div>
                    
                    <div style='background: #d4edda; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #28a745;'>
                        <h3 style='color: #155724; margin-top: 0;'>📚 Curriculum Status</h3>
                        <p style='color: #155724;'>{$curriculumInfo}</p>
                    </div>
                    
                    <div style='background: #f8d7da; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #dc3545;'>
                        <h3 style='color: #721c24; margin-top: 0;'>⚠️ Important Next Steps</h3>
                        <ol style='color: #721c24;'>
                            <li>Login to the Student Portal using your credentials</li>
                            <li><strong>Wait for section assignment</strong> by the Registrar's Office</li>
                            <li>Once section is assigned, you can <strong>click the ENROLL button</strong></li>
                            <li>After enrolling, view your subjects and class schedule</li>
                            <li>Download/print your Certificate of Registration (COR)</li>
                            <li>Change your passwords immediately after first login</li>
                        </ol>
                    </div>
                    
                    <p style='margin-top: 30px;'>If you have any questions, please contact the Registrar's Office.</p>
                    <p>We look forward to seeing you on campus!</p>
                    <p style='margin-top: 30px;'>Best regards,<br><strong>" . SITE_NAME . " Registrar's Office</strong></p>
                </div>
            </body>
            </html>
        ";
        
        $mail->AltBody = "Student Number: {$studentNumber}\nPortal Password: {$portalPassword}\nSchool Email: {$schoolEmail}\nEmail Password: {$emailPassword}\n\nIMPORTANT: Wait for section assignment before enrolling.";
        
        $emailSent = $mail->send();
        $status = 'sent';
        $errorMessage = null;
        
    } catch (Exception $e) {
        $status = 'failed';
        $errorMessage = $mail->ErrorInfo;
        error_log("Email Error for {$email}: " . $errorMessage);
    }
    
    // Log email to database
    $logStmt = $conn->prepare("INSERT INTO email_logs 
        (recipient_email, recipient_name, subject, body, email_type, application_id, sent_by, status, error_message) 
        VALUES (?, ?, ?, ?, 'student_credentials', ?, ?, ?, ?)");
    
    if ($logStmt) {
        $subject = $mail->Subject;
        $body = $mail->Body;
        $sentBy = $_SESSION['user_id'];
        $logStmt->bind_param("ssssisis", $email, $name, $subject, $body, $appId, $sentBy, $status, $errorMessage);
        $logStmt->execute();
        $logStmt->close();
    }
    
    return $status === 'sent';
}

// Fetch passed & approved applications ready for migration
$sql = "SELECT sa.*, 
        col.college_name, col.college_code, col.id AS college_id,
        c.course_name, c.course_code,
        sa.selected_college_id, sa.first_choice_course_id
        FROM student_applications sa
        INNER JOIN colleges col ON sa.selected_college_id = col.id
        INNER JOIN courses c ON sa.first_choice_course_id = c.id
        WHERE sa.exam_status = 'passed' 
        AND sa.application_status = 'approved'
        AND sa.student_number IS NULL
        ORDER BY sa.last_name ASC, sa.first_name ASC";
$passedApplications = $db->query($sql);

// Get all courses for modal dropdown
$allCoursesQuery = "SELECT c.id, c.course_code, c.course_name, c.college_id, col.college_name 
                    FROM courses c 
                    INNER JOIN colleges col ON c.college_id = col.id
                    WHERE c.is_active = 1 
                    ORDER BY col.college_name, c.course_name";
$allCoursesResult = $db->query($allCoursesQuery);

$allCoursesArray = [];
if ($allCoursesResult) {
    while ($row = $allCoursesResult->fetch_assoc()) {
        $allCoursesArray[$row['college_id']][] = $row;
    }
}
$allCoursesJson = json_encode($allCoursesArray);

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total_passed,
    SUM(CASE WHEN student_number IS NOT NULL THEN 1 ELSE 0 END) as already_migrated,
    SUM(CASE WHEN student_number IS NULL THEN 1 ELSE 0 END) as pending_migration
    FROM student_applications
    WHERE exam_status = 'passed' AND application_status = 'approved'";
$stats = $db->query($statsQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Migrate Students - Registrar Portal</title>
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
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 24px; font-weight: 300; color: var(--text-dark); margin-bottom: 5px; }
        .page-subtitle { font-size: 13px; color: var(--text-light); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s;
        }
        .stat-card:hover { transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.03); border-color: var(--primary); }
        .stat-value { font-size: 32px; font-weight: 700; color: var(--text-dark); margin-bottom: 5px; line-height: 1; }
        .stat-label { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-light); }
        .stat-card.migrated .stat-value { color: #3498db; }
        .stat-card.pending .stat-value { color: #f39c12; }

        /* Section Cards */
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
        .card-title { font-size: 16px; font-weight: 600; color: var(--text-dark); }
        .card-body { padding: 25px; }

        /* Alerts */
        .alert { padding: 15px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; display: flex; align-items: center; gap: 10px; }
        .alert-warning { background: #fff8e1; border: 1px solid #f39c12; color: #d35400; }
        .alert-info { background: #e3f2fd; border: 1px solid #2196f3; color: #0d47a1; }
        .alert-success { background: #e6f7ef; border: 1px solid #27ae60; color: #27ae60; }
        .alert-error { background: #fbe9e7; border: 1px solid #c0392b; color: #c0392b; }

        /* Batch Panel */
        .batch-panel {
            background: #f0fdf4;
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #bbf7d0;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .batch-info h3 { font-size: 14px; color: #166534; margin: 0 0 5px 0; }
        .batch-info p { font-size: 12px; color: #15803d; margin: 0; }

        /* Table */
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
        
        .app-number { font-weight: bold; color: var(--primary); font-family: monospace; }
        .arrow-icon { color: #ccc; margin: 0 5px; }
        .generated-id { color: #333; font-family: monospace; }

        /* Buttons */
        .btn { padding: 8px 16px; border-radius: 4px; border: none; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; transition: all 0.2s; }
        .btn-primary { background-color: var(--text-dark); color: white; }
        .btn-primary:hover { background-color: var(--text-light); }
        .btn-success { background-color: var(--primary); color: white; }
        .btn-success:hover { background-color: var(--primary-dark); }
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-outline:hover { background: #f8f9fa; }

        /* Modal */
        .modal { display: none; position: fixed; z-index: 3000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); backdrop-filter: blur(2px); }
        .modal-content { background: white; margin: 10% auto; padding: 0; width: 90%; max-width: 500px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); overflow: hidden; }
        .modal-header { padding: 15px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: #f8f9fa; }
        .modal-title { font-size: 16px; font-weight: 600; color: var(--text-dark); }
        .modal-body { padding: 25px; }
        .close { cursor: pointer; color: #999; font-size: 20px; }

        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 12px; font-weight: 600; color: var(--text-light); text-transform: uppercase; }
        .form-control { width: 100%; padding: 10px; border: 1px solid var(--border); border-radius: 4px; font-size: 14px; }
        .modal-info { background: #f0f9ff; padding: 15px; border-radius: 6px; font-size: 13px; color: #0c4a6e; line-height: 1.6; margin-bottom: 20px; }
        .modal-info ul { margin: 5px 0 0 20px; padding: 0; }

        @media (max-width: 1000px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .batch-panel { flex-direction: column; align-items: flex-start; gap: 15px; }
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
            <a href="dashboard.php" class="logout-link">Dashboard</a>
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
            <h1 class="page-title">Student Migration</h1>
            <div class="page-subtitle">Convert passed applicants into student accounts</div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType === 'success' ? 'success' : 'error'; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : '⚠️'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_passed'] ?? 0); ?></div>
                <div class="stat-label">Total Passed</div>
            </div>
            <div class="stat-card migrated">
                <div class="stat-value"><?php echo number_format($stats['already_migrated'] ?? 0); ?></div>
                <div class="stat-label">Already Migrated</div>
            </div>
            <div class="stat-card pending">
                <div class="stat-value"><?php echo number_format($stats['pending_migration'] ?? 0); ?></div>
                <div class="stat-label">Pending Migration</div>
            </div>
        </div>

        <div class="alert alert-warning">
            <div>
                <strong>⚠️ Manual Section Assignment Required</strong>
                <p style="margin:5px 0 0 0; font-size:13px;">Auto-section assignment is disabled. After migration, students must be assigned to sections via <strong>Section Management</strong> before they can enroll.</p>
            </div>
        </div>

        <div class="alert alert-info">
            <div>
                <strong>ℹ️ Migration Process</strong>
                <p style="margin:5px 0 0 0; font-size:13px;">Migration generates student numbers, creates portal accounts, and sends email credentials. It also auto-assigns the 1st Year curriculum.</p>
            </div>
        </div>

        <div class="batch-panel">
            <div class="batch-info">
                <h3>🚀 Batch Migration</h3>
                <p>Select multiple students (same college & course) to migrate at once.</p>
            </div>
            <form method="POST" action="migrate_students.php" id="batchMigrateForm" style="display:flex; align-items:center; gap:15px;">
                <span id="selectedCount" style="font-weight:600; color:#166534; font-size:13px;">0 selected</span>
                <button type="submit" name="migrate_batch" class="btn btn-success" onclick="return confirmBatchMigration()">
                    Migrate Selected
                </button>
            </form>
        </div>

        <div class="section-card">
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width:40px;"><input type="checkbox" id="selectAll"></th>
                            <th>App No. -> Student ID</th>
                            <th>Name</th>
                            <th>College</th>
                            <th>Course</th>
                            <th>Score</th>
                            <th>Graded Date</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($passedApplications->num_rows > 0): ?>
                            <?php while ($app = $passedApplications->fetch_assoc()): ?>
                            <tr>
                                <td>
                                    <input type="checkbox" class="app-checkbox" value="<?php echo $app['id']; ?>" 
                                           data-college="<?php echo $app['selected_college_id']; ?>"
                                           data-course="<?php echo $app['first_choice_course_id']; ?>"
                                           form="batchMigrateForm" name="selected_applications[]">
                                </td>
                                <td>
                                    <span class="app-number"><?php echo htmlspecialchars($app['application_number']); ?></span>
                                    <span class="arrow-icon">→</span>
                                    <span class="generated-id"><?php echo htmlspecialchars(rtrim($app['application_number'], 'A')); ?></span>
                                </td>
                                <td>
                                    <div style="font-weight:500;"><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($app['college_code']); ?></td>
                                <td><?php echo htmlspecialchars($app['course_code']); ?></td>
                                <td>
                                    <span style="color:var(--primary); font-weight:700;">
                                        <?php echo number_format($app['exam_score'], 2); ?>
                                    </span>
                                </td>
                                <td><?php echo date('M d, Y', strtotime($app['exam_graded_at'])); ?></td>
                                <td style="text-align:right;">
                                    <button type="button" class="btn btn-success"
                                            onclick="openMigrateModal(
                                                '<?php echo $app['id']; ?>', 
                                                '<?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?>', 
                                                '<?php echo $app['first_choice_course_id']; ?>', 
                                                '<?php echo htmlspecialchars($app['course_code'] . ' - ' . $app['course_name']); ?>',
                                                '<?php echo $app['selected_college_id']; ?>'
                                            )">
                                        Migrate
                                    </button>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="8" style="text-align:center; padding:30px; color:#999;">No pending migrations.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <div id="migrateModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Confirm Migration</div>
                <div class="close" onclick="closeMigrateModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form method="POST" action="migrate_students.php" id="individualMigrateForm">
                    <input type="hidden" name="application_id" id="modal_app_id">
                    
                    <div class="form-group">
                        <label>Student Name</label>
                        <div id="modal_student_name" style="font-size:14px; font-weight:500; padding:10px; background:#f8f9fa; border-radius:4px;"></div>
                    </div>
                    
                    <div class="form-group">
                        <label>Confirm Course</label>
                        <select name="final_course_id" id="modal_course_id" class="form-control" required></select>
                    </div>

                    <div class="modal-info">
                        <strong>This action will:</strong>
                        <ul>
                            <li>Generate Student Number & Portal Account</li>
                            <li>Send login credentials via email</li>
                            <li><strong>Skip section assignment</strong> (Must do manually)</li>
                        </ul>
                    </div>

                    <div style="text-align:right;">
                        <button type="button" class="btn btn-outline" onclick="closeMigrateModal()">Cancel</button>
                        <button type="submit" name="migrate_student" class="btn btn-success">Confirm & Migrate</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const allCoursesData = <?php echo $allCoursesJson; ?>; 
        const selectAll = document.getElementById('selectAll');
        const checkboxes = document.querySelectorAll('.app-checkbox');
        const selectedCount = document.getElementById('selectedCount');
        
        if(selectAll) {
            selectAll.addEventListener('change', () => {
                checkboxes.forEach(cb => cb.checked = selectAll.checked);
                updateSelectedCount();
            });
        }

        checkboxes.forEach(cb => cb.addEventListener('change', updateSelectedCount));

        function updateSelectedCount() {
            const count = document.querySelectorAll('.app-checkbox:checked').length;
            if (selectedCount) selectedCount.textContent = `${count} selected`;
        }

        function confirmBatchMigration() {
            const selected = document.querySelectorAll('.app-checkbox:checked');
            if (selected.length === 0) { alert("Please select students."); return false; }

            let colleges = new Set();
            let courses = new Set();
            selected.forEach(cb => { colleges.add(cb.dataset.college); courses.add(cb.dataset.course); });

            if (colleges.size > 1) { alert("Batch migration requires same college."); return false; }
            if (courses.size > 1) { alert("Batch migration requires same course."); return false; }

            return confirm(`Migrate ${selected.length} student(s)?\n\n- Accounts created\n- Emails sent\n- NO section assignment`);
        }

        function openMigrateModal(appId, name, courseId, courseName, collegeId) {
            document.getElementById('modal_app_id').value = appId;
            document.getElementById('modal_student_name').textContent = name;
            
            const select = document.getElementById('modal_course_id');
            select.innerHTML = '';
            
            const courses = allCoursesData[collegeId] || [];
            const preferred = courses.find(c => c.id == courseId);
            
            if(preferred) select.add(new Option(`${preferred.course_code} (Preferred)`, preferred.id, true, true));
            
            courses.forEach(c => {
                if(c.id != courseId) select.add(new Option(c.course_code + ' - ' + c.course_name, c.id));
            });

            document.getElementById('migrateModal').style.display = 'block';
        }

        function closeMigrateModal() {
            document.getElementById('migrateModal').style.display = 'none';
        }

        window.onclick = function(e) {
            if (e.target.classList.contains('modal')) closeMigrateModal();
        }
    </script>
</body>
</html>