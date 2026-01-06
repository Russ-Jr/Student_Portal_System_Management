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
                $subjectId = intval($_POST['subject_id']);
                $yearLevel = intval($_POST['year_level']);
                $semester = intval($_POST['semester']);
                $isRequired = isset($_POST['is_required']) ? 1 : 0;
                $prerequisiteId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
                
                // Check for duplicate
                $checkQuery = "SELECT id FROM curriculum WHERE course_id = ? AND subject_id = ? AND year_level = ? AND semester = ?";
                $checkStmt = $conn->prepare($checkQuery);
                $checkStmt->bind_param("iiii", $courseId, $subjectId, $yearLevel, $semester);
                $checkStmt->execute();
                if ($checkStmt->get_result()->num_rows > 0) {
                    throw new Exception("This subject already exists in the curriculum for this year/semester");
                }
                
                $insertQuery = "INSERT INTO curriculum (course_id, subject_id, year_level, semester, is_required, prerequisite_subject_id) 
                               VALUES (?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($insertQuery);
                $stmt->bind_param("iiiiii", $courseId, $subjectId, $yearLevel, $semester, $isRequired, $prerequisiteId);
                
                if ($stmt->execute()) {
                    logAction("Added Subject to Curriculum", "curriculum", $stmt->insert_id);
                    echo json_encode(['success' => true, 'message' => 'Subject added to curriculum successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'update':
                $id = intval($_POST['id']);
                $yearLevel = intval($_POST['year_level']);
                $semester = intval($_POST['semester']);
                $isRequired = isset($_POST['is_required']) ? 1 : 0;
                $prerequisiteId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
                
                $updateQuery = "UPDATE curriculum SET year_level = ?, semester = ?, is_required = ?, prerequisite_subject_id = ? WHERE id = ?";
                $stmt = $conn->prepare($updateQuery);
                $stmt->bind_param("iiiii", $yearLevel, $semester, $isRequired, $prerequisiteId, $id);
                
                if ($stmt->execute()) {
                    logAction("Updated Curriculum Entry", "curriculum", $id);
                    echo json_encode(['success' => true, 'message' => 'Curriculum updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'delete':
                $id = intval($_POST['id']);
                
                $deleteQuery = "DELETE FROM curriculum WHERE id = ?";
                $stmt = $conn->prepare($deleteQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Removed Subject from Curriculum", "curriculum", $id);
                    echo json_encode(['success' => true, 'message' => 'Subject removed from curriculum']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'toggle_status':
                $id = intval($_POST['id']);
                $toggleQuery = "UPDATE curriculum SET is_active = NOT is_active WHERE id = ?";
                $stmt = $conn->prepare($toggleQuery);
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    logAction("Toggled Curriculum Status", "curriculum", $id);
                    echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
                } else {
                    throw new Exception($stmt->error);
                }
                break;
                
            case 'get_subjects_by_course':
                $courseId = intval($_POST['course_id']);
                $yearLevel = isset($_POST['year_level']) ? intval($_POST['year_level']) : 0;
                
                $query = "SELECT s.id, s.subject_code, s.subject_name 
                         FROM subjects s 
                         WHERE s.is_active = 1";
                
                if ($yearLevel > 0) {
                    $query .= " AND s.id NOT IN (
                        SELECT subject_id FROM curriculum 
                        WHERE course_id = ? AND year_level = ?
                    )";
                }
                
                $query .= " ORDER BY s.subject_code";
                
                $stmt = $conn->prepare($query);
                if ($yearLevel > 0) {
                    $stmt->bind_param("ii", $courseId, $yearLevel);
                }
                $stmt->execute();
                $result = $stmt->get_result();
                
                $subjects = [];
                while ($row = $result->fetch_assoc()) {
                    $subjects[] = $row;
                }
                
                echo json_encode(['success' => true, 'subjects' => $subjects]);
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
$filterCourse = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$filterYear = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$filterSemester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;

// Build query
$query = "SELECT 
    c.id,
    c.course_id,
    c.subject_id,
    c.year_level,
    c.semester,
    c.is_required,
    c.is_active,
    co.course_code,
    co.course_name,
    s.subject_code,
    s.subject_name,
    s.units,
    s.lecture_hours,
    s.lab_hours,
    prereq.subject_code as prerequisite_code,
    prereq.subject_name as prerequisite_name
FROM curriculum c
INNER JOIN courses co ON c.course_id = co.id
INNER JOIN subjects s ON c.subject_id = s.id
LEFT JOIN subjects prereq ON c.prerequisite_subject_id = prereq.id
WHERE 1=1";

$params = [];
$types = "";

if ($filterCourse > 0) {
    $query .= " AND c.course_id = ?";
    $params[] = $filterCourse;
    $types .= "i";
}

if ($filterYear > 0) {
    $query .= " AND c.year_level = ?";
    $params[] = $filterYear;
    $types .= "i";
}

if ($filterSemester > 0) {
    $query .= " AND c.semester = ?";
    $params[] = $filterSemester;
    $types .= "i";
}

$query .= " ORDER BY co.course_code, c.year_level, c.semester, s.subject_code";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$curriculumResult = $stmt->get_result();

// Get courses for filter
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE is_active = 1 ORDER BY course_code";
$coursesResult = $conn->query($coursesQuery);

// Get all subjects for dropdown
$subjectsQuery = "SELECT id, subject_code, subject_name, units FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$subjectsResult = $conn->query($subjectsQuery);

// Calculate curriculum statistics
$statsQuery = "SELECT 
    co.course_code,
    c.year_level,
    c.semester,
    COUNT(DISTINCT c.subject_id) as subject_count,
    SUM(s.units) as total_units
FROM curriculum c
INNER JOIN courses co ON c.course_id = co.id
INNER JOIN subjects s ON c.subject_id = s.id
WHERE c.is_active = 1";

if ($filterCourse > 0) {
    $statsQuery .= " AND c.course_id = ?";
}

$statsQuery .= " GROUP BY co.course_code, c.year_level, c.semester ORDER BY co.course_code, c.year_level, c.semester";

$statsStmt = $conn->prepare($statsQuery);
if ($filterCourse > 0) {
    $statsStmt->bind_param("i", $filterCourse);
}
$statsStmt->execute();
$statsResult = $statsStmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Curriculum - Admin Portal</title>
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
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .stat-header { font-size: 12px; color: #7f8c8d; margin-bottom: 10px; text-transform: uppercase; font-weight: 600; }
        .stat-value { font-size: 24px; font-weight: bold; color: #2c3e50; }
        .stat-footer { font-size: 11px; color: #95a5a6; margin-top: 8px; }
        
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
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: white; margin: 5% auto; padding: 0; border-radius: 10px; width: 90%; max-width: 600px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); }
        .modal-header { padding: 20px; border-bottom: 1px solid #dee2e6; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h3 { color: #2c3e50; margin: 0; }
        .modal-body { padding: 20px; max-height: 60vh; overflow-y: auto; }
        .modal-footer { padding: 15px 20px; border-top: 1px solid #dee2e6; display: flex; justify-content: flex-end; gap: 10px; }
        .close { color: #aaa; font-size: 28px; font-weight: bold; cursor: pointer; }
        .close:hover { color: #000; }
        
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; margin-bottom: 5px; color: #2c3e50; font-weight: 600; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-group small { color: #7f8c8d; font-size: 12px; }
        
        .checkbox-group { display: flex; align-items: center; gap: 10px; }
        .checkbox-group input[type="checkbox"] { width: auto; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        .empty-state-text { font-size: 18px; margin-bottom: 10px; }
        
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .alert-info { background: #d1ecf1; color: #0c5460; border: 1px solid #bee5eb; }
        
        @media (max-width: 768px) {
            .container { margin: 15px; }
            .action-bar { flex-direction: column; align-items: stretch; }
            .filter-group { flex-direction: column; }
            .table-container { overflow-x: auto; }
            table { min-width: 800px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>📋 Curriculum Management</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">Curriculum Management</div>
            <div class="page-subtitle">Design and manage course curricula, subject requirements, and prerequisites</div>
        </div>
        
        <div class="action-bar">
            <div class="filter-group">
                <select id="filterCourse" onchange="applyFilters()">
                    <option value="0">All Courses</option>
                    <?php 
                    $coursesResult->data_seek(0);
                    while ($course = $coursesResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $filterCourse == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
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
                
                <select id="filterSemester" onchange="applyFilters()">
                    <option value="0">All Semesters</option>
                    <option value="1" <?php echo $filterSemester == 1 ? 'selected' : ''; ?>>1st Semester</option>
                    <option value="2" <?php echo $filterSemester == 2 ? 'selected' : ''; ?>>2nd Semester</option>
                </select>
                
                <button class="btn btn-sm btn-warning" onclick="resetFilters()">Reset Filters</button>
            </div>
            
            <button class="btn btn-success" onclick="openAddModal()">+ Add Subject to Curriculum</button>
        </div>
        
        <?php if ($statsResult->num_rows > 0): ?>
        <div class="stats-grid">
            <?php while ($stat = $statsResult->fetch_assoc()): ?>
            <div class="stat-card">
                <div class="stat-header"><?php echo htmlspecialchars($stat['course_code']); ?> - Year <?php echo $stat['year_level']; ?> Sem <?php echo $stat['semester']; ?></div>
                <div class="stat-value"><?php echo $stat['total_units']; ?> units</div>
                <div class="stat-footer"><?php echo $stat['subject_count']; ?> subjects</div>
            </div>
            <?php endwhile; ?>
        </div>
        <?php endif; ?>
        
        <div class="table-container">
            <div class="table-header">
                <h3>Curriculum List</h3>
                <span style="color: #7f8c8d; font-size: 14px;">Total: <?php echo $curriculumResult->num_rows; ?> entries</span>
            </div>
            
            <?php if ($curriculumResult->num_rows > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>Course</th>
                        <th>Subject</th>
                        <th>Year/Sem</th>
                        <th>Units</th>
                        <th>Type</th>
                        <th>Prerequisite</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($item = $curriculumResult->fetch_assoc()): ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($item['course_code']); ?></strong><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($item['course_name']); ?></small>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($item['subject_code']); ?></strong><br>
                            <small style="color: #7f8c8d;"><?php echo htmlspecialchars($item['subject_name']); ?></small>
                        </td>
                        <td>
                            <span class="badge badge-info">Year <?php echo $item['year_level']; ?></span>
                            <span class="badge badge-info">Sem <?php echo $item['semester']; ?></span>
                        </td>
                        <td><?php echo $item['units']; ?> (<?php echo $item['lecture_hours']; ?>L + <?php echo $item['lab_hours']; ?>Lab)</td>
                        <td>
                            <?php if ($item['is_required']): ?>
                                <span class="badge badge-danger">Required</span>
                            <?php else: ?>
                                <span class="badge badge-warning">Elective</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($item['prerequisite_code']): ?>
                                <small><?php echo htmlspecialchars($item['prerequisite_code']); ?></small>
                            <?php else: ?>
                                <small style="color: #95a5a6;">None</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($item['is_active']): ?>
                                <span class="badge badge-success">Active</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-primary" onclick='openEditModal(<?php echo json_encode($item); ?>)'>Edit</button>
                            <button class="btn btn-sm btn-warning" onclick="toggleStatus(<?php echo $item['id']; ?>)">
                                <?php echo $item['is_active'] ? 'Deactivate' : 'Activate'; ?>
                            </button>
                            <button class="btn btn-sm btn-danger" onclick="deleteEntry(<?php echo $item['id']; ?>)">Delete</button>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">📚</div>
                <div class="empty-state-text">No curriculum entries found</div>
                <p>Start by adding subjects to a course curriculum</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add/Edit Modal -->
    <div id="curriculumModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="modalTitle">Add Subject to Curriculum</h3>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="curriculumForm">
                    <input type="hidden" id="entryId" name="id">
                    <input type="hidden" id="formAction" name="action" value="add">
                    
                    <div class="form-group">
                        <label>Course *</label>
                        <select id="courseId" name="course_id" required onchange="loadAvailableSubjects()">
                            <option value="">Select Course</option>
                            <?php 
                            $coursesResult->data_seek(0);
                            while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $course['id']; ?>">
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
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
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                        <div class="form-group">
                            <label>Year Level *</label>
                            <select id="yearLevel" name="year_level" required onchange="loadAvailableSubjects()">
                                <option value="">Select Year</option>
                                <option value="1">1st Year</option>
                                <option value="2">2nd Year</option>
                                <option value="3">3rd Year</option>
                                <option value="4">4th Year</option>
                                <option value="5">5th Year</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Semester *</label>
                            <select id="semester" name="semester" required>
                                <option value="">Select Semester</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Prerequisite Subject</label>
                        <select id="prerequisiteId" name="prerequisite_subject_id">
                            <option value="">None</option>
                            <?php 
                            $subjectsResult->data_seek(0);
                            while ($subject = $subjectsResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $subject['id']; ?>">
                                    <?php echo htmlspecialchars($subject['subject_code'] . ' - ' . $subject['subject_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                        <small>Select prerequisite subject (if any)</small>
                    </div>
                    
                    <div class="form-group">
                        <div class="checkbox-group">
                            <input type="checkbox" id="isRequired" name="is_required" checked>
                            <label for="isRequired" style="margin: 0;">Required Subject</label>
                        </div>
                        <small>Uncheck if this is an elective subject</small>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger" onclick="closeModal()">Cancel</button>
                <button type="button" class="btn btn-success" onclick="submitForm()">Save</button>
            </div>
        </div>
    </div>
    
    <script>
        function openAddModal() {
            document.getElementById('modalTitle').textContent = 'Add Subject to Curriculum';
            document.getElementById('curriculumForm').reset();
            document.getElementById('formAction').value = 'add';
            document.getElementById('entryId').value = '';
            document.getElementById('curriculumModal').style.display = 'block';
        }
        
        function openEditModal(data) {
            document.getElementById('modalTitle').textContent = 'Edit Curriculum Entry';
            document.getElementById('formAction').value = 'update';
            document.getElementById('entryId').value = data.id;
            document.getElementById('courseId').value = data.course_id;
            document.getElementById('courseId').disabled = true; // Can't change course
            document.getElementById('subjectId').value = data.subject_id;
            document.getElementById('subjectId').disabled = true; // Can't change subject
            document.getElementById('yearLevel').value = data.year_level;
            document.getElementById('semester').value = data.semester;
            document.getElementById('prerequisiteId').value = data.prerequisite_subject_id || '';
            document.getElementById('isRequired').checked = data.is_required == 1;
            document.getElementById('curriculumModal').style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('curriculumModal').style.display = 'none';
            document.getElementById('courseId').disabled = false;
            document.getElementById('subjectId').disabled = false;
        }
        
        function submitForm() {
            const form = document.getElementById('curriculumForm');
            const formData = new FormData(form);
            
            // Validate
            if (!formData.get('course_id') || !formData.get('subject_id') || !formData.get('year_level') || !formData.get('semester')) {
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
            if (!confirm('Are you sure you want to change the status of this curriculum entry?')) {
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
        
        function deleteEntry(id) {
            if (!confirm('Are you sure you want to remove this subject from the curriculum? This action cannot be undone.')) {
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
        
        function applyFilters() {
            const course = document.getElementById('filterCourse').value;
            const year = document.getElementById('filterYear').value;
            const semester = document.getElementById('filterSemester').value;
            
            let url = 'manage_curriculum.php?';
            if (course > 0) url += 'course_id=' + course + '&';
            if (year > 0) url += 'year_level=' + year + '&';
            if (semester > 0) url += 'semester=' + semester;
            
            window.location.href = url;
        }
        
        function resetFilters() {
            window.location.href = 'manage_curriculum.php';
        }
        
        function loadAvailableSubjects() {
            const courseId = document.getElementById('courseId').value;
            const yearLevel = document.getElementById('yearLevel').value;
            
            if (!courseId || !yearLevel) return;
            
            const formData = new FormData();
            formData.append('action', 'get_subjects_by_course');
            formData.append('course_id', courseId);
            formData.append('year_level', yearLevel);
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const subjectSelect = document.getElementById('subjectId');
                    subjectSelect.innerHTML = '<option value="">Select Subject</option>';
                    
                    data.subjects.forEach(subject => {
                        const option = document.createElement('option');
                        option.value = subject.id;
                        option.textContent = subject.subject_code + ' - ' + subject.subject_name;
                        subjectSelect.appendChild(option);
                    });
                }
            })
            .catch(error => {
                console.error('Error:', error);
            });
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('curriculumModal');
            if (event.target == modal) {
                closeModal();
            }
        }
    </script>
</body>
</html>