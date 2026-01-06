<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle course creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_course'])) {
    $courseCode = sanitize($_POST['course_code']);
    $courseName = sanitize($_POST['course_name']);
    $description = sanitize($_POST['description']);
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $programDuration = !empty($_POST['program_duration']) ? intval($_POST['program_duration']) : 4;
    $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : null;
    
    if (empty($courseCode) || empty($courseName) || !$collegeId) {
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
                college_id, program_duration, total_units
            ) VALUES (
                '" . $db->escape($courseCode) . "',
                '" . $db->escape($courseName) . "',
                " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
                " . $collegeId . ",
                '$programDuration',
                " . ($totalUnits ? $totalUnits : "NULL") . "
            )";
            
            if ($db->query($insertQuery)) {
                $message = 'Course created successfully!';
                $messageType = 'success';
                logAction('Created Course', 'courses', $db->getLastInsertId(), null, [
                    'course_code' => $courseCode,
                    'college_id' => $collegeId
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
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $programDuration = !empty($_POST['program_duration']) ? intval($_POST['program_duration']) : 4;
    $totalUnits = !empty($_POST['total_units']) ? intval($_POST['total_units']) : null;
    
    if (empty($courseCode) || empty($courseName) || !$collegeId) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $updateQuery = "UPDATE courses SET 
            course_code = '" . $db->escape($courseCode) . "',
            course_name = '" . $db->escape($courseName) . "',
            description = " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
            college_id = " . $collegeId . ",
            program_duration = '$programDuration',
            total_units = " . ($totalUnits ? $totalUnits : "NULL") . "
            WHERE id = '$courseId'";
        
        if ($db->query($updateQuery)) {
            $message = 'Course updated successfully!';
            $messageType = 'success';
            logAction('Updated Course', 'courses', $courseId);
        } else {
            $message = 'Error updating course: ' . $db->getConnection()->error;
            $messageType = 'error';
        }
    }
}

// Handle course activation/deactivation
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE courses SET is_active = NOT is_active WHERE id = '$toggleId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled Course Status', 'courses', $toggleId);
    }
    header('Location: manage_courses.php');
    exit();
}

// Handle course deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM courses WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted Course', 'courses', $deleteId);
    }
    header('Location: manage_courses.php');
    exit();
}

// Get filters
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

$whereClause = "WHERE 1=1";
if ($collegeFilter > 0) {
    $whereClause .= " AND c.college_id = '$collegeFilter'";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (c.course_code LIKE '%$searchEscaped%' OR c.course_name LIKE '%$searchEscaped%')";
}

$coursesQuery = "SELECT c.*, 
    col.college_name, col.college_code,
    (SELECT COUNT(*) FROM users WHERE role = 'student' AND college_id = c.college_id AND is_active = 1) as student_count
FROM courses c
LEFT JOIN colleges col ON c.college_id = col.id
$whereClause 
ORDER BY col.college_name, c.course_code";
$coursesResult = $db->query($coursesQuery);

// Get colleges for dropdown
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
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
        .navbar-left { display:flex;  align-items:center;  gap:10px; }
        .navbar-right a { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }        
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }        
        .container {  margin: 30px; }        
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
        .filter-group input,
        .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .course-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(380px, 1fr)); gap: 20px; margin-top: 20px; }        
        .course-card { border: 2px solid #e0e0e0; border-radius: 10px; padding: 20px; transition: all 0.3s; position: relative; }        
        .course-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.1); border-color: #667eea; }        
        .course-card.inactive { opacity: 0.6; background-color: #f8f9fa; }        
        .course-header { display: flex; justify-content: space-between; align-items: start; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }        
        .course-code { font-size: 22px; font-weight: 700; color: #667eea; }        
        .course-name { font-size: 16px; color: #333; font-weight: 600; margin-bottom: 10px; line-height: 1.4; }        
        .course-info { font-size: 14px; color: #666; margin-bottom: 8px; }        
        .course-info strong { color: #333; display: inline-block; min-width: 120px; }        
        .course-actions { display: flex; gap: 5px; margin-top: 15px; flex-wrap: wrap; }        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }        
        .badge-active { background-color: #d4edda; color: #155724; }        
        .badge-inactive { background-color: #f8d7da; color: #721c24; }        
        .badge-college { background-color: #cce5ff; color: #004085; }        
        .badge-students { background-color: #fff3cd; color: #856404; }        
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
        .required { color: #e74c3c; }        
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }    
    </style>
</head>
<body>
<nav class="navbar">
    <div class="navbar-left">
        <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
        <h1>Manage Courses</h1>
    </div> 
    <div class="navbar-right">
        <a href="dashboard.php">Back to Dashboard</a>
    </div>
</nav>

<div class="container">
    <div class="section">
        <div class="page-header">
            <h1 class="page-title">Course Management</h1>
            <p style="color:#666;">Manage college courses and program information</p>
        </div>
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>
        <button class="btn btn-primary" onclick="openCreateModal()">Add New Course</button>
    </div>

    <div class="section">
        <form method="GET" action="">
            <div class="filter-section">
                <div class="filter-group">
                    <label>Filter by College:</label>
                    <select name="college" onchange="this.form.submit()">
                        <option value="0">All Colleges</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                                <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Search:</label>
                    <input type="text" name="search" placeholder="Course code or name" value="<?php echo htmlspecialchars($searchQuery); ?>">
                </div>
                <div>
                    <button type="submit" class="btn btn-primary">Search</button>
                    <a href="manage_courses.php" class="btn btn-warning">Clear</a>
                </div>
            </div>
        </form>
    </div>

    <div class="section">
        <h3>All Courses (<?php echo $coursesResult->num_rows; ?>)</h3>
        <?php if ($coursesResult->num_rows > 0): ?>
            <div class="course-grid">
                <?php while ($course = $coursesResult->fetch_assoc()): ?>
                    <div class="course-card <?php echo $course['is_active'] ? '' : 'inactive'; ?>">
                        <div class="course-header">
                            <div class="course-code"><?php echo $course['course_code']; ?></div>
                            <span class="badge badge-<?php echo $course['is_active'] ? 'active' : 'inactive'; ?>">
                                <?php echo $course['is_active'] ? 'Active' : 'Inactive'; ?>
                            </span>
                        </div>
                        <div class="course-name"><?php echo $course['course_name']; ?></div>
                        <div class="course-info"><strong>College:</strong> <span class="badge badge-college"><?php echo $course['college_code']; ?></span> <?php echo $course['college_name']; ?></div>
                        <div class="course-info"><strong>Program Duration:</strong> <?php echo $course['program_duration']; ?> years</div>
                        <?php if ($course['total_units']): ?><div class="course-info"><strong>Total Units:</strong> <?php echo $course['total_units']; ?> units</div><?php endif; ?>
                        <div class="course-info"><strong>Enrolled Students:</strong> <span class="badge badge-students"><?php echo $course['student_count']; ?> students</span></div>
                        <?php if ($course['description']): ?><div class="course-info" style="margin-top:10px;border-top:1px dashed #e0e0e0;padding-top:10px;"><em><?php echo nl2br(htmlspecialchars($course['description'])); ?></em></div><?php endif; ?>
                        <div class="course-actions">
                            <button class="btn btn-success btn-sm" onclick='openEditModal(<?php echo json_encode($course); ?>)'>Edit</button>
                            <a href="?toggle_status=<?php echo $course['id']; ?>" class="btn btn-warning btn-sm" onclick="return confirm('Change this course status?')"><?php echo $course['is_active'] ? 'Deactivate' : 'Activate'; ?></a>
                            <a href="?delete=<?php echo $course['id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete this course?')">Delete</a>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <p style="text-align:center;color:#999;padding:40px;">No courses found.</p>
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
            <div class="form-grid">
                <div class="form-group">
                    <label>Course Code <span class="required">*</span></label>
                    <input type="text" name="course_code" required>
                </div>
                <div class="form-group">
                    <label>College <span class="required">*</span></label>
                    <select name="college_id" required>
                        <option value="">Select College</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo $college['id']; ?>"><?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group full-width">
                <label>Course Name <span class="required">*</span></label>
                <input type="text" name="course_name" required>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Program Duration (Years)</label>
                    <input type="number" name="program_duration" value="4" min="1" max="10">
                </div>
                <div class="form-group">
                    <label>Total Units</label>
                    <input type="number" name="total_units" min="1" max="500">
                </div>
            </div>
            <div class="form-group full-width">
                <label>Description</label>
                <textarea name="description"></textarea>
            </div>
            <div style="margin-top:20px;display:flex;gap:10px;">
                <button type="submit" name="create_course" class="btn btn-success">Create</button>
                <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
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
                    <label>Course Code</label>
                    <input type="text" name="course_code" id="edit_course_code" required>
                </div>
                <div class="form-group">
                    <label>College</label>
                    <select name="college_id" id="edit_college_id" required>
                        <option value="">Select College</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo $college['id']; ?>"><?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group full-width">
                <label>Course Name</label>
                <input type="text" name="course_name" id="edit_course_name" required>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Program Duration (Years)</label>
                    <input type="number" name="program_duration" id="edit_program_duration" min="1" max="10">
                </div>
                <div class="form-group">
                    <label>Total Units</label>
                    <input type="number" name="total_units" id="edit_total_units" min="1" max="500">
                </div>
            </div>
            <div class="form-group full-width">
                <label>Description</label>
                <textarea name="description" id="edit_description"></textarea>
            </div>
            <div style="margin-top:20px;display:flex;gap:10px;">
                <button type="submit" name="update_course" class="btn btn-success">Update</button>
                <button type="button" class="btn btn-warning" onclick="closeEditModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal(){document.getElementById('createModal').style.display='block';}
function closeCreateModal(){document.getElementById('createModal').style.display='none';}
function openEditModal(c){
    document.getElementById('edit_course_id').value=c.id;
    document.getElementById('edit_course_code').value=c.course_code;
    document.getElementById('edit_course_name').value=c.course_name;
    document.getElementById('edit_college_id').value=c.college_id;
    document.getElementById('edit_program_duration').value=c.program_duration;
    document.getElementById('edit_total_units').value=c.total_units;
    document.getElementById('edit_description').value=c.description;
    document.getElementById('editModal').style.display='block';
}
function closeEditModal(){document.getElementById('editModal').style.display='none';}
window.onclick=function(e){
    if(e.target.classList.contains('modal')) e.target.style.display='none';
}
</script>
</body>
</html>
