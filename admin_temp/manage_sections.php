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
                $courseId = intval($_POST['course_id']);
                $collegeId = intval($_POST['college_id']);
                $sectionCode = trim($_POST['section_code']);
                $sectionName = trim($_POST['section_name']);
                $yearLevel = intval($_POST['year_level']);
                $maxStudents = intval($_POST['max_students']);
                $schoolYearId = intval($_POST['school_year_id']);
                
                // Validate section code format
                if (empty($sectionCode)) {
                    throw new Exception("Section code is required");
                }
                
                // Check for duplicate section code in same school year
                $checkQuery = "SELECT id FROM course_sections 
                              WHERE section_code = ? AND school_year_id = ?";
                $checkStmt = $conn->prepare($checkQuery);
                $checkStmt->bind_param("si", $sectionCode, $schoolYearId);
                $checkStmt->execute();
                if ($checkStmt->get_result()->num_rows > 0) {
                    throw new Exception("Section code already exists for this school year");
                }
                
                $insertQuery = "INSERT INTO course_sections 
                               (course_id, college_id, section_code, section_name, year_level, 
                                max_students, school_year_id, is_active) 
                               VALUES (?, ?, ?, ?, ?, ?, ?, 1)";
                $stmt = $conn->prepare($insertQuery);
                $stmt->bind_param("iissiii", $courseId, $collegeId, $sectionCode, $sectionName, 
                                 $yearLevel, $maxStudents, $schoolYearId);
                
                if ($stmt->execute()) {
                    logAction("Created Course Section", "course_sections", $stmt->insert_id, null, 
                             json_encode(['section_code' => $sectionCode]));
                    echo json_encode(['success' => true, 'message' => 'Course section created successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'update':
                $id = intval($_POST['id']);
                $sectionName = trim($_POST['section_name']);
                $yearLevel = intval($_POST['year_level']);
                $maxStudents = intval($_POST['max_students']);
                
                // Get old data for audit
                $oldQuery = "SELECT * FROM course_sections WHERE id = ?";
                $oldStmt = $conn->prepare($oldQuery);
                $oldStmt->bind_param("i", $id);
                $oldStmt->execute();
                $oldData = $oldStmt->get_result()->fetch_assoc();
                
                $updateQuery = "UPDATE course_sections 
                               SET section_name = ?, year_level = ?, max_students = ? 
                               WHERE id = ?";
                $stmt = $conn->prepare($updateQuery);
                $stmt->bind_param("siii", $sectionName, $yearLevel, $maxStudents, $id);
                
                if ($stmt->execute()) {
                    logAction("Updated Course Section", "course_sections", $id, 
                             json_encode($oldData), 
                             json_encode(['section_name' => $sectionName, 'year_level' => $yearLevel, 
                                         'max_students' => $maxStudents]));
                    echo json_encode(['success' => true, 'message' => 'Course section updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'delete':
                $id = intval($_POST['id']);
                
                // Check if section has enrolled students
                $checkQuery = "SELECT COUNT(*) as student_count 
                              FROM users 
                              WHERE course_section = (SELECT section_code FROM course_sections WHERE id = ?)";
                $checkStmt = $conn->prepare($checkQuery);
                $checkStmt->bind_param("i", $id);
                $checkStmt->execute();
                $result = $checkStmt->get_result()->fetch_assoc();
                
                if ($result['student_count'] > 0) {
                    throw new Exception("Cannot delete section with enrolled students. Please reassign students first.");
                }
                
                $deleteQuery = "DELETE FROM course_sections WHERE id = ?";
                $stmt = $conn->prepare($deleteQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Deleted Course Section", "course_sections", $id);
                    echo json_encode(['success' => true, 'message' => 'Course section deleted successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'toggle_status':
                $id = intval($_POST['id']);
                
                $toggleQuery = "UPDATE course_sections SET is_active = NOT is_active WHERE id = ?";
                $stmt = $conn->prepare($toggleQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Toggled Course Section Status", "course_sections", $id);
                    echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'assign_students':
                $sectionId = intval($_POST['section_id']);
                $studentIds = json_decode($_POST['student_ids'], true);
                
                if (empty($studentIds)) {
                    throw new Exception("No students selected");
                }
                
                // Get section details
                $sectionQuery = "SELECT section_code, max_students, current_enrolled 
                                FROM course_sections WHERE id = ?";
                $sectionStmt = $conn->prepare($sectionQuery);
                $sectionStmt->bind_param("i", $sectionId);
                $sectionStmt->execute();
                $section = $sectionStmt->get_result()->fetch_assoc();
                
                // Check capacity
                $newTotal = $section['current_enrolled'] + count($studentIds);
                if ($newTotal > $section['max_students']) {
                    throw new Exception("Section capacity exceeded. Available slots: " . 
                                      ($section['max_students'] - $section['current_enrolled']));
                }
                
                $conn->begin_transaction();
                
                try {
                    foreach ($studentIds as $studentId) {
                        // Update student's course_section
                        $updateQuery = "UPDATE users SET course_section = ? WHERE id = ?";
                        $updateStmt = $conn->prepare($updateQuery);
                        $updateStmt->bind_param("si", $section['section_code'], $studentId);
                        $updateStmt->execute();
                        
                        // Update academic status
                        $statusQuery = "UPDATE student_academic_status 
                                       SET course_section = ? 
                                       WHERE student_id = ?";
                        $statusStmt = $conn->prepare($statusQuery);
                        $statusStmt->bind_param("si", $section['section_code'], $studentId);
                        $statusStmt->execute();
                    }
                    
                    // Update section enrollment count
                    $updateCountQuery = "UPDATE course_sections 
                                        SET current_enrolled = current_enrolled + ? 
                                        WHERE id = ?";
                    $countStmt = $conn->prepare($updateCountQuery);
                    $count = count($studentIds);
                    $countStmt->bind_param("ii", $count, $sectionId);
                    $countStmt->execute();
                    
                    $conn->commit();
                    logAction("Assigned Students to Section", "course_sections", $sectionId, null, 
                             json_encode(['student_count' => count($studentIds)]));
                    echo json_encode(['success' => true, 'message' => count($studentIds) . ' student(s) assigned successfully']);
                } catch (Exception $e) {
                    $conn->rollback();
                    throw $e;
                }
                break;
                
            case 'get_unassigned_students':
                $courseId = intval($_POST['course_id']);
                $yearLevel = intval($_POST['year_level']);
                
                $query = "SELECT u.id, u.student_number, u.first_name, u.last_name, u.email
                         FROM users u
                         LEFT JOIN student_academic_status sas ON u.id = sas.student_id
                         WHERE u.role = 'student' 
                         AND u.course_id = ?
                         AND u.year_level = ?
                         AND (u.course_section IS NULL OR u.course_section = '')
                         AND u.is_active = 1
                         ORDER BY u.last_name, u.first_name";
                
                $stmt = $conn->prepare($query);
                $stmt->bind_param("ii", $courseId, $yearLevel);
                $stmt->execute();
                $result = $stmt->get_result();
                
                $students = [];
                while ($row = $result->fetch_assoc()) {
                    $students[] = $row;
                }
                
                echo json_encode(['success' => true, 'students' => $students]);
                break;
                
            default:
                throw new Exception("Invalid action");
        }
    } catch (Exception $e) {
        if (isset($conn) && $conn->errno) {
            $conn->rollback();
        }
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit();
}

// Get filter parameters
$filterCollege = isset($_GET['college_id']) ? intval($_GET['college_id']) : 0;
$filterCourse = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$filterYear = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$filterSchoolYear = isset($_GET['school_year_id']) ? intval($_GET['school_year_id']) : ($activeSchoolYear['id'] ?? 0);

// Build query for sections
$query = "SELECT 
    cs.id,
    cs.course_id,
    cs.college_id,
    cs.section_code,
    cs.section_name,
    cs.year_level,
    cs.max_students,
    cs.current_enrolled,
    cs.school_year_id,
    cs.is_active,
    cs.created_at,
    co.course_code,
    co.course_name,
    col.college_code,
    col.college_name,
    sy.year_name,
    sy.semester
FROM course_sections cs
INNER JOIN courses co ON cs.course_id = co.id
INNER JOIN colleges col ON cs.college_id = col.id
INNER JOIN school_years sy ON cs.school_year_id = sy.id
WHERE 1=1";

$params = [];
$types = "";

if ($filterCollege > 0) {
    $query .= " AND cs.college_id = ?";
    $params[] = $filterCollege;
    $types .= "i";
}

if ($filterCourse > 0) {
    $query .= " AND cs.course_id = ?";
    $params[] = $filterCourse;
    $types .= "i";
}

if ($filterYear > 0) {
    $query .= " AND cs.year_level = ?";
    $params[] = $filterYear;
    $types .= "i";
}

if ($filterSchoolYear > 0) {
    $query .= " AND cs.school_year_id = ?";
    $params[] = $filterSchoolYear;
    $types .= "i";
}

$query .= " ORDER BY col.college_code, co.course_code, cs.year_level, cs.section_code";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$sectionsResult = $stmt->get_result();

// Get colleges for filter
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_code";
$collegesResult = $conn->query($collegesQuery);

// Get courses for filter
$coursesQuery = "SELECT id, course_code, course_name, college_id FROM courses WHERE is_active = 1 ORDER BY course_code";
$coursesResult = $conn->query($coursesQuery);

// Get school years for filter
$schoolYearsQuery = "SELECT id, year_name, semester, is_active FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $conn->query($schoolYearsQuery);

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total_sections,
    SUM(current_enrolled) as total_students,
    SUM(max_students) as total_capacity,
    COUNT(CASE WHEN current_enrolled >= max_students THEN 1 END) as full_sections,
    COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_sections
FROM course_sections";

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
    <title>Manage Course Sections - Admin Portal</title>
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
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.capacity { border-left-color: #16a085; }
        .stat-card.full { border-left-color: #e74c3c; }
        .stat-card.active { border-left-color: #27ae60; }
        .stat-label { font-size: 12px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 8px; font-weight: 600; }
        .stat-value { font-size: 28px; font-weight: bold; color: #2c3e50; }
        .stat-subtext { font-size: 12px; color: #95a5a6; margin-top: 5px; }
        
        .action-bar { background: white; padding: 20px; border-radius: 10px; margin-bottom: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        .filter-group { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .filter-group select { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-info { background-color: #16a085; color: white; }
        .btn-info:hover { background-color: #138d75; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { background: white; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow: hidden; }
        .table-header { padding: 20px; border-bottom: 2px solid #ecf0f1; display: flex; justify-content: space-between; align-items: center; }
        .table-header h3 { color: #2c3e50; font-size: 18px; }
        
        table { width: 100%; border-collapse: collapse; }
        thead { background: #f8f9fa; }
        th { padding: 15px; text-align: left; font-weight: 600; color: #2c3e50; font-size: 13px; text-transform: uppercase; border-bottom: 2px solid #dee2e6; }
        td { padding: 15px; border-bottom: 1px solid #ecf0f1; }
        tbody tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-danger { background: #f8d7da; color: #721c24; }
        .badge-warning { background: #fff3cd; color: #856404; }
        .badge-info { background: #d1ecf1; color: #0c5460; }
        .badge-primary { background: #cce5ff; color: #004085; }
        
        .capacity-bar { width: 100%; height: 8px; background: #ecf0f1; border-radius: 4px; overflow: hidden; margin-top: 5px; }
        .capacity-fill { height: 100%; background: #27ae60; transition: width 0.3s; }
        .capacity-fill.warning { background: #f39c12; }
        .capacity-fill.danger { background: #e74c3c; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: white; margin: 3% auto; padding: 0; border-radius: 10px; width: 90%; max-width: 700px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); max-height: 90vh; overflow-y: auto; }
        .modal-header { padding: 20px; border-bottom: 1px solid #dee2e6; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h3 { color: #2c3e50; margin: 0; }
        .modal-body { padding: 20px; }
        .modal-footer { padding: 15px 20px; border-top: 1px solid #dee2e6; display: flex; justify-content: flex-end; gap: 10px; }
        .close { color: #aaa; font-size: 28px; font-weight: bold; cursor: pointer; }
        .close:hover { color: #000; }
        
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 5px; color: #2c3e50; font-weight: 600; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group small { color: #7f8c8d; font-size: 12px; }
        
        .student-list { max-height: 300px; overflow-y: auto; border: 1px solid #dee2e6; border-radius: 5px; padding: 10px; }
        .student-item { padding: 10px; border-bottom: 1px solid #ecf0f1; display: flex; align-items: center; gap: 10px; }
        .student-item:last-child { border-bottom: none; }
        .student-item:hover { background: #f8f9fa; }
        .student-item input[type="checkbox"] { width: auto; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-info { background: #d1ecf1; color: #0c5460; border: 1px solid #bee5eb; }
        
        @media (max-width: 768px) {
            .container { margin: 15px; }
            .action-bar { flex-direction: column; align-items: stretch; }
            .filter-group { flex-direction: column; }
            .table-container { overflow-x: auto; }
            table { min-width: 900px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>🔢 Course Sections Management</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">Course Sections Management</div>
            <div class="page-subtitle">Manage student sections for courses (e.g., BSCPE-1, BSCE-2, BSIT-3)</div>
        </div>
        
        <?php if ($activeSchoolYear): ?>
        <div class="alert alert-info">
            <strong>ℹ️ Active School Year:</strong> <?php echo htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']); ?>
        </div>
        <?php endif; ?>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Sections</div>
                <div class="stat-value"><?php echo number_format($stats['total_sections']); ?></div>
                <div class="stat-subtext">All course sections</div>
            </div>
            <div class="stat-card capacity">
                <div class="stat-label">Total Students</div>
                <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                <div class="stat-subtext">Enrolled in sections</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Capacity</div>
                <div class="stat-value"><?php echo number_format($stats['total_capacity']); ?></div>
                <div class="stat-subtext">Maximum slots available</div>
            </div>
            <div class="stat-card full">
                <div class="stat-label">Full Sections</div>
                <div class="stat-value"><?php echo number_format($stats['full_sections']); ?></div>
                <div class="stat-subtext">At capacity</div>
            </div>
            <div class="stat-card active">
                <div class="stat-label">Active Sections</div>
                <div class="stat-value"><?php echo number_format($stats['active_sections']); ?></div>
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
                
                <select id="filterCourse" onchange="applyFilters()">
                    <option value="0">All Courses</option>
                    <?php 
                    $coursesResult->data_seek(0);
                    while ($course = $coursesResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $filterCourse == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="filterYear" onchange="applyFilters()">
                    <option value="0">All Years</option>
                    <option value="1" <?php echo $filterYear == 1 ? 'selected' : ''; ?>>1st Year</option>
                    <option value="2" <?php echo $filterYear == 2 ? 'selected' : ''; ?>>2nd Year</option>
                    <option value="3" <?php echo $filterYear == 3 ? 'selected' : ''; ?>>3rd Year</option>
                    <option value="4" <?php echo $filterYear == 4 ? 'selected' : ''; ?>>4th Year</option>
                    <option value="5" <?php echo $filterYear == 5 ? 'selected' : ''; ?>>5th Year</option>
                </select>
                
                <button class="btn btn-sm btn-warning" onclick="resetFilters()">Reset</button>
            </div>
            
            <button class="btn btn-success" onclick="openAddModal()">+ Create Section</button>
        </div>
        
        <div class="table-container">
            <div class="table-header">
                <h3>Course Sections List</h3>
                <span style="color: #7f8c8d; font-size: 14px;">Total: <?php echo $sectionsResult->num_rows; ?> sections</span>
            </div>
            
            <?php if ($sectionsResult->num_rows > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>Section Code</th>
                        <th>Course</th>
                        <th>College</th>
                        <th>Year Level</th>
                        <th>Capacity</th>
                        <th>School Year</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($section = $sectionsResult->fetch_assoc()): 
                        $utilization = $section['max_students'] > 0 ? ($section['current_enrolled'] / $section['max_students']) * 100 : 0;
                        $capacityClass = $utilization >= 90 ? 'danger' : ($utilization >= 75 ? 'warning' : '');
                    ?>
                    <tr>
                        <td>
                            <strong style="font-size: 16px;"><?php echo htmlspecialchars($section['section_code']); ?></strong><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($section['section_name']); ?></small>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($section['course_code']); ?></strong><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($section['course_name']); ?></small>
                        </td>
                        <td>
                            <span class="badge badge-primary"><?php echo htmlspecialchars($section['college_code']); ?></span><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($section['college_name']); ?></small>
                        </td>
                        <td>
                            <span class="badge badge-info">Year <?php echo $section['year_level']; ?></span>
                        </td>
                        <td>
                            <strong><?php echo $section['current_enrolled']; ?> / <?php echo $section['max_students']; ?></strong>
                            <div class="capacity-bar">
                                <div class="capacity-fill <?php echo $capacityClass; ?>" style="width: <?php echo $utilization; ?>%"></div>
                            </div>
                            <small style="color: #7f8c8d;"><?php echo number_format($utilization, 1); ?>% filled</small>
                        </td>
                        <td>
                            <small><?php echo htmlspecialchars($section['year_name']); ?></small><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($section['semester']); ?></small>
                        </td>
                        <td>
                            <?php if ($section['is_active']): ?>
                                <span class="badge badge-success">Active</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-primary" onclick='openEditModal(<?php echo json_encode($section); ?>)'>Edit</button>
                            <button class="btn btn-sm btn-info" onclick="openAssignModal(<?php echo $section['id']; ?>, <?php echo $section['course_id']; ?>, <?php echo $section['year_level']; ?>, '<?php echo htmlspecialchars($section['section_code']); ?>')">Assign Students</button>
                            <button class="btn btn-sm btn-warning" onclick="toggleStatus(<?php echo $section['id']; ?>)">
                                <?php echo $section['is_active'] ? 'Deactivate' : 'Activate'; ?>
                            </button>
                            <button class="btn btn-sm btn-danger" onclick="deleteSection(<?php echo $section['id']; ?>)">Delete</button>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">🔢</div>
                <div class="empty-state-text">No course sections found</div>
                <p>Create sections to organize students by course and year level</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add/Edit Modal -->
    <div id="sectionModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="modalTitle">Create Course Section</h3>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="sectionForm">
                    <input type="hidden" id="sectionId" name="id">
                    <input type="hidden" id="formAction" name="action" value="add">
                    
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
                        <label>College *</label>
                        <select id="collegeId" name="college_id" required onchange="loadCoursesByCollege()">
                            <option value="">Select College</option>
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
                        <label>Course *</label>
                        <select id="courseId" name="course_id" required>
                            <option value="">Select Course</option>
                            <?php 
                            $coursesResult->data_seek(0);
                            while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $course['id']; ?>" data-college="<?php echo $course['college_id']; ?>">
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                        <div class="form-group">
                            <label>Section Code *</label>
                            <input type="text" id="sectionCode" name="section_code" required placeholder="e.g., BSCPE-1">
                            <small>Format: COURSE_CODE-NUMBER (e.g., BSCPE-1)</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Year Level *</label>
                            <select id="yearLevel" name="year_level" required>
                                <option value="">Select Year</option>
                                <option value="1">1st Year</option>
                                <option value="2">2nd Year</option>
                                <option value="3">3rd Year</option>
                                <option value="4">4th Year</option>
                                <option value="5">5th Year</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Section Name</label>
                        <input type="text" id="sectionName" name="section_name" placeholder="e.g., BSCPE Year 1 Section 1">
                        <small>Descriptive name for the section</small>
                    </div>
                    
                    <div class="form-group">
                        <label>Maximum Students *</label>
                        <input type="number" id="maxStudents" name="max_students" required min="1" max="100" value="45">
                        <small>Default: 45 students per section</small>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" onclick="closeModal()">Cancel</button>
                <button type="button" class="btn btn-success" onclick="submitForm()">Save Section</button>
            </div>
        </div>
    </div>
    
    <!-- Assign Students Modal -->
    <div id="assignModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>Assign Students to Section</h3>
                <span class="close" onclick="closeAssignModal()">&times;</span>
            </div>
            <div class="modal-body">
                <input type="hidden" id="assignSectionId">
                <div id="assignSectionInfo" style="background: #f8f9fa; padding: 15px; border-radius: 5px; margin-bottom: 15px;"></div>
                
                <div class="form-group">
                    <label>Unassigned Students</label>
                    <div id="studentsList" class="student-list">
                        <div style="text-align: center; padding: 20px; color: #7f8c8d;">
                            Loading students...
                        </div>
                    </div>
                </div>
                
                <div style="background: #fff3cd; padding: 10px; border-radius: 5px; margin-top: 15px;">
                    <small style="color: #856404;">
                        <strong>Note:</strong> Only students without assigned sections will appear here.
                    </small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" onclick="closeAssignModal()">Cancel</button>
                <button type="button" class="btn btn-success" onclick="submitAssignment()">Assign Selected Students</button>
            </div>
        </div>
    </div>
    
    <script>
        function openAddModal() {
            document.getElementById('modalTitle').textContent = 'Create Course Section';
            document.getElementById('sectionForm').reset();
            document.getElementById('formAction').value = 'add';
            document.getElementById('sectionId').value = '';
            document.getElementById('sectionCode').disabled = false;
            document.getElementById('courseId').disabled = false;
            document.getElementById('collegeId').disabled = false;
            document.getElementById('yearLevel').disabled = false;
            document.getElementById('schoolYearId').disabled = false;
            
            // Set default school year to active
            <?php if ($activeSchoolYear): ?>
            document.getElementById('schoolYearId').value = <?php echo $activeSchoolYear['id']; ?>;
            <?php endif; ?>
            
            document.getElementById('sectionModal').style.display = 'block';
        }
        
        function openEditModal(data) {
            document.getElementById('modalTitle').textContent = 'Edit Course Section';
            document.getElementById('formAction').value = 'update';
            document.getElementById('sectionId').value = data.id;
            document.getElementById('schoolYearId').value = data.school_year_id;
            document.getElementById('schoolYearId').disabled = true;
            document.getElementById('collegeId').value = data.college_id;
            document.getElementById('collegeId').disabled = true;
            document.getElementById('courseId').value = data.course_id;
            document.getElementById('courseId').disabled = true;
            document.getElementById('sectionCode').value = data.section_code;
            document.getElementById('sectionCode').disabled = true;
            document.getElementById('sectionName').value = data.section_name;
            document.getElementById('yearLevel').value = data.year_level;
            document.getElementById('maxStudents').value = data.max_students;
            document.getElementById('sectionModal').style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('sectionModal').style.display = 'none';
            document.getElementById('sectionCode').disabled = false;
            document.getElementById('courseId').disabled = false;
            document.getElementById('collegeId').disabled = false;
            document.getElementById('yearLevel').disabled = false;
            document.getElementById('schoolYearId').disabled = false;
        }
        
        function submitForm() {
            const form = document.getElementById('sectionForm');
            const formData = new FormData(form);
            
            // Validate required fields
            if (!formData.get('school_year_id') || !formData.get('college_id') || 
                !formData.get('course_id') || !formData.get('section_code') || 
                !formData.get('year_level') || !formData.get('max_students')) {
                alert('Please fill in all required fields');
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
            if (!confirm('Are you sure you want to change the status of this section?')) {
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
        
        function deleteSection(id) {
            if (!confirm('Are you sure you want to delete this section? This action cannot be undone.\n\nNote: Sections with enrolled students cannot be deleted.')) {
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
        
        function openAssignModal(sectionId, courseId, yearLevel, sectionCode) {
            document.getElementById('assignSectionId').value = sectionId;
            document.getElementById('assignSectionInfo').innerHTML = 
                '<strong>Section:</strong> ' + sectionCode + '<br>' +
                '<strong>Target:</strong> ' + yearLevel + ' Year Students';
            
            // Load unassigned students
            const formData = new FormData();
            formData.append('action', 'get_unassigned_students');
            formData.append('course_id', courseId);
            formData.append('year_level', yearLevel);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    displayStudents(data.students);
                } else {
                    document.getElementById('studentsList').innerHTML = 
                        '<div style="text-align: center; padding: 20px; color: #e74c3c;">Error loading students</div>';
                }
            })
            .catch(error => {
                console.error('Error:', error);
                document.getElementById('studentsList').innerHTML = 
                    '<div style="text-align: center; padding: 20px; color: #e74c3c;">Error loading students</div>';
            });
            
            document.getElementById('assignModal').style.display = 'block';
        }
        
        function displayStudents(students) {
            const container = document.getElementById('studentsList');
            
            if (students.length === 0) {
                container.innerHTML = 
                    '<div style="text-align: center; padding: 20px; color: #7f8c8d;">' +
                    'No unassigned students found for this course and year level' +
                    '</div>';
                return;
            }
            
            let html = '';
            students.forEach(student => {
                html += `
                    <div class="student-item">
                        <input type="checkbox" class="student-checkbox" value="${student.id}" id="student_${student.id}">
                        <label for="student_${student.id}" style="cursor: pointer; flex: 1; margin: 0;">
                            <strong>${student.student_number}</strong> - ${student.first_name} ${student.last_name}<br>
                            <small style="color: #7f8c8d;">${student.email}</small>
                        </label>
                    </div>
                `;
            });
            
            container.innerHTML = html;
        }
        
        function closeAssignModal() {
            document.getElementById('assignModal').style.display = 'none';
        }
        
        function submitAssignment() {
            const sectionId = document.getElementById('assignSectionId').value;
            const checkboxes = document.querySelectorAll('.student-checkbox:checked');
            
            if (checkboxes.length === 0) {
                alert('Please select at least one student');
                return;
            }
            
            const studentIds = Array.from(checkboxes).map(cb => cb.value);
            
            if (!confirm(`Assign ${studentIds.length} student(s) to this section?`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'assign_students');
            formData.append('section_id', sectionId);
            formData.append('student_ids', JSON.stringify(studentIds));
            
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
        
        function loadCoursesByCollege() {
            const collegeId = document.getElementById('collegeId').value;
            const courseSelect = document.getElementById('courseId');
            
            // Show all options
            Array.from(courseSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                } else {
                    const optionCollege = option.getAttribute('data-college');
                    option.style.display = (collegeId === '' || optionCollege === collegeId) ? 'block' : 'none';
                }
            });
            
            // Reset selection
            courseSelect.value = '';
        }
        
        function applyFilters() {
            const schoolYear = document.getElementById('filterSchoolYear').value;
            const college = document.getElementById('filterCollege').value;
            const course = document.getElementById('filterCourse').value;
            const year = document.getElementById('filterYear').value;
            
            let url = 'manage_sections.php?';
            if (schoolYear > 0) url += 'school_year_id=' + schoolYear + '&';
            if (college > 0) url += 'college_id=' + college + '&';
            if (course > 0) url += 'course_id=' + course + '&';
            if (year > 0) url += 'year_level=' + year;
            
            window.location.href = url;
        }
        
        function resetFilters() {
            window.location.href = 'manage_sections.php';
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const sectionModal = document.getElementById('sectionModal');
            const assignModal = document.getElementById('assignModal');
            
            if (event.target == sectionModal) {
                closeModal();
            }
            if (event.target == assignModal) {
                closeAssignModal();
            }
        }
    </script>
</body>
</html>