<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Handle student status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $studentId = intval($_POST['student_id']);
    $newStatus = sanitize($_POST['academic_status']);
    $remarks = sanitize($_POST['status_remarks']);
    
    $conn->begin_transaction();
    
    try {
        // Update user table
        $updateQuery = "UPDATE users SET 
            academic_status = '" . $db->escape($newStatus) . "'
            WHERE id = '$studentId' AND role = 'student'";
        
        if (!$db->query($updateQuery)) {
            throw new Exception("Failed to update student status");
        }
        
        // Update academic status table
        $updateStatusQuery = "UPDATE student_academic_status SET
            academic_status = '" . $db->escape($newStatus) . "'
            WHERE student_id = '$studentId'
            AND school_year_id = '" . $activeYear['id'] . "'";
        
        $db->query($updateStatusQuery);
        
        $conn->commit();
        $message = 'Student academic status updated successfully!';
        $messageType = 'success';
        logAction('Updated Student Status', 'users', $studentId, null, [
            'new_status' => $newStatus, 
            'remarks' => $remarks
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        $message = 'Error updating student status: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Handle year level promotion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['promote_student'])) {
    $studentId = intval($_POST['student_id']);
    $newYearLevel = intval($_POST['new_year_level']);
    $newSemester = intval($_POST['new_semester']);
    
    $conn->begin_transaction();
    
    try {
        // Update user table
        $updateQuery = "UPDATE users SET 
            year_level = '$newYearLevel',
            semester = '$newSemester'
            WHERE id = '$studentId' AND role = 'student'";
        
        if (!$db->query($updateQuery)) {
            throw new Exception("Failed to update user");
        }
        
        // Update or create academic status for current school year
        $updateStatusQuery = "INSERT INTO student_academic_status 
            (student_id, school_year_id, current_year_level, current_semester, 
             academic_status, is_enrolled, updated_at)
            SELECT 
                '$studentId', 
                '{$activeYear['id']}', 
                '$newYearLevel', 
                '$newSemester',
                u.academic_status,
                0,
                NOW()
            FROM users u
            WHERE u.id = '$studentId'
            ON DUPLICATE KEY UPDATE
            current_year_level = '$newYearLevel',
            current_semester = '$newSemester',
            is_enrolled = 0,
            updated_at = NOW()";
        
        if (!$db->query($updateStatusQuery)) {
            throw new Exception("Failed to update academic status");
        }
        
        $conn->commit();
        $message = 'Student promoted successfully to Year ' . $newYearLevel . ', Semester ' . $newSemester . '!';
        $messageType = 'success';
        logAction('Promoted Student', 'users', $studentId, null, [
            'year' => $newYearLevel, 
            'sem' => $newSemester
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        $message = 'Error promoting student: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Get filters
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$yearLevelFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : 'all';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$viewStudent = isset($_GET['view']) ? intval($_GET['view']) : 0;

// Build WHERE clause
$whereClause = "WHERE u.role = 'student' AND u.is_active = 1";

if ($collegeFilter > 0) {
    $whereClause .= " AND u.college_id = '$collegeFilter'";
}

if ($yearLevelFilter > 0) {
    $whereClause .= " AND u.year_level = '$yearLevelFilter'";
}

if ($statusFilter !== 'all') {
    $whereClause .= " AND u.academic_status = '" . $db->escape($statusFilter) . "'";
}

if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.student_number LIKE '%$searchEscaped%' 
        OR u.first_name LIKE '%$searchEscaped%' 
        OR u.last_name LIKE '%$searchEscaped%' 
        OR u.email LIKE '%$searchEscaped%')";
}

// Get students with proper course join
$studentsQuery = "SELECT 
    u.id,
    u.student_number,
    CONCAT(u.first_name, ' ', u.last_name) as full_name,
    u.email,
    u.school_email,
    u.contact_number,
    u.year_level,
    u.semester,
    u.academic_status,
    u.admission_year,
    col.college_name,
    col.college_code,
    sa.assigned_course_id,
    c.course_code,
    c.course_name,
    sas.gpa,
    sas.total_units_earned,
    sas.total_units_enrolled,
    sas.is_enrolled,
    COUNT(DISTINCT e.id) as enrolled_subjects,
    (SELECT COUNT(*) FROM grades g 
     INNER JOIN enrollments en ON g.enrollment_id = en.id 
     WHERE en.student_id = u.id AND g.is_finalized = 1) as graded_subjects
    FROM users u
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN student_applications sa ON u.student_number = sa.student_number
    LEFT JOIN courses c ON sa.assigned_course_id = c.id
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id 
        AND sas.school_year_id = '" . ($activeYear['id'] ?? 0) . "'
    LEFT JOIN enrollments e ON u.id = e.student_id AND e.status = 'enrolled'
    $whereClause
    GROUP BY u.id
    ORDER BY u.student_number ASC";

$studentsResult = $db->query($studentsQuery);

// Get detailed student view if requested
$studentDetails = null;
$studentGrades = null;
$studentEnrollments = null;

if ($viewStudent > 0) {
    // Get student details with proper course join
    $detailsQuery = "SELECT 
        u.*,
        col.college_name,
        col.college_code,
        sa.assigned_course_id,
        c.course_name,
        c.course_code,
        sas.gpa,
        sas.total_units_earned,
        sas.total_units_enrolled,
        sas.is_enrolled,
        sas.academic_status as current_status
        FROM users u
        LEFT JOIN colleges col ON u.college_id = col.id
        LEFT JOIN student_applications sa ON u.student_number = sa.student_number
        LEFT JOIN courses c ON sa.assigned_course_id = c.id
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id 
            AND sas.school_year_id = '" . ($activeYear['id'] ?? 0) . "'
        WHERE u.id = '$viewStudent' AND u.role = 'student'";
    
    $detailsResult = $db->query($detailsQuery);
    if ($detailsResult && $detailsResult->num_rows > 0) {
        $studentDetails = $detailsResult->fetch_assoc();
        
        // Get student grades
        $gradesQuery = "SELECT 
            sy.year_name,
            sy.semester as school_semester,
            s.subject_code,
            s.subject_name,
            s.units,
            g.midterm_grade,
            g.final_grade,
            g.overall_grade,
            g.letter_grade,
            g.is_finalized,
            CONCAT(t.first_name, ' ', t.last_name) as teacher_name
            FROM grades g
            INNER JOIN enrollments e ON g.enrollment_id = e.id
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            LEFT JOIN users t ON cs.teacher_id = t.id
            WHERE e.student_id = '$viewStudent'
            ORDER BY sy.year_name DESC, sy.semester DESC, s.subject_code ASC";
        
        $gradesResult = $db->query($gradesQuery);
        $studentGrades = [];
        while ($row = $gradesResult->fetch_assoc()) {
            $studentGrades[] = $row;
        }
        
        // Get current enrollments
        $enrollmentsQuery = "SELECT 
            cs.section_name,
            s.subject_code,
            s.subject_name,
            s.units,
            cs.room,
            cs.schedule_day,
            cs.schedule_time_start,
            cs.schedule_time_end,
            CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
            e.enrollment_date,
            e.is_approved,
            e.status
            FROM enrollments e
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN subjects s ON cs.subject_id = s.id
            LEFT JOIN users t ON cs.teacher_id = t.id
            WHERE e.student_id = '$viewStudent'
            AND cs.school_year_id = '" . ($activeYear['id'] ?? 0) . "'
            AND e.status = 'enrolled'
            ORDER BY s.subject_code ASC";
        
        $enrollmentsResult = $db->query($enrollmentsQuery);
        $studentEnrollments = [];
        while ($row = $enrollmentsResult->fetch_assoc()) {
            $studentEnrollments[] = $row;
        }
    }
}

// Get colleges for filter
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}

// Get application stats for sidebar counts
$applicationStatsQuery = "SELECT 
    SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) as pending_applications,
    SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_exams,
    SUM(CASE WHEN exam_status = 'passed' AND application_status = 'approved' AND student_number IS NULL THEN 1 ELSE 0 END) as ready_to_migrate
    FROM student_applications";
$applicationStatsResult = $db->query($applicationStatsQuery);
$applicationStats = $applicationStatsResult->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Records - <?php echo SITE_NAME; ?></title>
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
        }

        .page-header {
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
        }
        .page-meta {
            font-size: 13px;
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
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        
        /* Filters */
        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            align-items: flex-end;
            background: var(--white);
        }
        .filter-group { display: flex; flex-direction: column; gap: 5px; flex: 1; min-width: 150px; }
        .filter-group label { font-size: 12px; font-weight: 600; color: var(--text-light); }
        .filter-select, .filter-input {
            width: 100%;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            color: var(--text-dark);
        }
        .filter-select:focus, .filter-input:focus { border-color: var(--primary); outline: none; }

        /* Tables */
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
        }
        .table tr:last-child td { border-bottom: none; }
        .table tbody tr:hover { background: #f8f9ff; }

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
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-secondary { background: #95a5a6; color: white; }
        .btn-warning { background: #f39c12; color: white; }
        .btn-success { background: #27ae60; color: white; }
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-outline:hover { background: #f8f9ff; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }

        /* Badges */
        .badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-regular { background: #d4edda; color: #155724; }
        .badge-irregular { background: #fff3cd; color: #856404; }
        .badge-probation { background: #f8d7da; color: #721c24; }
        .badge-enrolled { background: #d1ecf1; color: #0c5460; }
        .badge-not-enrolled { background: #e2e3e5; color: #383d41; }
        .badge-finalized { background: #d4edda; color: #155724; }
        .badge-draft { background: #e2e3e5; color: #383d41; }

        /* Alert */
        .alert {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-success { background: #d4edda; border-left-color: #27ae60; color: #155724; }
        .alert-error { background: #f8d7da; border-left-color: #e74c3c; color: #721c24; }

        /* Detail View Layout */
        .detail-layout {
            display: grid;
            grid-template-columns: 300px 1fr;
            gap: 25px;
        }
        
        .profile-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 30px 20px;
            text-align: center;
            position: sticky;
            top: 80px;
        }
        .profile-avatar {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 36px;
            font-weight: bold;
            margin: 0 auto 15px;
        }
        .profile-info-row {
            display: flex;
            justify-content: space-between;
            font-size: 13px;
            padding: 10px 0;
            border-bottom: 1px solid #f0f0f0;
        }
        .profile-info-row:last-child { border-bottom: none; }
        .profile-label { color: var(--text-light); font-weight: 500; }
        .profile-value { color: var(--text-dark); font-weight: 600; text-align: right; }

        .grade-card-title {
            color: var(--primary);
            font-size: 15px;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 1px solid #eee;
        }
        .grade-failed { color: #e74c3c; font-weight: 700; }
        .grade-passed { color: var(--text-dark); font-weight: 600; }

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
            overflow-y: auto;
        }
        .modal-content {
            background: white;
            margin: 5% auto;
            width: 90%;
            max-width: 500px;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
            animation: slideDown 0.3s ease-out;
        }
        @keyframes slideDown {
            from { transform: translateY(-20px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        .modal-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #fafafa;
        }
        .modal-title { font-size: 16px; font-weight: 600; }
        .close-btn { background: none; border: none; font-size: 20px; color: var(--text-light); cursor: pointer; }
        .modal-body { padding: 25px; }
        .modal-footer { padding: 20px 25px; border-top: 1px solid var(--border); text-align: right; background: #fafafa; }
        .form-label { display: block; margin-bottom: 8px; font-size: 13px; font-weight: 600; color: var(--text-dark); }
        .form-control { width: 100%; padding: 10px; border: 1px solid var(--border); border-radius: 5px; font-size: 14px; margin-bottom: 15px; }

        @media (max-width: 1000px) {
            .detail-layout { grid-template-columns: 1fr; }
            .profile-card { position: relative; top: 0; margin-bottom: 20px; }
            .filter-bar { flex-direction: column; align-items: stretch; }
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
                <?php if (($applicationStats['pending_applications'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['pending_applications']; ?></span>
                <?php endif; ?>
            </a>
            <a href="exam_management.php" class="side-link">
                <span class="side-icon">📝</span> Exam Management
                <?php if (($applicationStats['scheduled_exams'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['scheduled_exams']; ?></span>
                <?php endif; ?>
            </a>
            <a href="migrate_students.php" class="side-link">
                <span class="side-icon">🎓</span> Migrate Students
                <?php if (($applicationStats['ready_to_migrate'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['ready_to_migrate']; ?></span>
                <?php endif; ?>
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
        
        <?php if (!$viewStudent): ?>
        <div class="page-header">
            <div>
                <h1 class="page-title">Student Records</h1>
                <div class="page-meta">
                    <?php if ($activeYear): ?>
                        Active: <strong><?php echo htmlspecialchars($activeYear['year_name']); ?></strong> (<?php echo htmlspecialchars($activeYear['semester']); ?>)
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Filter Records</div>
            </div>
            <form method="GET" action="" class="filter-bar">
                <div class="filter-group">
                    <label>College</label>
                    <select name="college" class="filter-select" onchange="this.form.submit()">
                        <option value="0">All Colleges</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($college['college_code']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Year Level</label>
                    <select name="year_level" class="filter-select" onchange="this.form.submit()">
                        <option value="0">All Levels</option>
                        <option value="1" <?php echo $yearLevelFilter == 1 ? 'selected' : ''; ?>>1st Year</option>
                        <option value="2" <?php echo $yearLevelFilter == 2 ? 'selected' : ''; ?>>2nd Year</option>
                        <option value="3" <?php echo $yearLevelFilter == 3 ? 'selected' : ''; ?>>3rd Year</option>
                        <option value="4" <?php echo $yearLevelFilter == 4 ? 'selected' : ''; ?>>4th Year</option>
                        <option value="5" <?php echo $yearLevelFilter == 5 ? 'selected' : ''; ?>>5th Year</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Status</label>
                    <select name="status" class="filter-select" onchange="this.form.submit()">
                        <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Status</option>
                        <option value="regular" <?php echo $statusFilter === 'regular' ? 'selected' : ''; ?>>Regular</option>
                        <option value="irregular" <?php echo $statusFilter === 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                        <option value="probation" <?php echo $statusFilter === 'probation' ? 'selected' : ''; ?>>Probation</option>
                        <option value="suspended" <?php echo $statusFilter === 'suspended' ? 'selected' : ''; ?>>Suspended</option>
                        <option value="loa" <?php echo $statusFilter === 'loa' ? 'selected' : ''; ?>>Leave of Absence</option>
                        <option value="graduated" <?php echo $statusFilter === 'graduated' ? 'selected' : ''; ?>>Graduated</option>
                    </select>
                </div>
                <div class="filter-group" style="flex: 2;">
                    <label>Search</label>
                    <div style="display: flex; gap: 5px;">
                        <input type="text" name="search" class="filter-input" placeholder="Search by name or number..." value="<?php echo htmlspecialchars($searchQuery); ?>">
                        <button type="submit" class="btn btn-primary">Go</button>
                        <?php if ($searchQuery || $collegeFilter || $yearLevelFilter || $statusFilter !== 'all'): ?>
                            <a href="student_records.php" class="btn btn-outline">Reset</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Student #</th>
                            <th>Name</th>
                            <th>College & Course</th>
                            <th>Year/Sem</th>
                            <th>GPA</th>
                            <th>Units</th>
                            <th>Enrolled?</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($studentsResult && $studentsResult->num_rows > 0): ?>
                            <?php while ($student = $studentsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><code style="color: var(--primary); font-weight: bold;"><?php echo htmlspecialchars($student['student_number'] ?? ""); ?></code></td>
                                    <td>
                                        <div style="font-weight: 500;"><?php echo htmlspecialchars($student['full_name'] ?? ""); ?></div>
                                        <small style="color: var(--text-light);"><?php echo htmlspecialchars($student['email']); ?></small>
                                    </td>
                                    <td>
                                        <div><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></div>
                                        <small style="color: var(--text-light);"><?php echo htmlspecialchars($student['college_code'] ?? ""); ?></small>
                                    </td>
                                    <td><?php echo $student['year_level']; ?> - <?php echo $student['semester']; ?></td>
                                    <td><strong><?php echo $student['gpa'] ? number_format($student['gpa'], 2) : '-'; ?></strong></td>
                                    <td><?php echo $student['total_units_earned'] ?? 0; ?> / <?php echo $student['total_units_enrolled'] ?? 0; ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $student['is_enrolled'] ? 'enrolled' : 'not-enrolled'; ?>">
                                            <?php echo $student['is_enrolled'] ? 'Yes' : 'No'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $student['academic_status']; ?>">
                                            <?php echo ucfirst($student['academic_status']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="?view=<?php echo $student['id']; ?>" class="btn btn-sm btn-outline">View</a>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" style="text-align: center; padding: 40px; color: #999;">No students found matching your criteria.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php elseif ($studentDetails): ?>
        <div class="page-header">
            <div>
                <a href="student_records.php" class="btn btn-outline" style="margin-bottom: 10px;">&larr; Back to List</a>
                <h1 class="page-title">Student Profile</h1>
            </div>
            <div>
                <a href="generate_cor.php?student_id=<?php echo $studentDetails['id']; ?>" class="btn btn-warning" target="_blank">🖨️ Generate COR</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="detail-layout">
            <div>
                <div class="profile-card">
                    <div class="profile-avatar">
                        <?php echo strtoupper(substr($studentDetails['first_name'], 0, 1) . substr($studentDetails['last_name'], 0, 1)); ?>
                    </div>
                    <h3 style="margin-bottom: 5px; color: var(--text-dark);"><?php echo htmlspecialchars($studentDetails['first_name'] . ' ' . $studentDetails['last_name']); ?></h3>
                    <div style="color: var(--primary); font-weight: 600; margin-bottom: 25px;"><?php echo htmlspecialchars($studentDetails['student_number'] ?? ""); ?></div>

                    <div class="profile-info-row">
                        <span class="profile-label">Status</span>
                        <span class="badge badge-<?php echo $studentDetails['academic_status']; ?>"><?php echo ucfirst($studentDetails['academic_status']); ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">Year Level</span>
                        <span class="profile-value">Year <?php echo $studentDetails['year_level']; ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">Semester</span>
                        <span class="profile-value"><?php echo $studentDetails['semester']; ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">Course</span>
                        <span class="profile-value"><?php echo htmlspecialchars($studentDetails['course_code'] ?? 'N/A'); ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">College</span>
                        <span class="profile-value"><?php echo htmlspecialchars($studentDetails['college_code'] ?? 'N/A'); ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">GPA</span>
                        <span class="profile-value"><?php echo $studentDetails['gpa'] ? number_format($studentDetails['gpa'], 2) : 'N/A'; ?></span>
                    </div>
                    <div class="profile-info-row">
                        <span class="profile-label">Email</span>
                        <span class="profile-value" style="font-size: 11px;"><?php echo htmlspecialchars($studentDetails['email']); ?></span>
                    </div>

                    <div style="margin-top: 25px; display: flex; flex-direction: column; gap: 10px;">
                        <button onclick="showStatusModal()" class="btn btn-outline" style="width: 100%;">Update Status</button>
                        <button onclick="showPromoteModal()" class="btn btn-success" style="width: 100%;">Promote Student</button>
                    </div>
                </div>
            </div>

            <div>
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Current Enrollments (<?php echo $activeYear['year_name']; ?>)</div>
                    </div>
                    <div class="table-container">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Subject</th>
                                    <th>Section</th>
                                    <th>Schedule</th>
                                    <th>Units</th>
                                    <th>Teacher</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($studentEnrollments) > 0): ?>
                                    <?php foreach ($studentEnrollments as $enroll): ?>
                                        <tr>
                                            <td>
                                                <strong style="color: var(--primary);"><?php echo htmlspecialchars($enroll['subject_code']); ?></strong><br>
                                                <small style="color: var(--text-light);"><?php echo htmlspecialchars($enroll['subject_name']); ?></small>
                                            </td>
                                            <td><?php echo htmlspecialchars($enroll['section_name']); ?></td>
                                            <td>
                                                <?php echo htmlspecialchars($enroll['schedule_day']); ?><br>
                                                <small><?php echo date('g:i A', strtotime($enroll['schedule_time_start'])); ?> - <?php echo date('g:i A', strtotime($enroll['schedule_time_end'])); ?></small>
                                            </td>
                                            <td><?php echo $enroll['units']; ?></td>
                                            <td><?php echo htmlspecialchars($enroll['teacher_name']); ?></td>
                                            <td>
                                                <span class="badge badge-<?php echo $enroll['is_approved'] ? 'regular' : 'irregular'; ?>">
                                                    <?php echo $enroll['is_approved'] ? 'Enrolled' : 'Pending'; ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" style="text-align: center; padding: 25px; color: #999;">No current enrollments.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Grade History</div>
                    </div>
                    <div style="padding: 25px;">
                        <?php if (count($studentGrades) > 0): ?>
                            <?php
                            $gradesBySY = [];
                            foreach ($studentGrades as $grade) {
                                $key = $grade['year_name'] . ' • ' . ($grade['school_semester'] == 1 ? '1st Sem' : '2nd Sem');
                                if (!isset($gradesBySY[$key])) $gradesBySY[$key] = [];
                                $gradesBySY[$key][] = $grade;
                            }
                            ?>
                            
                            <?php foreach ($gradesBySY as $syLabel => $grades): ?>
                                <div style="margin-bottom: 30px;">
                                    <div class="grade-card-title"><?php echo htmlspecialchars($syLabel); ?></div>
                                    <table class="table" style="border: 1px solid var(--border);">
                                        <thead style="background: #f8f9ff;">
                                            <tr>
                                                <th>Subject</th>
                                                <th>Units</th>
                                                <th>Midterm</th>
                                                <th>Final</th>
                                                <th>Overall</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($grades as $grade): ?>
                                                <tr>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($grade['subject_code']); ?></strong>
                                                        <span style="color: #999;">- <?php echo htmlspecialchars($grade['subject_name']); ?></span>
                                                    </td>
                                                    <td><?php echo $grade['units']; ?></td>
                                                    <td><?php echo $grade['midterm_grade'] ? number_format($grade['midterm_grade'], 2) : '-'; ?></td>
                                                    <td><?php echo $grade['final_grade'] ? number_format($grade['final_grade'], 2) : '-'; ?></td>
                                                    <td>
                                                        <span class="<?php echo ($grade['overall_grade'] && $grade['overall_grade'] < 75) ? 'grade-failed' : 'grade-passed'; ?>">
                                                            <?php echo $grade['overall_grade'] ? number_format($grade['overall_grade'], 2) : '-'; ?>
                                                        </span>
                                                        <?php if ($grade['letter_grade']): ?>
                                                            <small>(<?php echo $grade['letter_grade']; ?>)</small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge badge-<?php echo $grade['is_finalized'] ? 'finalized' : 'draft'; ?>">
                                                            <?php echo $grade['is_finalized'] ? 'Final' : 'Draft'; ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div style="text-align: center; color: #999;">No grade history available.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <?php endif; ?>

    </div>

    <?php if ($studentDetails): ?>
    <div id="statusModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Update Academic Status</div>
                <button class="close-btn" onclick="closeStatusModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="student_id" value="<?php echo $studentDetails['id']; ?>">
                <div class="modal-body">
                    <label class="form-label">New Status</label>
                    <select name="academic_status" class="form-control" required>
                        <option value="regular" <?php echo $studentDetails['academic_status'] === 'regular' ? 'selected' : ''; ?>>Regular</option>
                        <option value="irregular" <?php echo $studentDetails['academic_status'] === 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                        <option value="probation" <?php echo $studentDetails['academic_status'] === 'probation' ? 'selected' : ''; ?>>Probation</option>
                        <option value="suspended" <?php echo $studentDetails['academic_status'] === 'suspended' ? 'selected' : ''; ?>>Suspended</option>
                        <option value="loa" <?php echo $studentDetails['academic_status'] === 'loa' ? 'selected' : ''; ?>>Leave of Absence</option>
                        <option value="graduated" <?php echo $studentDetails['academic_status'] === 'graduated' ? 'selected' : ''; ?>>Graduated</option>
                    </select>

                    <label class="form-label">Remarks (Optional)</label>
                    <textarea name="status_remarks" class="form-control" style="height: 80px;" placeholder="Reason for status change..."></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeStatusModal()">Cancel</button>
                    <button type="submit" name="update_status" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <div id="promoteModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Promote Student</div>
                <button class="close-btn" onclick="closePromoteModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="student_id" value="<?php echo $studentDetails['id']; ?>">
                <div class="modal-body">
                    <div style="background: #e8f4fd; padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 13px; color: #0c5460;">
                        Current: <strong>Year <?php echo $studentDetails['year_level']; ?>, Semester <?php echo $studentDetails['semester']; ?></strong>
                    </div>

                    <label class="form-label">New Year Level</label>
                    <select name="new_year_level" class="form-control" required>
                        <?php for($i=1; $i<=5; $i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo $studentDetails['year_level'] == $i ? 'selected' : ''; ?>>Year <?php echo $i; ?></option>
                        <?php endfor; ?>
                    </select>

                    <label class="form-label">New Semester</label>
                    <select name="new_semester" class="form-control" required>
                        <option value="1" <?php echo $studentDetails['semester'] == 1 ? 'selected' : ''; ?>>1st Semester</option>
                        <option value="2" <?php echo $studentDetails['semester'] == 2 ? 'selected' : ''; ?>>2nd Semester</option>
                    </select>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closePromoteModal()">Cancel</button>
                    <button type="submit" name="promote_student" class="btn btn-success">Promote Student</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        function showStatusModal() { document.getElementById('statusModal').style.display = 'block'; }
        function closeStatusModal() { document.getElementById('statusModal').style.display = 'none'; }
        
        function showPromoteModal() { document.getElementById('promoteModal').style.display = 'block'; }
        function closePromoteModal() { document.getElementById('promoteModal').style.display = 'none'; }
        
        window.onclick = function(event) {
            const statusModal = document.getElementById('statusModal');
            const promoteModal = document.getElementById('promoteModal');
            if (event.target == statusModal) closeStatusModal();
            if (event.target == promoteModal) closePromoteModal();
        }
    </script>
</body>
</html>