<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// CRITICAL VALIDATION #1: Verify student has student number
if (empty($user['student_number'])) {
    echo '<script>alert("Invalid student account. Please contact the registrar."); window.location.href="dashboard.php";</script>';
    exit();
}

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

if (!$activeYear) {
    echo '<script>alert("No active enrollment period."); window.location.href="dashboard.php";</script>';
    exit();
}

// CRITICAL: Get student's course from student_applications
$courseQuery = "SELECT c.*, col.college_name 
                FROM student_applications sa
                INNER JOIN courses c ON sa.assigned_course_id = c.id
                LEFT JOIN colleges col ON c.college_id = col.id
                WHERE sa.student_number = '" . $db->escape($user['student_number']) . "'
                AND sa.application_status = 'enrolled'
                LIMIT 1";
$courseResult = $db->query($courseQuery);
$studentCourse = $courseResult->fetch_assoc();

// CRITICAL VALIDATION #2: Check if course is assigned
if (!$studentCourse) {
    echo '<script>alert("Course not assigned. Please contact the Office of the Registrar."); window.location.href="dashboard.php";</script>';
    exit();
}

// Get student's current academic status
$statusQuery = "SELECT * FROM student_academic_status 
                WHERE student_id = '" . $user['id'] . "' 
                ORDER BY id DESC LIMIT 1";
$statusResult = $db->query($statusQuery);
$studentStatus = $statusResult->fetch_assoc();

// If no status record, create one
if (!$studentStatus) {
    $insertStatusQuery = "INSERT INTO student_academic_status 
                          (student_id, current_year_level, current_semester, academic_status, school_year_id, is_enrolled, curriculum_assigned)
                          VALUES ('" . $user['id'] . "', '" . $user['year_level'] . "', '" . $user['semester'] . "', 
                                  '" . $user['academic_status'] . "', '" . $activeYear['id'] . "', 0, 0)";
    $db->query($insertStatusQuery);
    $studentStatus = [
        'student_id' => $user['id'],
        'current_year_level' => $user['year_level'],
        'current_semester' => $user['semester'],
        'academic_status' => $user['academic_status'],
        'is_enrolled' => 0,
        'total_units_enrolled' => 0,
        'curriculum_assigned' => 0,
        'course_section' => null
    ];
}

// CRITICAL VALIDATION #3: Check if curriculum is assigned
if ($studentStatus['curriculum_assigned'] != 1) {
    $message = '⚠️ Curriculum not assigned. Please contact the Registrar.';
    $messageType = 'error';
    $cannotEnroll = true;
} else {
    $cannotEnroll = false;
}

// CRITICAL VALIDATION #4: Check if section is assigned
$hasSection = !empty($studentStatus['course_section']) || !empty($user['course_section']);
$studentSection = $studentStatus['course_section'] ?? $user['course_section'] ?? null;

if (!$hasSection && !$cannotEnroll) {
    $message = '⚠️ Section not assigned. Please contact the Registrar.';
    $messageType = 'error';
    $cannotEnroll = true;
}

// Check if already enrolled for current term
$alreadyEnrolled = false;
if ($studentStatus['is_enrolled'] == 1 && !$cannotEnroll) {
    $message = '✅ You are officially enrolled for this semester.';
    $messageType = 'success';
    $alreadyEnrolled = true;
}

// Get curriculum for student's course (Year 1, Semester 1)
$curriculumQuery = "SELECT 
    curr.id as curriculum_id,
    curr.prerequisite_subject_id,
    curr.is_required,
    s.id as subject_id,
    s.subject_code,
    s.subject_name,
    s.units,
    s.subject_type
    FROM curriculum curr
    INNER JOIN subjects s ON curr.subject_id = s.id
    WHERE curr.course_id = '" . $studentCourse['id'] . "' 
    AND curr.year_level = 1
    AND curr.semester = 1
    AND curr.is_active = 1
    ORDER BY curr.is_required DESC, s.subject_code";
$curriculumResult = $db->query($curriculumQuery);

$curriculumSubjects = [];
$totalCurriculumUnits = 0;
$allSubjectsHaveSchedules = true;
$subjectsWithoutSchedules = [];

while ($currRow = $curriculumResult->fetch_assoc()) {
    $totalCurriculumUnits += $currRow['units'];
    
    // Check if this subject has class sections available for student's section
    $classQuery = "SELECT 
        cs.id,
        cs.section_name,
        cs.room,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.max_students,
        cs.course_section_id,
        CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
        COUNT(e.id) as enrolled_count,
        csec.section_code as course_section
        FROM class_sections cs
        INNER JOIN users t ON cs.teacher_id = t.id
        LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
        LEFT JOIN course_sections csec ON cs.course_section_id = csec.id
        WHERE cs.subject_id = '" . $currRow['subject_id'] . "' 
        AND cs.school_year_id = '" . $activeYear['id'] . "'
        AND cs.is_active = 1";
    
    // Filter by student's section if assigned
    if ($studentSection) {
        $classQuery .= " AND (csec.section_code = '" . $db->escape($studentSection) . "' OR cs.course_section_id IS NULL)";
    }
    
    $classQuery .= " GROUP BY cs.id
        HAVING enrolled_count < cs.max_students
        ORDER BY cs.section_name
        LIMIT 1";
    
    $classResult = $db->query($classQuery);
    
    if ($classResult->num_rows > 0) {
        $classSection = $classResult->fetch_assoc();
        $currRow['class_section'] = $classSection;
        $currRow['has_schedule'] = true;
    } else {
        $currRow['has_schedule'] = false;
        $allSubjectsHaveSchedules = false;
        $subjectsWithoutSchedules[] = $currRow['subject_code'] . ' - ' . $currRow['subject_name'];
    }
    
    $curriculumSubjects[] = $currRow;
}

// Determine if ENROLL button should be enabled
$canEnrollNow = !$cannotEnroll && !$alreadyEnrolled && $hasSection && $allSubjectsHaveSchedules && count($curriculumSubjects) > 0;

// Handle ONE-CLICK ENROLL to ALL subjects
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enroll_all_subjects']) && $canEnrollNow) {
    $db->getConnection()->begin_transaction();
    
    try {
        $enrolledCount = 0;
        $totalUnitsEnrolled = 0;
        
        foreach ($curriculumSubjects as $subject) {
            if ($subject['has_schedule']) {
                // Insert enrollment
                $insertEnrollQuery = "INSERT INTO enrollments 
                                    (student_id, class_section_id, enrollment_date, status, enrollment_type, is_approved, total_units)
                                    VALUES ('" . $user['id'] . "', '" . $subject['class_section']['id'] . "', 
                                            CURDATE(), 'enrolled', '" . $user['academic_status'] . "', 0, '" . $subject['units'] . "')";
                $db->query($insertEnrollQuery);
                $enrolledCount++;
                $totalUnitsEnrolled += $subject['units'];
            }
        }
        
        // Update student status - SET is_enrolled = 1
        $updateStatusQuery = "UPDATE student_academic_status SET
                             is_enrolled = 1,
                             enrollment_date = CURDATE(),
                             total_units_enrolled = '$totalUnitsEnrolled'
                             WHERE student_id = '" . $user['id'] . "' 
                             AND school_year_id = '" . $activeYear['id'] . "'";
        $db->query($updateStatusQuery);
        
        $db->getConnection()->commit();
        
        logAction('Student Enrolled All Subjects', 'enrollments', null, null, ['total_subjects' => $enrolledCount, 'total_units' => $totalUnitsEnrolled]);
        
        header('Location: enrollment_status.php?success=1&enrolled=' . $enrolledCount);
        exit();
        
    } catch (Exception $e) {
        $db->getConnection()->rollback();
        $message = 'Error processing enrollment: ' . $e->getMessage();
        $messageType = 'error';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enroll - <?php echo SITE_NAME; ?></title>
    <style>
        /* Minimalist Style Definitions */
        :root {
            --primary: #27ae60;
            --primary-dark: #219150;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --danger: #e74c3c;
            --sidebar-width: 250px;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            min-height: 100vh;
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
        .logout-link { color: var(--danger); text-decoration: none; font-weight: 500; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }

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
            width: var(--sidebar-width);
            position: absolute;
            left: calc(0px - var(--sidebar-width));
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
        .sidebar-container:hover { width: var(--sidebar-width); }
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
        .page-header { 
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title { 
            font-size: 28px; 
            font-weight: 300; 
            color: var(--text-dark); 
            margin-bottom: 5px; 
        }
        .page-subtitle { 
            color: var(--text-light); 
            font-size: 13px;
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }

        /* General Card */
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
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
        }
        .card-title { 
            font-size: 16px; 
            color: var(--text-dark); 
            font-weight: 600; 
        }
        .card-body { 
            padding: 25px; 
        }

        /* Alerts */
        .alert { 
            padding: 15px 20px; 
            border-radius: 6px; 
            margin-bottom: 25px; 
            font-size: 14px; 
            display: flex; 
            align-items: center; 
            gap: 15px;
        }
        .alert-success { background: #e6f7ef; border: 1px solid var(--primary); color: var(--primary-dark); }
        .alert-error { background: #fef0f0; border: 1px solid var(--danger); color: var(--danger); }
        .alert-warning { background: #fff8e1; border: 1px solid #f39c12; color: #d35400; }

        /* Status Grid */
        .status-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        .status-item {
            background: var(--white);
            padding: 15px;
            border: 1px solid var(--border);
            border-radius: 6px;
            border-left: 4px solid var(--primary);
        }
        .status-label { font-size: 11px; text-transform: uppercase; color: var(--text-light); font-weight: 600; margin-bottom: 5px; }
        .status-val { font-size: 14px; color: var(--text-dark); font-weight: 500; }

        /* Minimal Table */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .table th { 
            padding: 12px 15px; 
            text-align: left; 
            font-weight: 600; 
            color: var(--text-light); 
            border-bottom: 1px solid var(--border); 
            font-size: 12px;
            text-transform: uppercase;
        }
        .table td { 
            padding: 12px 15px; 
            border-bottom: 1px solid var(--border); 
            color: var(--text-dark);
        }
        .table tr:last-child td { border-bottom: none; }
        .text-right { text-align: right; }
        
        /* Badges */
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-req { background: #fef0f0; color: var(--danger); }
        .badge-elec { background: #fff8e1; color: #f39c12; }
        .badge-ok { background: #e6f7ef; color: var(--primary); }
        .badge-err { background: #fef0f0; color: var(--danger); }

        /* Enrollment Card */
        .enroll-action-area {
            background: #f8fafc;
            padding: 30px;
            border-top: 1px solid var(--border);
            text-align: center;
        }
        
        /* Buttons */
        .btn { 
            padding: 12px 30px; 
            border-radius: 6px; 
            border: none; 
            font-size: 14px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.2s; 
        }
        .btn-primary { 
            background-color: var(--primary); 
            color: white; 
        }
        .btn-primary:hover { 
            background-color: var(--primary-dark); 
        }
        .btn-secondary { 
            background-color: var(--text-dark); 
            color: white;
        }
        .btn-secondary:hover {
            background-color: var(--text-light);
        }
        .btn:disabled {
            background-color: #cbd5e0;
            cursor: not-allowed;
        }

        /* Checklist */
        .checklist {
            display: flex;
            justify-content: center;
            gap: 30px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }
        .checklist-item {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            color: var(--text-dark);
        }
        .icon-ok { color: var(--primary); font-size: 18px; }
        .icon-err { color: var(--danger); font-size: 18px; }

        @media (max-width: 1000px) {
            .main-wrapper { padding: 20px; }
            .navbar { padding: 0 20px; }
            .checklist { flex-direction: column; align-items: center; gap: 10px; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Student Portal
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
            <a href="enroll.php" class="side-link">
                <span class="side-icon">📝</span> Enroll Subjects
            </a>
            <a href="enrollment_status.php" class="side-link">
                <span class="side-icon">📚</span> My Schedule
            </a>
            <a href="curriculum_checklist.php" class="side-link">
                <span class="side-icon">📋</span> Curriculum
            </a>
            <a href="print_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Print COR
            </a>
            <a href="profile.php" class="side-link">
                <span class="side-icon">👤</span> My Profile
            </a>
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <h1 class="page-title">Enrollment</h1>
            <div class="page-subtitle">
                <?php if ($activeYear): ?>
                    Term: <strong><?php echo $activeYear['year_name']; ?> - <?php echo $activeYear['semester']; ?></strong>
                <?php else: ?>
                    No Active Enrollment Period
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : '⚠️'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>

        <div class="status-grid">
            <div class="status-item">
                <div class="status-label">Program</div>
                <div class="status-val"><?php echo $studentCourse['course_code']; ?></div>
            </div>
            <div class="status-item">
                <div class="status-label">Current Level</div>
                <div class="status-val">Year 1, Sem 1</div>
            </div>
            <div class="status-item">
                <div class="status-label">Section</div>
                <div class="status-val"><?php echo $hasSection ? htmlspecialchars($studentSection) : 'Unassigned'; ?></div>
            </div>
            <div class="status-item">
                <div class="status-label">Curriculum</div>
                <div class="status-val">
                    <?php if ($studentStatus['curriculum_assigned'] == 1): ?>
                        <span style="color:var(--primary)">Available</span>
                    <?php else: ?>
                        <span style="color:var(--danger)">Pending</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!$cannotEnroll && count($curriculumSubjects) > 0): ?>
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">📚 Subjects for Enrollment</h2>
                </div>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Subject Code</th>
                                <th>Subject Name</th>
                                <th>Units</th>
                                <th>Type</th>
                                <th>Schedule Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($curriculumSubjects as $subject): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($subject['subject_code']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($subject['subject_name']); ?></td>
                                    <td><?php echo $subject['units']; ?></td>
                                    <td>
                                        <span class="badge <?php echo $subject['is_required'] ? 'badge-req' : 'badge-elec'; ?>">
                                            <?php echo $subject['is_required'] ? 'Core' : 'Elective'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($subject['has_schedule']): ?>
                                            <span class="badge badge-ok">Available</span>
                                            <div style="font-size:11px; color:var(--text-light); margin-top:2px;">
                                                <?php echo htmlspecialchars($subject['class_section']['schedule_day']); ?> • 
                                                <?php echo date('g:i A', strtotime($subject['class_section']['schedule_time_start'])); ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge badge-err">Unavailable</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr style="background-color: #f8fafc;">
                                <td colspan="2" class="text-right"><strong>Total Units:</strong></td>
                                <td><strong><?php echo $totalCurriculumUnits; ?></strong></td>
                                <td colspan="2"></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="enroll-action-area">
                    <?php if (!$allSubjectsHaveSchedules): ?>
                        <div class="alert alert-warning" style="display:inline-flex; text-align:left;">
                            <span>⚠️</span> 
                            <div>
                                <strong>Schedule Conflict:</strong> Some subjects do not have schedules available. Please contact the Registrar.
                            </div>
                        </div>
                    <?php elseif (!$alreadyEnrolled): ?>
                        
                        <div class="checklist">
                            <div class="checklist-item">
                                <span class="<?php echo $studentStatus['curriculum_assigned'] == 1 ? 'icon-ok' : 'icon-err'; ?>">
                                    <?php echo $studentStatus['curriculum_assigned'] == 1 ? '✅' : '❌'; ?>
                                </span>
                                Curriculum
                            </div>
                            <div class="checklist-item">
                                <span class="<?php echo $hasSection ? 'icon-ok' : 'icon-err'; ?>">
                                    <?php echo $hasSection ? '✅' : '❌'; ?>
                                </span>
                                Section
                            </div>
                            <div class="checklist-item">
                                <span class="<?php echo $allSubjectsHaveSchedules ? 'icon-ok' : 'icon-err'; ?>">
                                    <?php echo $allSubjectsHaveSchedules ? '✅' : '❌'; ?>
                                </span>
                                Schedules
                            </div>
                        </div>

                        <form method="POST" action="" onsubmit="return confirm('Confirm enrollment in <?php echo count($curriculumSubjects); ?> subjects?');">
                            <button type="submit" name="enroll_all_subjects" class="btn btn-primary" <?php echo !$canEnrollNow ? 'disabled' : ''; ?>>
                                <?php if ($canEnrollNow): ?>
                                    📝 Enroll All Subjects
                                <?php else: ?>
                                    🚫 Enrollment Unavailable
                                <?php endif; ?>
                            </button>
                        </form>

                    <?php else: ?>
                        <h3 style="color:var(--primary); margin-bottom:10px;">✅ Enrollment Complete</h3>
                        <p style="color:var(--text-light); margin-bottom:20px;">You are already enrolled for this semester.</p>
                        <div style="display:flex; gap:10px; justify-content:center;">
                            <a href="enrollment_status.php" class="btn btn-primary">View Schedule</a>
                            <a href="print_cor.php" class="btn btn-secondary">Print COR</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($cannotEnroll): ?>
            <div class="card">
                <div class="card-body" style="text-align:center; padding:40px;">
                    <div style="font-size:40px; margin-bottom:15px;">🚫</div>
                    <h3 style="margin-bottom:10px;">Enrollment Locked</h3>
                    <p style="color:var(--text-light); margin-bottom:20px;">
                        Please check the alerts above or contact the Registrar to resolve pending requirements.
                    </p>
                    <a href="dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
                </div>
            </div>
        <?php else: ?>
            <div class="card">
                <div class="card-body" style="text-align:center; padding:40px;">
                    <div style="font-size:40px; margin-bottom:15px;">📂</div>
                    <h3 style="margin-bottom:10px;">No Subjects Found</h3>
                    <p style="color:var(--text-light); margin-bottom:20px;">
                        There are no subjects available for Year 1, Semester 1 in your curriculum.
                    </p>
                    <a href="dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
                </div>
            </div>
        <?php endif; ?>

    </div>

</body>
</html>