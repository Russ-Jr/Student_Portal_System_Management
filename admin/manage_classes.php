<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle class creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_class'])) {
    $sectionName = sanitize($_POST['section_name']);
    $subjectId = intval($_POST['subject_id']);
    $teacherId = intval($_POST['teacher_id']);
    $schoolYearId = intval($_POST['school_year_id']);
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
    $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : null;
    $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : null;
    $classType = sanitize($_POST['class_type']);
    $room = sanitize($_POST['room']);
    $scheduleDay = sanitize($_POST['schedule_day']);
    $scheduleTimeStart = sanitize($_POST['schedule_time_start']);
    $scheduleTimeEnd = sanitize($_POST['schedule_time_end']);
    $maxStudents = intval($_POST['max_students']);
    
    if (empty($sectionName) || empty($subjectId) || empty($teacherId) || empty($schoolYearId)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $insertQuery = "INSERT INTO class_sections (
            section_name, subject_id, teacher_id, school_year_id,
            college_id, department_id, year_level, semester, class_type,
            room, schedule_day, schedule_time_start, schedule_time_end, max_students
        ) VALUES (
            '" . $db->escape($sectionName) . "',
            '$subjectId',
            '$teacherId',
            '$schoolYearId',
            " . ($collegeId ? $collegeId : "NULL") . ",
            " . ($departmentId ? $departmentId : "NULL") . ",
            " . ($yearLevel ? $yearLevel : "NULL") . ",
            " . ($semester ? $semester : "NULL") . ",
            '" . $db->escape($classType) . "',
            " . (!empty($room) ? "'" . $db->escape($room) . "'" : "NULL") . ",
            " . (!empty($scheduleDay) ? "'" . $db->escape($scheduleDay) . "'" : "NULL") . ",
            " . (!empty($scheduleTimeStart) ? "'" . $db->escape($scheduleTimeStart) . "'" : "NULL") . ",
            " . (!empty($scheduleTimeEnd) ? "'" . $db->escape($scheduleTimeEnd) . "'" : "NULL") . ",
            '$maxStudents'
        )";
        
        if ($db->query($insertQuery)) {
            $message = 'Class section created successfully!';
            $messageType = 'success';
            logAction('Created Class Section', 'class_sections', $db->getLastInsertId());
        } else {
            $message = 'Error creating class section: ' . $db->getConnection()->error;
            $messageType = 'error';
        }
    }
}

// Handle class update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_class'])) {
    $classId = intval($_POST['class_id']);
    $sectionName = sanitize($_POST['section_name']);
    $subjectId = intval($_POST['subject_id']);
    $teacherId = intval($_POST['teacher_id']);
    $schoolYearId = intval($_POST['school_year_id']);
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
    $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : null;
    $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : null;
    $classType = sanitize($_POST['class_type']);
    $room = sanitize($_POST['room']);
    $scheduleDay = sanitize($_POST['schedule_day']);
    $scheduleTimeStart = sanitize($_POST['schedule_time_start']);
    $scheduleTimeEnd = sanitize($_POST['schedule_time_end']);
    $maxStudents = intval($_POST['max_students']);
    
    $updateQuery = "UPDATE class_sections SET 
        section_name = '" . $db->escape($sectionName) . "',
        subject_id = '$subjectId',
        teacher_id = '$teacherId',
        school_year_id = '$schoolYearId',
        college_id = " . ($collegeId ? $collegeId : "NULL") . ",
        department_id = " . ($departmentId ? $departmentId : "NULL") . ",
        year_level = " . ($yearLevel ? $yearLevel : "NULL") . ",
        semester = " . ($semester ? $semester : "NULL") . ",
        class_type = '" . $db->escape($classType) . "',
        room = " . (!empty($room) ? "'" . $db->escape($room) . "'" : "NULL") . ",
        schedule_day = " . (!empty($scheduleDay) ? "'" . $db->escape($scheduleDay) . "'" : "NULL") . ",
        schedule_time_start = " . (!empty($scheduleTimeStart) ? "'" . $db->escape($scheduleTimeStart) . "'" : "NULL") . ",
        schedule_time_end = " . (!empty($scheduleTimeEnd) ? "'" . $db->escape($scheduleTimeEnd) . "'" : "NULL") . ",
        max_students = '$maxStudents'
        WHERE id = '$classId'";
    
    if ($db->query($updateQuery)) {
        $message = 'Class section updated successfully!';
        $messageType = 'success';
        logAction('Updated Class Section', 'class_sections', $classId);
    } else {
        $message = 'Error updating class section: ' . $db->getConnection()->error;
        $messageType = 'error';
    }
}

// Handle toggle status
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE class_sections SET is_active = NOT is_active WHERE id = '$toggleId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled Class Status', 'class_sections', $toggleId);
    }
    header('Location: manage_classes.php');
    exit();
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM class_sections WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted Class Section', 'class_sections', $deleteId);
    }
    header('Location: manage_classes.php');
    exit();
}

// Get filter parameters
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$yearFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query
$whereClause = "WHERE 1=1";
if ($collegeFilter > 0) {
    $whereClause .= " AND cs.college_id = '$collegeFilter'";
}
if ($yearFilter > 0) {
    $whereClause .= " AND cs.year_level = '$yearFilter'";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (s.subject_code LIKE '%$searchEscaped%' OR s.subject_name LIKE '%$searchEscaped%' OR cs.section_name LIKE '%$searchEscaped%')";
}

$classesQuery = "SELECT 
    cs.*,
    s.subject_code, s.subject_name, s.units,
    CONCAT(u.first_name, ' ', u.last_name) as teacher_name, u.user_id as teacher_code,
    sy.year_name, sy.semester as school_semester,
    col.college_name, col.college_code,
    d.department_name, d.department_code,
    COUNT(DISTINCT e.id) as enrolled_count
FROM class_sections cs
INNER JOIN subjects s ON cs.subject_id = s.id
INNER JOIN users u ON cs.teacher_id = u.id
INNER JOIN school_years sy ON cs.school_year_id = sy.id
LEFT JOIN colleges col ON cs.college_id = col.id
LEFT JOIN departments d ON cs.department_id = d.id
LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
$whereClause
GROUP BY cs.id
ORDER BY sy.start_date DESC, col.college_name, cs.year_level, cs.semester, s.subject_code, cs.section_name";

$classesResult = $db->query($classesQuery);

// Get data for dropdowns
$subjectsQuery = "SELECT id, subject_code, subject_name FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$subjectsResult = $db->query($subjectsQuery);
$subjects = [];
while ($row = $subjectsResult->fetch_assoc()) {
    $subjects[] = $row;
}

$teachersQuery = "SELECT id, user_id, first_name, last_name FROM users WHERE role IN ('teacher', 'professor') AND is_active = 1 ORDER BY last_name, first_name";
$teachersResult = $db->query($teachersQuery);
$teachers = [];
while ($row = $teachersResult->fetch_assoc()) {
    $teachers[] = $row;
}

$schoolYearsQuery = "SELECT id, year_name, semester FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $db->query($schoolYearsQuery);
$schoolYears = [];
while ($row = $schoolYearsResult->fetch_assoc()) {
    $schoolYears[] = $row;
}

$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}

$departmentsQuery = "SELECT d.id, d.department_code, d.department_name, d.college_id FROM departments d WHERE d.is_active = 1 ORDER BY d.department_name";
$departmentsResult = $db->query($departmentsQuery);
$departments = [];
while ($row = $departmentsResult->fetch_assoc()) {
    $departments[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Classes - <?php echo SITE_NAME; ?></title>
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
        .filter-group input, .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .class-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(400px, 1fr)); gap: 20px; }
        .class-card { border: 2px solid #e0e0e0; border-radius: 10px; padding: 20px; transition: all 0.3s; }
        .class-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.1); border-color: #667eea; }
        .class-card.inactive { opacity: 0.6; background-color: #f8f9fa; }
        .class-header { display: flex; justify-content: space-between; align-items: start; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .class-title { font-size: 20px; font-weight: 700; color: #667eea; }
        .class-subtitle { font-size: 16px; color: #333; margin-bottom: 10px; font-weight: 600; }
        .class-info { font-size: 14px; color: #666; margin-bottom: 8px; }
        .class-info strong { color: #333; display: inline-block; min-width: 100px; }
        .class-actions { display: flex; gap: 5px; margin-top: 15px; flex-wrap: wrap; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-lecture { background-color: #cce5ff; color: #004085; }
        .badge-laboratory { background-color: #d4edda; color: #155724; }
        .badge-lecture_lab { background-color: #fff3cd; color: #856404; }
        .badge-college { background-color: #e7e7ff; color: #4a4a9f; }
        .badge-students { background-color: #fff3cd; color: #856404; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 850px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close-btn:hover { color: #000; }
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
        .form-group { margin-bottom: 15px; }
        .form-group.full-width { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }
        .form-group input, .form-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus { outline: none; border-color: #667eea; }
        .required { color: #e74c3c; }
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Classes (Enhanced)</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Class Section Management</h1>
                <p style="color: #666;">Create and manage class sections with college/department/year assignments</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                Create New Class Section
            </button>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Filter by College:</label>
                        <select name="college" onchange="this.form.submit()">
                            <option value="0">All Colleges</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                                    <?php echo $college['college_code']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Filter by Year Level:</label>
                        <select name="year_level" onchange="this.form.submit()">
                            <option value="0">All Years</option>
                            <option value="1" <?php echo $yearFilter == 1 ? 'selected' : ''; ?>>1st Year</option>
                            <option value="2" <?php echo $yearFilter == 2 ? 'selected' : ''; ?>>2nd Year</option>
                            <option value="3" <?php echo $yearFilter == 3 ? 'selected' : ''; ?>>3rd Year</option>
                            <option value="4" <?php echo $yearFilter == 4 ? 'selected' : ''; ?>>4th Year</option>
                            <option value="5" <?php echo $yearFilter == 5 ? 'selected' : ''; ?>>5th Year</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="Subject or section" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Search</button>
                        <a href="manage_classes.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <div class="section">
            <h3 style="margin-bottom: 15px;">All Class Sections (<?php echo $classesResult->num_rows; ?>)</h3>
            
            <?php if ($classesResult->num_rows > 0): ?>
                <div class="class-grid">
                    <?php while ($class = $classesResult->fetch_assoc()): ?>
                        <div class="class-card <?php echo $class['is_active'] ? '' : 'inactive'; ?>">
                            <div class="class-header">
                                <div>
                                    <div class="class-title"><?php echo $class['subject_code']; ?> - <?php echo $class['section_name']; ?></div>
                                    <div style="color: #666; font-size: 14px; margin-top: 5px;"><?php echo $class['subject_name']; ?></div>
                                </div>
                                <span class="badge badge-<?php echo $class['is_active'] ? 'active' : 'inactive'; ?>">
                                    <?php echo $class['is_active'] ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>
                            
                            <?php if ($class['college_name']): ?>
                                <div class="class-info">
                                    <strong>College:</strong>
                                    <span class="badge badge-college"><?php echo $class['college_code']; ?></span>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($class['department_name']): ?>
                                <div class="class-info">
                                    <strong>Department:</strong> <?php echo $class['department_code']; ?>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($class['year_level']): ?>
                                <div class="class-info">
                                    <strong>Year/Sem:</strong> Year <?php echo $class['year_level']; ?>, Semester <?php echo $class['semester']; ?>
                                </div>
                            <?php endif; ?>
                            
                            <div class="class-info">
                                <strong>Type:</strong>
                                <span class="badge badge-<?php echo $class['class_type']; ?>">
                                    <?php echo strtoupper(str_replace('_', ' ', $class['class_type'])); ?>
                                </span>
                            </div>
                            
                            <div class="class-info">
                                <strong>Teacher:</strong> <?php echo $class['teacher_name']; ?> (<?php echo $class['teacher_code']; ?>)
                            </div>
                            
                            <div class="class-info">
                                <strong>School Year:</strong> <?php echo $class['year_name']; ?> - <?php echo $class['school_semester']; ?>
                            </div>
                            
                            <?php if ($class['room']): ?>
                                <div class="class-info">
                                    <strong>Room:</strong> <?php echo $class['room']; ?>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($class['schedule_day']): ?>
                                <div class="class-info">
                                    <strong>Schedule:</strong> 
                                    <?php echo $class['schedule_day']; ?>, 
                                    <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                    <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                </div>
                            <?php endif; ?>
                            
                            <div class="class-info">
                                <strong>Enrolled:</strong>
                                <span class="badge badge-students"><?php echo $class['enrolled_count']; ?> / <?php echo $class['max_students']; ?></span>
                            </div>
                            
                            <div class="class-actions">
                                <button class="btn btn-success btn-sm" 
                                        onclick='openEditModal(<?php echo json_encode($class); ?>)'>
                                    Edit
                                </button>
                                <a href="?toggle_status=<?php echo $class['id']; ?>" 
                                   class="btn btn-warning btn-sm"
                                   onclick="return confirm('Change status?')">
                                    <?php echo $class['is_active'] ? 'Deactivate' : 'Activate'; ?>
                                </a>
                                <a href="?delete=<?php echo $class['id']; ?>" 
                                   class="btn btn-danger btn-sm"
                                   onclick="return confirm('Delete? This affects enrollments!')">
                                    Delete
                                </a>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 40px;">No class sections found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Create New Class Section</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-grid">
                    <div class="form-group">
                        <label>College</label>
                        <select name="college_id" id="create_college" onchange="filterDepartments('create')">
                            <option value="">Select College (Optional)</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>">
                                    <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id" id="create_department">
                            <option value="">Select Department (Optional)</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>" data-college="<?php echo $dept['college_id']; ?>">
                                    <?php echo $dept['department_code']; ?> - <?php echo $dept['department_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level</label>
                        <select name="year_level">
                            <option value="">Select Year (Optional)</option>
                            <option value="1">1st Year</option>
                            <option value="2">2nd Year</option>
                            <option value="3">3rd Year</option>
                            <option value="4">4th Year</option>
                            <option value="5">5th Year</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester</label>
                        <select name="semester">
                            <option value="">Select Semester (Optional)</option>
                            <option value="1">1st Semester</option>
                            <option value="2">2nd Semester</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Class Type <span class="required">*</span></label>
                        <select name="class_type" required>
                            <option value="lecture">Lecture</option>
                            <option value="laboratory">Laboratory</option>
                            <option value="lecture_lab">Lecture + Lab</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Room</label>
                        <input type="text" name="room" placeholder="e.g., Room 101">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Schedule Day</label>
                        <select name="schedule_day">
                            <option value="">Select Day</option>
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                            <option value="Sunday">Sunday</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Max Students <span class="required">*</span></label>
                        <input type="number" name="max_students" required min="1" value="40">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Start Time</label>
                        <input type="time" name="schedule_time_start">
                    </div>
                    <div class="form-group">
                        <label>End Time</label>
                        <input type="time" name="schedule_time_end">
                    </div>
                </div>
                
                <div class="info-badge">
                    <strong>Note:</strong> College/Department/Year/Semester assignments help organize classes for curriculum and enrollment management.
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_class" class="btn btn-success">Create Class Section</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit Class Section</h2>
                <span class="close-btn" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="class_id" id="edit_class_id">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Subject <span class="required">*</span></label>
                        <select name="subject_id" id="edit_subject_id" required>
                            <option value="">Select Subject</option>
                            <?php foreach ($subjects as $subj): ?>
                                <option value="<?php echo $subj['id']; ?>">
                                    <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Section Name <span class="required">*</span></label>
                        <input type="text" name="section_name" id="edit_section_name" required>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Teacher <span class="required">*</span></label>
                        <select name="teacher_id" id="edit_teacher_id" required>
                            <option value="">Select Teacher</option>
                            <?php foreach ($teachers as $teacher): ?>
                                <option value="<?php echo $teacher['id']; ?>">
                                    <?php echo $teacher['last_name']; ?>, <?php echo $teacher['first_name']; ?> (<?php echo $teacher['user_id']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>School Year <span class="required">*</span></label>
                        <select name="school_year_id" id="edit_school_year_id" required>
                            <option value="">Select School Year</option>
                            <?php foreach ($schoolYears as $year): ?>
                                <option value="<?php echo $year['id']; ?>">
                                    <?php echo $year['year_name']; ?> - <?php echo $year['semester']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>College</label>
                        <select name="college_id" id="edit_college" onchange="filterDepartments('edit')">
                            <option value="">Select College (Optional)</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>">
                                    <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id" id="edit_department">
                            <option value="">Select Department (Optional)</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>" data-college="<?php echo $dept['college_id']; ?>">
                                    <?php echo $dept['department_code']; ?> - <?php echo $dept['department_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level</label>
                        <select name="year_level" id="edit_year_level">
                            <option value="">Select Year (Optional)</option>
                            <option value="1">1st Year</option>
                            <option value="2">2nd Year</option>
                            <option value="3">3rd Year</option>
                            <option value="4">4th Year</option>
                            <option value="5">5th Year</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester</label>
                        <select name="semester" id="edit_semester">
                            <option value="">Select Semester (Optional)</option>
                            <option value="1">1st Semester</option>
                            <option value="2">2nd Semester</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Class Type <span class="required">*</span></label>
                        <select name="class_type" id="edit_class_type" required>
                            <option value="lecture">Lecture</option>
                            <option value="laboratory">Laboratory</option>
                            <option value="lecture_lab">Lecture + Lab</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Room</label>
                        <input type="text" name="room" id="edit_room">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Schedule Day</label>
                        <select name="schedule_day" id="edit_schedule_day">
                            <option value="">Select Day</option>
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                            <option value="Sunday">Sunday</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Max Students <span class="required">*</span></label>
                        <input type="number" name="max_students" id="edit_max_students" required min="1">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Start Time</label>
                        <input type="time" name="schedule_time_start" id="edit_schedule_time_start">
                    </div>
                    <div class="form-group">
                        <label>End Time</label>
                        <input type="time" name="schedule_time_end" id="edit_schedule_time_end">
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_class" class="btn btn-success">Update Class Section</button>
                    <button type="button" class="btn btn-warning" onclick="closeEditModal()">Cancel</button>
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
            document.querySelector('#createModal form').reset();
        }
        
        function openEditModal(classData) {
            document.getElementById('edit_class_id').value = classData.id;
            document.getElementById('edit_section_name').value = classData.section_name;
            document.getElementById('edit_subject_id').value = classData.subject_id;
            document.getElementById('edit_teacher_id').value = classData.teacher_id;
            document.getElementById('edit_school_year_id').value = classData.school_year_id;
            document.getElementById('edit_college').value = classData.college_id || '';
            
            filterDepartments('edit');
            document.getElementById('edit_department').value = classData.department_id || '';
            document.getElementById('edit_year_level').value = classData.year_level || '';
            document.getElementById('edit_semester').value = classData.semester || '';
            document.getElementById('edit_class_type').value = classData.class_type || 'lecture';
            document.getElementById('edit_room').value = classData.room || '';
            document.getElementById('edit_schedule_day').value = classData.schedule_day || '';
            document.getElementById('edit_schedule_time_start').value = classData.schedule_time_start || '';
            document.getElementById('edit_schedule_time_end').value = classData.schedule_time_end || '';
            document.getElementById('edit_max_students').value = classData.max_students;
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function filterDepartments(mode) {
            const collegeSelect = document.getElementById(mode + '_college');
            const departmentSelect = document.getElementById(mode + '_department');
            const selectedCollege = collegeSelect.value;
            
            Array.from(departmentSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                    return;
                }
                
                const deptCollege = option.getAttribute('data-college');
                if (!selectedCollege || deptCollege === selectedCollege) {
                    option.style.display = 'block';
                } else {
                    option.style.display = 'none';
                }
            });
            
            if (departmentSelect.selectedIndex > 0) {
                const selectedOption = departmentSelect.options[departmentSelect.selectedIndex];
                if (selectedOption.style.display === 'none') {
                    departmentSelect.value = '';
                }
            }
        }
        
        window.onclick = function(event) {
            const createModal = document.getElementById('createModal');
            const editModal = document.getElementById('editModal');
            if (event.target == createModal) {
                closeCreateModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
        }
    </script>
</body>
</html>