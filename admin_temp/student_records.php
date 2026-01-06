<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get active school year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    
    if ($_POST['action'] === 'get_student_details') {
        $studentId = intval($_POST['student_id']);
        
        // Get student information
        $studentQuery = "SELECT u.*, c.college_name, d.department_name, co.course_name, co.course_code,
                        sas.current_year_level, sas.current_semester, sas.academic_status, sas.gpa,
                        sas.total_units_earned, sas.total_units_enrolled, sas.is_enrolled, sas.course_section,
                        sas.curriculum_assigned, sas.enrollment_date
                        FROM users u
                        LEFT JOIN colleges c ON u.college_id = c.id
                        LEFT JOIN departments d ON u.department_id = d.id
                        LEFT JOIN courses co ON u.course_id = co.id
                        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
                        WHERE u.id = ? AND u.role = 'student'";
        $stmt = $conn->prepare($studentQuery);
        $stmt->bind_param("ii", $schoolYearId, $studentId);
        $stmt->execute();
        $student = $stmt->get_result()->fetch_assoc();
        
        if (!$student) {
            echo json_encode(['success' => false, 'message' => 'Student not found']);
            exit();
        }
        
        // Get enrollment history
        $enrollmentQuery = "SELECT e.*, cs.section_name, s.subject_code, s.subject_name, s.units,
                           CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
                           sy.year_name, sy.semester as school_semester
                           FROM enrollments e
                           INNER JOIN class_sections cs ON e.class_section_id = cs.id
                           INNER JOIN subjects s ON cs.subject_id = s.id
                           INNER JOIN users u ON cs.teacher_id = u.id
                           INNER JOIN school_years sy ON cs.school_year_id = sy.id
                           WHERE e.student_id = ?
                           ORDER BY sy.start_date DESC, e.enrollment_date DESC";
        $stmt = $conn->prepare($enrollmentQuery);
        $stmt->bind_param("i", $studentId);
        $stmt->execute();
        $enrollments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        // Get grades
        $gradesQuery = "SELECT g.*, e.id as enrollment_id, cs.section_name, s.subject_code, s.subject_name, s.units,
                       sy.year_name, sy.semester as school_semester
                       FROM grades g
                       INNER JOIN enrollments e ON g.enrollment_id = e.id
                       INNER JOIN class_sections cs ON e.class_section_id = cs.id
                       INNER JOIN subjects s ON cs.subject_id = s.id
                       INNER JOIN school_years sy ON cs.school_year_id = sy.id
                       WHERE e.student_id = ?
                       ORDER BY sy.start_date DESC";
        $stmt = $conn->prepare($gradesQuery);
        $stmt->bind_param("i", $studentId);
        $stmt->execute();
        $grades = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        // Get curriculum progress
        $curriculumQuery = "SELECT c.*, s.subject_code, s.subject_name, s.units,
                           CASE WHEN g.id IS NOT NULL THEN 1 ELSE 0 END as completed,
                           g.overall_grade
                           FROM curriculum c
                           INNER JOIN subjects s ON c.subject_id = s.id
                           LEFT JOIN enrollments e ON e.student_id = ? AND e.class_section_id IN (
                               SELECT id FROM class_sections WHERE subject_id = c.subject_id
                           )
                           LEFT JOIN grades g ON g.enrollment_id = e.id AND g.is_finalized = 1 AND g.overall_grade >= 75
                           WHERE c.course_id = ?
                           ORDER BY c.year_level, c.semester, s.subject_code";
        $stmt = $conn->prepare($curriculumQuery);
        $stmt->bind_param("ii", $studentId, $student['course_id']);
        $stmt->execute();
        $curriculum = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode([
            'success' => true,
            'student' => $student,
            'enrollments' => $enrollments,
            'grades' => $grades,
            'curriculum' => $curriculum
        ]);
        exit();
    }
    
    if ($_POST['action'] === 'update_student') {
        $studentId = intval($_POST['student_id']);
        $email = sanitize($_POST['email']);
        $schoolEmail = sanitize($_POST['school_email']);
        $firstName = sanitize($_POST['first_name']);
        $lastName = sanitize($_POST['last_name']);
        $contactNumber = sanitize($_POST['contact_number']);
        $address = sanitize($_POST['address']);
        $dateOfBirth = sanitize($_POST['date_of_birth']);
        $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : null;
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
        $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : null;
        $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : null;
        $academicStatus = sanitize($_POST['academic_status']);
        $courseSection = sanitize($_POST['course_section']);
        
        // Check if email is taken by another user
        $checkQuery = "SELECT id FROM users WHERE email = ? AND id != ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("si", $email, $studentId);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Email already in use by another user']);
            exit();
        }
        
        // Update users table
        $updateQuery = "UPDATE users SET email = ?, school_email = ?, first_name = ?, last_name = ?, 
                       contact_number = ?, address = ?, date_of_birth = ?, course_id = ?, college_id = ?,
                       year_level = ?, semester = ?, academic_status = ?, course_section = ?
                       WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("sssssssiiiissi", $email, $schoolEmail, $firstName, $lastName, $contactNumber, 
                         $address, $dateOfBirth, $courseId, $collegeId, $yearLevel, $semester, 
                         $academicStatus, $courseSection, $studentId);
        
        if ($stmt->execute()) {
            // Update student_academic_status table
            $updateStatusQuery = "UPDATE student_academic_status 
                                 SET current_year_level = ?, current_semester = ?, academic_status = ?, 
                                     course_section = ?
                                 WHERE student_id = ? AND school_year_id = ?";
            $stmt = $conn->prepare($updateStatusQuery);
            $stmt->bind_param("iissii", $yearLevel, $semester, $academicStatus, $courseSection, 
                             $studentId, $schoolYearId);
            $stmt->execute();
            
            logAction('Updated Student Record', 'users', $studentId, null, json_encode(['student_id' => $studentId]));
            echo json_encode(['success' => true, 'message' => 'Student record updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating student record: ' . $conn->error]);
        }
        exit();
    }
    
    if ($_POST['action'] === 'reset_password') {
        $studentId = intval($_POST['student_id']);
        $newPassword = $_POST['new_password'];
        
        if (strlen($newPassword) < PASSWORD_MIN_LENGTH) {
            echo json_encode(['success' => false, 'message' => 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters']);
            exit();
        }
        
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $updateQuery = "UPDATE users SET password = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("si", $hashedPassword, $studentId);
        
        if ($stmt->execute()) {
            logAction('Reset Student Password', 'users', $studentId);
            echo json_encode(['success' => true, 'message' => 'Password reset successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error resetting password']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'toggle_status') {
        $studentId = intval($_POST['student_id']);
        $isActive = intval($_POST['is_active']);
        
        $updateQuery = "UPDATE users SET is_active = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("ii", $isActive, $studentId);
        
        if ($stmt->execute()) {
            $action = $isActive ? 'Activated' : 'Deactivated';
            logAction($action . ' Student Account', 'users', $studentId);
            echo json_encode(['success' => true, 'message' => 'Student status updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating status']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'delete_student') {
        $studentId = intval($_POST['student_id']);
        
        // Check if student has enrollments
        $checkQuery = "SELECT COUNT(*) as count FROM enrollments WHERE student_id = ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("i", $studentId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        
        if ($result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete student with enrollment history. Please deactivate instead.']);
            exit();
        }
        
        $conn->begin_transaction();
        
        try {
            // Delete from student_academic_status
            $stmt = $conn->prepare("DELETE FROM student_academic_status WHERE student_id = ?");
            $stmt->bind_param("i", $studentId);
            $stmt->execute();
            
            // Delete from users
            $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
            $stmt->bind_param("i", $studentId);
            $stmt->execute();
            
            $conn->commit();
            logAction('Deleted Student', 'users', $studentId);
            echo json_encode(['success' => true, 'message' => 'Student deleted successfully']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Error deleting student: ' . $e->getMessage()]);
        }
        exit();
    }
    
    if ($_POST['action'] === 'promote_year_level') {
        $studentId = intval($_POST['student_id']);
        $newYearLevel = intval($_POST['new_year_level']);
        $newSemester = intval($_POST['new_semester']);
        
        // Update users table
        $updateQuery = "UPDATE users SET year_level = ?, semester = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("iii", $newYearLevel, $newSemester, $studentId);
        
        if ($stmt->execute()) {
            // Update student_academic_status
            $updateStatusQuery = "UPDATE student_academic_status 
                                 SET current_year_level = ?, current_semester = ?
                                 WHERE student_id = ? AND school_year_id = ?";
            $stmt = $conn->prepare($updateStatusQuery);
            $stmt->bind_param("iiii", $newYearLevel, $newSemester, $studentId, $schoolYearId);
            $stmt->execute();
            
            logAction('Promoted Student', 'users', $studentId, null, json_encode(['year_level' => $newYearLevel, 'semester' => $newSemester]));
            echo json_encode(['success' => true, 'message' => 'Student promoted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error promoting student']);
        }
        exit();
    }
}

// Get filters
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$yearLevelFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$semesterFilter = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$sectionFilter = isset($_GET['section']) ? sanitize($_GET['section']) : '';
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : 'all';
$academicStatusFilter = isset($_GET['academic_status']) ? sanitize($_GET['academic_status']) : '';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query
$query = "SELECT u.*, c.college_name, co.course_name, co.course_code,
          sas.current_year_level, sas.current_semester, sas.academic_status, sas.gpa,
          sas.total_units_earned, sas.is_enrolled, sas.course_section
          FROM users u
          LEFT JOIN colleges c ON u.college_id = c.id
          LEFT JOIN courses co ON u.course_id = co.id
          LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
          WHERE u.role = 'student'";

$params = [$schoolYearId];
$types = "i";

if ($collegeFilter) {
    $query .= " AND u.college_id = ?";
    $params[] = $collegeFilter;
    $types .= "i";
}

if ($courseFilter) {
    $query .= " AND u.course_id = ?";
    $params[] = $courseFilter;
    $types .= "i";
}

if ($yearLevelFilter) {
    $query .= " AND sas.current_year_level = ?";
    $params[] = $yearLevelFilter;
    $types .= "i";
}

if ($semesterFilter) {
    $query .= " AND sas.current_semester = ?";
    $params[] = $semesterFilter;
    $types .= "i";
}

if ($sectionFilter) {
    $query .= " AND sas.course_section LIKE ?";
    $params[] = "%$sectionFilter%";
    $types .= "s";
}

if ($statusFilter === 'active') {
    $query .= " AND u.is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $query .= " AND u.is_active = 0";
}

if ($academicStatusFilter) {
    $query .= " AND sas.academic_status = ?";
    $params[] = $academicStatusFilter;
    $types .= "s";
}

if ($searchQuery) {
    $query .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.user_id LIKE ? OR u.student_number LIKE ? OR u.email LIKE ?)";
    $searchParam = "%$searchQuery%";
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $types .= "sssss";
}

$query .= " ORDER BY u.student_number DESC";

$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$studentsResult = $stmt->get_result();

// Get colleges for dropdown
$collegesQuery = "SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $conn->query($collegesQuery);

// Get courses for dropdown
$coursesQuery = "SELECT * FROM courses WHERE is_active = 1 ORDER BY course_name";
$coursesResult = $conn->query($coursesQuery);

// Get student statistics
$statsQuery = "SELECT 
    COUNT(u.id) as total_students,
    COUNT(CASE WHEN u.is_active = 1 THEN 1 END) as active_students,
    COUNT(CASE WHEN u.is_active = 0 THEN 1 END) as inactive_students,
    COUNT(CASE WHEN sas.is_enrolled = 1 THEN 1 END) as enrolled_students,
    COUNT(CASE WHEN sas.academic_status = 'regular' THEN 1 END) as regular_students,
    COUNT(CASE WHEN sas.academic_status = 'irregular' THEN 1 END) as irregular_students,
    ROUND(AVG(sas.gpa), 2) as average_gpa
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    WHERE u.role = 'student'";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("i", $schoolYearId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Records - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn, .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover, .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.total { border-left-color: #3498db; }
        .stat-card.active { border-left-color: #2ecc71; }
        .stat-card.inactive { border-left-color: #95a5a6; }
        .stat-card.enrolled { border-left-color: #27ae60; }
        .stat-card.regular { border-left-color: #1abc9c; }
        .stat-card.irregular { border-left-color: #f39c12; }
        .stat-card.gpa { border-left-color: #9b59b6; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 8px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .action-bar { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .filter-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 15px; }
        .filter-row:last-child { margin-bottom: 0; }
        .filter-row select, .filter-row input { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-row select { min-width: 150px; }
        .search-box { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; width: 300px; font-size: 14px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #d68910; }
        .btn-info { background-color: #17a2b8; color: white; }
        .btn-info:hover { background-color: #138496; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #eee; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-enrolled { background-color: #d1ecf1; color: #0c5460; }
        .badge-regular { background-color: #d4edda; color: #155724; }
        .badge-irregular { background-color: #fff3cd; color: #856404; }
        .badge-probation { background-color: #f8d7da; color: #721c24; }
        .badge-suspended { background-color: #f8d7da; color: #721c24; }
        .badge-loa { background-color: #e2e3e5; color: #383d41; }
        .badge-graduated { background-color: #d1ecf1; color: #0c5460; }
        
        .action-btns { display: flex; gap: 5px; flex-wrap: wrap; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 900px; box-shadow: 0 4px 20px rgba(0,0,0,0.2); max-height: 90vh; overflow-y: auto; }
        .modal-header { padding: 20px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; background: white; z-index: 10; }
        .modal-header h2 { font-size: 20px; color: #2c3e50; }
        .close { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close:hover { color: #000; }
        .modal-body { padding: 20px; }
        
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #2c3e50; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group textarea { resize: vertical; min-height: 60px; }
        .form-group small { display: block; margin-top: 5px; color: #666; font-size: 12px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .form-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px; }
        .required { color: red; }
        
        .info-section { background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .info-section h3 { font-size: 16px; color: #2c3e50; margin-bottom: 10px; border-bottom: 2px solid #ddd; padding-bottom: 8px; }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
        .info-item { display: flex; flex-direction: column; }
        .info-label { font-size: 12px; color: #666; font-weight: 600; margin-bottom: 3px; }
        .info-value { font-size: 14px; color: #2c3e50; font-weight: 500; }
        
        .tabs { display: flex; gap: 10px; border-bottom: 2px solid #eee; margin-bottom: 20px; }
        .tab { padding: 10px 20px; cursor: pointer; border-bottom: 3px solid transparent; transition: all 0.3s; font-weight: 600; }
        .tab:hover { background-color: #f8f9fa; }
        .tab.active { border-bottom-color: #3498db; color: #3498db; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        
        .grade-table { margin-top: 10px; }
        .grade-table th { font-size: 12px; }
        .grade-table td { font-size: 13px; padding: 8px; }
        .grade-pass { color: #27ae60; font-weight: 600; }
        .grade-fail { color: #e74c3c; font-weight: 600; }
        
        .empty-state { text-align: center; padding: 40px 20px; color: #999; }
        .empty-state-icon { font-size: 48px; margin-bottom: 15px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: none; }
        .alert-success { background-color: #d4edda; color: #155724; border-left: 4px solid #28a745; }
        .alert-error { background-color: #f8d7da; color: #721c24; border-left: 4px solid #dc3545; }
        .alert-info { background-color: #d1ecf1; color: #0c5460; border-left: 4px solid #17a2b8; }
        
        @media (max-width: 768px) {
            .filter-row { flex-direction: column; }
            .filter-row select, .search-box { width: 100%; }
            .form-row, .form-row-3 { grid-template-columns: 1fr; }
            .info-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
            .action-btns { flex-direction: column; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Student Records Management</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">🎓 Complete Student Records</div>
            <div class="page-subtitle">Comprehensive student information, academic records, and enrollment history</div>
        </div>
        
        <div id="alertMessage" class="alert"></div>
        
        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-label">Total Students</div>
                <div class="stat-value"><?php echo $stats['total_students']; ?></div>
            </div>
            <div class="stat-card active">
                <div class="stat-label">Active</div>
                <div class="stat-value"><?php echo $stats['active_students']; ?></div>
            </div>
            <div class="stat-card enrolled">
                <div class="stat-label">Enrolled</div>
                <div class="stat-value"><?php echo $stats['enrolled_students']; ?></div>
            </div>
            <div class="stat-card regular">
                <div class="stat-label">Regular</div>
                <div class="stat-value"><?php echo $stats['regular_students']; ?></div>
            </div>
            <div class="stat-card irregular">
                <div class="stat-label">Irregular</div>
                <div class="stat-value"><?php echo $stats['irregular_students']; ?></div>
            </div>
            <div class="stat-card inactive">
                <div class="stat-label">Inactive</div>
                <div class="stat-value"><?php echo $stats['inactive_students']; ?></div>
            </div>
            <div class="stat-card gpa">
                <div class="stat-label">Average GPA</div>
                <div class="stat-value"><?php echo $stats['average_gpa'] ?? '0.00'; ?></div>
            </div>
        </div>
        
        <div class="action-bar">
            <div class="filter-row">
                <select id="collegeFilter" onchange="applyFilters()">
                    <option value="">All Colleges</option>
                    <?php while ($college = $collegesResult->fetch_assoc()): ?>
                        <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($college['college_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="courseFilter" onchange="applyFilters()">
                    <option value="">All Courses</option>
                    <?php while ($course = $coursesResult->fetch_assoc()): ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="yearLevelFilter" onchange="applyFilters()">
                    <option value="">All Year Levels</option>
                    <option value="1" <?php echo $yearLevelFilter == 1 ? 'selected' : ''; ?>>1st Year</option>
                    <option value="2" <?php echo $yearLevelFilter == 2 ? 'selected' : ''; ?>>2nd Year</option>
                    <option value="3" <?php echo $yearLevelFilter == 3 ? 'selected' : ''; ?>>3rd Year</option>
                    <option value="4" <?php echo $yearLevelFilter == 4 ? 'selected' : ''; ?>>4th Year</option>
                    <option value="5" <?php echo $yearLevelFilter == 5 ? 'selected' : ''; ?>>5th Year</option>
                </select>
                
                <select id="semesterFilter" onchange="applyFilters()">
                    <option value="">All Semesters</option>
                    <option value="1" <?php echo $semesterFilter == 1 ? 'selected' : ''; ?>>1st Semester</option>
                    <option value="2" <?php echo $semesterFilter == 2 ? 'selected' : ''; ?>>2nd Semester</option>
                </select>
                
                <input type="text" id="sectionFilter" placeholder="Section..." value="<?php echo htmlspecialchars($sectionFilter); ?>" onkeyup="handleSearchKey(event)">
            </div>
            
            <div class="filter-row">
                <select id="statusFilter" onchange="applyFilters()">
                    <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Status</option>
                    <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                    <option value="inactive" <?php echo $statusFilter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                </select>
                
                <select id="academicStatusFilter" onchange="applyFilters()">
                    <option value="">All Academic Status</option>
                    <option value="regular" <?php echo $academicStatusFilter === 'regular' ? 'selected' : ''; ?>>Regular</option>
                    <option value="irregular" <?php echo $academicStatusFilter === 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                    <option value="probation" <?php echo $academicStatusFilter === 'probation' ? 'selected' : ''; ?>>Probation</option>
                    <option value="suspended" <?php echo $academicStatusFilter === 'suspended' ? 'selected' : ''; ?>>Suspended</option>
                    <option value="loa" <?php echo $academicStatusFilter === 'loa' ? 'selected' : ''; ?>>LOA</option>
                    <option value="graduated" <?php echo $academicStatusFilter === 'graduated' ? 'selected' : ''; ?>>Graduated</option>
                </select>
                
                <input type="text" id="searchBox" class="search-box" placeholder="Search by name, student number, or email..." value="<?php echo htmlspecialchars($searchQuery); ?>" onkeyup="handleSearchKey(event)">
                
                <button class="btn btn-primary" onclick="applyFilters()">🔍 Search</button>
                <button class="btn btn-success" onclick="clearFilters()">🔄 Clear Filters</button>
            </div>
        </div>
        
        <div class="table-container">
            <?php if ($studentsResult->num_rows > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Student Number</th>
                            <th>Name</th>
                            <th>Course</th>
                            <th>Year/Sem</th>
                            <th>Section</th>
                            <th>GPA</th>
                            <th>Academic Status</th>
                            <th>Account Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($student = $studentsResult->fetch_assoc()): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($student['student_number'] ?? 'N/A'); ?></strong></td>
                                <td>
                                    <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?>
                                    <br><small style="color: #666;"><?php echo htmlspecialchars($student['email']); ?></small>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></strong>
                                    <br><small><?php echo htmlspecialchars($student['college_name'] ?? 'N/A'); ?></small>
                                </td>
                                <td>
                                    <?php 
                                    $yearLevel = $student['current_year_level'] ?? $student['year_level'] ?? 'N/A';
                                    $semester = $student['current_semester'] ?? $student['semester'] ?? 'N/A';
                                    echo $yearLevel !== 'N/A' ? "{$yearLevel}Y / {$semester}S" : 'N/A';
                                    ?>
                                </td>
                                <td><?php echo htmlspecialchars($student['course_section'] ?? 'Not Assigned'); ?></td>
                                <td>
                                    <strong style="color: <?php echo ($student['gpa'] ?? 0) >= 2.0 ? '#27ae60' : '#e74c3c'; ?>">
                                        <?php echo number_format($student['gpa'] ?? 0, 2); ?>
                                    </strong>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo $student['academic_status'] ?? 'regular'; ?>">
                                        <?php echo ucfirst($student['academic_status'] ?? 'Regular'); ?>
                                    </span>
                                    <?php if ($student['is_enrolled']): ?>
                                        <br><span class="badge badge-enrolled" style="margin-top: 5px;">Enrolled</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo $student['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $student['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="action-btns">
                                        <button class="btn btn-primary btn-sm" onclick="viewStudentDetails(<?php echo $student['id']; ?>)" title="View Full Details">👁️</button>
                                        <button class="btn btn-info btn-sm" onclick="openEditModal(<?php echo $student['id']; ?>)" title="Edit">✏️</button>
                                        <button class="btn btn-warning btn-sm" onclick="openPasswordModal(<?php echo $student['id']; ?>, '<?php echo htmlspecialchars($student['first_name'] . ' ' . $student['last_name']); ?>')" title="Reset Password">🔑</button>
                                        <button class="btn btn-<?php echo $student['is_active'] ? 'danger' : 'success'; ?> btn-sm" 
                                                onclick="toggleStatus(<?php echo $student['id']; ?>, <?php echo $student['is_active'] ? 0 : 1; ?>)" 
                                                title="<?php echo $student['is_active'] ? 'Deactivate' : 'Activate'; ?>">
                                            <?php echo $student['is_active'] ? '🚫' : '✅'; ?>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🎓</div>
                    <p>No students found matching the selected filters</p>
                    <button class="btn btn-primary" onclick="clearFilters()" style="margin-top: 15px;">Clear Filters</button>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Student Details Modal -->
    <div id="detailsModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>📋 Complete Student Record</h2>
                <span class="close" onclick="closeDetailsModal()">&times;</span>
            </div>
            <div class="modal-body">
                <div id="studentDetailsContent">
                    <div style="text-align: center; padding: 40px;">
                        <div style="font-size: 48px; margin-bottom: 15px;">⏳</div>
                        <p>Loading student details...</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Edit Student Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>✏️ Edit Student Record</h2>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="editStudentForm" onsubmit="updateStudent(event)">
                    <input type="hidden" name="student_id" id="editStudentId">
                    
                    <div class="info-section">
                        <h3>Personal Information</h3>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Student Number</label>
                                <input type="text" id="editStudentNumber" disabled style="background: #f0f0f0;">
                            </div>
                            <div class="form-group">
                                <label>User ID</label>
                                <input type="text" id="editUserId" disabled style="background: #f0f0f0;">
                            </div>
                        </div>
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label>First Name <span class="required">*</span></label>
                                <input type="text" name="first_name" id="editFirstName" required>
                            </div>
                            <div class="form-group">
                                <label>Last Name <span class="required">*</span></label>
                                <input type="text" name="last_name" id="editLastName" required>
                            </div>
                        </div>
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label>Email <span class="required">*</span></label>
                                <input type="email" name="email" id="editEmail" required>
                            </div>
                            <div class="form-group">
                                <label>School Email</label>
                                <input type="email" name="school_email" id="editSchoolEmail">
                            </div>
                        </div>
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label>Contact Number</label>
                                <input type="text" name="contact_number" id="editContactNumber">
                            </div>
                            <div class="form-group">
                                <label>Date of Birth</label>
                                <input type="date" name="date_of_birth" id="editDateOfBirth">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label>Address</label>
                            <textarea name="address" id="editAddress" rows="2"></textarea>
                        </div>
                    </div>
                    
                    <div class="info-section">
                        <h3>Academic Information</h3>
                        <div class="form-row">
                            <div class="form-group">
                                <label>College</label>
                                <select name="college_id" id="editCollegeId" onchange="loadCourses('edit')">
                                    <option value="">Select College</option>
                                    <?php 
                                    $collegesResult->data_seek(0);
                                    while ($college = $collegesResult->fetch_assoc()): 
                                    ?>
                                        <option value="<?php echo $college['id']; ?>">
                                            <?php echo htmlspecialchars($college['college_name']); ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Course</label>
                                <select name="course_id" id="editCourseId">
                                    <option value="">Select Course</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-row-3">
                            <div class="form-group">
                                <label>Year Level</label>
                                <select name="year_level" id="editYearLevel">
                                    <option value="">Select</option>
                                    <option value="1">1st Year</option>
                                    <option value="2">2nd Year</option>
                                    <option value="3">3rd Year</option>
                                    <option value="4">4th Year</option>
                                    <option value="5">5th Year</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Semester</label>
                                <select name="semester" id="editSemester">
                                    <option value="">Select</option>
                                    <option value="1">1st Semester</option>
                                    <option value="2">2nd Semester</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Academic Status</label>
                                <select name="academic_status" id="editAcademicStatus">
                                    <option value="regular">Regular</option>
                                    <option value="irregular">Irregular</option>
                                    <option value="probation">Probation</option>
                                    <option value="suspended">Suspended</option>
                                    <option value="loa">LOA</option>
                                    <option value="graduated">Graduated</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label>Course Section</label>
                            <input type="text" name="course_section" id="editCourseSection" placeholder="e.g., BSCPE-1">
                            <small>Student's assigned section (e.g., BSCPE-1, BSCE-2)</small>
                        </div>
                    </div>
                    
                    <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-danger" onclick="closeEditModal()">Cancel</button>
                        <button type="submit" class="btn btn-success">Update Student Record</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Password Reset Modal -->
    <div id="passwordModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>🔑 Reset Student Password</h2>
                <span class="close" onclick="closePasswordModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="passwordForm" onsubmit="resetPassword(event)">
                    <input type="hidden" name="student_id" id="passwordStudentId">
                    
                    <div class="form-group">
                        <label>Student</label>
                        <input type="text" id="passwordStudentName" disabled style="background: #f0f0f0;">
                    </div>
                    
                    <div class="form-group">
                        <label>New Password <span class="required">*</span></label>
                        <input type="password" name="new_password" id="newPassword" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>">
                        <small>Minimum <?php echo PASSWORD_MIN_LENGTH; ?> characters</small>
                    </div>
                    
                    <div class="form-group">
                        <label>Confirm Password <span class="required">*</span></label>
                        <input type="password" id="confirmPassword" required>
                    </div>
                    
                    <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-danger" onclick="closePasswordModal()">Cancel</button>
                        <button type="submit" class="btn btn-warning">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script>
        function showAlert(message, type) {
            const alert = document.getElementById('alertMessage');
            alert.className = 'alert alert-' + type;
            alert.textContent = message;
            alert.style.display = 'block';
            
            setTimeout(() => {
                alert.style.display = 'none';
            }, 5000);
            
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        
        function applyFilters() {
            const college = document.getElementById('collegeFilter').value;
            const course = document.getElementById('courseFilter').value;
            const yearLevel = document.getElementById('yearLevelFilter').value;
            const semester = document.getElementById('semesterFilter').value;
            const section = document.getElementById('sectionFilter').value;
            const status = document.getElementById('statusFilter').value;
            const academicStatus = document.getElementById('academicStatusFilter').value;
            const search = document.getElementById('searchBox').value;
            
            let url = 'student_records.php?';
            if (college) url += 'college=' + college + '&';
            if (course) url += 'course=' + course + '&';
            if (yearLevel) url += 'year_level=' + yearLevel + '&';
            if (semester) url += 'semester=' + semester + '&';
            if (section) url += 'section=' + encodeURIComponent(section) + '&';
            if (status) url += 'status=' + status + '&';
            if (academicStatus) url += 'academic_status=' + academicStatus + '&';
            if (search) url += 'search=' + encodeURIComponent(search);
            
            window.location.href = url;
        }
        
        function clearFilters() {
            window.location.href = 'student_records.php';
        }
        
        function handleSearchKey(event) {
            if (event.key === 'Enter') {
                applyFilters();
            }
        }
        
        function loadCourses(mode) {
            const collegeSelect = document.getElementById(mode + 'CollegeId');
            const courseSelect = document.getElementById(mode + 'CourseId');
            const collegeId = collegeSelect.value;
            
            courseSelect.innerHTML = '<option value="">Select Course</option>';
            
            if (!collegeId) return;
            
            fetch('../api/get_courses.php?college_id=' + collegeId)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        data.courses.forEach(course => {
                            const option = document.createElement('option');
                            option.value = course.id;
                            option.textContent = course.course_name;
                            courseSelect.appendChild(option);
                        });
                    }
                })
                .catch(error => console.error('Error:', error));
        }
        
        // View Student Details
        function viewStudentDetails(studentId) {
            document.getElementById('detailsModal').style.display = 'block';
            document.getElementById('studentDetailsContent').innerHTML = `
                <div style="text-align: center; padding: 40px;">
                    <div style="font-size: 48px; margin-bottom: 15px;">⏳</div>
                    <p>Loading student details...</p>
                </div>
            `;
            
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'get_student_details');
            formData.append('student_id', studentId);
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    displayStudentDetails(data);
                } else {
                    document.getElementById('studentDetailsContent').innerHTML = `
                        <div class="empty-state">
                            <div class="empty-state-icon">❌</div>
                            <p>${data.message}</p>
                        </div>
                    `;
                }
            })
            .catch(error => {
                console.error('Error:', error);
                document.getElementById('studentDetailsContent').innerHTML = `
                    <div class="empty-state">
                        <div class="empty-state-icon">❌</div>
                        <p>Error loading student details</p>
                    </div>
                `;
            });
        }
        
        function displayStudentDetails(data) {
            const student = data.student;
            const enrollments = data.enrollments;
            const grades = data.grades;
            const curriculum = data.curriculum;
            
            let html = `
                <div class="info-section">
                    <h3>Personal Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <div class="info-label">Student Number</div>
                            <div class="info-value">${student.student_number || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">User ID</div>
                            <div class="info-value">${student.user_id}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Full Name</div>
                            <div class="info-value">${student.first_name} ${student.last_name}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Email</div>
                            <div class="info-value">${student.email}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">School Email</div>
                            <div class="info-value">${student.school_email || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Contact Number</div>
                            <div class="info-value">${student.contact_number || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Date of Birth</div>
                            <div class="info-value">${student.date_of_birth || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Address</div>
                            <div class="info-value">${student.address || 'N/A'}</div>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Academic Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <div class="info-label">College</div>
                            <div class="info-value">${student.college_name || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Course</div>
                            <div class="info-value">${student.course_name || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Year Level / Semester</div>
                            <div class="info-value">${student.current_year_level || 'N/A'} / ${student.current_semester || 'N/A'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Course Section</div>
                            <div class="info-value">${student.course_section || 'Not Assigned'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Academic Status</div>
                            <div class="info-value"><span class="badge badge-${student.academic_status}">${student.academic_status || 'Regular'}</span></div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">GPA</div>
                            <div class="info-value" style="color: ${(student.gpa || 0) >= 2.0 ? '#27ae60' : '#e74c3c'}"><strong>${parseFloat(student.gpa || 0).toFixed(2)}</strong></div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Units Earned</div>
                            <div class="info-value">${student.total_units_earned || 0} units</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Enrollment Status</div>
                            <div class="info-value">${student.is_enrolled ? '<span class="badge badge-enrolled">Enrolled</span>' : '<span class="badge badge-inactive">Not Enrolled</span>'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Curriculum Assigned</div>
                            <div class="info-value">${student.curriculum_assigned ? '<span class="badge badge-active">Yes</span>' : '<span class="badge badge-inactive">No</span>'}</div>
                        </div>
                        <div class="info-item">
                            <div class="info-label">Enrollment Date</div>
                            <div class="info-value">${student.enrollment_date || 'N/A'}</div>
                        </div>
                    </div>
                </div>
                
                <div class="tabs">
                    <div class="tab active" onclick="switchTab('enrollments')">📚 Enrollment History</div>
                    <div class="tab" onclick="switchTab('grades')">📊 Grade Records</div>
                    <div class="tab" onclick="switchTab('curriculum')">📋 Curriculum Progress</div>
                </div>
                
                <div id="enrollments" class="tab-content active">
                    <h3 style="margin-bottom: 15px;">Enrollment History</h3>
            `;
            
            if (enrollments.length > 0) {
                html += `
                    <table class="grade-table">
                        <thead>
                            <tr>
                                <th>School Year</th>
                                <th>Subject Code</th>
                                <th>Subject Name</th>
                                <th>Section</th>
                                <th>Teacher</th>
                                <th>Units</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                `;
                
                enrollments.forEach(enrollment => {
                    html += `
                        <tr>
                            <td>${enrollment.year_name} - ${enrollment.school_semester}</td>
                            <td><strong>${enrollment.subject_code}</strong></td>
                            <td>${enrollment.subject_name}</td>
                            <td>${enrollment.section_name}</td>
                            <td>${enrollment.teacher_name}</td>
                            <td>${enrollment.units}</td>
                            <td><span class="badge badge-${enrollment.status}">${enrollment.status}</span></td>
                        </tr>
                    `;
                });
                
                html += `</tbody></table>`;
            } else {
                html += `<div class="empty-state"><div class="empty-state-icon">📚</div><p>No enrollment history</p></div>`;
            }
            
            html += `</div>`;
            
            // Grades tab
            html += `<div id="grades" class="tab-content">
                <h3 style="margin-bottom: 15px;">Grade Records</h3>
            `;
            
            if (grades.length > 0) {
                html += `
                    <table class="grade-table">
                        <thead>
                            <tr>
                                <th>School Year</th>
                                <th>Subject Code</th>
                                <th>Subject Name</th>
                                <th>Midterm</th>
                                <th>Final</th>
                                <th>Overall</th>
                                <th>Letter</th>
                                <th>Units</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                `;
                
                grades.forEach(grade => {
                    const overallGrade = parseFloat(grade.overall_grade || 0);
                    const isPassing = overallGrade >= 75;
                    const gradeClass = isPassing ? 'grade-pass' : 'grade-fail';
                    
                    html += `
                        <tr>
                            <td>${grade.year_name} - ${grade.school_semester}</td>
                            <td><strong>${grade.subject_code}</strong></td>
                            <td>${grade.subject_name}</td>
                            <td>${grade.midterm_grade || '-'}</td>
                            <td>${grade.final_grade || '-'}</td>
                            <td class="${gradeClass}">${grade.overall_grade || '-'}</td>
                            <td>${grade.letter_grade || '-'}</td>
                            <td>${grade.units}</td>
                            <td>${grade.is_finalized ? '<span class="badge badge-active">Finalized</span>' : '<span class="badge badge-inactive">Pending</span>'}</td>
                        </tr>
                    `;
                });
                
                html += `</tbody></table>`;
            } else {
                html += `<div class="empty-state"><div class="empty-state-icon">📊</div><p>No grade records</p></div>`;
            }
            
            html += `</div>`;
            
            // Curriculum tab
            html += `<div id="curriculum" class="tab-content">
                <h3 style="margin-bottom: 15px;">Curriculum Progress</h3>
            `;
            
            if (curriculum.length > 0) {
                // Group by year and semester
                const grouped = {};
                curriculum.forEach(item => {
                    const key = `${item.year_level}-${item.semester}`;
                    if (!grouped[key]) {
                        grouped[key] = [];
                    }
                    grouped[key].push(item);
                });
                
                Object.keys(grouped).sort().forEach(key => {
                    const [year, sem] = key.split('-');
                    const subjects = grouped[key];
                    const completed = subjects.filter(s => s.completed == 1).length;
                    const total = subjects.length;
                    
                    html += `
                        <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 15px;">
                            <h4 style="margin-bottom: 10px;">Year ${year} - Semester ${sem} 
                                <span style="float: right; color: #666; font-size: 14px;">
                                    Progress: ${completed}/${total} (${((completed/total)*100).toFixed(0)}%)
                                </span>
                            </h4>
                            <table class="grade-table">
                                <thead>
                                    <tr>
                                        <th>Subject Code</th>
                                        <th>Subject Name</th>
                                        <th>Units</th>
                                        <th>Grade</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                    `;
                    
                    subjects.forEach(subject => {
                        const completed = subject.completed == 1;
                        const grade = parseFloat(subject.overall_grade || 0);
                        const gradeClass = grade >= 75 ? 'grade-pass' : (grade > 0 ? 'grade-fail' : '');
                        
                        html += `
                            <tr>
                                <td><strong>${subject.subject_code}</strong></td>
                                <td>${subject.subject_name}</td>
                                <td>${subject.units}</td>
                                <td class="${gradeClass}">${subject.overall_grade || '-'}</td>
                                <td>${completed ? '<span class="badge badge-active">✓ Completed</span>' : '<span class="badge badge-inactive">Not Taken</span>'}</td>
                            </tr>
                        `;
                    });
                    
                    html += `</tbody></table></div>`;
                });
            } else {
                html += `<div class="empty-state"><div class="empty-state-icon">📋</div><p>No curriculum assigned</p></div>`;
            }
            
            html += `</div>`;
            
            // Action buttons
            html += `
                <div style="margin-top: 30px; padding-top: 20px; border-top: 2px solid #eee; display: flex; gap: 10px; justify-content: flex-end;">
                    <button class="btn btn-info" onclick="closeDetailsModal(); openEditModal(${student.id});">✏️ Edit Record</button>
                    <button class="btn btn-warning" onclick="closeDetailsModal(); openPasswordModal(${student.id}, '${student.first_name} ${student.last_name}');">🔑 Reset Password</button>
                    <button class="btn btn-success" onclick="openPromoteModal(${student.id}, '${student.first_name} ${student.last_name}', ${student.current_year_level || 1}, ${student.current_semester || 1});">⬆️ Promote</button>
                    <button class="btn btn-${student.is_active ? 'danger' : 'success'}" onclick="closeDetailsModal(); toggleStatus(${student.id}, ${student.is_active ? 0 : 1});">${student.is_active ? '🚫 Deactivate' : '✅ Activate'}</button>
                </div>
            `;
            
            document.getElementById('studentDetailsContent').innerHTML = html;
        }
        
        function switchTab(tabName) {
            // Hide all tabs
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });
            document.querySelectorAll('.tab').forEach(tab => {
                tab.classList.remove('active');
            });
            
            // Show selected tab
            document.getElementById(tabName).classList.add('active');
            event.target.classList.add('active');
        }
        
        function closeDetailsModal() {
            document.getElementById('detailsModal').style.display = 'none';
        }
        
        // Edit Student Modal
        function openEditModal(studentId) {
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'get_student_details');
            formData.append('student_id', studentId);
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const student = data.student;
                    
                    document.getElementById('editStudentId').value = student.id;
                    document.getElementById('editStudentNumber').value = student.student_number || 'N/A';
                    document.getElementById('editUserId').value = student.user_id;
                    document.getElementById('editFirstName').value = student.first_name;
                    document.getElementById('editLastName').value = student.last_name;
                    document.getElementById('editEmail').value = student.email;
                    document.getElementById('editSchoolEmail').value = student.school_email || '';
                    document.getElementById('editContactNumber').value = student.contact_number || '';
                    document.getElementById('editDateOfBirth').value = student.date_of_birth || '';
                    document.getElementById('editAddress').value = student.address || '';
                    document.getElementById('editCollegeId').value = student.college_id || '';
                    document.getElementById('editYearLevel').value = student.current_year_level || '';
                    document.getElementById('editSemester').value = student.current_semester || '';
                    document.getElementById('editAcademicStatus').value = student.academic_status || 'regular';
                    document.getElementById('editCourseSection').value = student.course_section || '';
                    
                    if (student.college_id) {
                        loadCourses('edit');
                        setTimeout(() => {
                            document.getElementById('editCourseId').value = student.course_id || '';
                        }, 500);
                    }
                    
                    document.getElementById('editModal').style.display = 'block';
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function updateStudent(event) {
            event.preventDefault();
            
            const formData = new FormData(event.target);
            formData.append('ajax', '1');
            formData.append('action', 'update_student');
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    closeEditModal();
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Password Reset Modal
        function openPasswordModal(studentId, studentName) {
            document.getElementById('passwordStudentId').value = studentId;
            document.getElementById('passwordStudentName').value = studentName;
            document.getElementById('passwordForm').reset();
            document.getElementById('passwordStudentId').value = studentId;
            document.getElementById('passwordModal').style.display = 'block';
        }
        
        function closePasswordModal() {
            document.getElementById('passwordModal').style.display = 'none';
        }
        
        function resetPassword(event) {
            event.preventDefault();
            
            const newPassword = document.getElementById('newPassword').value;
            const confirmPassword = document.getElementById('confirmPassword').value;
            
            if (newPassword !== confirmPassword) {
                showAlert('Passwords do not match', 'error');
                return;
            }
            
            const formData = new FormData(event.target);
            formData.append('ajax', '1');
            formData.append('action', 'reset_password');
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    closePasswordModal();
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Toggle Status
        function toggleStatus(studentId, newStatus) {
            const action = newStatus ? 'activate' : 'deactivate';
            
            if (!confirm(`Are you sure you want to ${action} this student account?`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'toggle_status');
            formData.append('student_id', studentId);
            formData.append('is_active', newStatus);
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Promote Student
        function openPromoteModal(studentId, studentName, currentYear, currentSem) {
            let newYear = currentYear;
            let newSem = currentSem;
            
            if (currentSem == 1) {
                newSem = 2;
            } else {
                newYear = currentYear + 1;
                newSem = 1;
            }
            
            const message = `Promote ${studentName} from Year ${currentYear} Sem ${currentSem} to Year ${newYear} Sem ${newSem}?`;
            
            if (!confirm(message)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'promote_year_level');
            formData.append('student_id', studentId);
            formData.append('new_year_level', newYear);
            formData.append('new_semester', newSem);
            
            fetch('student_records.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const detailsModal = document.getElementById('detailsModal');
            const editModal = document.getElementById('editModal');
            const passwordModal = document.getElementById('passwordModal');
            
            if (event.target == detailsModal) closeDetailsModal();
            if (event.target == editModal) closeEditModal();
            if (event.target == passwordModal) closePasswordModal();
        }
    </script>
</body>
</html>