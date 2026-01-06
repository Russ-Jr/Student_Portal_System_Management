<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get active school year
$activeSchoolYear = getActiveSchoolYear();

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    try {
        switch ($_POST['action']) {
            case 'add':
                $sectionName = trim($_POST['section_name']);
                $subjectId = intval($_POST['subject_id']);
                $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
                $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
                $courseSectionId = !empty($_POST['course_section_id']) ? intval($_POST['course_section_id']) : null;
                $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : null;
                $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : null;
                $classType = $_POST['class_type'];
                $teacherId = intval($_POST['teacher_id']);
                $schoolYearId = intval($_POST['school_year_id']);
                $room = trim($_POST['room']);
                $scheduleDay = trim($_POST['schedule_day']);
                $scheduleTimeStart = $_POST['schedule_time_start'];
                $scheduleTimeEnd = $_POST['schedule_time_end'];
                $maxStudents = intval($_POST['max_students']);
                
                // Validate schedule conflict for teacher
                $conflictQuery = "SELECT id, section_name FROM class_sections 
                                 WHERE teacher_id = ? AND school_year_id = ? 
                                 AND schedule_day = ? 
                                 AND ((schedule_time_start < ? AND schedule_time_end > ?) 
                                      OR (schedule_time_start < ? AND schedule_time_end > ?))
                                 AND is_active = 1";
                $conflictStmt = $conn->prepare($conflictQuery);
                $conflictStmt->bind_param("iisssss", $teacherId, $schoolYearId, $scheduleDay, 
                                         $scheduleTimeEnd, $scheduleTimeStart, 
                                         $scheduleTimeEnd, $scheduleTimeStart);
                $conflictStmt->execute();
                if ($conflictStmt->get_result()->num_rows > 0) {
                    throw new Exception("Schedule conflict: Teacher already has a class at this time");
                }
                
                $insertQuery = "INSERT INTO class_sections 
                               (section_name, subject_id, college_id, department_id, course_section_id,
                                year_level, semester, class_type, teacher_id, school_year_id, room, 
                                schedule_day, schedule_time_start, schedule_time_end, max_students, is_active) 
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)";
                $stmt = $conn->prepare($insertQuery);
                $stmt->bind_param("siiiiiisississi", $sectionName, $subjectId, $collegeId, $departmentId,
                                 $courseSectionId, $yearLevel, $semester, $classType, $teacherId, 
                                 $schoolYearId, $room, $scheduleDay, $scheduleTimeStart, 
                                 $scheduleTimeEnd, $maxStudents);
                
                if ($stmt->execute()) {
                    logAction("Created Class Section", "class_sections", $stmt->insert_id, null,
                             json_encode(['section_name' => $sectionName, 'subject_id' => $subjectId]));
                    echo json_encode(['success' => true, 'message' => 'Class section created successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'update':
                $id = intval($_POST['id']);
                $sectionName = trim($_POST['section_name']);
                $room = trim($_POST['room']);
                $scheduleDay = trim($_POST['schedule_day']);
                $scheduleTimeStart = $_POST['schedule_time_start'];
                $scheduleTimeEnd = $_POST['schedule_time_end'];
                $maxStudents = intval($_POST['max_students']);
                $teacherId = intval($_POST['teacher_id']);
                
                // Get old data
                $oldQuery = "SELECT * FROM class_sections WHERE id = ?";
                $oldStmt = $conn->prepare($oldQuery);
                $oldStmt->bind_param("i", $id);
                $oldStmt->execute();
                $oldData = $oldStmt->get_result()->fetch_assoc();
                
                // Check schedule conflict
                $conflictQuery = "SELECT id FROM class_sections 
                                 WHERE teacher_id = ? AND school_year_id = ? 
                                 AND schedule_day = ? AND id != ?
                                 AND ((schedule_time_start < ? AND schedule_time_end > ?) 
                                      OR (schedule_time_start < ? AND schedule_time_end > ?))
                                 AND is_active = 1";
                $conflictStmt = $conn->prepare($conflictQuery);
                $conflictStmt->bind_param("iisisssss", $teacherId, $oldData['school_year_id'], 
                                         $scheduleDay, $id,
                                         $scheduleTimeEnd, $scheduleTimeStart,
                                         $scheduleTimeEnd, $scheduleTimeStart);
                $conflictStmt->execute();
                if ($conflictStmt->get_result()->num_rows > 0) {
                    throw new Exception("Schedule conflict: Teacher already has a class at this time");
                }
                
                $updateQuery = "UPDATE class_sections 
                               SET section_name = ?, teacher_id = ?, room = ?, schedule_day = ?, 
                                   schedule_time_start = ?, schedule_time_end = ?, max_students = ? 
                               WHERE id = ?";
                $stmt = $conn->prepare($updateQuery);
                $stmt->bind_param("sissssii", $sectionName, $teacherId, $room, $scheduleDay, 
                                 $scheduleTimeStart, $scheduleTimeEnd, $maxStudents, $id);
                
                if ($stmt->execute()) {
                    logAction("Updated Class Section", "class_sections", $id, 
                             json_encode($oldData),
                             json_encode(['section_name' => $sectionName, 'teacher_id' => $teacherId]));
                    echo json_encode(['success' => true, 'message' => 'Class section updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'delete':
                $id = intval($_POST['id']);
                
                // Check if class has enrollments
                $checkQuery = "SELECT COUNT(*) as enrollment_count FROM enrollments WHERE class_section_id = ?";
                $checkStmt = $conn->prepare($checkQuery);
                $checkStmt->bind_param("i", $id);
                $checkStmt->execute();
                $result = $checkStmt->get_result()->fetch_assoc();
                
                if ($result['enrollment_count'] > 0) {
                    throw new Exception("Cannot delete class with enrolled students. Please remove enrollments first.");
                }
                
                $deleteQuery = "DELETE FROM class_sections WHERE id = ?";
                $stmt = $conn->prepare($deleteQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Deleted Class Section", "class_sections", $id);
                    echo json_encode(['success' => true, 'message' => 'Class section deleted successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'toggle_status':
                $id = intval($_POST['id']);
                
                $toggleQuery = "UPDATE class_sections SET is_active = NOT is_active WHERE id = ?";
                $stmt = $conn->prepare($toggleQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Toggled Class Section Status", "class_sections", $id);
                    echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'get_teachers':
                $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : 0;
                
                $query = "SELECT u.id, u.first_name, u.last_name, u.role, 
                                c.college_code, d.department_name
                         FROM users u
                         LEFT JOIN colleges c ON u.college_id = c.id
                         LEFT JOIN departments d ON u.department_id = d.id
                         WHERE u.role IN ('teacher', 'professor', 'chairperson', 'dean')
                         AND u.is_active = 1";
                
                if ($collegeId > 0) {
                    $query .= " AND u.college_id = ?";
                }
                
                $query .= " ORDER BY u.last_name, u.first_name";
                
                $stmt = $conn->prepare($query);
                if ($collegeId > 0) {
                    $stmt->bind_param("i", $collegeId);
                }
                $stmt->execute();
                $result = $stmt->get_result();
                
                $teachers = [];
                while ($row = $result->fetch_assoc()) {
                    $teachers[] = $row;
                }
                
                echo json_encode(['success' => true, 'teachers' => $teachers]);
                break;
                
            case 'get_course_sections':
                $courseId = intval($_POST['course_id']);
                $yearLevel = intval($_POST['year_level']);
                $schoolYearId = intval($_POST['school_year_id']);
                
                $query = "SELECT id, section_code, section_name FROM course_sections 
                         WHERE course_id = ? AND year_level = ? AND school_year_id = ? 
                         AND is_active = 1
                         ORDER BY section_code";
                
                $stmt = $conn->prepare($query);
                $stmt->bind_param("iii", $courseId, $yearLevel, $schoolYearId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                $sections = [];
                while ($row = $result->fetch_assoc()) {
                    $sections[] = $row;
                }
                
                echo json_encode(['success' => true, 'sections' => $sections]);
                break;
                
            default:
                throw new Exception("Invalid action");
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// Get filter parameters
$filterCollege = isset($_GET['college_id']) ? intval($_GET['college_id']) : 0;
$filterTeacher = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;
$filterSubject = isset($_GET['subject_id']) ? intval($_GET['subject_id']) : 0;
$filterSchoolYear = isset($_GET['school_year_id']) ? intval($_GET['school_year_id']) : ($activeSchoolYear['id'] ?? 0);

// Build query for class sections
$query = "SELECT 
    cs.id,
    cs.section_name,
    cs.subject_id,
    cs.college_id,
    cs.department_id,
    cs.course_section_id,
    cs.year_level,
    cs.semester,
    cs.class_type,
    cs.teacher_id,
    cs.school_year_id,
    cs.room,
    cs.schedule_day,
    cs.schedule_time_start,
    cs.schedule_time_end,
    cs.max_students,
    cs.capacity_enrolled,
    cs.is_active,
    cs.created_at,
    s.subject_code,
    s.subject_name,
    s.units,
    s.lecture_hours,
    s.lab_hours,
    CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
    u.role as teacher_role,
    col.college_code,
    col.college_name,
    d.department_code,
    d.department_name,
    coursesec.section_code as course_section_code,
    sy.year_name,
    sy.semester as school_semester
FROM class_sections cs
INNER JOIN subjects s ON cs.subject_id = s.id
INNER JOIN users u ON cs.teacher_id = u.id
LEFT JOIN colleges col ON cs.college_id = col.id
LEFT JOIN departments d ON cs.department_id = d.id
LEFT JOIN course_sections coursesec ON cs.course_section_id = coursesec.id
INNER JOIN school_years sy ON cs.school_year_id = sy.id
WHERE 1=1";

$params = [];
$types = "";

if ($filterCollege > 0) {
    $query .= " AND cs.college_id = ?";
    $params[] = $filterCollege;
    $types .= "i";
}

if ($filterTeacher > 0) {
    $query .= " AND cs.teacher_id = ?";
    $params[] = $filterTeacher;
    $types .= "i";
}

if ($filterSubject > 0) {
    $query .= " AND cs.subject_id = ?";
    $params[] = $filterSubject;
    $types .= "i";
}

if ($filterSchoolYear > 0) {
    $query .= " AND cs.school_year_id = ?";
    $params[] = $filterSchoolYear;
    $types .= "i";
}

$query .= " ORDER BY sy.start_date DESC, col.college_code, s.subject_code, cs.section_name";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$classesResult = $stmt->get_result();

// Get data for filters
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_code";
$collegesResult = $conn->query($collegesQuery);

$teachersQuery = "SELECT u.id, u.first_name, u.last_name, u.role, c.college_code
                 FROM users u
                 LEFT JOIN colleges c ON u.college_id = c.id
                 WHERE u.role IN ('teacher', 'professor', 'chairperson', 'dean')
                 AND u.is_active = 1
                 ORDER BY u.last_name, u.first_name";
$teachersResult = $conn->query($teachersQuery);

$subjectsQuery = "SELECT id, subject_code, subject_name, units FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$subjectsResult = $conn->query($subjectsQuery);

$schoolYearsQuery = "SELECT id, year_name, semester, is_active FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $conn->query($schoolYearsQuery);

$coursesQuery = "SELECT id, course_code, course_name, college_id FROM courses WHERE is_active = 1 ORDER BY course_code";
$coursesResult = $conn->query($coursesQuery);

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total_classes,
    COUNT(DISTINCT teacher_id) as total_teachers,
    COUNT(DISTINCT subject_id) as total_subjects,
    SUM(capacity_enrolled) as total_enrolled,
    SUM(max_students) as total_capacity,
    COUNT(CASE WHEN capacity_enrolled >= max_students THEN 1 END) as full_classes,
    COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_classes
FROM class_sections";

if ($filterSchoolYear > 0) {
    $statsQuery .= " WHERE school_year_id = ?";
    $statsStmt = $conn->prepare($statsQuery);
    $statsStmt->bind_param("i", $filterSchoolYear);
    $statsStmt->execute();
    $stats = $statsStmt->get_result()->fetch_assoc();
} else {
    $stats = $conn->query($statsQuery)->fetch_assoc();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Class Sections - Admin Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
        .page-subtitle { color: #7f8c8d; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.teachers { border-left-color: #27ae60; }
        .stat-card.subjects { border-left-color: #9b59b6; }
        .stat-card.enrolled { border-left-color: #f39c12; }
        .stat-card.full { border-left-color: #e74c3c; }
        .stat-card.active { border-left-color: #16a085; }
        .stat-label { font-size: 11px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 8px; font-weight: 600; }
        .stat-value { font-size: 26px; font-weight: bold; color: #2c3e50; }
        .stat-subtext { font-size: 11px; color: #95a5a6; margin-top: 5px; }
        
        .action-bar { background: white; padding: 20px; border-radius: 10px; margin-bottom: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .filter-group { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .filter-group select { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; min-width: 150px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { background: white; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow: hidden; }
        .table-header { padding: 20px; border-bottom: 2px solid #ecf0f1; display: flex; justify-content: space-between; align-items: center; }
        .table-header h3 { color: #2c3e50; font-size: 18px; }
        
        table { width: 100%; border-collapse: collapse; }
        thead { background: #f8f9fa; }
        th { padding: 15px; text-align: left; font-weight: 600; color: #2c3e50; font-size: 12px; text-transform: uppercase; border-bottom: 2px solid #dee2e6; }
        td { padding: 15px; border-bottom: 1px solid #ecf0f1; font-size: 13px; }
        tbody tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-danger { background: #f8d7da; color: #721c24; }
        .badge-warning { background: #fff3cd; color: #856404; }
        .badge-info { background: #d1ecf1; color: #0c5460; }
        .badge-primary { background: #cce5ff; color: #004085; }
        .badge-purple { background: #e2d5f5; color: #5a3d7a; }
        
        .schedule-info { font-size: 12px; color: #7f8c8d; }
        .schedule-info strong { color: #2c3e50; }
        
        .capacity-indicator { display: flex; align-items: center; gap: 5px; }
        .capacity-bar { flex: 1; height: 6px; background: #ecf0f1; border-radius: 3px; overflow: hidden; }
        .capacity-fill { height: 100%; background: #27ae60; transition: width 0.3s; }
        .capacity-fill.warning { background: #f39c12; }
        .capacity-fill.danger { background: #e74c3c; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: white; margin: 2% auto; padding: 0; border-radius: 10px; width: 90%; max-width: 900px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); max-height: 90vh; overflow-y: auto; }
        .modal-header { padding: 20px; border-bottom: 1px solid #dee2e6; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h3 { color: #2c3e50; margin: 0; }
        .modal-body { padding: 20px; }
        .modal-footer { padding: 15px 20px; border-top: 1px solid #dee2e6; display: flex; justify-content: flex-end; gap: 10px; }
        .close { color: #aaa; font-size: 28px; font-weight: bold; cursor: pointer; }
        .close:hover { color: #000; }
        
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
        .form-grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
        .form-group { margin-bottom: 20px; }
        .form-group.full-width { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 5px; color: #2c3e50; font-weight: 600; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group small { color: #7f8c8d; font-size: 12px; display: block; margin-top: 3px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-info { background: #d1ecf1; color: #0c5460; border: 1px solid #bee5eb; }
        
        @media (max-width: 1200px) {
            .form-grid, .form-grid-3 { grid-template-columns: 1fr; }
        }
        
        @media (max-width: 768px) {
            .container { margin: 15px; }
            .action-bar { flex-direction: column; align-items: stretch; }
            .filter-group { flex-direction: column; }
            .filter-group select { min-width: 100%; }
            .table-container { overflow-x: auto; }
            table { min-width: 1100px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>🏫 Class Sections Management</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">Class Sections Management</div>
            <div class="page-subtitle">Create and assign class sections with subjects, teachers, schedules, and student groups</div>
        </div>
        
        <?php if ($activeSchoolYear): ?>
        <div class="alert alert-info">
            <strong>ℹ️ Active School Year:</strong> <?php echo htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']); ?>
        </div>
        <?php endif; ?>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Classes</div>
                <div class="stat-value"><?php echo number_format($stats['total_classes']); ?></div>
                <div class="stat-subtext">All class sections</div>
            </div>
            <div class="stat-card teachers">
                <div class="stat-label">Active Teachers</div>
                <div class="stat-value"><?php echo number_format($stats['total_teachers']); ?></div>
                <div class="stat-subtext">Teaching faculty</div>
            </div>
            <div class="stat-card subjects">
                <div class="stat-label">Subjects Offered</div>
                <div class="stat-value"><?php echo number_format($stats['total_subjects']); ?></div>
                <div class="stat-subtext">Unique subjects</div>
            </div>
            <div class="stat-card enrolled">
                <div class="stat-label">Total Enrolled</div>
                <div class="stat-value"><?php echo number_format($stats['total_enrolled']); ?></div>
                <div class="stat-subtext">Students in classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Capacity</div>
                <div class="stat-value"><?php echo number_format($stats['total_capacity']); ?></div>
                <div class="stat-subtext">Maximum slots</div>
            </div>
            <div class="stat-card full">
                <div class="stat-label">Full Classes</div>
                <div class="stat-value"><?php echo number_format($stats['full_classes']); ?></div>
                <div class="stat-subtext">At capacity</div>
            </div>
            <div class="stat-card active">
                <div class="stat-label">Active Classes</div>
                <div class="stat-value"><?php echo number_format($stats['active_classes']); ?></div>
                <div class="stat-subtext">Currently active</div>
            </div>
        </div>
        
        <div class="action-bar">
            <div class="filter-group">
                <select id="filterSchoolYear" onchange="applyFilters()">
                    <option value="0">All School Years</option>
                    <?php 
                    $schoolYearsResult->data_seek(0);
                    while ($sy = $schoolYearsResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $sy['id']; ?>" <?php echo $filterSchoolYear == $sy['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sy['year_name'] . ' - ' . $sy['semester']); ?>
                            <?php echo $sy['is_active'] ? ' (Active)' : ''; ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="filterCollege" onchange="applyFilters()">
                    <option value="0">All Colleges</option>
                    <?php 
                    $collegesResult->data_seek(0);
                    while ($college = $collegesResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $college['id']; ?>" <?php echo $filterCollege == $college['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($college['college_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="filterTeacher" onchange="applyFilters()">
                    <option value="0">All Teachers</option>
                    <?php 
                    $teachersResult->data_seek(0);
                    while ($teacher = $teachersResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $teacher['id']; ?>" <?php echo $filterTeacher == $teacher['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']); ?>
                            (<?php echo htmlspecialchars($teacher['college_code'] ?? 'N/A'); ?>)
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="filterSubject" onchange="applyFilters()">
                    <option value="0">All Subjects</option>
                    <?php 
                    $subjectsResult->data_seek(0);
                    while ($subject = $subjectsResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $subject['id']; ?>" <?php echo $filterSubject == $subject['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($subject['subject_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <button class="btn btn-sm btn-warning" onclick="resetFilters()">Reset</button>
            </div>
            
            <button class="btn btn-success" onclick="openAddModal()">+ Create Class Section</button>
        </div>
        
        <div class="table-container">
            <div class="table-header">
                <h3>Class Sections List</h3>
                <span style="color: #7f8c8d; font-size: 14px;">Total: <?php echo $classesResult->num_rows; ?> classes</span>
            </div>
            
            <?php if ($classesResult->num_rows > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>Section Name</th>
                        <th>Subject</th>
                        <th>Teacher</th>
                        <th>Schedule</th>
                        <th>Capacity</th>
                        <th>Details</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($class = $classesResult->fetch_assoc()): 
                        $utilization = $class['max_students'] > 0 ? ($class['capacity_enrolled'] / $class['max_students']) * 100 : 0;
                        $capacityClass = $utilization >= 90 ? 'danger' : ($utilization >= 75 ? 'warning' : '');
                    ?>
                    <tr>
                        <td>
                            <strong style="font-size: 15px;"><?php echo htmlspecialchars($class['section_name']); ?></strong><br>
                            <?php if ($class['course_section_code']): ?>
                                <span class="badge badge-info"><?php echo htmlspecialchars($class['course_section_code']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($class['subject_code']); ?></strong><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($class['subject_name']); ?></small><br>
                            <span class="badge badge-purple"><?php echo $class['units']; ?> units</span>
                            <span class="badge badge-warning"><?php echo ucfirst($class['class_type']); ?></span>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($class['teacher_name']); ?></strong><br>
                            <span class="badge badge-primary"><?php echo ucfirst($class['teacher_role']); ?></span><br>
                            <?php if ($class['college_code']): ?>
                                <small style="color: #7f8c8d;"><?php echo htmlspecialchars($class['college_code']); ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="schedule-info">
                            <strong><?php echo htmlspecialchars($class['schedule_day']); ?></strong><br>
                            <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                            <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?><br>
                            <small>Room: <?php echo htmlspecialchars($class['room']); ?></small>
                        </td>
                        <td>
                            <div class="capacity-indicator">
                                <strong style="font-size: 13px;"><?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?></strong>
                            </div>
                            <div class="capacity-bar">
                                <div class="capacity-fill <?php echo $capacityClass; ?>" style="width: <?php echo $utilization; ?>%"></div>
                            </div>
                            <small style="color: #7f8c8d;"><?php echo number_format($utilization, 0); ?>%</small>
                        </td>
                        <td>
                            <?php if ($class['year_level']): ?>
                                <span class="badge badge-info">Year <?php echo $class['year_level']; ?></span>
                            <?php endif; ?>
                            <?php if ($class['semester']): ?>
                                <span class="badge badge-info">Sem <?php echo $class['semester']; ?></span>
                            <?php endif; ?>
                            <br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($class['year_name'] . ' - ' . $class['school_semester']); ?></small>
                        </td>
                        <td>
                            <?php if ($class['is_active']): ?>
                                <span class="badge badge-success">Active</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-primary" onclick='openEditModal(<?php echo json_encode($class); ?>)'>Edit</button>
                            <button class="btn btn-sm btn-warning" onclick="toggleStatus(<?php echo $class['id']; ?>)">
                                <?php echo $class['is_active'] ? 'Deactivate' : 'Activate'; ?>
                            </button>
                            <button class="btn btn-sm btn-danger" onclick="deleteClass(<?php echo $class['id']; ?>)">Delete</button>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">🏫</div>
                <div class="empty-state-text">No class sections found</div>
                <p>Create class sections to assign subjects to teachers and students</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add/Edit Modal -->
    <div id="classModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="modalTitle">Create Class Section</h3>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="classForm">
                    <input type="hidden" id="classId" name="id">
                    <input type="hidden" id="formAction" name="action" value="add">
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>School Year *</label>
                            <select id="schoolYearId" name="school_year_id" required>
                                <option value="">Select School Year</option>
                                <?php 
                                $schoolYearsResult->data_seek(0);
                                while ($sy = $schoolYearsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $sy['id']; ?>" <?php echo ($activeSchoolYear && $sy['id'] == $activeSchoolYear['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($sy['year_name'] . ' - ' . $sy['semester']); ?>
                                        <?php echo $sy['is_active'] ? ' (Active)' : ''; ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Section Name *</label>
                            <input type="text" id="sectionName" name="section_name" required placeholder="e.g., DSA-1A, CS101-1B">
                        </div>
                    </div>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Subject *</label>
                            <select id="subjectId" name="subject_id" required>
                                <option value="">Select Subject</option>
                                <?php 
                                $subjectsResult->data_seek(0);
                                while ($subject = $subjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subject['id']; ?>">
                                        <?php echo htmlspecialchars($subject['subject_code'] . ' - ' . $subject['subject_name'] . ' (' . $subject['units'] . ' units)'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Class Type *</label>
                            <select id="classType" name="class_type" required>
                                <option value="lecture">Lecture</option>
                                <option value="laboratory">Laboratory</option>
                                <option value="lecture_lab">Lecture + Lab</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>College</label>
                            <select id="collegeId" name="college_id" onchange="loadTeachersByCollege()">
                                <option value="">None</option>
                                <?php 
                                $collegesResult->data_seek(0);
                                while ($college = $collegesResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Teacher *</label>
                            <select id="teacherId" name="teacher_id" required>
                                <option value="">Select Teacher</option>
                                <?php 
                                $teachersResult->data_seek(0);
                                while ($teacher = $teachersResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $teacher['id']; ?>">
                                        <?php echo htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name'] . ' (' . ucfirst($teacher['role']) . ')'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-grid-3">
                        <div class="form-group">
                            <label>Year Level</label>
                            <select id="yearLevel" name="year_level" onchange="loadCourseSections()">
                                <option value="">None</option>
                                <option value="1">1st Year</option>
                                <option value="2">2nd Year</option>
                                <option value="3">3rd Year</option>
                                <option value="4">4th Year</option>
                                <option value="5">5th Year</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Semester</label>
                            <select id="semester" name="semester">
                                <option value="">None</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Max Students *</label>
                            <input type="number" id="maxStudents" name="max_students" required min="1" max="100" value="40">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Course Section (Optional)</label>
                        <select id="courseSectionId" name="course_section_id">
                            <option value="">None - Open to all</option>
                        </select>
                        <small>Link this class to a specific course section</small>
                    </div>
                    
                    <div class="form-grid-3">
                        <div class="form-group">
                            <label>Room *</label>
                            <input type="text" id="room" name="room" required placeholder="e.g., Room 301">
                        </div>
                        
                        <div class="form-group">
                            <label>Schedule Day *</label>
                            <select id="scheduleDay" name="schedule_day" required>
                                <option value="">Select Day</option>
                                <option value="Monday">Monday</option>
                                <option value="Tuesday">Tuesday</option>
                                <option value="Wednesday">Wednesday</option>
                                <option value="Thursday">Thursday</option>
                                <option value="Friday">Friday</option>
                                <option value="Saturday">Saturday</option>
                                <option value="MWF">MWF</option>
                                <option value="TTH">TTH</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Time Start *</label>
                            <input type="time" id="scheduleTimeStart" name="schedule_time_start" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Time End *</label>
                        <input type="time" id="scheduleTimeEnd" name="schedule_time_end" required>
                    </div>
                    
                    <div style="background: #fff3cd; padding: 15px; border-radius: 5px; margin-top: 15px;">
                        <small style="color: #856404;">
                            <strong>⚠️ Note:</strong> The system will check for schedule conflicts with the selected teacher's existing classes.
                        </small>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" onclick="closeModal()">Cancel</button>
                <button type="button" class="btn btn-success" onclick="submitForm()">Save Class Section</button>
            </div>
        </div>
    </div>
    
    <script>
        function openAddModal() {
            document.getElementById('modalTitle').textContent = 'Create Class Section';
            document.getElementById('classForm').reset();
            document.getElementById('formAction').value = 'add';
            document.getElementById('classId').value = '';
            document.getElementById('subjectId').disabled = false;
            document.getElementById('collegeId').disabled = false;
            document.getElementById('schoolYearId').disabled = false;
            
            <?php if ($activeSchoolYear): ?>
            document.getElementById('schoolYearId').value = <?php echo $activeSchoolYear['id']; ?>;
            <?php endif; ?>
            
            document.getElementById('classModal').style.display = 'block';
        }
        
        function openEditModal(data) {
            document.getElementById('modalTitle').textContent = 'Edit Class Section';
            document.getElementById('formAction').value = 'update';
            document.getElementById('classId').value = data.id;
            document.getElementById('sectionName').value = data.section_name;
            document.getElementById('teacherId').value = data.teacher_id;
            document.getElementById('room').value = data.room;
            document.getElementById('scheduleDay').value = data.schedule_day;
            document.getElementById('scheduleTimeStart').value = data.schedule_time_start;
            document.getElementById('scheduleTimeEnd').value = data.schedule_time_end;
            document.getElementById('maxStudents').value = data.max_students;
            
            // Disable fields that shouldn't be changed
            document.getElementById('subjectId').disabled = true;
            document.getElementById('collegeId').disabled = true;
            document.getElementById('schoolYearId').disabled = true;
            
            document.getElementById('classModal').style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('classModal').style.display = 'none';
            document.getElementById('subjectId').disabled = false;
            document.getElementById('collegeId').disabled = false;
            document.getElementById('schoolYearId').disabled = false;
        }
        
        function submitForm() {
            const form = document.getElementById('classForm');
            const formData = new FormData(form);
            
            // Validate
            const requiredFields = ['section_name', 'subject_id', 'teacher_id', 'school_year_id', 
                                   'room', 'schedule_day', 'schedule_time_start', 'schedule_time_end', 'max_students'];
            
            for (let field of requiredFields) {
                if (!formData.get(field)) {
                    alert('Please fill in all required fields');
                    return;
                }
            }
            
            // Validate time
            const startTime = formData.get('schedule_time_start');
            const endTime = formData.get('schedule_time_end');
            if (startTime >= endTime) {
                alert('End time must be after start time');
                return;
            }
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred. Please try again.');
            });
        }
        
        function toggleStatus(id) {
            if (!confirm('Are you sure you want to change the status of this class?')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'toggle_status');
            formData.append('id', id);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred. Please try again.');
            });
        }
        
        function deleteClass(id) {
            if (!confirm('Are you sure you want to delete this class section? This action cannot be undone.\n\nNote: Classes with enrolled students cannot be deleted.')) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('id', id);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred. Please try again.');
            });
        }
        
        function loadTeachersByCollege() {
            const collegeId = document.getElementById('collegeId').value;
            
            if (!collegeId) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'get_teachers');
            formData.append('college_id', collegeId);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const teacherSelect = document.getElementById('teacherId');
                    teacherSelect.innerHTML = '<option value="">Select Teacher</option>';
                    
                    data.teachers.forEach(teacher => {
                        const option = document.createElement('option');
                        option.value = teacher.id;
                        option.textContent = `${teacher.first_name} ${teacher.last_name} (${teacher.role})`;
                        teacherSelect.appendChild(option);
                    });
                }
            })
            .catch(error => console.error('Error:', error));
        }
        
        function loadCourseSections() {
            const courseId = document.getElementById('courseId')?.value;
            const yearLevel = document.getElementById('yearLevel').value;
            const schoolYearId = document.getElementById('schoolYearId').value;
            
            if (!yearLevel || !schoolYearId) {
                return;
            }
            
            // This would need a course selector in the form
            // For now, we'll leave it empty
        }
        
        function applyFilters() {
            const schoolYear = document.getElementById('filterSchoolYear').value;
            const college = document.getElementById('filterCollege').value;
            const teacher = document.getElementById('filterTeacher').value;
            const subject = document.getElementById('filterSubject').value;
            
            let url = 'manage_classes.php?';
            if (schoolYear > 0) url += 'school_year_id=' + schoolYear + '&';
            if (college > 0) url += 'college_id=' + college + '&';
            if (teacher > 0) url += 'teacher_id=' + teacher + '&';
            if (subject > 0) url += 'subject_id=' + subject;
            
            window.location.href = url;
        } 
        
        function resetFilters() {
            window.location.href = 'manage_classes.php';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('classModal');
            if (event.target == modal) {
                closeModal();
            }
        }
    </script>
</body>
</html>