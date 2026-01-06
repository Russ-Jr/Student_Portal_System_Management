<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// CRITICAL: Get Dean's assigned college
if (empty($user['college_id'])) {
    die('Error: You are not assigned to any college. Please contact the administrator.');
}

$deanCollegeId = $user['college_id'];

// Get Dean's college information
$collegeQuery = "SELECT * FROM colleges WHERE id = '$deanCollegeId'";
$collegeResult = $db->query($collegeQuery);
$deanCollege = $collegeResult->fetch_assoc();

if (!$deanCollege) {
    die('Error: College information not found.');
}

// Handle course creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_course'])) {
    $courseCode = sanitize($_POST['course_code']);
    $courseName = sanitize($_POST['course_name']);
    $description = sanitize($_POST['description']);
    $programDuration = !empty($_POST['program_duration']) ? intval($_POST['program_duration']) : 4;
    $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : null;
    $isGraduate = isset($_POST['is_graduate_program']) ? 1 : 0;
    
    if (empty($courseCode) || empty($courseName)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        // Check if course code exists
        $checkQuery = "SELECT id FROM courses WHERE course_code = '" . $db->escape($courseCode) . "'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'Course code already exists.';
            $messageType = 'error';
        } else {
            $insertQuery = "INSERT INTO courses (
                course_code, course_name, description, 
                college_id, program_duration, total_units, is_graduate_program
            ) VALUES (
                '" . $db->escape($courseCode) . "',
                '" . $db->escape($courseName) . "',
                " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
                '$deanCollegeId',
                '$programDuration',
                " . ($totalUnits ? $totalUnits : "NULL") . ",
                '$isGraduate'
            )";
            
            if ($db->query($insertQuery)) {
                $message = 'Course created successfully!';
                $messageType = 'success';
                logAction('Dean Created Course', 'courses', $db->getLastInsertId(), null, [
                    'course_code' => $courseCode,
                    'college_id' => $deanCollegeId
                ]);
            } else {
                $message = 'Error creating course: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle course update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_course'])) {
    $courseId = intval($_POST['course_id']);
    $courseCode = sanitize($_POST['course_code']);
    $courseName = sanitize($_POST['course_name']);
    $description = sanitize($_POST['description']);
    $programDuration = !empty($_POST['program_duration']) ? intval($_POST['program_duration']) : 4;
    $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : null;
    $isGraduate = isset($_POST['is_graduate_program']) ? 1 : 0;
    
    if (empty($courseCode) || empty($courseName)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        // Verify course belongs to dean's college
        $verifyQuery = "SELECT id FROM courses WHERE id = '$courseId' AND college_id = '$deanCollegeId'";
        $verifyResult = $db->query($verifyQuery);
        
        if ($verifyResult->num_rows === 0) {
            $message = 'Unauthorized: This course does not belong to your college.';
            $messageType = 'error';
        } else {
            $updateQuery = "UPDATE courses SET 
                course_code = '" . $db->escape($courseCode) . "',
                course_name = '" . $db->escape($courseName) . "',
                description = " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
                program_duration = '$programDuration',
                total_units = " . ($totalUnits ? $totalUnits : "NULL") . ",
                is_graduate_program = '$isGraduate'
                WHERE id = '$courseId' AND college_id = '$deanCollegeId'";
            
            if ($db->query($updateQuery)) {
                $message = 'Course updated successfully!';
                $messageType = 'success';
                logAction('Dean Updated Course', 'courses', $courseId);
            } else {
                $message = 'Error updating course: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle course activation/deactivation
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE courses SET is_active = NOT is_active 
                   WHERE id = '$toggleId' AND college_id = '$deanCollegeId'";
    if ($db->query($toggleQuery)) {
        logAction('Dean Toggled Course Status', 'courses', $toggleId);
    }
    header('Location: manage_courses.php');
    exit();
}

// Handle chairperson assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_chairperson'])) {
    $courseId = intval($_POST['course_id']);
    $chairpersonId = !empty($_POST['chairperson_id']) ? intval($_POST['chairperson_id']) : null;
    
    // Verify course belongs to dean's college
    $verifyQuery = "SELECT id FROM courses WHERE id = '$courseId' AND college_id = '$deanCollegeId'";
    $verifyResult = $db->query($verifyQuery);
    
    if ($verifyResult->num_rows === 0) {
        $message = 'Unauthorized: This course does not belong to your college.';
        $messageType = 'error';
    } else {
        // Update user's course assignment
        if ($chairpersonId) {
            $assignQuery = "UPDATE users SET 
                           course_id = '$courseId',
                           department_id = NULL
                           WHERE id = '$chairpersonId' 
                           AND role = 'chairperson' 
                           AND college_id = '$deanCollegeId'";
            
            if ($db->query($assignQuery)) {
                $message = 'Chairperson assigned successfully!';
                $messageType = 'success';
                logAction('Dean Assigned Chairperson', 'users', $chairpersonId, null, ['course_id' => $courseId]);
            }
        } else {
            $message = 'Please select a chairperson.';
            $messageType = 'error';
        }
    }
}

// Get search query
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$programTypeFilter = isset($_GET['program_type']) ? sanitize($_GET['program_type']) : 'all';

$whereClause = "WHERE c.college_id = '$deanCollegeId'";
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (c.course_code LIKE '%$searchEscaped%' OR c.course_name LIKE '%$searchEscaped%')";
}
if ($programTypeFilter === 'undergraduate') {
    $whereClause .= " AND c.is_graduate_program = 0";
} elseif ($programTypeFilter === 'graduate') {
    $whereClause .= " AND c.is_graduate_program = 1";
}

// Get all courses for dean's college with additional stats
$coursesQuery = "SELECT c.*, 
    CONCAT(chair.first_name, ' ', chair.last_name) as chairperson_name,
    chair.id as chairperson_id,
    (SELECT COUNT(*) FROM users WHERE role = 'student' AND course_id = c.id AND is_active = 1) as student_count,
    (SELECT COUNT(*) FROM curriculum WHERE course_id = c.id AND is_active = 1) as curriculum_count,
    (SELECT COUNT(DISTINCT cs.id) FROM class_sections cs 
     INNER JOIN subjects s ON cs.subject_id = s.id 
     WHERE s.course_id = c.id AND cs.is_active = 1) as class_count
FROM courses c
LEFT JOIN users chair ON c.id = chair.course_id AND chair.role = 'chairperson' AND chair.college_id = c.college_id
$whereClause 
ORDER BY c.is_graduate_program, c.course_code";
$coursesResult = $db->query($coursesQuery);

// Get available chairpersons (those not assigned to any course yet)
$chairpersonsQuery = "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) as full_name, u.course_id
                     FROM users u
                     WHERE u.role = 'chairperson' 
                     AND u.college_id = '$deanCollegeId'
                     AND u.is_active = 1
                     ORDER BY u.first_name, u.last_name";
$chairpersonsResult = $db->query($chairpersonsQuery);
$chairpersons = [];
while ($row = $chairpersonsResult->fetch_assoc()) {
    $chairpersons[] = $row;
}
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
        .navbar { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }        
        .navbar h1 { font-size: 20px; }        
        .navbar-left { display:flex; align-items:center; gap:10px; }
        .navbar-right a { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }        
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }        
        .container { margin: 30px; }        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }        
        .page-header { margin-bottom: 30px; }        
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }        
        .college-badge { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 20px; border-radius: 8px; display: inline-block; font-size: 16px; font-weight: 600; margin-bottom: 20px; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; }        
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }        
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; transition: all 0.3s; text-decoration: none; display: inline-block; }        
        .btn-primary { background-color: #667eea; color: white; }  
        .btn-primary:hover { background-color: #5568d3; }
        .btn-success { background-color: #27ae60; color: white; }        
        .btn-success:hover { background-color: #229954; }        
        .btn-warning { background-color: #f39c12; color: white; }        
        .btn-warning:hover { background-color: #e67e22; }        
        .btn-danger { background-color: #e74c3c; color: white; }        
        .btn-danger:hover { background-color: #c0392b; }        
        .btn-sm { padding: 6px 12px; font-size: 12px; }        
        .filter-section { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; align-items: end; }        
        .filter-group { flex: 1; min-width: 200px; }        
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: 14px; }        
        .filter-group input,
        .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .course-list { display: flex; flex-direction: column; gap: 15px; margin-top: 20px; }        
        .course-row { border: 1px solid #e0e0e0; border-radius: 8px; padding: 15px 20px; transition: all 0.3s; background: white; display: flex; justify-content: space-between; align-items: center; }        
        .course-row:hover { box-shadow: 0 2px 8px rgba(0,0,0,0.08); border-color: #667eea; }        
        .course-row.inactive { opacity: 0.6; background-color: #fafafa; }        
        .course-main { flex: 1; display: flex; align-items: center; gap: 20px; }
        .course-code { font-size: 18px; font-weight: 700; color: #667eea; min-width: 100px; }        
        .course-info-block { flex: 1; }
        .course-name { font-size: 15px; color: #333; font-weight: 600; margin-bottom: 4px; }        
        .course-meta { font-size: 13px; color: #666; display: flex; gap: 15px; flex-wrap: wrap; }        
        .course-meta span { display: inline-flex; align-items: center; gap: 5px; }
        .course-actions-block { display: flex; align-items: center; gap: 10px; }
        .badge { padding: 4px 10px; border-radius: 15px; font-size: 11px; font-weight: 600; white-space: nowrap; }        
        .badge-active { background-color: #d4edda; color: #155724; }        
        .badge-inactive { background-color: #f8d7da; color: #721c24; }        
        .badge-undergrad { background-color: #cce5ff; color: #004085; }        
        .badge-graduate { background-color: #f8d7da; color: #721c24; }        
        .chairperson-info { font-size: 13px; padding: 8px 12px; background: #f8f9fa; border-radius: 6px; display: inline-block; }
        .chairperson-info.assigned { background: #d4edda; color: #155724; }
        .chairperson-info.not-assigned { background: #fff3cd; color: #856404; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }        
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 700px; }        
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }        
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }        
        .close-btn:hover { color: #000; }        
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }        
        .form-group { margin-bottom: 15px; }        
        .form-group.full-width { grid-column: 1 / -1; }        
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }        
        .form-group input,
        .form-group select,
        .form-group textarea { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus { outline: none; border-color: #667eea; }        
        .form-group textarea { resize: vertical; min-height: 80px; }        
        .form-group input[type="checkbox"] { width: auto; margin-right: 8px; }
        .required { color: #e74c3c; }        
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }
        .empty-state { text-align:center; color:#999; padding:40px; }
        @media (max-width: 768px) {
            .course-row { flex-direction: column; align-items: stretch; }
            .course-main { flex-direction: column; align-items: stretch; }
            .course-actions-block { margin-top: 10px; justify-content: space-between; }
        }
    </style>
</head>
<body>
<nav class="navbar">
    <div class="navbar-left">
        <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
        <h1>📚 Manage Courses</h1>
    </div> 
    <div class="navbar-right">
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>
</nav>

<div class="container">
    <div class="section">
        <div class="page-header">
            <h1 class="page-title">Course Management</h1>
            <div class="college-badge">
                🏛️ <?php echo htmlspecialchars($deanCollege['college_name']); ?> (<?php echo htmlspecialchars($deanCollege['college_code']); ?>)
            </div>
            <p style="color:#666;">Manage courses within your college and assign chairpersons</p>
        </div>
        
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>
        
        <div class="info-badge">
            <strong>ℹ️ Dean Responsibilities:</strong>
            <ul style="margin: 8px 0 0 20px; font-size: 13px;">
                <li>Create and manage courses within your college</li>
                <li>Assign chairpersons to oversee specific courses</li>
                <li>Monitor student enrollment and curriculum status</li>
                <li>All courses will be automatically assigned to <strong><?php echo htmlspecialchars($deanCollege['college_name']); ?></strong></li>
            </ul>
        </div>
        
        <button class="btn btn-primary" onclick="openCreateModal()">➕ Add New Course</button>
    </div>

    <div class="section">
        <form method="GET" action="">
            <div class="filter-section">
                <div class="filter-group">
                    <label>Program Type:</label>
                    <select name="program_type" onchange="this.form.submit()">
                        <option value="all" <?php echo $programTypeFilter === 'all' ? 'selected' : ''; ?>>All Programs</option>
                        <option value="undergraduate" <?php echo $programTypeFilter === 'undergraduate' ? 'selected' : ''; ?>>Undergraduate Only</option>
                        <option value="graduate" <?php echo $programTypeFilter === 'graduate' ? 'selected' : ''; ?>>Graduate Only</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Search:</label>
                    <input type="text" name="search" placeholder="Course code or name" value="<?php echo htmlspecialchars($searchQuery); ?>">
                </div>
                <div>
                    <button type="submit" class="btn btn-primary">🔍 Search</button>
                    <a href="manage_courses.php" class="btn btn-warning">Clear</a>
                </div>
            </div>
        </form>
    </div>

    <div class="section">
        <h3>All Courses in <?php echo htmlspecialchars($deanCollege['college_code']); ?> (<?php echo $coursesResult->num_rows; ?>)</h3>
        
        <?php if ($coursesResult->num_rows > 0): ?>
            <div class="course-list">
                <?php while ($course = $coursesResult->fetch_assoc()): ?>
                    <div class="course-row <?php echo $course['is_active'] ? '' : 'inactive'; ?>">
                        <div class="course-main">
                            <div class="course-code"><?php echo htmlspecialchars($course['course_code']); ?></div>
                            <div class="course-info-block">
                                <div class="course-name"><?php echo htmlspecialchars($course['course_name']); ?></div>
                                <div class="course-meta">
                                    <span>👥 <?php echo $course['student_count']; ?> Students</span>
                                    <span>📖 <?php echo $course['curriculum_count']; ?> Subjects</span>
                                    <span>🏫 <?php echo $course['class_count']; ?> Classes</span>
                                    <span>⏱️ <?php echo $course['program_duration']; ?> years</span>
                                    <?php if ($course['total_units']): ?>
                                        <span>📊 <?php echo $course['total_units']; ?> units</span>
                                    <?php endif; ?>
                                </div>
                                <div style="margin-top: 8px;">
                                    <?php if ($course['chairperson_name']): ?>
                                        <span class="chairperson-info assigned">
                                            👤 Chair: <?php echo htmlspecialchars($course['chairperson_name']); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="chairperson-info not-assigned">
                                            ⚠️ No Chairperson Assigned
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="course-actions-block">
                            <div>
                                <span class="badge badge-<?php echo $course['is_active'] ? 'active' : 'inactive'; ?>">
                                    <?php echo $course['is_active'] ? '✅ Active' : '⛔ Inactive'; ?>
                                </span>
                                <?php if ($course['is_graduate_program']): ?>
                                    <span class="badge badge-graduate">🎓 Graduate</span>
                                <?php else: ?>
                                    <span class="badge badge-undergrad">📚 Undergrad</span>
                                <?php endif; ?>
                            </div>
                            <div style="display: flex; gap: 5px; margin-top: 8px;">
                                <button class="btn btn-success btn-sm" onclick='openEditModal(<?php echo json_encode($course); ?>)'>✏️ Edit</button>
                                <button class="btn btn-primary btn-sm" onclick='openChairpersonModal(<?php echo json_encode($course); ?>)'>
                                    👤 <?php echo $course['chairperson_name'] ? 'Change' : 'Assign'; ?>
                                </button>
                                <a href="?toggle_status=<?php echo $course['id']; ?>" class="btn btn-warning btn-sm" 
                                   onclick="return confirm('Change this course status?')">
                                    <?php echo $course['is_active'] ? '🔒' : '🔓'; ?>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <p class="empty-state">
                🔭 No courses found. Click "Add New Course" to create one.
            </p>
        <?php endif; ?>
    </div>
</div>

<!-- Create Course Modal -->
<div id="createModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Create New Course</h2>
            <span class="close-btn" onclick="closeCreateModal()">&times;</span>
        </div>
        <form method="POST">
            <div class="info-badge">
                This course will be automatically assigned to <strong><?php echo htmlspecialchars($deanCollege['college_name']); ?></strong>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Course Code <span class="required">*</span></label>
                    <input type="text" name="course_code" placeholder="e.g., BSCpE, BSEE" required>
                </div>
                <div class="form-group">
                    <label>Program Duration (Years) <span class="required">*</span></label>
                    <input type="number" name="program_duration" value="4" min="1" max="10" required>
                </div>
            </div>
            <div class="form-group full-width">
                <label>Course Name <span class="required">*</span></label>
                <input type="text" name="course_name" placeholder="Full course name" required>
            </div>
            <div class="form-group">
                <label>Total Units</label>
                <input type="number" name="total_units" placeholder="Optional" min="1" max="500">
            </div>
            <div class="form-group full-width">
                <label style="display: flex; align-items: center; cursor: pointer;">
                    <input type="checkbox" name="is_graduate_program" value="1">
                    <span>This is a Graduate Program (Master's/Doctoral)</span>
                </label>
            </div>
            <div class="form-group full-width">
                <label>Description</label>
                <textarea name="description" placeholder="Optional course description"></textarea>
            </div>
            <div style="margin-top:20px;display:flex;gap:10px;">
                <button type="submit" name="create_course" class="btn btn-success">✅ Create Course</button>
                <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Course Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Edit Course</h2>
            <span class="close-btn" onclick="closeEditModal()">&times;</span>
        </div>
        <form method="POST">
            <input type="hidden" name="course_id" id="edit_course_id">
            <div class="form-grid">
                <div class="form-group">
                    <label>Course Code <span class="required">*</span></label>
                    <input type="text" name="course_code" id="edit_course_code" required>
                </div>
                <div class="form-group">
                    <label>Program Duration (Years) <span class="required">*</span></label>
                    <input type="number" name="program_duration" id="edit_program_duration" min="1" max="10" required>
                </div>
            </div>
            <div class="form-group full-width">
                <label>Course Name <span class="required">*</span></label>
                <input type="text" name="course_name" id="edit_course_name" required>
            </div>
            <div class="form-group">
                <label>Total Units</label>
                <input type="number" name="total_units" id="edit_total_units" min="1" max="500">
            </div>
            <div class="form-group full-width">
                <label style="display: flex; align-items: center; cursor: pointer;">
                    <input type="checkbox" name="is_graduate_program" id="edit_is_graduate" value="1">
                    <span>This is a Graduate Program (Master's/Doctoral)</span>
                </label>
            </div>
            <div class="form-group full-width">
                <label>Description</label>
                <textarea name="description" id="edit_description"></textarea>
            </div>
            <div style="margin-top:20px;display:flex;gap:10px;">
                <button type="submit" name="update_course" class="btn btn-success">💾 Update Course</button>
                <button type="button" class="btn btn-warning" onclick="closeEditModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Assign Chairperson Modal -->
<div id="chairpersonModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Assign Chairperson</h2>
            <span class="close-btn" onclick="closeChairpersonModal()">&times;</span>
        </div>
        <form method="POST">
            <input type="hidden" name="course_id" id="chair_course_id">
            
            <div class="info-badge">
                <strong>Course:</strong> <span id="chair_course_name"></span> (<span id="chair_course_code"></span>)
            </div>
            
            <div class="form-group full-width">
                <label>Select Chairperson <span class="required">*</span></label>
                <select name="chairperson_id" id="chair_chairperson_id" required>
                    <option value="">-- Select Chairperson --</option>
                    <?php foreach ($chairpersons as $chair): ?>
                        <option value="<?php echo $chair['id']; ?>" 
                                data-current-course="<?php echo $chair['course_id'] ?? ''; ?>">
                            <?php echo htmlspecialchars($chair['full_name']); ?>
                            <?php if ($chair['course_id']): ?>
                                (Currently assigned)
                            <?php else: ?>
                                (Available)
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small style="color: #666; display: block; margin-top: 8px;">
                    ℹ️ Note: Assigning a chairperson who is already assigned to another course will reassign them to this course.
                </small>
            </div>
            
            <?php if (count($chairpersons) === 0): ?>
                <div class="alert alert-error">
                    ⚠️ No chairpersons available. Please add chairpersons first via the "Manage Users" section.
                </div>
            <?php endif; ?>
            
            <div style="margin-top:20px;display:flex;gap:10px;">
                <button type="submit" name="assign_chairperson" class="btn btn-success" 
                        <?php echo count($chairpersons) === 0 ? 'disabled' : ''; ?>>
                    ✅ Assign Chairperson
                </button>
                <button type="button" class="btn btn-warning" onclick="closeChairpersonModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('createModal').style.display = 'block';
}

function closeCreateModal() {
    document.getElementById('createModal').style.display = 'none';
}

function openEditModal(course) {
    document.getElementById('edit_course_id').value = course.id;
    document.getElementById('edit_course_code').value = course.course_code;
    document.getElementById('edit_course_name').value = course.course_name;
    document.getElementById('edit_program_duration').value = course.program_duration;
    document.getElementById('edit_total_units').value = course.total_units || '';
    document.getElementById('edit_description').value = course.description || '';
    document.getElementById('edit_is_graduate').checked = course.is_graduate_program == 1;
    document.getElementById('editModal').style.display = 'block';
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

function openChairpersonModal(course) {
    document.getElementById('chair_course_id').value = course.id;
    document.getElementById('chair_course_code').textContent = course.course_code;
    document.getElementById('chair_course_name').textContent = course.course_name;
    
    // Pre-select current chairperson if exists
    const chairSelect = document.getElementById('chair_chairperson_id');
    if (course.chairperson_id) {
        chairSelect.value = course.chairperson_id;
    } else {
        chairSelect.value = '';
    }
    
    document.getElementById('chairpersonModal').style.display = 'block';
}

function closeChairpersonModal() {
    document.getElementById('chairpersonModal').style.display = 'none';
}

// Close modal when clicking outside
window.onclick = function(event) {
    if (event.target.classList.contains('modal')) {
        event.target.style.display = 'none';
    }
}

// Close modals with Escape key
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeCreateModal();
        closeEditModal();
        closeChairpersonModal();
    }
});
</script>
</body>
</html>