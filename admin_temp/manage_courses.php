<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Handle form submissions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'add') {
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : 'NULL';
        $courseCode = strtoupper($conn->real_escape_string($_POST['course_code']));
        $courseName = $conn->real_escape_string($_POST['course_name']);
        $description = $conn->real_escape_string($_POST['description']);
        $department = $conn->real_escape_string($_POST['department']);
        $programDuration = intval($_POST['program_duration']);
        $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : 'NULL';
        $isGraduate = isset($_POST['is_graduate_program']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate course code
        $checkQuery = "SELECT id FROM courses WHERE course_code = '$courseCode'";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "Course code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $insertQuery = "INSERT INTO courses (college_id, course_code, course_name, description, department, 
                            program_duration, total_units, is_graduate_program, is_active) 
                            VALUES ($collegeId, '$courseCode', '$courseName', '$description', '$department', 
                            $programDuration, $totalUnits, $isGraduate, $isActive)";
            
            if ($conn->query($insertQuery)) {
                // Update college's total_departments count
                if ($collegeId !== 'NULL') {
                    $conn->query("UPDATE colleges SET total_departments = total_departments + 1 WHERE id = $collegeId");
                }
                
                logAction('Created Course', 'courses', $conn->insert_id, null, json_encode([
                    'course_code' => $courseCode,
                    'course_name' => $courseName
                ]));
                $message = "Course added successfully!";
                $messageType = "success";
            } else {
                $message = "Error adding course: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'edit') {
        $id = intval($_POST['id']);
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : 'NULL';
        $courseCode = strtoupper($conn->real_escape_string($_POST['course_code']));
        $courseName = $conn->real_escape_string($_POST['course_name']);
        $description = $conn->real_escape_string($_POST['description']);
        $department = $conn->real_escape_string($_POST['department']);
        $programDuration = intval($_POST['program_duration']);
        $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : 'NULL';
        $isGraduate = isset($_POST['is_graduate_program']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate course code (excluding current record)
        $checkQuery = "SELECT id FROM courses WHERE course_code = '$courseCode' AND id != $id";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "Course code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $updateQuery = "UPDATE courses 
                            SET college_id = $collegeId, 
                                course_code = '$courseCode', 
                                course_name = '$courseName', 
                                description = '$description', 
                                department = '$department', 
                                program_duration = $programDuration, 
                                total_units = $totalUnits, 
                                is_graduate_program = $isGraduate, 
                                is_active = $isActive 
                            WHERE id = $id";
            
            if ($conn->query($updateQuery)) {
                logAction('Updated Course', 'courses', $id, null, json_encode([
                    'course_code' => $courseCode,
                    'course_name' => $courseName
                ]));
                $message = "Course updated successfully!";
                $messageType = "success";
            } else {
                $message = "Error updating course: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'delete') {
        $id = intval($_POST['id']);
        
        // Check for dependencies
        $checkQuery = "SELECT 
            (SELECT COUNT(*) FROM curriculum WHERE course_id = $id) as curriculum_count,
            (SELECT COUNT(*) FROM users WHERE course_id = $id AND is_active = 1) as student_count,
            (SELECT COUNT(*) FROM course_sections WHERE course_id = $id) as section_count
        ";
        $checkResult = $conn->query($checkQuery);
        $check = $checkResult->fetch_assoc();
        
        if ($check['curriculum_count'] > 0 || $check['student_count'] > 0 || $check['section_count'] > 0) {
            $message = "Cannot delete course with associated curriculum, students, or sections. Please remove all dependencies first.";
            $messageType = "danger";
        } else {
            // Get college_id before deleting
            $courseQuery = "SELECT college_id FROM courses WHERE id = $id";
            $courseResult = $conn->query($courseQuery);
            $course = $courseResult->fetch_assoc();
            
            $deleteQuery = "DELETE FROM courses WHERE id = $id";
            if ($conn->query($deleteQuery)) {
                // Update college's total_departments count
                if ($course['college_id']) {
                    $conn->query("UPDATE colleges SET total_departments = total_departments - 1 WHERE id = " . $course['college_id']);
                }
                
                logAction('Deleted Course', 'courses', $id);
                $message = "Course deleted successfully!";
                $messageType = "success";
            } else {
                $message = "Error deleting course: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'toggle_status') {
        $id = intval($_POST['id']);
        $currentStatus = intval($_POST['current_status']);
        $newStatus = $currentStatus ? 0 : 1;
        
        $updateQuery = "UPDATE courses SET is_active = $newStatus WHERE id = $id";
        
        if ($conn->query($updateQuery)) {
            logAction('Toggled Course Status', 'courses', $id, null, json_encode([
                'new_status' => $newStatus ? 'active' : 'inactive'
            ]));
            $message = "Course status updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating course status: " . $conn->error;
            $messageType = "danger";
        }
    }
}

// Get all courses with statistics
$coursesQuery = "
    SELECT 
        c.*,
        col.college_name,
        col.college_code,
        COUNT(DISTINCT cur.id) as subject_count,
        COUNT(DISTINCT u.id) as student_count,
        COUNT(DISTINCT cs.id) as section_count
    FROM courses c
    LEFT JOIN colleges col ON c.college_id = col.id
    LEFT JOIN curriculum cur ON c.id = cur.course_id AND cur.is_active = 1
    LEFT JOIN users u ON c.id = u.course_id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN course_sections cs ON c.id = cs.course_id AND cs.is_active = 1
    GROUP BY c.id
    ORDER BY c.is_active DESC, col.college_name, c.course_name
";
$coursesResult = $conn->query($coursesQuery);

// Get all colleges for dropdown
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $conn->query($collegesQuery);
$colleges = [];
while ($college = $collegesResult->fetch_assoc()) {
    $colleges[] = $college;
}

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_courses,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_courses,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_courses,
        SUM(CASE WHEN is_graduate_program = 1 THEN 1 ELSE 0 END) as graduate_programs,
        SUM(CASE WHEN is_graduate_program = 0 THEN 1 ELSE 0 END) as undergraduate_programs
    FROM courses
";
$stats = $conn->query($statsQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Courses - <?php echo SITE_NAME; ?></title>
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
        
        .page-header { background: white; padding: 25px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); display: flex; justify-content: space-between; align-items: center; }
        .page-title { font-size: 28px; color: #2c3e50; }
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-info { background-color: #17a2b8; color: white; }
        .btn-info:hover { background-color: #138496; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background-color: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background-color: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-label { font-size: 14px; color: #666; margin-bottom: 8px; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .card { background: white; border-radius: 10px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .card-header { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        
        .form-group { margin-bottom: 20px; }
        .form-label { display: block; font-weight: 600; margin-bottom: 8px; color: #2c3e50; }
        .form-control { width: 100%; padding: 10px 15px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; transition: border-color 0.3s; }
        .form-control:focus { outline: none; border-color: #3498db; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-check { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
        .form-check input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #e0e0e0; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 5px 12px; border-radius: 15px; font-size: 12px; font-weight: 600; display: inline-block; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-danger { background-color: #f8d7da; color: #721c24; }
        .badge-info { background-color: #cff4fc; color: #055160; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        .badge-secondary { background-color: #e9ecef; color: #495057; }
        
        .action-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: white; margin: 30px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 800px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); animation: slideDown 0.3s; }
        @keyframes slideDown { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-header { padding: 20px 25px; background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; }
        .modal-title { font-size: 20px; font-weight: 600; }
        .close { color: white; font-size: 28px; font-weight: bold; cursor: pointer; transition: color 0.3s; }
        .close:hover { color: #ddd; }
        .modal-body { padding: 25px; max-height: 70vh; overflow-y: auto; }
        .modal-footer { padding: 20px 25px; background-color: #f8f9fa; border-radius: 0 0 10px 10px; display: flex; justify-content: flex-end; gap: 10px; }
        
        .search-filter { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; }
        .search-box input { width: 100%; padding: 12px 15px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        .search-box input:focus { outline: none; border-color: #3498db; }
        
        .filter-box { min-width: 200px; }
        .filter-box select { width: 100%; padding: 12px 15px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .detail-row { display: grid; grid-template-columns: 200px 1fr; gap: 15px; padding: 15px; border-bottom: 1px solid #f0f0f0; }
        .detail-label { font-weight: 600; color: #666; }
        .detail-value { color: #2c3e50; }
        
        @media (max-width: 768px) {
            .page-header { flex-direction: column; gap: 15px; align-items: flex-start; }
            .stats-grid { grid-template-columns: 1fr; }
            .form-row { grid-template-columns: 1fr; }
            .search-filter { flex-direction: column; }
            .detail-row { grid-template-columns: 1fr; gap: 5px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Manage Courses</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <strong><?php echo $messageType === 'success' ? '✓' : '✗'; ?></strong>
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>
        
        <div class="page-header">
            <div>
                <div class="page-title">🎓 Course Management</div>
                <p style="color: #666; margin-top: 5px;">Manage degree programs and course offerings</p>
            </div>
            <button class="btn btn-primary" onclick="openAddModal()">
                + Add New Course
            </button>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card" style="border-left-color: #3498db;">
                <div class="stat-label">Total Courses</div>
                <div class="stat-value" style="color: #3498db;"><?php echo $stats['total_courses']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #27ae60;">
                <div class="stat-label">Active Courses</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo $stats['active_courses']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #9b59b6;">
                <div class="stat-label">Undergraduate</div>
                <div class="stat-value" style="color: #9b59b6;"><?php echo $stats['undergraduate_programs']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #e67e22;">
                <div class="stat-label">Graduate</div>
                <div class="stat-value" style="color: #e67e22;"><?php echo $stats['graduate_programs']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #e74c3c;">
                <div class="stat-label">Inactive</div>
                <div class="stat-value" style="color: #e74c3c;"><?php echo $stats['inactive_courses']; ?></div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">Courses List</div>
            
            <div class="search-filter">
                <div class="search-box">
                    <input type="text" id="searchInput" placeholder="🔍 Search by course name or code..." onkeyup="filterTable()">
                </div>
                <div class="filter-box">
                    <select id="collegeFilter" onchange="filterTable()">
                        <option value="">All Colleges</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo htmlspecialchars($college['college_code']); ?>">
                                <?php echo htmlspecialchars($college['college_code']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-box">
                    <select id="typeFilter" onchange="filterTable()">
                        <option value="">All Types</option>
                        <option value="undergraduate">Undergraduate</option>
                        <option value="graduate">Graduate</option>
                    </select>
                </div>
                <div class="filter-box">
                    <select id="statusFilter" onchange="filterTable()">
                        <option value="">All Status</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
            
            <?php if ($coursesResult->num_rows > 0): ?>
                <div class="table-container">
                    <table id="coursesTable">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Course Name</th>
                                <th>College</th>
                                <th>Type</th>
                                <th>Duration</th>
                                <th>Statistics</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $coursesResult->data_seek(0); // Reset result pointer
                            while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <tr data-college="<?php echo htmlspecialchars($course['college_code'] ?? ''); ?>" 
                                    data-type="<?php echo $course['is_graduate_program'] ? 'graduate' : 'undergraduate'; ?>"
                                    data-status="<?php echo $course['is_active'] ? 'active' : 'inactive'; ?>">
                                    <td>
                                        <strong style="color: #3498db; font-size: 15px;">
                                            <?php echo htmlspecialchars($course['course_code']); ?>
                                        </strong>
                                        <?php if ($course['is_graduate_program']): ?>
                                            <span class="badge badge-warning" style="margin-left: 5px;">Graduate</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; margin-bottom: 5px;">
                                            <?php echo htmlspecialchars($course['course_name']); ?>
                                        </div>
                                        <?php if ($course['department']): ?>
                                            <div style="font-size: 12px; color: #666;">
                                                📌 <?php echo htmlspecialchars($course['department']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($course['college_name']): ?>
                                            <div style="font-weight: 600;">
                                                <?php echo htmlspecialchars($course['college_code']); ?>
                                            </div>
                                            <div style="font-size: 12px; color: #666;">
                                                <?php echo htmlspecialchars($course['college_name']); ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge badge-secondary">No College</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($course['is_graduate_program']): ?>
                                            <span class="badge badge-warning">🎓 Graduate</span>
                                        <?php else: ?>
                                            <span class="badge badge-info">📚 Undergraduate</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 13px;">
                                            <div><strong><?php echo $course['program_duration']; ?></strong> years</div>
                                            <?php if ($course['total_units']): ?>
                                                <div style="color: #666;"><?php echo $course['total_units']; ?> units</div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;">
                                            <div>📚 <?php echo $course['subject_count']; ?> Subjects</div>
                                            <div>🔢 <?php echo $course['section_count']; ?> Sections</div>
                                            <div>👥 <?php echo $course['student_count']; ?> Students</div>
                                        </div>
                                    </td>
                                    <td>
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="id" value="<?php echo $course['id']; ?>">
                                            <input type="hidden" name="current_status" value="<?php echo $course['is_active']; ?>">
                                            <button type="submit" class="badge <?php echo $course['is_active'] ? 'badge-success' : 'badge-danger'; ?>" 
                                                    style="border: none; cursor: pointer;"
                                                    onclick="return confirm('Toggle course status?');">
                                                <?php echo $course['is_active'] ? '✓ Active' : '✗ Inactive'; ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-info btn-sm" onclick='viewDetails(<?php echo json_encode($course); ?>)'>
                                                👁️ View
                                            </button>
                                            <button class="btn btn-warning btn-sm" onclick='openEditModal(<?php echo json_encode($course); ?>)'>
                                                ✏️ Edit
                                            </button>
                                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this course? This action cannot be undone.');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $course['id']; ?>">
                                                <button type="submit" class="btn btn-danger btn-sm" 
                                                    <?php echo ($course['subject_count'] > 0 || $course['student_count'] > 0 || $course['section_count'] > 0) ? 
                                                    'disabled title="Cannot delete: has associated data"' : ''; ?>>
                                                    🗑️ Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🎓</div>
                    <h3>No Courses Found</h3>
                    <p>Click "Add New Course" to create your first course</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add Course Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Add New Course</span>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <div class="modal-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Course Code * <small>(e.g., BSCS, BSIT)</small></label>
                            <input type="text" name="course_code" class="form-control" placeholder="Enter course code" required style="text-transform: uppercase;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">College</label>
                            <select name="college_id" class="form-control">
                                <option value="">-- No College --</option>
                                <?php foreach ($colleges as $college): ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Course Name *</label>
                        <input type="text" name="course_name" class="form-control" placeholder="e.g., Bachelor of Science in Computer Science" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Department/Specialization</label>
                        <input type="text" name="department" class="form-control" placeholder="e.g., Computer Science Department">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3" placeholder="Brief description of the course program"></textarea>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Program Duration (Years) *</label>
                            <input type="number" name="program_duration" class="form-control" min="1" max="10" value="4" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Total Units</label>
                            <input type="number" name="total_units" class="form-control" min="0" placeholder="e.g., 180">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_graduate_program">
                            <span>Graduate Program (Master's/Doctorate)</span>
                        </label>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" checked>
                            <span>Active (Accepting Students)</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Add Course</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Course Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Edit Course</span>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" id="editForm">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Course Code * <small>(e.g., BSCS, BSIT)</small></label>
                            <input type="text" name="course_code" id="edit_course_code" class="form-control" required style="text-transform: uppercase;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">College</label>
                            <select name="college_id" id="edit_college_id" class="form-control">
                                <option value="">-- No College --</option>
                                <?php foreach ($colleges as $college): ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Course Name *</label>
                        <input type="text" name="course_name" id="edit_course_name" class="form-control" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Department/Specialization</label>
                        <input type="text" name="department" id="edit_department" class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" id="edit_description" class="form-control" rows="3"></textarea>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Program Duration (Years) *</label>
                            <input type="number" name="program_duration" id="edit_program_duration" class="form-control" min="1" max="10" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Total Units</label>
                            <input type="number" name="total_units" id="edit_total_units" class="form-control" min="0">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_graduate_program" id="edit_is_graduate_program">
                            <span>Graduate Program (Master's/Doctorate)</span>
                        </label>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" id="edit_is_active">
                            <span>Active (Accepting Students)</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-success">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- View Details Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Course Details</span>
                <span class="close" onclick="closeViewModal()">&times;</span>
            </div>
            <div class="modal-body" id="viewModalBody">
                <!-- Content will be populated by JavaScript -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeViewModal()">Close</button>
            </div>
        </div>
    </div>
    
    <script>
        // Modal Functions
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function openEditModal(course) {
            document.getElementById('edit_id').value = course.id;
            document.getElementById('edit_course_code').value = course.course_code;
            document.getElementById('edit_course_name').value = course.course_name;
            document.getElementById('edit_department').value = course.department || '';
            document.getElementById('edit_description').value = course.description || '';
            document.getElementById('edit_program_duration').value = course.program_duration;
            document.getElementById('edit_total_units').value = course.total_units || '';
            document.getElementById('edit_college_id').value = course.college_id || '';
            document.getElementById('edit_is_graduate_program').checked = course.is_graduate_program == 1;
            document.getElementById('edit_is_active').checked = course.is_active == 1;
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function viewDetails(course) {
            const modalBody = document.getElementById('viewModalBody');
            
            const statusBadge = course.is_active == 1 
                ? '<span class="badge badge-success">✓ Active</span>' 
                : '<span class="badge badge-danger">✗ Inactive</span>';
            
            const typeBadge = course.is_graduate_program == 1
                ? '<span class="badge badge-warning">🎓 Graduate Program</span>'
                : '<span class="badge badge-info">📚 Undergraduate Program</span>';
            
            const collegeName = course.college_name 
                ? `${course.college_code} - ${course.college_name}`
                : '<span class="badge badge-secondary">No College Assigned</span>';
            
            modalBody.innerHTML = `
                <div class="detail-row">
                    <div class="detail-label">Course Code:</div>
                    <div class="detail-value"><strong style="font-size: 18px; color: #3498db;">${course.course_code}</strong></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Course Name:</div>
                    <div class="detail-value"><strong>${course.course_name}</strong></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">College:</div>
                    <div class="detail-value">${collegeName}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Department:</div>
                    <div class="detail-value">${course.department || '<em style="color: #999;">Not specified</em>'}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Program Type:</div>
                    <div class="detail-value">${typeBadge}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Program Duration:</div>
                    <div class="detail-value"><strong>${course.program_duration}</strong> years</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Total Units:</div>
                    <div class="detail-value">${course.total_units || '<em style="color: #999;">Not specified</em>'}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Description:</div>
                    <div class="detail-value">${course.description || '<em style="color: #999;">No description provided</em>'}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Status:</div>
                    <div class="detail-value">${statusBadge}</div>
                </div>
                <div class="detail-row" style="border-bottom: none; background: #f8f9fa; margin-top: 20px;">
                    <div class="detail-label">Statistics:</div>
                    <div class="detail-value">
                        <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; margin-top: 10px;">
                            <div style="text-align: center; padding: 15px; background: white; border-radius: 8px;">
                                <div style="font-size: 24px; font-weight: bold; color: #3498db;">${course.subject_count}</div>
                                <div style="font-size: 12px; color: #666;">Subjects</div>
                            </div>
                            <div style="text-align: center; padding: 15px; background: white; border-radius: 8px;">
                                <div style="font-size: 24px; font-weight: bold; color: #27ae60;">${course.section_count}</div>
                                <div style="font-size: 12px; color: #666;">Sections</div>
                            </div>
                            <div style="text-align: center; padding: 15px; background: white; border-radius: 8px;">
                                <div style="font-size: 24px; font-weight: bold; color: #e67e22;">${course.student_count}</div>
                                <div style="font-size: 12px; color: #666;">Students</div>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            document.getElementById('viewModal').style.display = 'block';
        }
        
        function closeViewModal() {
            document.getElementById('viewModal').style.display = 'none';
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            const viewModal = document.getElementById('viewModal');
            
            if (event.target == addModal) {
                closeAddModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
            if (event.target == viewModal) {
                closeViewModal();
            }
        }
        
        // Filter Table Function
        function filterTable() {
            const searchInput = document.getElementById('searchInput').value.toLowerCase();
            const collegeFilter = document.getElementById('collegeFilter').value.toLowerCase();
            const typeFilter = document.getElementById('typeFilter').value.toLowerCase();
            const statusFilter = document.getElementById('statusFilter').value.toLowerCase();
            
            const table = document.getElementById('coursesTable');
            const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            
            let visibleCount = 0;
            
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                const code = row.cells[0].textContent.toLowerCase();
                const name = row.cells[1].textContent.toLowerCase();
                const college = row.getAttribute('data-college').toLowerCase();
                const type = row.getAttribute('data-type').toLowerCase();
                const status = row.getAttribute('data-status').toLowerCase();
                
                const matchesSearch = code.includes(searchInput) || name.includes(searchInput);
                const matchesCollege = collegeFilter === '' || college === collegeFilter;
                const matchesType = typeFilter === '' || type === typeFilter;
                const matchesStatus = statusFilter === '' || status === statusFilter;
                
                if (matchesSearch && matchesCollege && matchesType && matchesStatus) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            }
            
            // Show/hide empty state message
            const tableContainer = document.querySelector('.table-container');
            let emptyMessage = document.getElementById('filterEmptyMessage');
            
            if (visibleCount === 0 && rows.length > 0) {
                if (!emptyMessage) {
                    emptyMessage = document.createElement('div');
                    emptyMessage.id = 'filterEmptyMessage';
                    emptyMessage.className = 'empty-state';
                    emptyMessage.innerHTML = `
                        <div class="empty-state-icon">🔍</div>
                        <h3>No Matching Courses</h3>
                        <p>Try adjusting your search or filters</p>
                    `;
                    tableContainer.parentNode.insertBefore(emptyMessage, tableContainer.nextSibling);
                }
                tableContainer.style.display = 'none';
                emptyMessage.style.display = 'block';
            } else {
                if (emptyMessage) {
                    emptyMessage.style.display = 'none';
                }
                tableContainer.style.display = 'block';
            }
        }
        
        // Auto-dismiss alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(function(alert) {
                alert.style.transition = 'opacity 0.5s';
                alert.style.opacity = '0';
                setTimeout(function() {
                    alert.remove();
                }, 500);
            });
        }, 5000);
        
        // Keyboard shortcuts
        document.addEventListener('keydown', function(event) {
            // Ctrl/Cmd + K to focus search
            if ((event.ctrlKey || event.metaKey) && event.key === 'k') {
                event.preventDefault();
                document.getElementById('searchInput').focus();
            }
            
            // Escape to close modals
            if (event.key === 'Escape') {
                closeAddModal();
                closeEditModal();
                closeViewModal();
            }
        });
        
        // Course code auto-uppercase
        document.querySelectorAll('input[name="course_code"]').forEach(function(input) {
            input.addEventListener('input', function() {
                this.value = this.value.toUpperCase();
            });
        });
    </script>
</body>
</html>