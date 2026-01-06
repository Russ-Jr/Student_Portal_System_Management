<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Dean's College ID
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0) {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}

// Get Dean's College Info
$collegeInfoQuery = "SELECT college_name, college_code FROM colleges WHERE id = ?";
$stmt = $conn->prepare($collegeInfoQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Get all courses in dean's college
$coursesQuery = "SELECT id, course_code, course_name, program_duration FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name";
$stmt = $conn->prepare($coursesQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$coursesResult = $stmt->get_result();

// Selected course for viewing/editing curriculum
$selectedCourseId = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$selectedCourse = null;

if ($selectedCourseId > 0) {
    $courseQuery = "SELECT * FROM courses WHERE id = ? AND college_id = ?";
    $stmt = $conn->prepare($courseQuery);
    $stmt->bind_param("ii", $selectedCourseId, $deanCollegeId);
    $stmt->execute();
    $selectedCourse = $stmt->get_result()->fetch_assoc();
}

// Handle Add Subject to Curriculum
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_subject') {
    $courseId = intval($_POST['course_id']);
    $subjectId = intval($_POST['subject_id']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $isRequired = isset($_POST['is_required']) ? 1 : 0;
    $prerequisiteId = !empty($_POST['prerequisite_id']) ? intval($_POST['prerequisite_id']) : null;
    
    // Verify course belongs to dean's college
    $verifyCourseQuery = "SELECT id FROM courses WHERE id = ? AND college_id = ?";
    $stmt = $conn->prepare($verifyCourseQuery);
    $stmt->bind_param("ii", $courseId, $deanCollegeId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        // Check if subject already exists in curriculum
        $checkQuery = "SELECT id FROM curriculum WHERE course_id = ? AND subject_id = ? AND year_level = ? AND semester = ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("iiii", $courseId, $subjectId, $yearLevel, $semester);
        $stmt->execute();
        
        if ($stmt->get_result()->num_rows === 0) {
            $insertQuery = "INSERT INTO curriculum (course_id, subject_id, year_level, semester, is_required, prerequisite_subject_id) VALUES (?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($insertQuery);
            $stmt->bind_param("iiiiii", $courseId, $subjectId, $yearLevel, $semester, $isRequired, $prerequisiteId);
            
            if ($stmt->execute()) {
                logAction('Added Subject to Curriculum', 'curriculum', $stmt->insert_id);
                $_SESSION['success_message'] = "Subject added to curriculum successfully!";
            } else {
                $_SESSION['error_message'] = "Failed to add subject to curriculum.";
            }
        } else {
            $_SESSION['error_message'] = "Subject already exists in this curriculum slot.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid course selection.";
    }
    
    header("Location: manage_curriculum.php?course_id=$courseId");
    exit();
}

// Handle Remove Subject from Curriculum
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remove_subject') {
    $curriculumId = intval($_POST['curriculum_id']);
    $courseId = intval($_POST['course_id']);
    
    // Verify course belongs to dean's college
    $verifyQuery = "SELECT c.id FROM curriculum c INNER JOIN courses co ON c.course_id = co.id WHERE c.id = ? AND co.college_id = ?";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("ii", $curriculumId, $deanCollegeId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $deleteQuery = "DELETE FROM curriculum WHERE id = ?";
        $stmt = $conn->prepare($deleteQuery);
        $stmt->bind_param("i", $curriculumId);
        
        if ($stmt->execute()) {
            logAction('Removed Subject from Curriculum', 'curriculum', $curriculumId);
            $_SESSION['success_message'] = "Subject removed from curriculum successfully!";
        } else {
            $_SESSION['error_message'] = "Failed to remove subject from curriculum.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid curriculum entry.";
    }
    
    header("Location: manage_curriculum.php?course_id=$courseId");
    exit();
}

// Get curriculum if course is selected
$curriculumByYear = [];
if ($selectedCourseId > 0 && $selectedCourse) {
    $curriculumQuery = "
        SELECT 
            cur.id as curriculum_id,
            cur.year_level,
            cur.semester,
            cur.is_required,
            s.id as subject_id,
            s.subject_code,
            s.subject_name,
            s.units,
            s.subject_type,
            s.lecture_hours,
            s.lab_hours,
            prereq.subject_code as prerequisite_code,
            prereq.subject_name as prerequisite_name
        FROM curriculum cur
        INNER JOIN subjects s ON cur.subject_id = s.id
        LEFT JOIN subjects prereq ON cur.prerequisite_subject_id = prereq.id
        WHERE cur.course_id = ?
        AND cur.is_active = 1
        ORDER BY cur.year_level, cur.semester, s.subject_code
    ";
    $stmt = $conn->prepare($curriculumQuery);
    $stmt->bind_param("i", $selectedCourseId);
    $stmt->execute();
    $curriculumResult = $stmt->get_result();
    
    while ($row = $curriculumResult->fetch_assoc()) {
        $year = $row['year_level'];
        $sem = $row['semester'];
        if (!isset($curriculumByYear[$year])) {
            $curriculumByYear[$year] = [];
        }
        if (!isset($curriculumByYear[$year][$sem])) {
            $curriculumByYear[$year][$sem] = [];
        }
        $curriculumByYear[$year][$sem][] = $row;
    }
}

// Get all available subjects for adding
$allSubjectsQuery = "SELECT id, subject_code, subject_name, units, subject_type FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$allSubjectsResult = $conn->query($allSubjectsQuery);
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
        
        .navbar { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 30px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 4px 15px rgba(22, 160, 133, 0.3); }
        .page-title { font-size: 28px; margin-bottom: 10px; }
        .page-subtitle { font-size: 16px; opacity: 0.9; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; }
        .alert-success { background-color: #d4edda; color: #155724; border-left: 4px solid #28a745; }
        .alert-error { background-color: #f8d7da; color: #721c24; border-left: 4px solid #dc3545; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .section-title { font-size: 20px; color: #333; font-weight: 600; }
        
        .course-selector { margin-bottom: 30px; }
        .course-selector label { display: block; margin-bottom: 8px; font-weight: 600; color: #555; }
        .course-selector select { width: 100%; max-width: 500px; padding: 12px; border: 2px solid #ddd; border-radius: 8px; font-size: 15px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #16a085; color: white; }
        .btn-primary:hover { background-color: #138d75; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .year-section { margin-bottom: 30px; }
        .year-header { background: linear-gradient(135deg, #3498db, #2980b9); color: white; padding: 15px 20px; border-radius: 8px 8px 0 0; font-size: 18px; font-weight: 600; }
        .semester-section { border: 2px solid #3498db; border-radius: 0 0 8px 8px; margin-bottom: 20px; }
        .semester-header { background: #ecf0f1; padding: 12px 20px; font-weight: 600; color: #2c3e50; border-bottom: 2px solid #bdc3c7; }
        
        .subjects-grid { padding: 20px; display: grid; gap: 15px; }
        .subject-card { background: #f8f9fa; padding: 15px; border-radius: 8px; border-left: 4px solid #16a085; display: flex; justify-content: space-between; align-items: center; transition: transform 0.2s; }
        .subject-card:hover { transform: translateX(5px); background: #e9ecef; }
        .subject-info h4 { color: #2c3e50; margin-bottom: 5px; }
        .subject-details { font-size: 13px; color: #666; }
        .subject-actions { display: flex; gap: 10px; align-items: center; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; margin-right: 5px; }
        .badge-required { background-color: #e74c3c; color: white; }
        .badge-elective { background-color: #3498db; color: white; }
        .badge-units { background-color: #95a5a6; color: white; }
        .badge-prereq { background-color: #f39c12; color: white; }
        
        .add-subject-form { background: #f8f9fa; padding: 25px; border-radius: 8px; border: 2px dashed #16a085; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { margin-bottom: 8px; font-weight: 600; color: #555; }
        .form-group select, .form-group input { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group input[type="checkbox"] { width: auto; margin-right: 8px; }
        .checkbox-group { display: flex; align-items: center; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        .total-units { background: #e8f5e9; padding: 15px; border-radius: 8px; margin-top: 15px; }
        .total-units strong { color: #27ae60; font-size: 18px; }
        
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Dean Portal</h1>
        </div>
        <div class="navbar-right">
            <div class="user-info">
                <span>Welcome, <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            </div>
            <a href="dashboard.php" class="logout-btn">Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">📜 Manage Curriculum - <?php echo htmlspecialchars($collegeInfo['college_name']); ?></div>
            <div class="page-subtitle">
                <strong>College:</strong> <?php echo htmlspecialchars($collegeInfo['college_code']); ?>
                | Manage curriculum and degree programs
            </div>
        </div>
        
        <?php if (isset($_SESSION['success_message'])): ?>
            <div class="alert alert-success">
                ✓ <?php echo htmlspecialchars($_SESSION['success_message']); unset($_SESSION['success_message']); ?>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error_message'])): ?>
            <div class="alert alert-error">
                ✗ <?php echo htmlspecialchars($_SESSION['error_message']); unset($_SESSION['error_message']); ?>
            </div>
        <?php endif; ?>
        
        <div class="section">
            <div class="course-selector">
                <label for="courseSelect">Select Course/Program:</label>
                <select id="courseSelect" onchange="if(this.value) window.location.href='manage_curriculum.php?course_id='+this.value;">
                    <option value="">-- Select a Course to Manage Curriculum --</option>
                    <?php 
                    $coursesResult->data_seek(0);
                    while ($course = $coursesResult->fetch_assoc()): 
                    ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $selectedCourseId == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name'] . ' (' . $course['program_duration'] . ' years)'); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
        </div>
        
        <?php if ($selectedCourse): ?>
            <!-- Add Subject Form -->
            <div class="section">
                <div class="section-header">
                    <h2 class="section-title">➕ Add Subject to Curriculum</h2>
                </div>
                
                <form method="POST" class="add-subject-form">
                    <input type="hidden" name="action" value="add_subject">
                    <input type="hidden" name="course_id" value="<?php echo $selectedCourseId; ?>">
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="subject_id">Subject: *</label>
                            <select name="subject_id" id="subject_id" required>
                                <option value="">-- Select Subject --</option>
                                <?php 
                                $allSubjectsResult->data_seek(0);
                                while ($subj = $allSubjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name'] . ' (' . $subj['units'] . ' units)'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="year_level">Year Level: *</label>
                            <select name="year_level" id="year_level" required>
                                <?php for ($i = 1; $i <= $selectedCourse['program_duration']; $i++): ?>
                                    <option value="<?php echo $i; ?>">Year <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="semester">Semester: *</label>
                            <select name="semester" id="semester" required>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="prerequisite_id">Prerequisite (Optional):</label>
                            <select name="prerequisite_id" id="prerequisite_id">
                                <option value="">-- No Prerequisite --</option>
                                <?php 
                                $allSubjectsResult->data_seek(0);
                                while ($subj = $allSubjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group checkbox-group">
                        <input type="checkbox" name="is_required" id="is_required" value="1" checked>
                        <label for="is_required">Required Subject</label>
                    </div>
                    
                    <button type="submit" class="btn btn-primary" style="margin-top: 15px;">Add Subject to Curriculum</button>
                </form>
            </div>
            
            <!-- Display Curriculum -->
            <div class="section">
                <div class="section-header">
                    <h2 class="section-title">📚 Current Curriculum - <?php echo htmlspecialchars($selectedCourse['course_code']); ?></h2>
                </div>
                
                <?php if (empty($curriculumByYear)): ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📖</div>
                        <h3>No Curriculum Defined</h3>
                        <p>Start adding subjects to this course's curriculum using the form above.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($curriculumByYear as $year => $semesters): ?>
                        <div class="year-section">
                            <div class="year-header">
                                📘 Year <?php echo $year; ?>
                            </div>
                            
                            <?php foreach ($semesters as $sem => $subjects): 
                                $semesterUnits = array_sum(array_column($subjects, 'units'));
                            ?>
                                <div class="semester-section">
                                    <div class="semester-header">
                                        Semester <?php echo $sem; ?> (<?php echo count($subjects); ?> subjects)
                                    </div>
                                    
                                    <div class="subjects-grid">
                                        <?php foreach ($subjects as $subject): ?>
                                            <div class="subject-card">
                                                <div class="subject-info">
                                                    <h4><?php echo htmlspecialchars($subject['subject_code'] . ' - ' . $subject['subject_name']); ?></h4>
                                                    <div class="subject-details">
                                                        <span class="badge badge-units"><?php echo $subject['units']; ?> units</span>
                                                        <?php if ($subject['is_required']): ?>
                                                            <span class="badge badge-required">Required</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-elective">Elective</span>
                                                        <?php endif; ?>
                                                        <?php if ($subject['prerequisite_code']): ?>
                                                            <span class="badge badge-prereq">
                                                                Prereq: <?php echo htmlspecialchars($subject['prerequisite_code']); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                        <br>
                                                        <small style="color: #7f8c8d;">
                                                            <?php echo ucfirst($subject['subject_type']); ?> | 
                                                            Lec: <?php echo $subject['lecture_hours']; ?>hrs | 
                                                            Lab: <?php echo $subject['lab_hours']; ?>hrs
                                                        </small>
                                                    </div>
                                                </div>
                                                
                                                <div class="subject-actions">
                                                    <form method="POST" style="display: inline;" onsubmit="return confirm('Remove this subject from curriculum?');">
                                                        <input type="hidden" name="action" value="remove_subject">
                                                        <input type="hidden" name="curriculum_id" value="<?php echo $subject['curriculum_id']; ?>">
                                                        <input type="hidden" name="course_id" value="<?php echo $selectedCourseId; ?>">
                                                        <button type="submit" class="btn btn-danger btn-sm">Remove</button>
                                                    </form>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                        
                                        <div class="total-units">
                                            <strong>Semester Total: <?php echo $semesterUnits; ?> units</strong>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    
                    <?php 
                    // Calculate total units
                    $totalUnits = 0;
                    foreach ($curriculumByYear as $semesters) {
                        foreach ($semesters as $subjects) {
                            $totalUnits += array_sum(array_column($subjects, 'units'));
                        }
                    }
                    ?>
                    <div style="background: #d4edda; padding: 20px; border-radius: 8px; text-align: center; margin-top: 20px;">
                        <h3 style="color: #155724; margin-bottom: 5px;">Total Program Units: <?php echo $totalUnits; ?></h3>
                        <p style="color: #155724; margin: 0;">Required to complete <?php echo htmlspecialchars($selectedCourse['course_name']); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="section">
                <div class="empty-state">
                    <div class="empty-state-icon">🎓</div>
                    <h3>Select a Course</h3>
                    <p>Please select a course from the dropdown above to view and manage its curriculum.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>