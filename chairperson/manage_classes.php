<?php
require_once '../config.php';
startSecureSession();
requireRole(['chairperson']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Chairperson's College ID and Course ID
$chairCollegeId = $user['college_id'] ?? 0;
$chairCourseId = $user['course_id'] ?? 0;

if ($chairCollegeId <= 0 || $chairCourseId <= 0) {
    die("Error: Chairperson account is not properly assigned to a college and course. Please contact the system administrator.");
}

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Get Chairperson's Course Info
$courseQuery = "
    SELECT 
        c.college_name, 
        c.college_code,
        co.course_code,
        co.course_name,
        co.program_duration
    FROM colleges c
    INNER JOIN courses co ON c.id = co.college_id
    WHERE c.id = ? AND co.id = ?
";
$stmt = $conn->prepare($courseQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$courseInfo = $stmt->get_result()->fetch_assoc();

// Handle Create Class
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_class') {
    $subjectId = intval($_POST['subject_id']);
    $teacherId = intval($_POST['teacher_id']);
    $courseSectionId = !empty($_POST['course_section_id']) ? intval($_POST['course_section_id']) : null;
    $sectionName = trim($_POST['section_name']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $room = trim($_POST['room']);
    $scheduleDay = trim($_POST['schedule_day']);
    $scheduleTimeStart = $_POST['schedule_time_start'];
    $scheduleTimeEnd = $_POST['schedule_time_end'];
    $maxStudents = intval($_POST['max_students']);
    
    // Verify teacher belongs to same college
    $verifyTeacherQuery = "SELECT id FROM users WHERE id = ? AND college_id = ? AND role IN ('teacher', 'professor', 'chairperson')";
    $stmt = $conn->prepare($verifyTeacherQuery);
    $stmt->bind_param("ii", $teacherId, $chairCollegeId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $insertQuery = "
            INSERT INTO class_sections 
            (section_name, subject_id, college_id, course_id, course_section_id, year_level, semester, 
             teacher_id, school_year_id, room, schedule_day, schedule_time_start, schedule_time_end, max_students) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ";
        $stmt = $conn->prepare($insertQuery);
        $stmt->bind_param("siiiiiiisssssi", 
            $sectionName, $subjectId, $chairCollegeId, $chairCourseId, $courseSectionId,
            $yearLevel, $semester, $teacherId, $schoolYearId, 
            $room, $scheduleDay, $scheduleTimeStart, $scheduleTimeEnd, $maxStudents
        );
        
        if ($stmt->execute()) {
            logAction('Created Class Section', 'class_sections', $stmt->insert_id);
            $_SESSION['success_message'] = "Class created successfully!";
        } else {
            $_SESSION['error_message'] = "Failed to create class.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid teacher selection.";
    }
    
    header("Location: manage_classes.php");
    exit();
}

// Handle Edit Class with Auto-Enrollment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_class') {
    $classId = intval($_POST['class_id']);
    $teacherId = intval($_POST['teacher_id']);
    $courseSectionId = !empty($_POST['course_section_id']) ? intval($_POST['course_section_id']) : null;
    $room = trim($_POST['room']);
    $scheduleDay = trim($_POST['schedule_day']);
    $scheduleTimeStart = $_POST['schedule_time_start'];
    $scheduleTimeEnd = $_POST['schedule_time_end'];
    $maxStudents = intval($_POST['max_students']);
    
    // Verify class belongs to chairperson's course
    $verifyQuery = "SELECT id, course_section_id FROM class_sections WHERE id = ? AND college_id = ? AND course_id = ?";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("iii", $classId, $chairCollegeId, $chairCourseId);
    $stmt->execute();
    $classResult = $stmt->get_result();
    
    if ($classResult->num_rows > 0) {
        $oldClass = $classResult->fetch_assoc();
        $oldCourseSectionId = $oldClass['course_section_id'];
        
        // Verify teacher belongs to same college
        $verifyTeacherQuery = "SELECT id FROM users WHERE id = ? AND college_id = ? AND role IN ('teacher', 'professor', 'chairperson')";
        $stmt = $conn->prepare($verifyTeacherQuery);
        $stmt->bind_param("ii", $teacherId, $chairCollegeId);
        $stmt->execute();
        
        if ($stmt->get_result()->num_rows > 0) {
            // Update class details
            $updateQuery = "
                UPDATE class_sections 
                SET teacher_id = ?, course_section_id = ?, room = ?, 
                    schedule_day = ?, schedule_time_start = ?, schedule_time_end = ?, max_students = ?
                WHERE id = ?
            ";
            $stmt = $conn->prepare($updateQuery);
            $stmt->bind_param("iissssii", $teacherId, $courseSectionId, $room, $scheduleDay, 
                             $scheduleTimeStart, $scheduleTimeEnd, $maxStudents, $classId);
            
            if ($stmt->execute()) {
                // If course section changed and is now set, enroll all students from that section
                if ($courseSectionId !== null && $courseSectionId != $oldCourseSectionId) {
                    // Get all students from the selected course section
                    $studentsQuery = "
                        SELECT id 
                        FROM users 
                        WHERE role = 'student' 
                        AND is_active = 1 
                        AND college_id = ? 
                        AND course_id = ?
                        AND course_section = (SELECT section_code FROM course_sections WHERE id = ?)
                    ";
                    $stmt = $conn->prepare($studentsQuery);
                    $stmt->bind_param("iii", $chairCollegeId, $chairCourseId, $courseSectionId);
                    $stmt->execute();
                    $studentsResult = $stmt->get_result();
                    
                    $enrolledCount = 0;
                    $today = date('Y-m-d');
                    
                    while ($student = $studentsResult->fetch_assoc()) {
                        $studentId = $student['id'];
                        
                        // Check if student is already enrolled in this class
                        $checkEnrollmentQuery = "
                            SELECT id FROM enrollments 
                            WHERE student_id = ? AND class_section_id = ? AND status = 'enrolled'
                        ";
                        $checkStmt = $conn->prepare($checkEnrollmentQuery);
                        $checkStmt->bind_param("ii", $studentId, $classId);
                        $checkStmt->execute();
                        
                        if ($checkStmt->get_result()->num_rows == 0) {
                            // Enroll student
                            $enrollQuery = "
                                INSERT INTO enrollments 
                                (student_id, class_section_id, enrollment_date, status, is_approved) 
                                VALUES (?, ?, ?, 'enrolled', 1)
                            ";
                            $enrollStmt = $conn->prepare($enrollQuery);
                            $enrollStmt->bind_param("iis", $studentId, $classId, $today);
                            
                            if ($enrollStmt->execute()) {
                                $enrolledCount++;
                            }
                        }
                    }
                    
                    // Update capacity_enrolled count
                    $updateCapacityQuery = "
                        UPDATE class_sections 
                        SET capacity_enrolled = (
                            SELECT COUNT(*) FROM enrollments 
                            WHERE class_section_id = ? AND status = 'enrolled'
                        )
                        WHERE id = ?
                    ";
                    $stmt = $conn->prepare($updateCapacityQuery);
                    $stmt->bind_param("ii", $classId, $classId);
                    $stmt->execute();
                    
                    logAction('Updated Class Section and Auto-Enrolled Students', 'class_sections', $classId);
                    $_SESSION['success_message'] = "Class updated successfully! $enrolledCount student(s) automatically enrolled.";
                } else {
                    logAction('Updated Class Section', 'class_sections', $classId);
                    $_SESSION['success_message'] = "Class updated successfully!";
                }
            } else {
                $_SESSION['error_message'] = "Failed to update class.";
            }
        } else {
            $_SESSION['error_message'] = "Invalid teacher selection.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid class selection.";
    }
    
    header("Location: manage_classes.php");
    exit();
}

// Handle Delete Class
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_class') {
    $classId = intval($_POST['class_id']);
    
    // Verify class belongs to chairperson's course
    $verifyQuery = "SELECT id FROM class_sections WHERE id = ? AND college_id = ? AND course_id = ?";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("iii", $classId, $chairCollegeId, $chairCourseId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $deleteQuery = "UPDATE class_sections SET is_active = 0 WHERE id = ?";
        $stmt = $conn->prepare($deleteQuery);
        $stmt->bind_param("i", $classId);
        
        if ($stmt->execute()) {
            logAction('Deleted Class Section', 'class_sections', $classId);
            $_SESSION['success_message'] = "Class deleted successfully!";
        } else {
            $_SESSION['error_message'] = "Failed to delete class.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid class selection.";
    }
    
    header("Location: manage_classes.php");
    exit();
}

// Pagination
$itemsPerPage = 10;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $itemsPerPage;

// Get curriculum subjects for this course
$subjectsQuery = "
    SELECT DISTINCT
        s.id, 
        s.subject_code, 
        s.subject_name, 
        s.units,
        c.year_level,
        c.semester
    FROM subjects s
    INNER JOIN curriculum c ON s.id = c.subject_id
    WHERE c.course_id = ?
    AND s.is_active = 1
    AND c.is_active = 1
    ORDER BY c.year_level, c.semester, s.subject_code
";
$stmt = $conn->prepare($subjectsQuery);
$stmt->bind_param("i", $chairCourseId);
$stmt->execute();
$subjectsResult = $stmt->get_result();

// Get all teachers in the same college
$teachersQuery = "
    SELECT 
        id, 
        CONCAT(first_name, ' ', last_name) as full_name,
        role
    FROM users 
    WHERE college_id = ? 
    AND role IN ('teacher', 'professor', 'chairperson')
    AND is_active = 1
    ORDER BY first_name, last_name
";
$stmt = $conn->prepare($teachersQuery);
$stmt->bind_param("i", $chairCollegeId);
$stmt->execute();
$teachersResult = $stmt->get_result();

// Get course sections for this course
$courseSectionsQuery = "
    SELECT 
        id,
        section_code,
        year_level,
        current_enrolled
    FROM course_sections
    WHERE course_id = ?
    AND college_id = ?
    AND school_year_id = ?
    AND is_active = 1
    ORDER BY year_level, section_code
";
$stmt = $conn->prepare($courseSectionsQuery);
$stmt->bind_param("iii", $chairCourseId, $chairCollegeId, $schoolYearId);
$stmt->execute();
$courseSectionsResult = $stmt->get_result();

// Get existing classes with filters
$filterSection = isset($_GET['section_id']) ? intval($_GET['section_id']) : 0;
$filterYearLevel = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$filterSemester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';

// Count total for pagination
$countQuery = "
    SELECT COUNT(*) as total
    FROM class_sections cs
    WHERE cs.college_id = ?
    AND cs.course_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";

$countParams = [$chairCollegeId, $chairCourseId, $schoolYearId];
$countTypes = "iii";

if ($filterSection > 0) {
    $countQuery .= " AND cs.course_section_id = ?";
    $countParams[] = $filterSection;
    $countTypes .= "i";
}

if ($filterYearLevel > 0) {
    $countQuery .= " AND cs.year_level = ?";
    $countParams[] = $filterYearLevel;
    $countTypes .= "i";
}

if ($filterSemester > 0) {
    $countQuery .= " AND cs.semester = ?";
    $countParams[] = $filterSemester;
    $countTypes .= "i";
}

if (!empty($searchTerm)) {
    $countQuery .= " AND EXISTS (
        SELECT 1 FROM subjects s WHERE s.id = cs.subject_id 
        AND (s.subject_code LIKE ? OR s.subject_name LIKE ? OR cs.section_name LIKE ?)
    )";
    $searchWildcard = "%$searchTerm%";
    $countParams = array_merge($countParams, [$searchWildcard, $searchWildcard, $searchWildcard]);
    $countTypes .= "sss";
}

$stmt = $conn->prepare($countQuery);
$stmt->bind_param($countTypes, ...$countParams);
$stmt->execute();
$totalClasses = $stmt->get_result()->fetch_assoc()['total'];
$totalPages = ceil($totalClasses / $itemsPerPage);

// Get classes with pagination
$classesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.max_students,
        cs.capacity_enrolled,
        cs.year_level,
        cs.semester,
        cs.course_section_id,
        s.subject_code,
        s.subject_name,
        s.units,
        CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
        u.id as teacher_id,
        u.role as teacher_role,
        sec.section_code as course_section_code
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users u ON cs.teacher_id = u.id
    LEFT JOIN course_sections sec ON cs.course_section_id = sec.id
    WHERE cs.college_id = ?
    AND cs.course_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";

$params = [$chairCollegeId, $chairCourseId, $schoolYearId];
$types = "iii";

if ($filterSection > 0) {
    $classesQuery .= " AND cs.course_section_id = ?";
    $params[] = $filterSection;
    $types .= "i";
}

if ($filterYearLevel > 0) {
    $classesQuery .= " AND cs.year_level = ?";
    $params[] = $filterYearLevel;
    $types .= "i";
}

if ($filterSemester > 0) {
    $classesQuery .= " AND cs.semester = ?";
    $params[] = $filterSemester;
    $types .= "i";
}

if (!empty($searchTerm)) {
    $classesQuery .= " AND (
        s.subject_code LIKE ? OR 
        s.subject_name LIKE ? OR 
        cs.section_name LIKE ? OR
        CONCAT(u.first_name, ' ', u.last_name) LIKE ?
    )";
    $params = array_merge($params, [$searchWildcard, $searchWildcard, $searchWildcard, $searchWildcard]);
    $types .= "ssss";
}

$classesQuery .= " ORDER BY cs.year_level, cs.semester, cs.section_name, s.subject_code LIMIT ? OFFSET ?";
$params[] = $itemsPerPage;
$params[] = $offset;
$types .= "ii";

$stmt = $conn->prepare($classesQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$classesResult = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Classes - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #8e44ad;
            --primary-dark: #6c3483;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --success: #27ae60;
            --danger: #e74c3c;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
        }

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
        .navbar-right { display: flex; gap: 15px; align-items: center; }
        .nav-link { 
            color: var(--text-light); 
            text-decoration: none; 
            font-size: 14px; 
            font-weight: 500;
            transition: color 0.2s;
        }
        .nav-link:hover { color: var(--primary); }
        .nav-link.danger { color: var(--danger); }

        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        .page-header {
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .page-meta {
            font-size: 13px;
            color: var(--text-light);
        }

        .alert {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-success {
            background: #d4edda;
            border-left-color: var(--success);
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            border-left-color: var(--danger);
            color: #721c24;
        }

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .card-body {
            padding: 25px;
        }

        .filter-bar {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .filter-bar select,
        .filter-bar input[type="text"] {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 150px;
        }

        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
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
        .btn-secondary:hover {
            background: #7f8c8d;
        }
        .btn-success {
            background: var(--success);
            color: white;
        }
        .btn-success:hover {
            background: #229954;
        }
        .btn-danger {
            background: var(--danger);
            color: white;
        }
        .btn-danger:hover {
            background: #c0392b;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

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
            padding: 15px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
        }
        .table td {
            padding: 15px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td {
            border-bottom: none;
        }
        .table tbody tr:hover {
            background: #f8f9ff;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-teacher { background: #e3f2fd; color: #1976d2; }
        .badge-professor { background: #f3e5f5; color: #7b1fa2; }
        .badge-chairperson { background: #fff3e0; color: #e65100; }

        .enrollment-bar {
            width: 100%;
            height: 6px;
            background: #e0e0e0;
            border-radius: 3px;
            overflow: hidden;
            margin-top: 5px;
        }
        .enrollment-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--primary), var(--primary-dark));
            transition: width 0.3s;
        }

        .action-buttons {
            display: flex;
            gap: 5px;
        }

        .pagination {
            padding: 20px;
            display: flex;
            justify-content: center;
            gap: 5px;
        }
        .page-link {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 4px;
            font-size: 13px;
            color: var(--text-dark);
            text-decoration: none;
            transition: all 0.2s;
        }
        .page-link:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .page-link.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .page-link.disabled {
            opacity: 0.5;
            pointer-events: none;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        .modal {
            display: none;
            position: fixed;
            z-index: 2000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background: rgba(0,0,0,0.5);
        }
        .modal-content {
            background: var(--white);
            margin: 50px auto;
            border-radius: 8px;
            width: 90%;
            max-width: 800px;
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header {
            background: var(--primary);
            color: white;
            padding: 20px 25px;
            border-radius: 8px 8px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-title {
            font-size: 18px;
            font-weight: 600;
        }
        .modal-close {
            color: white;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            border: none;
            background: none;
        }
        .modal-close:hover {
            opacity: 0.8;
        }
        .modal-body {
            padding: 30px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }
        .form-group {
            display: flex;
            flex-direction: column;
        }
        .form-group label {
            margin-bottom: 8px;
            font-weight: 600;
            color: #555;
            font-size: 13px;
        }
        .form-group input,
        .form-group select,
        .form-group textarea {
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 14px;
        }
        .form-group small {
            color: #666;
            font-size: 12px;
            margin-top: 5px;
        }
        .form-info {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        @media (max-width: 768px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select,
            .filter-bar input {
                min-width: 100%;
            }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Manage Classes
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">Class Management</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo htmlspecialchars($courseInfo['college_code']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?>
            </div>
        </div>

        <?php if (isset($_SESSION['success_message'])): ?>
            <div class="alert alert-success">
                ✓ <?php echo htmlspecialchars($_SESSION['success_message']); unset($_SESSION['success_message']); ?>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error_message'])): ?>
            <div class="alert alert-error">
                ✗ <?php echo htmlspecialchars($_SESSION['error_message']); unset($_SESSION['error_message']); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Create New Class</div>
                <button onclick="document.getElementById('createModal').style.display='block'" class="btn btn-primary">
                    + New Class
                </button>
            </div>
            <div class="card-body">
                <p style="color: #666; font-size: 14px;">Assign teachers/professors to course subjects and create class sections. When you assign a course section to a class, all students in that section will be automatically enrolled.</p>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Classes (<?php echo $totalClasses; ?>)</div>
                <form method="GET" class="filter-bar">
                    <select name="year_level" onchange="this.form.submit()">
                        <option value="0">All Years</option>
                        <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo $filterYearLevel == $i ? 'selected' : ''; ?>>
                                Year <?php echo $i; ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                    
                    <select name="semester" onchange="this.form.submit()">
                        <option value="0">All Semesters</option>
                        <option value="1" <?php echo $filterSemester == 1 ? 'selected' : ''; ?>>Semester 1</option>
                        <option value="2" <?php echo $filterSemester == 2 ? 'selected' : ''; ?>>Semester 2</option>
                    </select>
                    
                    <select name="section_id" onchange="this.form.submit()">
                        <option value="0">All Sections</option>
                        <?php 
                        $courseSectionsResult->data_seek(0);
                        while ($sec = $courseSectionsResult->fetch_assoc()): 
                        ?>
                            <option value="<?php echo $sec['id']; ?>" <?php echo $filterSection == $sec['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($sec['section_code']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                    
                    <input type="text" name="search" placeholder="Search..." 
                           value="<?php echo htmlspecialchars($searchTerm); ?>">
                    
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                    <?php if ($filterSection > 0 || $filterYearLevel > 0 || $filterSemester > 0 || !empty($searchTerm)): ?>
                        <a href="manage_classes.php" class="btn btn-secondary btn-sm">Clear</a>
                    <?php endif; ?>
                </form>
            </div>
            
            <div class="table-container">
                <?php if ($classesResult->num_rows > 0): ?>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Subject</th>
                                <th>Section</th>
                                <th>Course Section</th>
                                <th>Teacher</th>
                                <th>Schedule</th>
                                <th>Room</th>
                                <th>Year/Sem</th>
                                <th>Enrollment</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($class = $classesResult->fetch_assoc()): 
                                $enrollmentPercent = $class['max_students'] > 0 
                                    ? ($class['capacity_enrolled'] / $class['max_students']) * 100 
                                    : 0;
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($class['subject_code']); ?></strong><br>
                                        <small style="color: #666;"><?php echo htmlspecialchars($class['subject_name']); ?></small><br>
                                        <small style="color: #999;"><?php echo $class['units']; ?> units</small>
                                    </td>
                                    <td><?php echo htmlspecialchars($class['section_name']); ?></td>
                                    <td><?php echo htmlspecialchars($class['course_section_code'] ?? 'General'); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($class['teacher_name']); ?><br>
                                        <span class="badge badge-<?php echo strtolower($class['teacher_role']); ?>">
                                            <?php echo ucfirst($class['teacher_role']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($class['schedule_day']); ?></strong><br>
                                        <small style="color: #666;">
                                            <?php echo date('g:i A', strtotime($class['schedule_time_start'])) . ' - ' . 
                                                     date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                        </small>
                                    </td>
                                    <td><?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?></td>
                                    <td>
                                        Y<?php echo $class['year_level']; ?><br>
                                        <small style="color: #666;">S<?php echo $class['semester']; ?></small>
                                    </td>
                                    <td>
                                        <strong><?php echo $class['capacity_enrolled']; ?></strong> / <?php echo $class['max_students']; ?>
                                        <div class="enrollment-bar">
                                            <div class="enrollment-fill" style="width: <?php echo min($enrollmentPercent, 100); ?>%;"></div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button onclick='editClass(<?php echo json_encode($class); ?>)' 
                                                    class="btn btn-success btn-sm">Edit</button>
                                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this class? Enrolled students will be affected.');">
                                                <input type="hidden" name="action" value="delete_class">
                                                <input type="hidden" name="class_id" value="<?php echo $class['id']; ?>">
                                                <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div style="font-size: 48px; margin-bottom: 15px;">🏫</div>
                        <h3>No Classes Found</h3>
                        <p>Create your first class using the button above.</p>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section_id=<?php echo $filterSection; ?>&search=<?php echo urlencode($searchTerm); ?>" class="page-link">&laquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&laquo;</span>
                    <?php endif; ?>
                    
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a href="?page=<?php echo $i; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section_id=<?php echo $filterSection; ?>&search=<?php echo urlencode($searchTerm); ?>" 
                           class="page-link <?php echo $i == $page ? 'active' : ''; ?>">
                            <?php echo $i; ?>
                        </a>
                    <?php endfor; ?>
                    
                    <?php if ($page < $totalPages): ?>
                        <a href="?page=<?php echo $page + 1; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section_id=<?php echo $filterSection; ?>&search=<?php echo urlencode($searchTerm); ?>" class="page-link">&raquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&raquo;</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Create Class Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Create New Class</div>
                <button class="modal-close" onclick="document.getElementById('createModal').style.display='none'">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" id="createForm">
                    <input type="hidden" name="action" value="create_class">
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="subject_id">Subject: *</label>
                            <select name="subject_id" id="subject_id" required>
                                <option value="">-- Select Subject --</option>
                                <?php 
                                $subjectsResult->data_seek(0);
                                while ($subj = $subjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>" 
                                            data-year="<?php echo $subj['year_level']; ?>" 
                                            data-sem="<?php echo $subj['semester']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name'] . ' (' . $subj['units'] . 'u) - Y' . $subj['year_level'] . '/S' . $subj['semester']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="teacher_id">Teacher: *</label>
                            <select name="teacher_id" id="teacher_id" required>
                                <option value="">-- Select Teacher --</option>
                                <?php 
                                $teachersResult->data_seek(0);
                                while ($teacher = $teachersResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $teacher['id']; ?>">
                                        <?php echo htmlspecialchars($teacher['full_name'] . ' (' . ucfirst($teacher['role']) . ')'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="section_name">Class Section Name: *</label>
                            <input type="text" name="section_name" id="section_name" required 
                                   placeholder="e.g., CS101-A, MATH-1A">
                        </div>
                        
                        <div class="form-group">
                            <label for="course_section_id">Course Section:</label>
                            <select name="course_section_id" id="course_section_id">
                                <option value="">-- General (All) --</option>
                                <?php 
                                $courseSectionsResult->data_seek(0);
                                while ($sec = $courseSectionsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $sec['id']; ?>">
                                        <?php echo htmlspecialchars($sec['section_code'] . ' (Year ' . $sec['year_level'] . ') - ' . $sec['current_enrolled'] . ' students'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <small>Leave empty for general class</small>
                        </div>
                        
                        <div class="form-group">
                            <label for="year_level">Year Level: *</label>
                            <select name="year_level" id="year_level" required>
                                <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                                    <option value="<?php echo $i; ?>">Year <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="semester">Semester: *</label>
                            <select name="semester" id="semester" required>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="schedule_day">Schedule Day: *</label>
                            <input type="text" name="schedule_day" id="schedule_day" required 
                                   placeholder="e.g., MWF, TTH, Monday">
                        </div>
                        
                        <div class="form-group">
                            <label for="schedule_time_start">Start Time: *</label>
                            <input type="time" name="schedule_time_start" id="schedule_time_start" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="schedule_time_end">End Time: *</label>
                            <input type="time" name="schedule_time_end" id="schedule_time_end" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="room">Room:</label>
                            <input type="text" name="room" id="room" placeholder="e.g., Room 301">
                        </div>
                        
                        <div class="form-group">
                            <label for="max_students">Max Students: *</label>
                            <input type="number" name="max_students" id="max_students" value="40" min="1" max="100" required>
                        </div>
                    </div>
                    
                    <div style="display: flex; gap: 10px; margin-top: 20px;">
                        <button type="submit" class="btn btn-primary">Create Class</button>
                        <button type="button" class="btn btn-secondary" 
                                onclick="document.getElementById('createModal').style.display='none'">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Class Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Edit Class</div>
                <button class="modal-close" onclick="document.getElementById('editModal').style.display='none'">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" id="editForm">
                    <input type="hidden" name="action" value="edit_class">
                    <input type="hidden" name="class_id" id="edit_class_id">
                    
                    <div class="form-info">
                        <strong>Subject:</strong>
                        <div id="edit_subject_info" style="margin-top: 8px; color: #555;"></div>
                        <small style="color: #999; display: block; margin-top: 5px;">Subject cannot be changed</small>
                    </div>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="edit_teacher_id">Teacher: *</label>
                            <select name="teacher_id" id="edit_teacher_id" required>
                                <option value="">-- Select Teacher --</option>
                                <?php 
                                $teachersResult->data_seek(0);
                                while ($teacher = $teachersResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $teacher['id']; ?>">
                                        <?php echo htmlspecialchars($teacher['full_name'] . ' (' . ucfirst($teacher['role']) . ')'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_course_section_id">Course Section:</label>
                            <select name="course_section_id" id="edit_course_section_id">
                                <option value="">-- General (All) --</option>
                                <?php 
                                $courseSectionsResult->data_seek(0);
                                while ($sec = $courseSectionsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $sec['id']; ?>">
                                        <?php echo htmlspecialchars($sec['section_code'] . ' (Year ' . $sec['year_level'] . ') - ' . $sec['current_enrolled'] . ' students'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <small>⚠️ Changing section will auto-enroll all students from the new section</small>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_schedule_day">Schedule Day: *</label>
                            <input type="text" name="schedule_day" id="edit_schedule_day" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_schedule_time_start">Start Time: *</label>
                            <input type="time" name="schedule_time_start" id="edit_schedule_time_start" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_schedule_time_end">End Time: *</label>
                            <input type="time" name="schedule_time_end" id="edit_schedule_time_end" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_room">Room:</label>
                            <input type="text" name="room" id="edit_room">
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_max_students">Max Students: *</label>
                            <input type="number" name="max_students" id="edit_max_students" min="1" max="100" required>
                        </div>
                    </div>
                    
                    <div style="display: flex; gap: 10px; margin-top: 20px;">
                        <button type="submit" class="btn btn-success">Update Class</button>
                        <button type="button" class="btn btn-secondary" 
                                onclick="document.getElementById('editModal').style.display='none'">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        // Auto-fill year/semester when subject is selected
        document.getElementById('subject_id').addEventListener('change', function() {
            const selected = this.options[this.selectedIndex];
            if (selected.value) {
                const year = selected.getAttribute('data-year');
                const sem = selected.getAttribute('data-sem');
                
                if (year) document.getElementById('year_level').value = year;
                if (sem) document.getElementById('semester').value = sem;
            }
        });
        
        // Edit class function
        function editClass(classData) {
            document.getElementById('edit_class_id').value = classData.id;
            document.getElementById('edit_subject_info').innerHTML = 
                '<strong>' + classData.subject_code + '</strong> - ' + classData.subject_name + 
                '<br><small>Year ' + classData.year_level + ', Semester ' + classData.semester + 
                ' | ' + classData.units + ' units | Section: ' + classData.section_name + '</small>';
            
            // Set teacher by ID
            document.getElementById('edit_teacher_id').value = classData.teacher_id;
            
            // Set course section
            document.getElementById('edit_course_section_id').value = classData.course_section_id || '';
            
            // Set schedule details
            document.getElementById('edit_schedule_day').value = classData.schedule_day;
            document.getElementById('edit_schedule_time_start').value = classData.schedule_time_start;
            document.getElementById('edit_schedule_time_end').value = classData.schedule_time_end;
            document.getElementById('edit_room').value = classData.room || '';
            document.getElementById('edit_max_students').value = classData.max_students;
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const createModal = document.getElementById('createModal');
            const editModal = document.getElementById('editModal');
            if (event.target == createModal) {
                createModal.style.display = "none";
            }
            if (event.target == editModal) {
                editModal.style.display = "none";
            }
        }
        
        // Form validation
        document.getElementById('createForm').addEventListener('submit', function(e) {
            const startTime = document.getElementById('schedule_time_start').value;
            const endTime = document.getElementById('schedule_time_end').value;
            
            if (startTime && endTime && startTime >= endTime) {
                e.preventDefault();
                alert('End time must be after start time!');
                return false;
            }
        });
        
        document.getElementById('editForm').addEventListener('submit', function(e) {
            const startTime = document.getElementById('edit_schedule_time_start').value;
            const endTime = document.getElementById('edit_schedule_time_end').value;
            
            if (startTime && endTime && startTime >= endTime) {
                e.preventDefault();
                alert('End time must be after start time!');
                return false;
            }
        });
    </script>
</body>
</html>