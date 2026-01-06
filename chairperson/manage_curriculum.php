<?php
require_once '../config.php';
startSecureSession();
requireRole(['chairperson']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Chairperson's College ID and Course ID
$chairCollegeId = $user['college_id'] ?? 0;
$chairCourseId = $user['course_id'] ?? 0;

if ($chairCollegeId <= 0 || $chairCourseId <= 0) {
    die("Error: Chairperson account is not properly assigned to a college and course. Please contact the system administrator.");
}

// Get Chairperson's Course Info
$courseQuery = "
    SELECT 
        c.college_name, 
        c.college_code,
        co.course_code,
        co.course_name,
        co.program_duration
    FROM colleges c
    INNER JOIN courses co ON c.id = co.college_id
    WHERE c.id = ? AND co.id = ?
";
$stmt = $conn->prepare($courseQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$courseInfo = $stmt->get_result()->fetch_assoc();

// Handle Add Subject to Curriculum
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_subject') {
    $subjectId = intval($_POST['subject_id']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $isRequired = isset($_POST['is_required']) ? 1 : 0;
    $prerequisiteId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
    
    // Check if subject already exists in curriculum
    $checkQuery = "SELECT id FROM curriculum WHERE course_id = ? AND subject_id = ? AND year_level = ? AND semester = ?";
    $stmt = $conn->prepare($checkQuery);
    $stmt->bind_param("iiii", $chairCourseId, $subjectId, $yearLevel, $semester);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $_SESSION['error_message'] = "Subject already exists in this year/semester!";
    } else {
        $insertQuery = "
            INSERT INTO curriculum (course_id, subject_id, year_level, semester, is_required, prerequisite_subject_id) 
            VALUES (?, ?, ?, ?, ?, ?)
        ";
        $stmt = $conn->prepare($insertQuery);
        $stmt->bind_param("iiiiii", $chairCourseId, $subjectId, $yearLevel, $semester, $isRequired, $prerequisiteId);
        
        if ($stmt->execute()) {
            logAction('Added Subject to Curriculum', 'curriculum', $stmt->insert_id);
            $_SESSION['success_message'] = "Subject added to curriculum successfully!";
        } else {
            $_SESSION['error_message'] = "Failed to add subject to curriculum.";
        }
    }
    
    header("Location: manage_curriculum.php");
    exit();
}

// Handle Update Curriculum Item
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_subject') {
    $curriculumId = intval($_POST['curriculum_id']);
    $yearLevel = intval($_POST['year_level']);
    $semester = intval($_POST['semester']);
    $isRequired = isset($_POST['is_required']) ? 1 : 0;
    $prerequisiteId = !empty($_POST['prerequisite_subject_id']) ? intval($_POST['prerequisite_subject_id']) : null;
    
    // Verify curriculum belongs to chairperson's course
    $verifyQuery = "SELECT id FROM curriculum WHERE id = ? AND course_id = ?";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("ii", $curriculumId, $chairCourseId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $updateQuery = "
            UPDATE curriculum 
            SET year_level = ?, semester = ?, is_required = ?, prerequisite_subject_id = ?
            WHERE id = ?
        ";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("iiiii", $yearLevel, $semester, $isRequired, $prerequisiteId, $curriculumId);
        
        if ($stmt->execute()) {
            logAction('Updated Curriculum', 'curriculum', $curriculumId);
            $_SESSION['success_message'] = "Curriculum updated successfully!";
        } else {
            $_SESSION['error_message'] = "Failed to update curriculum.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid curriculum selection.";
    }
    
    header("Location: manage_curriculum.php");
    exit();
}

// Handle Remove Subject from Curriculum
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remove_subject') {
    $curriculumId = intval($_POST['curriculum_id']);
    
    // Verify curriculum belongs to chairperson's course
    $verifyQuery = "SELECT id FROM curriculum WHERE id = ? AND course_id = ?";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("ii", $curriculumId, $chairCourseId);
    $stmt->execute();
    
    if ($stmt->get_result()->num_rows > 0) {
        $deleteQuery = "UPDATE curriculum SET is_active = 0 WHERE id = ?";
        $stmt = $conn->prepare($deleteQuery);
        $stmt->bind_param("i", $curriculumId);
        
        if ($stmt->execute()) {
            logAction('Removed Subject from Curriculum', 'curriculum', $curriculumId);
            $_SESSION['success_message'] = "Subject removed from curriculum!";
        } else {
            $_SESSION['error_message'] = "Failed to remove subject.";
        }
    } else {
        $_SESSION['error_message'] = "Invalid curriculum selection.";
    }
    
    header("Location: manage_curriculum.php");
    exit();
}

// Get filter parameters
$filterYearLevel = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$filterSemester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$filterType = isset($_GET['type']) ? trim($_GET['type']) : '';

// Get curriculum for this course
$curriculumQuery = "
    SELECT 
        c.id as curriculum_id,
        c.year_level,
        c.semester,
        c.is_required,
        c.prerequisite_subject_id,
        s.id as subject_id,
        s.subject_code,
        s.subject_name,
        s.units,
        s.subject_type,
        s.lecture_hours,
        s.lab_hours,
        ps.subject_code as prerequisite_code,
        ps.subject_name as prerequisite_name
    FROM curriculum c
    INNER JOIN subjects s ON c.subject_id = s.id
    LEFT JOIN subjects ps ON c.prerequisite_subject_id = ps.id
    WHERE c.course_id = ?
    AND c.is_active = 1
";

$params = [$chairCourseId];
$types = "i";

if ($filterYearLevel > 0) {
    $curriculumQuery .= " AND c.year_level = ?";
    $params[] = $filterYearLevel;
    $types .= "i";
}

if ($filterSemester > 0) {
    $curriculumQuery .= " AND c.semester = ?";
    $params[] = $filterSemester;
    $types .= "i";
}

if (!empty($filterType)) {
    $curriculumQuery .= " AND s.subject_type = ?";
    $params[] = $filterType;
    $types .= "s";
}

$curriculumQuery .= " ORDER BY c.year_level, c.semester, s.subject_code";

$stmt = $conn->prepare($curriculumQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$curriculumResult = $stmt->get_result();

// Get all available subjects
$subjectsQuery = "SELECT id, subject_code, subject_name, units, subject_type FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$subjectsResult = $conn->query($subjectsQuery);

// Calculate total units per year/semester
$unitsQuery = "
    SELECT 
        c.year_level,
        c.semester,
        SUM(s.units) as total_units,
        COUNT(*) as subject_count
    FROM curriculum c
    INNER JOIN subjects s ON c.subject_id = s.id
    WHERE c.course_id = ?
    AND c.is_active = 1
    GROUP BY c.year_level, c.semester
    ORDER BY c.year_level, c.semester
";
$stmt = $conn->prepare($unitsQuery);
$stmt->bind_param("i", $chairCourseId);
$stmt->execute();
$unitsResult = $stmt->get_result();

// Organize units by year and semester
$unitsByYearSem = [];
while ($row = $unitsResult->fetch_assoc()) {
    $unitsByYearSem[$row['year_level']][$row['semester']] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Curriculum - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #8e44ad;
            --primary-dark: #6c3483;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --success: #27ae60;
            --danger: #e74c3c;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
        }

        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .navbar-right { display: flex; gap: 15px; align-items: center; }
        .nav-link { 
            color: var(--text-light); 
            text-decoration: none; 
            font-size: 14px; 
            font-weight: 500;
            transition: color 0.2s;
        }
        .nav-link:hover { color: var(--primary); }
        .nav-link.danger { color: var(--danger); }

        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        .page-header {
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .page-meta {
            font-size: 13px;
            color: var(--text-light);
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }

        .alert {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-success {
            background: #d4edda;
            border-left-color: var(--success);
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            border-left-color: var(--danger);
            color: #721c24;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        .stat-card {
            background: var(--white);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
        }
        .stat-value {
            font-size: 28px;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 5px;
        }
        .stat-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }
        .stat-sublabel {
            font-size: 10px;
            color: #999;
            margin-top: 3px;
        }

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }

        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .filter-bar select {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 140px;
        }

        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s;
        }
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        .btn-primary:hover {
            background: var(--primary-dark);
        }
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        .btn-secondary:hover {
            background: #7f8c8d;
        }
        .btn-success {
            background: var(--success);
            color: white;
        }
        .btn-success:hover {
            background: #229954;
        }
        .btn-danger {
            background: var(--danger);
            color: white;
        }
        .btn-danger:hover {
            background: #c0392b;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        .year-section {
            margin-bottom: 30px;
        }
        .year-header {
            background: #f8f9fa;
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 15px;
            border-left: 4px solid var(--primary);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .year-title {
            font-size: 18px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .year-units {
            font-size: 13px;
            color: var(--text-light);
        }

        .semester-section {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 15px;
            overflow: hidden;
        }
        .semester-header {
            background: #fafafa;
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .semester-title {
            font-size: 14px;
            font-weight: 600;
            color: var(--text-dark);
        }

        .table-container {
            overflow-x: auto;
        }
        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .table th {
            text-align: left;
            padding: 12px 20px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #f8f9fa;
            white-space: nowrap;
        }
        .table td {
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td {
            border-bottom: none;
        }
        .table tbody tr:hover {
            background: #f8f9ff;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-required { background: #fee; color: #c00; }
        .badge-elective { background: #eee; color: #666; }
        .badge-major { background: #e3f2fd; color: #1976d2; }
        .badge-minor { background: #f3e5f5; color: #7b1fa2; }
        .badge-general_education { background: #fff3e0; color: #e65100; }
        .badge-nstp { background: #e8f5e9; color: #2e7d32; }
        .badge-pe { background: #f3e5f5; color: #7b1fa2; }

        .action-buttons {
            display: flex;
            gap: 5px;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        .modal {
            display: none;
            position: fixed;
            z-index: 2000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background: rgba(0,0,0,0.5);
        }
        .modal-content {
            background: var(--white);
            margin: 50px auto;
            border-radius: 8px;
            width: 90%;
            max-width: 700px;
            max-height: 85vh;
            overflow-y: auto;
        }
        .modal-header {
            background: var(--primary);
            color: white;
            padding: 20px 25px;
            border-radius: 8px 8px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-title {
            font-size: 18px;
            font-weight: 600;
        }
        .modal-close {
            color: white;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            border: none;
            background: none;
        }
        .modal-close:hover {
            opacity: 0.8;
        }
        .modal-body {
            padding: 25px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 15px;
            margin-bottom: 15px;
        }
        .form-group {
            display: flex;
            flex-direction: column;
        }
        .form-group label {
            margin-bottom: 6px;
            font-weight: 600;
            color: #555;
            font-size: 13px;
        }
        .form-group select,
        .form-group input {
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 14px;
        }
        .form-group small {
            color: #666;
            font-size: 11px;
            margin-top: 4px;
        }
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 15px;
        }
        .checkbox-group input[type="checkbox"] {
            width: 18px;
            height: 18px;
        }
        .form-info {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
            border: 1px solid var(--border);
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .form-grid {
                grid-template-columns: 1fr;
            }
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select {
                min-width: 100%;
            }
        }

        @media print {
            .navbar, .filter-bar, .btn, .modal, .action-buttons { display: none !important; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: none !important; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Manage Curriculum
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">Course Curriculum</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo htmlspecialchars($courseInfo['college_code']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $courseInfo['program_duration']; ?> Year Program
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

        <div class="stats-grid">
            <?php
            $totalUnits = 0;
            $totalSubjects = 0;
            foreach ($unitsByYearSem as $year => $semesters):
                foreach ($semesters as $sem => $data):
                    $totalUnits += $data['total_units'];
                    $totalSubjects += $data['subject_count'];
            ?>
                <div class="stat-card">
                    <div class="stat-value"><?php echo $data['total_units']; ?></div>
                    <div class="stat-label">Y<?php echo $year; ?> S<?php echo $sem; ?></div>
                    <div class="stat-sublabel"><?php echo $data['subject_count']; ?> subjects</div>
                </div>
            <?php 
                endforeach;
            endforeach; 
            ?>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo $totalUnits; ?></div>
                <div class="stat-label">Total Units</div>
                <div class="stat-sublabel"><?php echo $totalSubjects; ?> subjects</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Curriculum Management</div>
                <button onclick="openAddModal()" class="btn btn-primary">
                    + Add Subject
                </button>
            </div>
            
            <form method="GET" class="filter-bar">
                <select name="year_level" onchange="this.form.submit()">
                    <option value="0">All Years</option>
                    <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo $filterYearLevel == $i ? 'selected' : ''; ?>>
                            Year <?php echo $i; ?>
                        </option>
                    <?php endfor; ?>
                </select>
                
                <select name="semester" onchange="this.form.submit()">
                    <option value="0">All Semesters</option>
                    <option value="1" <?php echo $filterSemester == 1 ? 'selected' : ''; ?>>Semester 1</option>
                    <option value="2" <?php echo $filterSemester == 2 ? 'selected' : ''; ?>>Semester 2</option>
                </select>
                
                <select name="type" onchange="this.form.submit()">
                    <option value="">All Types</option>
                    <option value="major" <?php echo $filterType == 'major' ? 'selected' : ''; ?>>Major</option>
                    <option value="minor" <?php echo $filterType == 'minor' ? 'selected' : ''; ?>>Minor</option>
                    <option value="elective" <?php echo $filterType == 'elective' ? 'selected' : ''; ?>>Elective</option>
                    <option value="general_education" <?php echo $filterType == 'general_education' ? 'selected' : ''; ?>>GE</option>
                    <option value="nstp" <?php echo $filterType == 'nstp' ? 'selected' : ''; ?>>NSTP</option>
                    <option value="pe" <?php echo $filterType == 'pe' ? 'selected' : ''; ?>>PE</option>
                </select>
                
                <?php if ($filterYearLevel > 0 || $filterSemester > 0 || !empty($filterType)): ?>
                    <a href="manage_curriculum.php" class="btn btn-secondary btn-sm">Clear</a>
                <?php endif; ?>
            </form>
            
            <div style="padding: 25px;">
                <?php
                // Group curriculum by year and semester
                $curriculumByYear = [];
                $curriculumResult->data_seek(0);
                while ($row = $curriculumResult->fetch_assoc()) {
                    $curriculumByYear[$row['year_level']][$row['semester']][] = $row;
                }
                
                if (!empty($curriculumByYear)):
                    foreach ($curriculumByYear as $year => $semesters):
                ?>
                    <div class="year-section">
                        <div class="year-header">
                            <div class="year-title">Year <?php echo $year; ?></div>
                            <div class="year-units">
                                <?php echo ($unitsByYearSem[$year][1]['total_units'] ?? 0) + ($unitsByYearSem[$year][2]['total_units'] ?? 0); ?> units total
                            </div>
                        </div>
                        
                        <?php foreach ($semesters as $sem => $subjects): ?>
                            <div class="semester-section">
                                <div class="semester-header">
                                    <div class="semester-title">
                                        <?php echo $sem == 1 ? '1st' : '2nd'; ?> Semester
                                    </div>
                                    <div class="semester-title">
                                        <?php echo $unitsByYearSem[$year][$sem]['total_units'] ?? 0; ?> units &bull; 
                                        <?php echo count($subjects); ?> subjects
                                    </div>
                                </div>
                                
                                <div class="table-container">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>Code</th>
                                                <th>Subject Name</th>
                                                <th>Units</th>
                                                <th>Type</th>
                                                <th>Hours</th>
                                                <th>Status</th>
                                                <th>Prerequisite</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($subjects as $subject): ?>
                                                <tr>
                                                    <td><strong><?php echo htmlspecialchars($subject['subject_code']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($subject['subject_name']); ?></td>
                                                    <td><?php echo $subject['units']; ?></td>
                                                    <td>
                                                        <span class="badge badge-<?php echo $subject['subject_type']; ?>">
                                                            <?php echo ucfirst(str_replace('_', ' ', $subject['subject_type'])); ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo $subject['lecture_hours'] . 'L'; ?><?php if ($subject['lab_hours'] > 0) echo ' / ' . $subject['lab_hours'] . 'Lab'; ?></td>
                                                    <td>
                                                        <span class="badge badge-<?php echo $subject['is_required'] ? 'required' : 'elective'; ?>">
                                                            <?php echo $subject['is_required'] ? 'Required' : 'Elective'; ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <?php if ($subject['prerequisite_code']): ?>
                                                            <small><?php echo htmlspecialchars($subject['prerequisite_code']); ?></small>
                                                        <?php else: ?>
                                                            <small style="color: #ccc;">None</small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <div class="action-buttons">
                                                            <button onclick='openEditModal(<?php echo json_encode($subject); ?>)' class="btn btn-sm btn-primary">
                                                                Edit
                                                            </button>
                                                            <button onclick="confirmRemove(<?php echo $subject['curriculum_id']; ?>, '<?php echo htmlspecialchars($subject['subject_code']); ?>')" class="btn btn-sm btn-danger">
                                                                Remove
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php 
                    endforeach;
                else:
                ?>
                    <div class="empty-state">
                        <p>No subjects in curriculum yet.</p>
                        <p style="margin-top: 10px;">
                            <button onclick="openAddModal()" class="btn btn-primary">Add First Subject</button>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Add Subject Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Add Subject to Curriculum</div>
                <button class="modal-close" onclick="closeAddModal()">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" action="">
                    <input type="hidden" name="action" value="add_subject">
                    
                    <div class="form-info">
                        <strong>Course:</strong> <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                    </div>

                    <div class="form-grid">
                        <div class="form-group">
                            <label>Select Subject *</label>
                            <select name="subject_id" required>
                                <option value="">-- Choose Subject --</option>
                                <?php 
                                $subjectsResult->data_seek(0);
                                while ($subj = $subjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name'] . ' (' . $subj['units'] . ' units)'); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Year Level *</label>
                            <select name="year_level" required>
                                <option value="">-- Select Year --</option>
                                <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                                    <option value="<?php echo $i; ?>">Year <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Semester *</label>
                            <select name="semester" required>
                                <option value="">-- Select Semester --</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Prerequisite (Optional)</label>
                            <select name="prerequisite_subject_id">
                                <option value="">-- No Prerequisite --</option>
                                <?php 
                                $subjectsResult->data_seek(0);
                                while ($subj = $subjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <small>Subject must be taken before this one</small>
                        </div>
                    </div>

                    <div class="checkbox-group">
                        <input type="checkbox" name="is_required" id="is_required" checked>
                        <label for="is_required" style="font-weight: 500; margin: 0;">Required Subject</label>
                        <small style="margin-left: 5px; color: #999;">(Uncheck if elective)</small>
                    </div>

                    <div style="margin-top: 25px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" onclick="closeAddModal()" class="btn btn-secondary">Cancel</button>
                        <button type="submit" class="btn btn-success">Add Subject</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Subject Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Edit Curriculum Entry</div>
                <button class="modal-close" onclick="closeEditModal()">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" action="">
                    <input type="hidden" name="action" value="update_subject">
                    <input type="hidden" name="curriculum_id" id="edit_curriculum_id">
                    
                    <div class="form-info">
                        <strong>Subject:</strong> <span id="edit_subject_display"></span>
                    </div>

                    <div class="form-grid">
                        <div class="form-group">
                            <label>Year Level *</label>
                            <select name="year_level" id="edit_year_level" required>
                                <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                                    <option value="<?php echo $i; ?>">Year <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Semester *</label>
                            <select name="semester" id="edit_semester" required>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>

                        <div class="form-group" style="grid-column: 1 / -1;">
                            <label>Prerequisite (Optional)</label>
                            <select name="prerequisite_subject_id" id="edit_prerequisite">
                                <option value="">-- No Prerequisite --</option>
                                <?php 
                                $subjectsResult->data_seek(0);
                                while ($subj = $subjectsResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $subj['id']; ?>">
                                        <?php echo htmlspecialchars($subj['subject_code'] . ' - ' . $subj['subject_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>

                    <div class="checkbox-group">
                        <input type="checkbox" name="is_required" id="edit_is_required">
                        <label for="edit_is_required" style="font-weight: 500; margin: 0;">Required Subject</label>
                    </div>

                    <div style="margin-top: 25px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" onclick="closeEditModal()" class="btn btn-secondary">Cancel</button>
                        <button type="submit" class="btn btn-success">Update</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Remove Confirmation Form (Hidden) -->
    <form id="removeForm" method="POST" action="" style="display: none;">
        <input type="hidden" name="action" value="remove_subject">
        <input type="hidden" name="curriculum_id" id="remove_curriculum_id">
    </form>

    <script>
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }

        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }

        function openEditModal(subject) {
            document.getElementById('edit_curriculum_id').value = subject.curriculum_id;
            document.getElementById('edit_subject_display').textContent = subject.subject_code + ' - ' + subject.subject_name;
            document.getElementById('edit_year_level').value = subject.year_level;
            document.getElementById('edit_semester').value = subject.semester;
            document.getElementById('edit_prerequisite').value = subject.prerequisite_subject_id || '';
            document.getElementById('edit_is_required').checked = subject.is_required == 1;
            
            document.getElementById('editModal').style.display = 'block';
        }

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }

        function confirmRemove(curriculumId, subjectCode) {
            if (confirm('Are you sure you want to remove ' + subjectCode + ' from the curriculum?\n\nThis action can be reversed by re-adding the subject.')) {
                document.getElementById('remove_curriculum_id').value = curriculumId;
                document.getElementById('removeForm').submit();
            }
        }

        // Close modal when clicking outside
        window.onclick = function(event) {
            if (event.target.className === 'modal') {
                event.target.style.display = 'none';
            }
        }

        // Close modals on escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeAddModal();
                closeEditModal();
            }
        });
    </script>
</body>
</html>