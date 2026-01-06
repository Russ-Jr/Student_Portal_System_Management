<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// ========== GET DEAN'S COLLEGE ID ==========
$deanCollegeId = $user['college_id'] ?? 0;

// Function to generate student number
function generateStudentNumber($db, $year) {
    $prefix = $year . '-';
    
    $query = "SELECT student_number FROM users 
              WHERE student_number LIKE '" . $db->escape($prefix) . "%' 
              ORDER BY student_number DESC LIMIT 1";
    $result = $db->query($query);
    
    if ($result && $result->num_rows > 0) {
        $lastNumber = $result->fetch_assoc()['student_number'];
        $lastSequence = intval(substr($lastNumber, -5)); 
        $newSequence = str_pad($lastSequence + 1, 5, '0', STR_PAD_LEFT);
    } else {
        $newSequence = '00001';
    }
    
    return $prefix . $newSequence;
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
    $cleanLastName = str_replace(' ', '', $lastName);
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

// Handle student enrollment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enroll_student'])) {
    $applicationId = intval($_POST['application_id']);
    $assignedCourseId = intval($_POST['assigned_course']);
    
    // Verify application belongs to Dean's college and is approved
    $appQuery = "SELECT sa.*, c.course_code, c.college_id, d.id as department_id
                  FROM student_applications sa
                  INNER JOIN courses c ON sa.assigned_course_id = c.id
                  LEFT JOIN departments d ON c.college_id = d.college_id
                  WHERE sa.id = ? AND sa.application_status = 'approved' 
                  AND sa.selected_college_id = ?
                  LIMIT 1";
    $appStmt = $conn->prepare($appQuery);
    $appStmt->bind_param("ii", $applicationId, $deanCollegeId);
    $appStmt->execute();
    $appResult = $appStmt->get_result();
    
    if ($appResult && $appResult->num_rows > 0) {
        $application = $appResult->fetch_assoc();
        
        // Get assigned course info
        $courseQuery = "SELECT course_code, college_id FROM courses WHERE id = ?";
        $courseStmt = $conn->prepare($courseQuery);
        $courseStmt->bind_param("i", $assignedCourseId);
        $courseStmt->execute();
        $courseResult = $courseStmt->get_result();
        $assignedCourse = $courseResult->fetch_assoc();
        
        // Get department for this college
        $deptQuery = "SELECT id FROM departments WHERE college_id = ? LIMIT 1";
        $deptStmt = $conn->prepare($deptQuery);
        $deptStmt->bind_param("i", $deanCollegeId);
        $deptStmt->execute();
        $deptResult = $deptStmt->get_result();
        $department = $deptResult->fetch_assoc();
        $assignedDepartmentId = $department ? $department['id'] : null;
        
        // Generate credentials
        $year = date('Y');
        $studentNumber = generateStudentNumber($db, $year);
        $schoolEmail = generateSchoolEmail(
            $application['first_name'],
            $application['middle_name'],
            $application['last_name'],
            $application['suffix'],
            $studentNumber
        );
        
        $defaultPassword = strtolower(str_replace(' ', '', $application['last_name']));
        $hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);
        
        // Start transaction
        $conn->begin_transaction();
        
        try {
            // Create user account
            $insertUserStmt = $conn->prepare("INSERT INTO users (
                user_id, student_number, email, school_email, password,
                first_name, last_name, role,
                contact_number, address, date_of_birth,
                college_id, department_id, year_level, semester,
                academic_status, admission_year, is_active
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'student', ?, ?, ?, ?, ?, 1, 1, 'regular', ?, 1)");
            
            $insertUserStmt->bind_param("ssssssssssiis",
                $studentNumber,
                $studentNumber,
                $application['email'],
                $schoolEmail,
                $hashedPassword,
                $application['first_name'],
                $application['last_name'],
                $application['mobile_number'],
                $application['current_address'],
                $application['date_of_birth'],
                $deanCollegeId,
                $assignedDepartmentId,
                $year
            );
            
            if (!$insertUserStmt->execute()) {
                throw new Exception("Failed to create user account");
            }
            
            $newUserId = $conn->insert_id;
            
            // Update application status
            $updateAppStmt = $conn->prepare("UPDATE student_applications SET
                application_status = 'enrolled',
                student_number = ?,
                assigned_course_id = ?,
                assigned_college_id = ?,
                assigned_department_id = ?,
                school_email = ?,
                enrollment_date = CURDATE()
                WHERE id = ?");
            
            $updateAppStmt->bind_param("siiisi",
                $studentNumber,
                $assignedCourseId,
                $deanCollegeId,
                $assignedDepartmentId,
                $schoolEmail,
                $applicationId
            );
            
            if (!$updateAppStmt->execute()) {
                throw new Exception("Failed to update application");
            }
            
            // ========== AUTO-ASSIGN CURRICULUM ==========
            // Get curriculum for the assigned course (1st year, 1st semester)
            $curriculumQuery = "SELECT subject_id FROM curriculum 
                                WHERE course_id = ? AND year_level = 1 AND semester = 1 AND is_active = 1";
            $currStmt = $conn->prepare($curriculumQuery);
            $currStmt->bind_param("i", $assignedCourseId);
            $currStmt->execute();
            $currResult = $currStmt->get_result();
            
            $curriculumAssigned = false;
            if ($currResult->num_rows > 0) {
                // Curriculum exists, mark as assigned
                $curriculumAssigned = true;
            }
            
            // Create initial academic status with curriculum flag
            $activeYearQuery = "SELECT id FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
            $activeYearResult = $db->query($activeYearQuery);
            $activeYear = $activeYearResult->fetch_assoc();
            
            if ($activeYear) {
                $insertStatusStmt = $conn->prepare("INSERT INTO student_academic_status (
                    student_id, current_year_level, current_semester,
                    academic_status, school_year_id, is_enrolled, curriculum_assigned
                ) VALUES (?, 1, 1, 'regular', ?, 0, ?)");
                
                $insertStatusStmt->bind_param("iii", $newUserId, $activeYear['id'], $curriculumAssigned);
                $insertStatusStmt->execute();
            }
            
            // Commit transaction
            $conn->commit();
            
            $message = "✅ <strong>Student Successfully Enrolled!</strong><br><br>
                        <strong>Name:</strong> {$application['first_name']} {$application['last_name']}<br>
                        <strong>Student Number:</strong> $studentNumber<br>
                        <strong>School Email:</strong> $schoolEmail<br>
                        <strong>Default Password:</strong> $defaultPassword (lastname in lowercase)<br>
                        <strong>Curriculum:</strong> " . ($curriculumAssigned ? "✅ Auto-assigned for Year 1, Semester 1" : "⚠️ No curriculum found - needs manual setup") . "<br><br>
                        <em>Student can now login to the student portal.</em>";
            $messageType = 'success';
            
            logAction('Enrolled Student from Application', 'users', $newUserId, null, [
                'application_id' => $applicationId,
                'student_number' => $studentNumber,
                'curriculum_assigned' => $curriculumAssigned
            ]);
            
        } catch (Exception $e) {
            $conn->rollback();
            $message = '❌ Error enrolling student: ' . $e->getMessage();
            $messageType = 'error';
        }
        
    } else {
        $message = '❌ Application not found, not approved, or does not belong to your college.';
        $messageType = 'error';
    }
}

// Handle decline
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decline_student'])) {
    $applicationId = intval($_POST['application_id']);
    $declineReason = sanitize($_POST['decline_reason']);
    
    $updateStmt = $conn->prepare("UPDATE student_applications SET
        application_status = 'declined',
        decline_reason = ?,
        reviewed_by = ?,
        reviewed_at = NOW()
        WHERE id = ? AND selected_college_id = ?");
    
    $updateStmt->bind_param("siii", $declineReason, $user['id'], $applicationId, $deanCollegeId);
    
    if ($updateStmt->execute()) {
        $message = '✅ Application declined successfully.';
        $messageType = 'success';
        logAction('Declined Application', 'student_applications', $applicationId);
    } else {
        $message = '❌ Error declining application.';
        $messageType = 'error';
    }
}

// ========== GET APPROVED APPLICATIONS (FILTERED BY DEAN'S COLLEGE) ==========
$approvedQuery = "SELECT sa.*, 
    c1.course_name as first_choice_name, c1.course_code as first_choice_code, c1.id as first_choice_id,
    c2.course_name as second_choice_name, c2.course_code as second_choice_code, c2.id as second_choice_id,
    c3.course_name as third_choice_name, c3.course_code as third_choice_code, c3.id as third_choice_id,
    assigned_c.course_name as assigned_course_name, assigned_c.course_code as assigned_course_code,
    assigned_c.id as assigned_course_id,
    selected_col.college_name as selected_college_name
    FROM student_applications sa
    LEFT JOIN colleges selected_col ON sa.selected_college_id = selected_col.id
    LEFT JOIN courses c1 ON sa.first_choice_course_id = c1.id
    LEFT JOIN courses c2 ON sa.second_choice_course_id = c2.id
    LEFT JOIN courses c3 ON sa.third_choice_course_id = c3.id
    LEFT JOIN courses assigned_c ON sa.assigned_course_id = assigned_c.id
    WHERE sa.application_status = 'approved' AND sa.selected_college_id = ?
    ORDER BY sa.reviewed_at DESC";

$approvedStmt = $conn->prepare($approvedQuery);
$approvedStmt->bind_param("i", $deanCollegeId);
$approvedStmt->execute();
$approvedResult = $approvedStmt->get_result();

// Get courses from Dean's college for dropdown
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name";
$coursesStmt = $conn->prepare($coursesQuery);
$coursesStmt->bind_param("i", $deanCollegeId);
$coursesStmt->execute();
$coursesResult = $coursesStmt->get_result();
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Migrate Students - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        .navbar {
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .navbar h1 { font-size: 20px; }
        .navbar-right a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 8px 20px;
            border-radius: 5px;
            text-decoration: none;
            transition: background 0.3s;
        }
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }
        .container { max-width: 1400px; margin: 30px auto; padding: 0 30px; }
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; line-height: 1.6; }
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .info-box {
            background: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 5px;
        }
        .info-box h4 { margin-bottom: 10px; color: #0c5460; }
        .info-box ul { margin-left: 20px; color: #0c5460; }
        .info-box li { margin-bottom: 5px; }
        .applicant-grid { display: grid; gap: 20px; }
        .applicant-card {
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            padding: 20px;
            transition: all 0.3s;
        }
        .applicant-card:hover {
            border-color: #9b59b6;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }
        .applicant-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }
        .applicant-name {
            font-size: 22px;
            font-weight: 600;
            color: #333;
            margin-bottom: 5px;
        }
        .applicant-number { color: #666; font-size: 14px; }
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        .info-item {
            padding: 12px;
            background: #f8f9fa;
            border-radius: 5px;
        }
        .info-label {
            font-size: 11px;
            color: #666;
            text-transform: uppercase;
            margin-bottom: 5px;
            font-weight: 600;
        }
        .info-value {
            font-size: 14px;
            color: #333;
            font-weight: 500;
        }
        .choices-section {
            background: #fff3cd;
            border-left: 4px solid #f39c12;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        .choices-section h4 { color: #856404; margin-bottom: 10px; }
        .choice-item {
            padding: 10px;
            background: white;
            border-radius: 5px;
            margin-bottom: 8px;
        }
        .choice-label {
            font-size: 11px;
            color: #856404;
            font-weight: 600;
            text-transform: uppercase;
        }
        .choice-value { color: #333; font-weight: 500; }
        .assigned-course-section {
            background: #d4edda;
            border-left: 4px solid #28a745;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        .assigned-course-section h4 { color: #155724; margin-bottom: 10px; }
        .form-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        .form-section h4 { color: #9b59b6; margin-bottom: 15px; }
        .form-group { margin-bottom: 15px; }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }
        .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: #9b59b6;
        }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .required { color: #e74c3c; }
        .action-buttons {
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
        }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .preview-box {
            background: #e7e3ff;
            border-left: 4px solid #9b59b6;
            padding: 15px;
            border-radius: 5px;
            margin-top: 15px;
        }
        .preview-box h5 { color: #5a3a7c; margin-bottom: 10px; }
        .preview-item { margin-bottom: 5px; color: #5a3a7c; }
        .no-data {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }
        .no-data-icon { font-size: 80px; margin-bottom: 20px; }
    </style>
</head>
<body>
    <nav class="navbar">
        <h1>👥 Student Migration</h1>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Student Migration & Enrollment</h1>
                <p style="color: #666;">Enroll approved applicants and auto-assign curriculum</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="info-box">
                <h4>📋 Migration Process:</h4>
                <ul>
                    <li>Review approved applications from your college</li>
                    <li>Confirm or change the assigned course (must be from your college)</li>
                    <li><strong>✨ System automatically assigns curriculum</strong> for Year 1, Semester 1</li>
                    <li>System generates: Student Number, School Email, and Default Password</li>
                    <li>Student can immediately login to the student portal</li>
                    <li>Default password is the student's <strong>lastname (lowercase)</strong></li>
                </ul>
            </div>
        </div>
        
        <?php if ($approvedResult->num_rows > 0): ?>
            <div class="applicant-grid">
                <?php while ($applicant = $approvedResult->fetch_assoc()): ?>
                    <div class="applicant-card">
                        <div class="applicant-header">
                            <div>
                                <div class="applicant-name">
                                    <?php echo $applicant['first_name'] . ' ' . 
                                               ($applicant['middle_name'] ? $applicant['middle_name'] . ' ' : '') . 
                                               $applicant['last_name'] . 
                                               ($applicant['suffix'] ? ' ' . $applicant['suffix'] : ''); ?>
                                </div>
                                <div class="applicant-number">App #: <?php echo $applicant['application_number']; ?></div>
                            </div>
                        </div>
                        
                        <!-- Applicant Information -->
                        <div class="info-grid">
                            <div class="info-item">
                                <div class="info-label">Email</div>
                                <div class="info-value"><?php echo $applicant['email']; ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label">Mobile</div>
                                <div class="info-value"><?php echo $applicant['mobile_number']; ?></div>
                            </div>
                            <div class="info-item">
                                <div class="info-label">General Average</div>
                                <div class="info-value" style="color: #27ae60; font-size: 18px;">
                                    <?php echo $applicant['general_average'] ? number_format($applicant['general_average'], 2) : 'N/A'; ?>
                                </div>
                            </div>
                            <div class="info-item">
                                <div class="info-label">SHS Track/Strand</div>
                                <div class="info-value"><?php echo $applicant['senior_high_track'] . ' - ' . $applicant['senior_high_strand']; ?></div>
                            </div>
                        </div>
                        
                        <!-- Assigned Course (from review) -->
                        <?php if ($applicant['assigned_course_name']): ?>
                        <div class="assigned-course-section">
                            <h4>✅ Course Assigned by Reviewer</h4>
                            <div class="choice-item" style="background: #e7f3ff;">
                                <div class="choice-value">
                                    <strong><?php echo $applicant['assigned_course_code']; ?> - <?php echo $applicant['assigned_course_name']; ?></strong>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <!-- Course Choices (if no assignment yet) -->
                        <div class="choices-section">
                            <h4>🎯 Course Preferences</h4>
                            <div class="choice-item">
                                <div class="choice-label">1st Choice</div>
                                <div class="choice-value">
                                    <?php echo $applicant['first_choice_code']; ?> - <?php echo $applicant['first_choice_name']; ?>
                                </div>
                            </div>
                            <?php if ($applicant['second_choice_name']): ?>
                            <div class="choice-item">
                                <div class="choice-label">2nd Choice</div>
                                <div class="choice-value">
                                    <?php echo $applicant['second_choice_code']; ?> - <?php echo $applicant['second_choice_name']; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php if ($applicant['third_choice_name']): ?>
                            <div class="choice-item">
                                <div class="choice-label">3rd Choice</div>
                                <div class="choice-value">
                                    <?php echo $applicant['third_choice_code']; ?> - <?php echo $applicant['third_choice_name']; ?>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        
                        <!-- Enrollment Form -->
                        <form method="POST" action="" id="enrollForm<?php echo $applicant['id']; ?>">
                            <input type="hidden" name="application_id" value="<?php echo $applicant['id']; ?>">
                            
                            <div class="form-section">
                                <h4>✏️ Confirm Course Assignment</h4>
                                
                                <div class="form-group">
                                    <label>Final Course Assignment <span class="required">*</span></label>
                                    <select name="assigned_course" id="course_<?php echo $applicant['id']; ?>" required onchange="previewCredentials(this.value, <?php echo $applicant['id']; ?>, '<?php echo addslashes($applicant['last_name']); ?>')">
                                        <option value="">Select Course</option>
                                        <?php foreach ($courses as $course): ?>
                                            <option value="<?php echo $course['id']; ?>" 
                                                    data-code="<?php echo $course['course_code']; ?>"
                                                    <?php echo $course['id'] == $applicant['assigned_course_id'] ? 'selected' : ''; ?>>
                                                <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small style="color: #666;">Curriculum for Year 1, Semester 1 will be auto-assigned</small>
                                </div>
                                
                                <div class="preview-box" id="preview_<?php echo $applicant['id']; ?>" style="display: none;">
                                    <h5>📋 Credentials Preview</h5>
                                    <div class="preview-item"><strong>Student Number:</strong> <span id="preview_sn_<?php echo $applicant['id']; ?>"></span></div>
                                    <div class="preview-item"><strong>School Email:</strong> <span id="preview_email_<?php echo $applicant['id']; ?>"></span></div>
                                    <div class="preview-item"><strong>Default Password:</strong> <?php echo strtolower($applicant['last_name']); ?></div>
                                    <div class="preview-item"><strong>📚 Curriculum:</strong> Auto-assigned for Year 1, Semester 1</div>
                                </div>
                            </div>
                            
                            <div class="action-buttons">
                                <button type="button" class="btn btn-danger" onclick="showDeclineForm(<?php echo $applicant['id']; ?>)">
                                    ❌ Decline
                                </button>
                                <button type="submit" name="enroll_student" class="btn btn-success"
                                        onclick="return confirm('Enroll this student? Curriculum will be auto-assigned and credentials will be generated.')">
                                    ✅ Enroll Student
                                </button>
                            </div>
                        </form>
                        
                        <!-- Decline Form (Hidden by default) -->
                        <form method="POST" action="" id="declineForm<?php echo $applicant['id']; ?>" style="display: none;">
                            <input type="hidden" name="application_id" value="<?php echo $applicant['id']; ?>">
                            <div class="form-section" style="background: #f8d7da;">
                                <h4 style="color: #721c24;">Decline Application</h4>
                                <div class="form-group">
                                    <label>Reason for Declining <span class="required">*</span></label>
                                    <textarea name="decline_reason" required placeholder="Please provide a reason..."></textarea>
                                </div>
                                <div class="action-buttons">
                                    <button type="button" class="btn btn-success" onclick="hideDeclineForm(<?php echo $applicant['id']; ?>)">
                                        Cancel
                                    </button>
                                    <button type="submit" name="decline_student" class="btn btn-danger"
                                            onclick="return confirm('Are you sure you want to decline this application?')">
                                        Confirm Decline
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <div class="section">
                <div class="no-data">
                    <div class="no-data-icon">🔭</div>
                    <h3>No Approved Applications</h3>
                    <p>There are no approved applications ready for migration.</p>
                    <p style="margin-top: 10px;">
                        <a href="review_applications.php" style="color: #9b59b6; text-decoration: none; font-weight: 600;">
                            Review Applications →
                        </a>
                    </p>
                </div>
            </div>
        <?php endif; ?>
    </div>
    
    <script>
        const courses = <?php echo json_encode($courses); ?>;
        
        function previewCredentials(courseId, applicantId, lastName) {
            const courseSelect = document.getElementById('course_' + applicantId);
            const selectedOption = courseSelect.options[courseSelect.selectedIndex];
            
            if (courseId && selectedOption) {
                const courseCode = selectedOption.getAttribute('data-code');
                const year = new Date().getFullYear();
                
                // Generate preview student number
                const studentNumber = year + '-XXXXX';
                const schoolEmail = 'generated@university.edu';
                
                // Update preview
                document.getElementById('preview_sn_' + applicantId).textContent = studentNumber + ' (auto-generated)';
                document.getElementById('preview_email_' + applicantId).textContent = schoolEmail + ' (auto-generated)';
                document.getElementById('preview_' + applicantId).style.display = 'block';
            } else {
                document.getElementById('preview_' + applicantId).style.display = 'none';
            }
        }
        
        function showDeclineForm(applicantId) {
            document.getElementById('enrollForm' + applicantId).style.display = 'none';
            document.getElementById('declineForm' + applicantId).style.display = 'block';
        }
        
        function hideDeclineForm(applicantId) {
            document.getElementById('enrollForm' + applicantId).style.display = 'block';
            document.getElementById('declineForm' + applicantId).style.display = 'none';
        }
        
        // Auto-show preview if course already selected
        window.addEventListener('DOMContentLoaded', function() {
            <?php 
            $approvedResult->data_seek(0);
            while ($app = $approvedResult->fetch_assoc()): 
                if ($app['assigned_course_id']):
            ?>
            previewCredentials(<?php echo $app['assigned_course_id']; ?>, <?php echo $app['id']; ?>, '<?php echo addslashes($app['last_name']); ?>');
            <?php 
                endif;
            endwhile; 
            ?>
        });
    </script>
</body>
</html>