<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get dean's assigned college 
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0 && $user['role'] === 'dean') {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}
 
$message = '';
$messageType = '';

// Handle class creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_class'])) {
    $sectionName = sanitize($_POST['section_name']);
    $subjectId = intval($_POST['subject_id']);
    $teacherId = intval($_POST['teacher_id']);
    $schoolYearId = intval($_POST['school_year_id']);
    $courseId = intval($_POST['course_id']);
    $courseSectionId = !empty($_POST['course_section_id']) ? intval($_POST['course_section_id']) : null;
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $classType = sanitize($_POST['class_type']);
    $room = sanitize($_POST['room']);
    $scheduleDay = sanitize($_POST['schedule_day']);
    $scheduleTimeStart = sanitize($_POST['schedule_time_start']);
    $scheduleTimeEnd = sanitize($_POST['schedule_time_end']);
    $maxStudents = intval($_POST['max_students']);
    
    // Get selected students (section-based)
    $selectedStudents = isset($_POST['selected_students']) ? $_POST['selected_students'] : [];
    
    if (empty($sectionName) || empty($subjectId) || empty($teacherId) || empty($schoolYearId) || empty($courseId)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        // Insert class section
        $insertQuery = "INSERT INTO class_sections (
            section_name, subject_id, teacher_id, school_year_id,
            college_id, course_section_id, year_level, semester, class_type,
            room, schedule_day, schedule_time_start, schedule_time_end, max_students
        ) VALUES (
            '" . $db->escape($sectionName) . "',
            '$subjectId',
            '$teacherId',
            '$schoolYearId',
            '$deanCollegeId',
            " . ($courseSectionId ? $courseSectionId : "NULL") . ",
            '$yearLevel',
            '$semester',
            '" . $db->escape($classType) . "',
            " . (!empty($room) ? "'" . $db->escape($room) . "'" : "NULL") . ",
            " . (!empty($scheduleDay) ? "'" . $db->escape($scheduleDay) . "'" : "NULL") . ",
            " . (!empty($scheduleTimeStart) ? "'" . $db->escape($scheduleTimeStart) . "'" : "NULL") . ",
            " . (!empty($scheduleTimeEnd) ? "'" . $db->escape($scheduleTimeEnd) . "'" : "NULL") . ",
            '$maxStudents'
        )";
        
        if ($db->query($insertQuery)) {
            $classId = $db->getLastInsertId();
            
            // Enroll selected students
            if (!empty($selectedStudents)) {
                foreach ($selectedStudents as $studentId) {
                    $enrollQuery = "INSERT INTO enrollments (student_id, class_section_id, enrollment_date, status) 
                                   VALUES ('$studentId', '$classId', CURDATE(), 'enrolled')";
                    $db->query($enrollQuery);
                }
            }
            
            $message = 'Class section created successfully with ' . count($selectedStudents) . ' students enrolled!';
            $messageType = 'success';
            logAction('Created Class Section', 'class_sections', $classId);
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
    $courseSectionId = !empty($_POST['course_section_id']) ? intval($_POST['course_section_id']) : null;
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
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
        course_section_id = " . ($courseSectionId ? $courseSectionId : "NULL") . ",
        year_level = '$yearLevel',
        semester = '$semester',
        class_type = '" . $db->escape($classType) . "',
        room = " . (!empty($room) ? "'" . $db->escape($room) . "'" : "NULL") . ",
        schedule_day = " . (!empty($scheduleDay) ? "'" . $db->escape($scheduleDay) . "'" : "NULL") . ",
        schedule_time_start = " . (!empty($scheduleTimeStart) ? "'" . $db->escape($scheduleTimeStart) . "'" : "NULL") . ",
        schedule_time_end = " . (!empty($scheduleTimeEnd) ? "'" . $db->escape($scheduleTimeEnd) . "'" : "NULL") . ",
        max_students = '$maxStudents'
        WHERE id = '$classId' AND college_id = '$deanCollegeId'";
    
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
    $toggleQuery = "UPDATE class_sections SET is_active = NOT is_active 
                   WHERE id = '$toggleId' AND college_id = '$deanCollegeId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled Class Status', 'class_sections', $toggleId);
    }
    header('Location: manage_classes.php');
    exit();
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM class_sections 
                   WHERE id = '$deleteId' AND college_id = '$deanCollegeId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted Class Section', 'class_sections', $deleteId);
    }
    header('Location: manage_classes.php');
    exit();
}

// Get filter parameters
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$yearFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query - DEAN SEES ONLY THEIR COLLEGE
$whereClause = "WHERE cs.college_id = '$deanCollegeId'";
if ($courseFilter > 0) {
    $whereClause .= " AND co.id = '$courseFilter'";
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
    co.course_name, co.course_code,
    sect.section_code,
    COUNT(DISTINCT e.id) as enrolled_count
FROM class_sections cs
INNER JOIN subjects s ON cs.subject_id = s.id
INNER JOIN users u ON cs.teacher_id = u.id
INNER JOIN school_years sy ON cs.school_year_id = sy.id
LEFT JOIN colleges col ON cs.college_id = col.id
LEFT JOIN course_sections sect ON cs.course_section_id = sect.id
LEFT JOIN courses co ON sect.course_id = co.id
LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
$whereClause
GROUP BY cs.id
ORDER BY sy.start_date DESC, cs.year_level, cs.semester, s.subject_code, cs.section_name";

$classesResult = $db->query($classesQuery);

// Get data for dropdowns - FILTERED BY DEAN'S COLLEGE
$subjectsQuery = "SELECT DISTINCT s.id, s.subject_code, s.subject_name 
                 FROM subjects s
                 INNER JOIN curriculum c ON s.id = c.subject_id
                 INNER JOIN courses co ON c.course_id = co.id
                 WHERE co.college_id = '$deanCollegeId' AND s.is_active = 1 
                 ORDER BY s.subject_code";
$subjectsResult = $db->query($subjectsQuery);
$subjects = [];
while ($row = $subjectsResult->fetch_assoc()) {
    $subjects[] = $row;
}

// Teachers and Chairpersons from dean's college
$teachersQuery = "SELECT u.id, u.user_id, u.first_name, u.last_name, u.role 
                 FROM users u 
                 WHERE u.role IN ('teacher', 'professor', 'chairperson') 
                 AND u.college_id = '$deanCollegeId' 
                 AND u.is_active = 1 
                 ORDER BY u.role, u.last_name, u.first_name";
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

// Get dean's college info
$collegeQuery = "SELECT id, college_code, college_name FROM colleges WHERE id = '$deanCollegeId'";
$collegeResult = $db->query($collegeQuery);
$collegeInfo = $collegeResult->fetch_assoc();

// Get courses in dean's college
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = '$deanCollegeId' AND is_active = 1 ORDER BY course_name";
$coursesResult = $db->query($coursesQuery);
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}

// Get course sections for dean's college
$sectionsQuery = "SELECT cs.id, cs.section_code, cs.course_id, c.course_code, cs.year_level 
                 FROM course_sections cs
                 INNER JOIN courses c ON cs.course_id = c.id
                 WHERE cs.college_id = '$deanCollegeId' AND cs.is_active = 1
                 ORDER BY c.course_code, cs.year_level, cs.section_code";
$sectionsResult = $db->query($sectionsQuery);
$courseSections = [];
while ($row = $sectionsResult->fetch_assoc()) {
    $courseSections[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Classes - Dean Portal</title>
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
        .college-badge { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 10px 20px; border-radius: 8px; display: inline-block; font-weight: 600; margin-bottom: 15px; }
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
        .class-list { display: flex; flex-direction: column; gap: 12px; }
        .class-row { border: 1px solid #e0e0e0; border-radius: 8px; padding: 15px 20px; transition: all 0.3s; background: white; display: flex; justify-content: space-between; align-items: center; }
        .class-row:hover { box-shadow: 0 2px 8px rgba(0,0,0,0.08); border-color: #667eea; }
        .class-row.inactive { opacity: 0.6; background-color: #fafafa; }
        .class-main { flex: 1; display: flex; align-items: center; gap: 20px; }
        .class-code { font-size: 16px; font-weight: 700; color: #667eea; min-width: 120px; }
        .class-info-block { flex: 1; }
        .class-name { font-size: 14px; color: #333; font-weight: 600; margin-bottom: 4px; }
        .class-meta { font-size: 13px; color: #666; display: flex; gap: 15px; flex-wrap: wrap; }
        .class-meta span { display: inline-flex; align-items: center; gap: 5px; }
        .class-actions-block { display: flex; align-items: center; gap: 8px; }
        .badge { padding: 4px 10px; border-radius: 15px; font-size: 11px; font-weight: 600; white-space: nowrap; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-lecture { background-color: #cce5ff; color: #004085; }
        .badge-laboratory { background-color: #d4edda; color: #155724; }
        .badge-lecture_lab { background-color: #fff3cd; color: #856404; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 900px; max-height: 85vh; overflow-y: auto; }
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
        .student-selection { border: 2px solid #e0e0e0; border-radius: 8px; padding: 15px; max-height: 300px; overflow-y: auto; }
        .student-item { padding: 8px; border-bottom: 1px solid #f0f0f0; display: flex; align-items: center; gap: 10px; }
        .student-item:hover { background-color: #f8f9fa; }
        .student-item input[type="checkbox"] { width: auto; }
        .empty-state { text-align: center; color: #999; padding: 40px; }
        @media (max-width: 768px) {
            .class-row { flex-direction: column; align-items: stretch; }
            .class-main { flex-direction: column; align-items: stretch; }
            .class-actions-block { margin-top: 10px; justify-content: space-between; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Classes - Dean Portal</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <div class="college-badge">
                    <?php echo $collegeInfo['college_code']; ?> - <?php echo $collegeInfo['college_name']; ?>
                </div>
                <h1 class="page-title">Class Section Management</h1>
                <p style="color: #666;">Assign teachers/chairpersons and students to subjects within your college</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                ➕ Create New Class Section
            </button>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Filter by Course:</label>
                        <select name="course" onchange="this.form.submit()">
                            <option value="0">All Courses</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo $course['course_code']; ?>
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
                        <button type="submit" class="btn btn-primary">🔍 Search</button>
                        <a href="manage_classes.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <div class="section">
            <h3 style="margin-bottom: 15px;">All Class Sections (<?php echo $classesResult->num_rows; ?>)</h3>
            
            <?php if ($classesResult->num_rows > 0): ?>
                <div class="class-list">
                    <?php while ($class = $classesResult->fetch_assoc()): ?>
                        <div class="class-row <?php echo $class['is_active'] ? '' : 'inactive'; ?>">
                            <div class="class-main">
                                <div class="class-code"><?php echo htmlspecialchars($class['subject_code']); ?> - <?php echo htmlspecialchars($class['section_name']); ?></div>
                                <div class="class-info-block">
                                    <div class="class-name"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                    <div class="class-meta">
                                        <?php if ($class['course_code']): ?>
                                            <span>📚 <?php echo htmlspecialchars($class['course_code']); ?></span>
                                        <?php endif; ?>
                                        <?php if ($class['section_code']): ?>
                                            <span>👥 <?php echo htmlspecialchars($class['section_code']); ?></span>
                                        <?php endif; ?>
                                        <span>📅 Year <?php echo $class['year_level']; ?>, Sem <?php echo $class['semester']; ?></span>
                                        <span>👨‍🏫 <?php echo htmlspecialchars($class['teacher_name']); ?></span>
                                        <span>🎓 <?php echo $class['enrolled_count']; ?>/<?php echo $class['max_students']; ?> students</span>
                                        <?php if ($class['room']): ?>
                                            <span>🚪 <?php echo htmlspecialchars($class['room']); ?></span>
                                        <?php endif; ?>
                                        <?php if ($class['schedule_day']): ?>
                                            <span>🕐 <?php echo $class['schedule_day']; ?>, <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="class-actions-block">
                                <div>
                                    <span class="badge badge-<?php echo $class['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $class['is_active'] ? '✅ Active' : '⛔ Inactive'; ?>
                                    </span>
                                    <span class="badge badge-<?php echo $class['class_type']; ?>">
                                        <?php echo strtoupper(str_replace('_', ' ', $class['class_type'])); ?>
                                    </span>
                                </div>
                                <div style="display: flex; gap: 5px; margin-top: 8px;">
                                    <button class="btn btn-success btn-sm" onclick='openEditModal(<?php echo json_encode($class); ?>)'>✏️ Edit</button>
                                    <a href="?toggle_status=<?php echo $class['id']; ?>" class="btn btn-warning btn-sm" onclick="return confirm('Change status?')">
                                        <?php echo $class['is_active'] ? '🔒' : '🔓'; ?>
                                    </a>
                                    <a href="?delete=<?php echo $class['id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete? This affects enrollments!')">🗑️</a>
                                </div>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <p class="empty-state">🔭 No class sections found.</p>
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
                        <label>Subject <span class="required">*</span></label>
                        <select name="subject_id" required>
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
                        <input type="text" name="section_name" required placeholder="e.g., CS101-1A">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Teacher/Chairperson <span class="required">*</span></label>
                        <select name="teacher_id" required>
                            <option value="">Select Teacher/Chairperson</option>
                            <?php foreach ($teachers as $teacher): ?>
                                <option value="<?php echo $teacher['id']; ?>">
                                    <?php echo $teacher['last_name']; ?>, <?php echo $teacher['first_name']; ?> (<?php echo ucfirst($teacher['role']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>School Year <span class="required">*</span></label>
                        <select name="school_year_id" required>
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
                        <label>Course <span class="required">*</span></label>
                        <select name="course_id" id="create_course" required onchange="loadCourseSections('create')">
                            <option value="">Select Course</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['id']; ?>">
                                    <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Course Section</label>
                        <select name="course_section_id" id="create_course_section">
                            <option value="">Select Course Section</option>
                            <?php foreach ($courseSections as $sect): ?>
                                <option value="<?php echo $sect['id']; ?>" data-course="<?php echo $sect['course_id']; ?>">
                                    <?php echo $sect['section_code']; ?> (Year <?php echo $sect['year_level']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level <span class="required">*</span></label>
                        <select name="year_level" required id="create_year_level" onchange="loadStudentsBySection('create')">
                            <option value="">Select Year</option>
                            <option value="1">1st Year</option>
                            <option value="2">2nd Year</option>
                            <option value="3">3rd Year</option>
                            <option value="4">4th Year</option>
                            <option value="5">5th Year</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester <span class="required">*</span></label>
                        <select name="semester" required id="create_semester" onchange="loadStudentsBySection('create')">
                            <option value="">Select Semester</option>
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
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Max Students <span class="required">*</span></label>
                        <input type="number" name="max_students" required min="1" value="45">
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
                
                <div class="form-group full-width">
                    <label>Select Students (by Section)</label>
                    <div class="info-badge">
                        <strong>Tip:</strong> Select course section above to filter students. Check students to enroll them in this class.
                    </div>
                    <div class="student-selection" id="create_student_list">
                        <p style="color: #999; text-align: center; padding: 20px;">Select course section to load students</p>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_class" class="btn btn-success">✅ Create Class Section</button>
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
                        <label>Teacher/Chairperson <span class="required">*</span></label>
                        <select name="teacher_id" id="edit_teacher_id" required>
                            <option value="">Select Teacher/Chairperson</option>
                            <?php foreach ($teachers as $teacher): ?>
                                <option value="<?php echo $teacher['id']; ?>">
                                    <?php echo $teacher['last_name']; ?>, <?php echo $teacher['first_name']; ?> (<?php echo ucfirst($teacher['role']); ?>)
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
                        <label>Course Section</label>
                        <select name="course_section_id" id="edit_course_section">
                            <option value="">Select Course Section</option>
                            <?php foreach ($courseSections as $sect): ?>
                                <option value="<?php echo $sect['id']; ?>">
                                    <?php echo $sect['section_code']; ?> (Year <?php echo $sect['year_level']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Class Type <span class="required">*</span></label>
                        <select name="class_type" id="edit_class_type" required>
                            <option value="lecture">Lecture</option>
                            <option value="laboratory">Laboratory</option>
                            <option value="lecture_lab">Lecture + Lab</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level <span class="required">*</span></label>
                        <select name="year_level" id="edit_year_level" required>
                            <option value="">Select Year</option>
                            <option value="1">1st Year</option>
                            <option value="2">2nd Year</option>
                            <option value="3">3rd Year</option>
                            <option value="4">4th Year</option>
                            <option value="5">5th Year</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester <span class="required">*</span></label>
                        <select name="semester" id="edit_semester" required>
                            <option value="">Select Semester</option>
                            <option value="1">1st Semester</option>
                            <option value="2">2nd Semester</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Room</label>
                        <input type="text" name="room" id="edit_room">
                    </div>
                    <div class="form-group">
                        <label>Max Students <span class="required">*</span></label>
                        <input type="number" name="max_students" id="edit_max_students" required min="1">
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
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Start Time</label>
                        <input type="time" name="schedule_time_start" id="edit_schedule_time_start">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>End Time</label>
                        <input type="time" name="schedule_time_end" id="edit_schedule_time_end">
                    </div>
                    <div class="form-group"></div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_class" class="btn btn-success">💾 Update Class Section</button>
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
            document.getElementById('edit_course_section').value = classData.course_section_id || '';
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
        
        function loadCourseSections(mode) {
            const courseSelect = document.getElementById(mode + '_course');
            const sectionSelect = document.getElementById(mode + '_course_section');
            const selectedCourse = courseSelect.value;
            
            Array.from(sectionSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                    return;
                }
                
                const optionCourse = option.getAttribute('data-course');
                if (!selectedCourse || optionCourse === selectedCourse) {
                    option.style.display = 'block';
                } else {
                    option.style.display = 'none';
                }
            });
            
            if (sectionSelect.selectedIndex > 0) {
                const selectedOption = sectionSelect.options[sectionSelect.selectedIndex];
                if (selectedOption.style.display === 'none') {
                    sectionSelect.value = '';
                }
            }
            
            loadStudentsBySection(mode);
        }
        
        function loadStudentsBySection(mode) {
            const sectionSelect = document.getElementById(mode + '_course_section');
            const yearSelect = document.getElementById(mode + '_year_level');
            const semesterSelect = document.getElementById(mode + '_semester');
            const studentList = document.getElementById(mode + '_student_list');
            
            const sectionId = sectionSelect.value;
            const yearLevel = yearSelect.value;
            const semester = semesterSelect.value;
            
            if (!sectionId || !yearLevel || !semester) {
                studentList.innerHTML = '<p style="color: #999; text-align: center; padding: 20px;">Select course section, year level, and semester to load students</p>';
                return;
            }
            
            studentList.innerHTML = '<p style="color: #999; text-align: center; padding: 20px;">Loading students...</p>';
            
            fetch('get_students_by_section.php?section_id=' + sectionId + '&year_level=' + yearLevel + '&semester=' + semester)
                .then(response => response.json())
                .then(data => {
                    if (data.students && data.students.length > 0) {
                        let html = '';
                        data.students.forEach(student => {
                            html += `<div class="student-item">
                                <input type="checkbox" name="selected_students[]" value="${student.id}" id="student_${student.id}">
                                <label for="student_${student.id}" style="cursor: pointer; flex: 1;">
                                    ${student.student_number} - ${student.full_name}
                                </label>
                            </div>`;
                        });
                        studentList.innerHTML = html;
                    } else {
                        studentList.innerHTML = '<p style="color: #999; text-align: center; padding: 20px;">No students found in this section</p>';
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    studentList.innerHTML = '<p style="color: #e74c3c; text-align: center; padding: 20px;">Error loading students</p>';
                });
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