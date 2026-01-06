<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin', 'dean', 'chairperson']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Get selected course
$selectedCourseId = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;

// Handle curriculum item creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_to_curriculum'])) {
    $courseId = intval($_POST['course_id']);
    $subjectId = intval($_POST['subject_id']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $isRequired = isset($_POST['is_required']) ? 1 : 0;
    $prerequisiteSubjectId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
    
    if (empty($courseId) || empty($subjectId) || empty($yearLevel) || empty($semester)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        // Check if already exists
        $checkQuery = "SELECT id FROM curriculum WHERE course_id = '$courseId' AND subject_id = '$subjectId' AND year_level = '$yearLevel' AND semester = '$semester'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'This subject is already in the curriculum for this year/semester.';
            $messageType = 'error';
        } else {
            $insertQuery = "INSERT INTO curriculum (course_id, subject_id, year_level, semester, is_required, prerequisite_subject_id) 
                           VALUES ('$courseId', '$subjectId', '$yearLevel', '$semester', '$isRequired', " . ($prerequisiteSubjectId ? $prerequisiteSubjectId : "NULL") . ")";
            
            if ($db->query($insertQuery)) {
                $message = 'Subject added to curriculum successfully!';
                $messageType = 'success';
                logAction('Added to Curriculum', 'curriculum', $db->getLastInsertId());
            } else {
                $message = 'Error adding to curriculum: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle curriculum item update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_curriculum'])) {
    $curriculumId = intval($_POST['curriculum_id']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $isRequired = isset($_POST['is_required']) ? 1 : 0;
    $prerequisiteSubjectId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
    
    $updateQuery = "UPDATE curriculum SET 
        year_level = '$yearLevel',
        semester = '$semester',
        is_required = '$isRequired',
        prerequisite_subject_id = " . ($prerequisiteSubjectId ? $prerequisiteSubjectId : "NULL") . "
        WHERE id = '$curriculumId'";
    
    if ($db->query($updateQuery)) {
        $message = 'Curriculum updated successfully!';
        $messageType = 'success';
        logAction('Updated Curriculum', 'curriculum', $curriculumId);
    } else {
        $message = 'Error updating curriculum: ' . $db->getConnection()->error;
        $messageType = 'error';
    }
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM curriculum WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        $message = 'Subject removed from curriculum successfully!';
        $messageType = 'success';
        logAction('Deleted from Curriculum', 'curriculum', $deleteId);
    }
    header('Location: manage_curriculum.php?course_id=' . $selectedCourseId);
    exit();
}

// Get all courses
$coursesQuery = "SELECT c.*, col.college_name, col.college_code 
                FROM courses c 
                LEFT JOIN colleges col ON c.college_id = col.id 
                WHERE c.is_active = 1 
                ORDER BY col.college_name, c.course_code";
$coursesResult = $db->query($coursesQuery);
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}

// Get selected course details
$selectedCourse = null;
if ($selectedCourseId > 0) {
    $courseQuery = "SELECT c.*, col.college_name 
                   FROM courses c 
                   LEFT JOIN colleges col ON c.college_id = col.id 
                   WHERE c.id = '$selectedCourseId'";
    $courseResult = $db->query($courseQuery);
    $selectedCourse = $courseResult->fetch_assoc();
}

// Get curriculum for selected course
$curriculumData = [];
if ($selectedCourseId > 0) {
    $curriculumQuery = "SELECT 
        cur.*,
        s.subject_code, s.subject_name, s.units, s.subject_type,
        s.lecture_hours, s.lab_hours,
        prereq.subject_code as prereq_code, prereq.subject_name as prereq_name
    FROM curriculum cur
    INNER JOIN subjects s ON cur.subject_id = s.id
    LEFT JOIN subjects prereq ON cur.prerequisite_subject_id = prereq.id
    WHERE cur.course_id = '$selectedCourseId'
    ORDER BY cur.year_level, cur.semester, s.subject_code";
    
    $curriculumResult = $db->query($curriculumQuery);
    while ($row = $curriculumResult->fetch_assoc()) {
        $key = $row['year_level'] . '-' . $row['semester'];
        if (!isset($curriculumData[$key])) {
            $curriculumData[$key] = [];
        }
        $curriculumData[$key][] = $row;
    }
}

// Get all subjects for dropdown
$subjectsQuery = "SELECT id, subject_code, subject_name, units, subject_type FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$subjectsResult = $db->query($subjectsQuery);
$subjects = [];
while ($row = $subjectsResult->fetch_assoc()) {
    $subjects[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Curriculum - <?php echo SITE_NAME; ?></title>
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
        .course-selector { margin-bottom: 20px; }
        .course-selector label { display: block; margin-bottom: 10px; font-weight: 600; font-size: 16px; }
        .course-selector select { width: 100%; max-width: 500px; padding: 12px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .course-info { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
        .course-info h2 { font-size: 24px; margin-bottom: 5px; }
        .course-info p { opacity: 0.9; }
        .year-section { margin-bottom: 30px; }
        .year-header { background: #667eea; color: white; padding: 15px 20px; border-radius: 8px; margin-bottom: 15px; display: flex; justify-content: space-between; align-items: center; }
        .year-title { font-size: 20px; font-weight: 600; }
        .semester-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(500px, 1fr)); gap: 20px; }
        .semester-card { border: 2px solid #e0e0e0; border-radius: 8px; padding: 20px; }
        .semester-header { background: #f8f9fa; padding: 10px 15px; border-radius: 5px; margin-bottom: 15px; font-weight: 600; color: #667eea; }
        .subject-list { list-style: none; }
        .subject-item { padding: 12px; border-bottom: 1px solid #f0f0f0; display: flex; justify-content: space-between; align-items: start; }
        .subject-item:last-child { border-bottom: none; }
        .subject-info { flex: 1; }
        .subject-code { font-weight: 600; color: #667eea; font-size: 14px; }
        .subject-name { color: #333; font-size: 14px; margin: 3px 0; }
        .subject-details { font-size: 12px; color: #666; }
        .subject-actions { display: flex; gap: 5px; }
        .badge { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; margin-right: 5px; }
        .badge-required { background-color: #fee; color: #c33; }
        .badge-elective { background-color: #efe; color: #3c3; }
        .badge-major { background-color: #667eea; color: white; }
        .badge-minor { background-color: #95a5a6; color: white; }
        .badge-ge { background-color: #e67e22; color: white; }
        .badge-nstp { background-color: #27ae60; color: white; }
        .badge-pe { background-color: #f39c12; color: white; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 700px; }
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
        .checkbox-group { display: flex; align-items: center; gap: 10px; }
        .checkbox-group input[type="checkbox"] { width: auto; }
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; opacity: 0.3; }
        .summary-box { background: #f8f9fa; padding: 15px; border-radius: 5px; margin-top: 15px; }
        .summary-item { display: flex; justify-content: space-between; padding: 5px 0; font-size: 14px; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Curriculum</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Curriculum Management</h1>
                <p style="color: #666;">Design course curriculum by assigning subjects to year levels and semesters</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="course-selector">
                <label>Select Course to Manage Curriculum:</label>
                <select onchange="window.location.href='manage_curriculum.php?course_id=' + this.value">
                    <option value="0">-- Select a Course --</option>
                    <?php foreach ($courses as $course): ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $selectedCourseId == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                            <?php if ($course['college_name']): ?>
                                (<?php echo $course['college_code']; ?>)
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        
        <?php if ($selectedCourse): ?>
            <div class="course-info">
                <h2><?php echo $selectedCourse['course_code']; ?> - <?php echo $selectedCourse['course_name']; ?></h2>
                <p>
                    College: <?php echo $selectedCourse['college_name']; ?> | 
                    Duration: <?php echo $selectedCourse['program_duration']; ?> years
                    <?php if ($selectedCourse['total_units']): ?>
                        | Total Units: <?php echo $selectedCourse['total_units']; ?>
                    <?php endif; ?>
                </p>
            </div>
            
            <div class="section">
                <button class="btn btn-primary" onclick="openAddModal()">
                    Add Subject to Curriculum
                </button>
            </div>
            
            <?php if (empty($curriculumData)): ?>
                <div class="section">
                    <div class="empty-state">
                        <div class="empty-state-icon">📚</div>
                        <h3>No Curriculum Defined Yet</h3>
                        <p>Start building the curriculum by adding subjects for each year level and semester.</p>
                        <button class="btn btn-primary" onclick="openAddModal()" style="margin-top: 20px;">
                            Add First Subject
                        </button>
                    </div>
                </div>
            <?php else: ?>
                <?php for ($year = 1; $year <= $selectedCourse['program_duration']; $year++): ?>
                    <div class="section year-section">
                        <div class="year-header">
                            <div class="year-title">Year <?php echo $year; ?></div>
                            <button class="btn btn-success btn-sm" onclick="openAddModal(<?php echo $year; ?>, 1)">
                                Add Subject
                            </button>
                        </div>
                        
                        <div class="semester-grid">
                            <?php for ($sem = 1; $sem <= 2; $sem++): ?>
                                <?php
                                $key = $year . '-' . $sem;
                                $semesterSubjects = $curriculumData[$key] ?? [];
                                $semesterUnits = array_sum(array_column($semesterSubjects, 'units'));
                                ?>
                                <div class="semester-card">
                                    <div class="semester-header">
                                        Semester <?php echo $sem; ?> (<?php echo count($semesterSubjects); ?> subjects, <?php echo $semesterUnits; ?> units)
                                    </div>
                                    
                                    <?php if (empty($semesterSubjects)): ?>
                                        <p style="text-align: center; color: #999; padding: 20px;">No subjects yet</p>
                                    <?php else: ?>
                                        <ul class="subject-list">
                                            <?php foreach ($semesterSubjects as $item): ?>
                                                <li class="subject-item">
                                                    <div class="subject-info">
                                                        <div class="subject-code"><?php echo $item['subject_code']; ?></div>
                                                        <div class="subject-name"><?php echo $item['subject_name']; ?></div>
                                                        <div class="subject-details">
                                                            <span class="badge badge-<?php echo $item['subject_type']; ?>">
                                                                <?php echo strtoupper(str_replace('_', ' ', $item['subject_type'])); ?>
                                                            </span>
                                                            <span class="badge badge-<?php echo $item['is_required'] ? 'required' : 'elective'; ?>">
                                                                <?php echo $item['is_required'] ? 'REQUIRED' : 'ELECTIVE'; ?>
                                                            </span>
                                                            <?php echo $item['units']; ?> units | 
                                                            Lecture: <?php echo $item['lecture_hours']; ?>hrs | 
                                                            Lab: <?php echo $item['lab_hours']; ?>hrs
                                                            <?php if ($item['prereq_code']): ?>
                                                                <br>Prerequisite: <?php echo $item['prereq_code']; ?> - <?php echo $item['prereq_name']; ?>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                    <div class="subject-actions">
                                                        <button class="btn btn-success btn-sm" 
                                                                onclick='openEditModal(<?php echo json_encode($item); ?>)'>
                                                            Edit
                                                        </button>
                                                        <a href="?course_id=<?php echo $selectedCourseId; ?>&delete=<?php echo $item['id']; ?>" 
                                                           class="btn btn-danger btn-sm"
                                                           onclick="return confirm('Remove this subject from curriculum?')">
                                                            Remove
                                                        </a>
                                                    </div>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                <?php endfor; ?>
                
                <!-- Curriculum Summary -->
                <div class="section">
                    <h3 style="margin-bottom: 15px;">Curriculum Summary</h3>
                    <div class="summary-box">
                        <?php
                        $totalSubjects = 0;
                        $totalUnits = 0;
                        $requiredCount = 0;
                        $electiveCount = 0;
                        
                        foreach ($curriculumData as $subjects) {
                            foreach ($subjects as $subj) {
                                $totalSubjects++;
                                $totalUnits += $subj['units'];
                                if ($subj['is_required']) {
                                    $requiredCount++;
                                } else {
                                    $electiveCount++;
                                }
                            }
                        }
                        ?>
                        <div class="summary-item">
                            <strong>Total Subjects:</strong>
                            <span><?php echo $totalSubjects; ?></span>
                        </div>
                        <div class="summary-item">
                            <strong>Total Units:</strong>
                            <span><?php echo $totalUnits; ?> units</span>
                        </div>
                        <div class="summary-item">
                            <strong>Required Subjects:</strong>
                            <span><?php echo $requiredCount; ?></span>
                        </div>
                        <div class="summary-item">
                            <strong>Elective Subjects:</strong>
                            <span><?php echo $electiveCount; ?></span>
                        </div>
                        <?php if ($selectedCourse['total_units'] && $totalUnits != $selectedCourse['total_units']): ?>
                            <div class="summary-item" style="color: #e74c3c; font-weight: 600;">
                                <strong>⚠️ Units Mismatch:</strong>
                                <span>Expected: <?php echo $selectedCourse['total_units']; ?> | Current: <?php echo $totalUnits; ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    
    <!-- Add to Curriculum Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Add Subject to Curriculum</h2>
                <span class="close-btn" onclick="closeAddModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="course_id" value="<?php echo $selectedCourseId; ?>">
                
                <div class="form-group full-width">
                    <label>Subject <span class="required">*</span></label>
                    <select name="subject_id" required>
                        <option value="">Select Subject</option>
                        <?php foreach ($subjects as $subj): ?>
                            <option value="<?php echo $subj['id']; ?>">
                                <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?> 
                                (<?php echo $subj['units']; ?> units, <?php echo strtoupper($subj['subject_type']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level <span class="required">*</span></label>
                        <select name="year_level" id="add_year_level" required>
                            <option value="">Select Year</option>
                            <?php for ($y = 1; $y <= ($selectedCourse['program_duration'] ?? 5); $y++): ?>
                                <option value="<?php echo $y; ?>">Year <?php echo $y; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester <span class="required">*</span></label>
                        <select name="semester" id="add_semester" required>
                            <option value="">Select Semester</option>
                            <option value="1">1st Semester</option>
                            <option value="2">2nd Semester</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Prerequisite Subject</label>
                    <select name="prerequisite_subject_id">
                        <option value="">None</option>
                        <?php foreach ($subjects as $subj): ?>
                            <option value="<?php echo $subj['id']; ?>">
                                <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group full-width">
                    <div class="checkbox-group">
                        <input type="checkbox" name="is_required" id="add_is_required" checked>
                        <label for="add_is_required" style="margin: 0;">Required Subject</label>
                    </div>
                </div>
                
                <div class="info-badge">
                    <strong>Note:</strong> Required subjects must be taken by all students. Elective subjects are optional choices.
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="add_to_curriculum" class="btn btn-success">Add to Curriculum</button>
                    <button type="button" class="btn btn-warning" onclick="closeAddModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Curriculum Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit Curriculum Item</h2>
                <span class="close-btn" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="curriculum_id" id="edit_curriculum_id">
                
                <div class="form-group full-width">
                    <label>Subject</label>
                    <input type="text" id="edit_subject_display" disabled style="background: #f0f0f0;">
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Year Level <span class="required">*</span></label>
                        <select name="year_level" id="edit_year_level" required>
                            <?php for ($y = 1; $y <= ($selectedCourse['program_duration'] ?? 5); $y++): ?>
                                <option value="<?php echo $y; ?>">Year <?php echo $y; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Semester <span class="required">*</span></label>
                        <select name="semester" id="edit_semester" required>
                            <option value="1">1st Semester</option>
                            <option value="2">2nd Semester</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Prerequisite Subject</label>
                    <select name="prerequisite_subject_id" id="edit_prerequisite">
                        <option value="">None</option>
                        <?php foreach ($subjects as $subj): ?>
                            <option value="<?php echo $subj['id']; ?>">
                                <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group full-width">
                    <div class="checkbox-group">
                        <input type="checkbox" name="is_required" id="edit_is_required">
                        <label for="edit_is_required" style="margin: 0;">Required Subject</label>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_curriculum" class="btn btn-success">Update</button>
                    <button type="button" class="btn btn-warning" onclick="closeEditModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        function openAddModal(year = null, semester = null) {
            if (year) {
                document.getElementById('add_year_level').value = year;
            }
            if (semester) {
                document.getElementById('add_semester').value = semester;
            }
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
            document.querySelector('#addModal form').reset();
        }
        
        function openEditModal(item) {
            document.getElementById('edit_curriculum_id').value = item.id;
            document.getElementById('edit_subject_display').value = item.subject_code + ' - ' + item.subject_name;
            document.getElementById('edit_year_level').value = item.year_level;
            document.getElementById('edit_semester').value = item.semester;
            document.getElementById('edit_prerequisite').value = item.prerequisite_subject_id || '';
            document.getElementById('edit_is_required').checked = item.is_required == 1;
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            if (event.target == addModal) {
                closeAddModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
        }
    </script>
</body>
</html>