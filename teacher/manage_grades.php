<?php
require_once '../config.php';
startSecureSession();
requireRole(['teacher', 'professor']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Handle grade submission
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_grades'])) {
    $classId = intval($_POST['class_id']);
    
    // Verify this class belongs to the teacher
    $verifyQuery = "SELECT id FROM class_sections WHERE id = ? AND teacher_id = ? AND is_active = 1";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("ii", $classId, $user['id']);
    $stmt->execute();
    if ($stmt->get_result()->num_rows === 0) {
        $message = "Unauthorized access to this class.";
        $messageType = "error";
    } else {
        $conn->begin_transaction();
        try {
            foreach ($_POST['grades'] as $enrollmentId => $gradeData) {
                $enrollmentId = intval($enrollmentId);
                $midterm = !empty($gradeData['midterm']) ? floatval($gradeData['midterm']) : null;
                $final = !empty($gradeData['final']) ? floatval($gradeData['final']) : null;
                
                // Calculate overall grade if both are provided
                $overall = null;
                if ($midterm !== null && $final !== null) {
                    $overall = ($midterm + $final) / 2;
                }
                
                // Check if grade record exists
                $checkQuery = "SELECT id FROM grades WHERE enrollment_id = ?";
                $stmt = $conn->prepare($checkQuery);
                $stmt->bind_param("i", $enrollmentId);
                $stmt->execute();
                $existingGrade = $stmt->get_result()->fetch_assoc();
                
                if ($existingGrade) {
                    // Update existing grade
                    $updateQuery = "
                        UPDATE grades 
                        SET midterm_grade = ?, 
                            final_grade = ?, 
                            overall_grade = ?,
                            graded_by = ?,
                            graded_at = NOW(),
                            updated_at = NOW()
                        WHERE enrollment_id = ?
                    ";
                    $stmt = $conn->prepare($updateQuery);
                    $stmt->bind_param("dddii", $midterm, $final, $overall, $user['id'], $enrollmentId);
                } else {
                    // Insert new grade
                    $insertQuery = "
                        INSERT INTO grades 
                        (enrollment_id, midterm_grade, final_grade, overall_grade, graded_by, graded_at)
                        VALUES (?, ?, ?, ?, ?, NOW())
                    ";
                    $stmt = $conn->prepare($insertQuery);
                    $stmt->bind_param("idddi", $enrollmentId, $midterm, $final, $overall, $user['id']);
                }
                
                $stmt->execute();
            }
            
            $conn->commit();
            logAction('Updated Grades', 'grades', null, null, ['class_id' => $classId]);
            $message = "Grades saved successfully!";
            $messageType = "success";
        } catch (Exception $e) {
            $conn->rollback();
            $message = "Error saving grades: " . $e->getMessage();
            $messageType = "error";
        }
    }
}

// Handle grade finalization
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['finalize_grades'])) {
    $classId = intval($_POST['class_id']);
    
    $conn->begin_transaction();
    try {
        $finalizeQuery = "
            UPDATE grades g
            INNER JOIN enrollments e ON g.enrollment_id = e.id
            SET g.is_finalized = 1
            WHERE e.class_section_id = ? 
            AND g.midterm_grade IS NOT NULL 
            AND g.final_grade IS NOT NULL
            AND g.overall_grade IS NOT NULL
        ";
        $stmt = $conn->prepare($finalizeQuery);
        $stmt->bind_param("i", $classId);
        $stmt->execute();
        
        $conn->commit();
        logAction('Finalized Grades', 'grades', null, null, ['class_id' => $classId]);
        $message = "Grades finalized successfully! Students can now view their grades.";
        $messageType = "success";
    } catch (Exception $e) {
        $conn->rollback();
        $message = "Error finalizing grades: " . $e->getMessage();
        $messageType = "error";
    }
}

// Filter parameters
$selectedClass = isset($_GET['class']) ? intval($_GET['class']) : 0;
$searchQuery = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterStatus = isset($_GET['status']) ? $_GET['status'] : 'all';

// Get all classes assigned to this teacher
$classesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        s.units,
        cs.schedule_day,
        cs.year_level,
        cs.semester,
        cs.capacity_enrolled,
        co.course_code,
        co.course_name
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses co ON cs.course_id = co.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
    ORDER BY cs.schedule_day, cs.schedule_time_start
";
$stmt = $conn->prepare($classesQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$classesResult = $stmt->get_result();
$classList = [];
while ($row = $classesResult->fetch_assoc()) {
    $classList[] = $row;
}

// Get selected class details
$selectedClassInfo = null;
if ($selectedClass > 0) {
    foreach ($classList as $class) {
        if ($class['id'] == $selectedClass) {
            $selectedClassInfo = $class;
            break;
        }
    }
}

// Get students and grades for selected class
$students = [];
if ($selectedClass > 0) {
    $studentsQuery = "
        SELECT 
            u.id,
            u.student_number,
            CONCAT(u.first_name, ' ', u.last_name) as full_name,
            u.email,
            u.year_level,
            u.semester,
            u.course_section,
            co.course_code,
            e.id as enrollment_id,
            e.enrollment_date,
            e.status as enrollment_status,
            g.id as grade_id,
            g.midterm_grade,
            g.final_grade,
            g.overall_grade,
            g.is_finalized,
            g.remarks
        FROM enrollments e
        INNER JOIN users u ON e.student_id = u.id
        LEFT JOIN courses co ON u.course_id = co.id
        LEFT JOIN grades g ON e.id = g.enrollment_id
        WHERE e.class_section_id = ?
        AND e.is_approved = 1
        AND u.is_active = 1
    ";
    
    $params = [$selectedClass];
    $types = "i";
    
    // Add search filter
    if ($searchQuery) {
        $studentsQuery .= " AND (
            u.student_number LIKE ? OR
            u.first_name LIKE ? OR
            u.last_name LIKE ? OR
            CONCAT(u.first_name, ' ', u.last_name) LIKE ?
        )";
        $searchTerm = "%{$searchQuery}%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        $types .= "ssss";
    }
    
    // Add status filter
    if ($filterStatus === 'graded') {
        $studentsQuery .= " AND g.is_finalized = 1";
    } elseif ($filterStatus === 'pending') {
        $studentsQuery .= " AND (g.is_finalized = 0 OR g.id IS NULL)";
    } elseif ($filterStatus === 'incomplete') {
        $studentsQuery .= " AND (g.midterm_grade IS NULL OR g.final_grade IS NULL OR g.overall_grade IS NULL)";
    }
    
    $studentsQuery .= " ORDER BY u.last_name, u.first_name";
    
    $stmt = $conn->prepare($studentsQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $studentsResult = $stmt->get_result();
    
    while ($row = $studentsResult->fetch_assoc()) {
        $students[] = $row;
    }
}

// Calculate statistics
$stats = [
    'total_students' => count($students),
    'graded_count' => 0,
    'pending_count' => 0,
    'incomplete_count' => 0,
    'average_grade' => 0,
    'passing_count' => 0,
    'failing_count' => 0
];

$totalGrades = 0;
$gradeCount = 0;

foreach ($students as $student) {
    if ($student['is_finalized']) {
        $stats['graded_count']++;
    } else {
        $stats['pending_count']++;
    }
    
    if (!$student['midterm_grade'] || !$student['final_grade'] || !$student['overall_grade']) {
        $stats['incomplete_count']++;
    }
    
    if ($student['overall_grade']) {
        $totalGrades += $student['overall_grade'];
        $gradeCount++;
        
        if ($student['overall_grade'] >= 75) {
            $stats['passing_count']++;
        } else {
            $stats['failing_count']++;
        }
    }
}

if ($gradeCount > 0) {
    $stats['average_grade'] = round($totalGrades / $gradeCount, 2);
}

// Check if all grades are complete and can be finalized
$canFinalize = false;
if ($selectedClass > 0 && $stats['total_students'] > 0) {
    $canFinalize = ($stats['incomplete_count'] === 0 && $stats['pending_count'] > 0);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Grades - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085;
            --primary-dark: #138d75;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            min-height: 100vh;
        }

        /* Minimal Navbar */
        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }
        .logout-btn { color: #e74c3c; }

        .container { 
            max-width: 1400px; 
            margin: 30px auto; 
            padding: 0 40px; 
        }

        /* Page Header - Minimalist */
        .page-header { 
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title { 
            font-size: 28px; 
            font-weight: 300; 
            color: var(--text-dark); 
            margin-bottom: 5px; 
        }
        .page-subtitle { 
            color: var(--text-light); 
            font-size: 13px;
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }

        /* Alerts */
        .alert { 
            padding: 15px 20px; 
            border-radius: 6px; 
            margin-bottom: 25px; 
            display: flex; 
            align-items: center; 
            gap: 15px; 
            font-size: 14px;
        }
        .alert-success { background: #f0fff4; border: 1px solid #c6f6d5; color: #2f855a; }
        .alert-error { background: #fff5f5; border: 1px solid #fed7d7; color: #c53030; }
        .alert-info { background: #ebf8ff; border: 1px solid #bee3f8; color: #2b6cb0; }
        
        .content-grid { 
            display: grid; 
            grid-template-columns: 300px 1fr; 
            gap: 30px; 
        }
        
        .section { 
            background: var(--white); 
            border: 1px solid var(--border);
            border-radius: 8px; 
            overflow: hidden; 
            margin-bottom: 25px; 
        }
        .section-header { 
            padding: 15px 25px; 
            border-bottom: 1px solid var(--border); 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
        }
        .section-title { 
            font-size: 16px; 
            color: var(--text-dark); 
            font-weight: 600; 
        }
        
        /* Class List */
        .class-list { 
            max-height: calc(100vh - 200px); 
            overflow-y: auto; 
            padding: 0 15px 15px 15px;
        }
        .class-card { 
            padding: 12px; 
            border: 1px solid var(--border); 
            border-radius: 6px; 
            margin-top: 15px; 
            cursor: pointer; 
            transition: all 0.2s; 
            background: #ffffff;
            border-left: 3px solid transparent;
        }
        .class-card:hover { 
            border-color: var(--primary); 
            box-shadow: 0 4px 10px rgba(0,0,0,0.05); 
            transform: translateY(-1px);
        }
        .class-card.active { 
            border-color: var(--primary); 
            background: #f4fffe;
        }
        .class-subject { 
            font-weight: 600; 
            color: var(--text-dark); 
            font-size: 14px; 
            margin-bottom: 4px; 
        }
        .class-name { 
            font-size: 12px; 
            color: var(--text-light); 
            margin-bottom: 8px; 
        }
        .class-meta { 
            display: flex; 
            flex-wrap: wrap; 
            gap: 8px; 
            font-size: 11px; 
        }
        .meta-badge { 
            padding: 3px 8px; 
            border-radius: 12px; 
            background: #e3f2fd; 
            color: #1976d2;
            font-weight: 500;
        }

        /* Minimal Stats Grid */
        .stats-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); 
            gap: 15px; 
            margin-bottom: 20px; 
            padding: 20px;
        }
        .stat-card { 
            background: var(--white); 
            padding: 15px; 
            border-radius: 8px; 
            border: 1px solid var(--border);
            text-align: left;
        }
        .stat-label { 
            font-size: 11px; 
            color: var(--text-light); 
            margin-bottom: 5px; 
            font-weight: 600;
            text-transform: uppercase;
        }
        .stat-value { 
            font-size: 24px; 
            font-weight: 700; 
            color: var(--text-dark);
            line-height: 1;
        }
        .stat-value.graded-value { color: #27ae60; }
        .stat-value.pending-value { color: #e74c3c; }
        .stat-value.average-value { color: #f39c12; }

        /* Grade Input Styles */
        .grade-input { 
            width: 70px; 
            padding: 8px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            text-align: center; 
            font-size: 14px; 
            transition: border 0.2s;
        }
        .grade-input:focus { 
            outline: none; 
            border-color: var(--primary); 
            box-shadow: 0 0 0 2px rgba(22, 160, 133, 0.1);
        }
        .grade-input:disabled { 
            background: #f7fafc; 
            color: var(--text-light);
            cursor: not-allowed;
        }
        .grade-display { font-weight: 600; color: var(--text-dark); }
        .grade-display.passing { color: #27ae60; }
        .grade-display.failing { color: #e74c3c; }

        /* Filter Bar */
        .filter-bar { 
            background: #f8f9fa; 
            padding: 15px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            display: flex; 
            gap: 10px; 
            align-items: center; 
        }
        .filter-bar input, .filter-bar select { 
            flex: 1; 
            padding: 8px 12px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            font-size: 14px; 
        }
        .filter-bar input:focus, .filter-bar select:focus { 
            outline: none; 
            border-color: var(--primary); 
        }

        /* Minimal Table */
        .table-container { overflow-x: auto; max-height: 600px; }
        .table { 
            width: 100%; 
            border-collapse: collapse; 
            font-size: 13px; 
        }
        .table thead { 
            background-color: #f8f9fa; 
            position: sticky; 
            top: 0; 
            z-index: 10;
        }
        .table th { 
            padding: 12px 18px; 
            text-align: left; 
            font-weight: 600; 
            color: var(--text-light); 
            font-size: 12px; 
            border-bottom: 1px solid var(--border); 
            white-space: nowrap; 
            text-transform: uppercase;
        }
        .table td { 
            padding: 12px 18px; 
            border-bottom: 1px solid #f0f0f0; 
            color: var(--text-dark);
            vertical-align: middle;
        }
        .table tbody tr:hover { background-color: #f9fbfd; }
        .table tbody tr:last-child td { border-bottom: none; }

        /* Info Card */
        .info-card { 
            background: var(--white); 
            border: 1px solid var(--border);
            padding: 20px; 
            border-radius: 8px; 
            margin-bottom: 25px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.02);
            border-left: 4px solid var(--primary);
        }
        .info-card h3 { 
            color: var(--text-dark); 
            margin-bottom: 10px; 
            font-size: 16px; 
            font-weight: 600;
        }
        .info-card p { 
            color: var(--text-light); 
            margin-bottom: 5px; 
            font-size: 13px;
        }
        .help-text { font-size: 12px; color: var(--text-light); font-style: italic; margin-top: 10px; display: block; }

        /* Badges */
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-finalized { background: #d4edda; color: #155724; }
        .badge-pending { background: #fffbe6; color: #faad14; }
        .badge-incomplete { background: #fff5f5; color: #c53030; }
        .badge-year { background: #fce4ec; color: #ad1457; }

        /* Buttons & Actions */
        .form-actions { 
            position: sticky; 
            bottom: 0; 
            background: white; 
            padding: 15px 25px; 
            border-top: 1px solid var(--border); 
            display: flex; 
            gap: 15px; 
            justify-content: flex-end; 
            align-items: center;
            z-index: 20;
        }
        .btn { 
            padding: 8px 16px; 
            border-radius: 4px; 
            border: none; 
            font-size: 13px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s; 
        }
        .btn-primary { background-color: var(--text-dark); color: white; }
        .btn-primary:hover { background-color: var(--text-light); }
        .btn-success { background-color: var(--primary); color: white; }
        .btn-success:hover { background-color: var(--primary-dark); }
        .btn:disabled { background: #cbd5e0; cursor: not-allowed; }

        .empty-state { text-align: center; padding: 40px 20px; color: #999; }
        .empty-state-icon { font-size: 40px; margin-bottom: 15px; }
        .empty-state h3 { font-size: 16px; color: var(--text-dark); margin-bottom: 5px; }

        @media (max-width: 1024px) {
            .content-grid { grid-template-columns: 1fr; }
            .container { padding: 0 20px; }
            .navbar { padding: 0 20px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Grade Management
        </div>
        <div class="user-menu">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">Grade Management</h1>
            <p class="page-subtitle">
                Teacher: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong> |
                Academic Year: <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?></strong>
            </p>
        </div>
        
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : '❌'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>
        
        <div class="content-grid">
            <div>
                <div class="section" style="position: sticky; top: 90px;">
                    <div class="section-header">
                        <h2 class="section-title">My Classes</h2>
                    </div>
                    
                    <?php if (count($classList) > 0): ?>
                        <div class="class-list">
                            <?php foreach ($classList as $class): ?>
                                <div class="class-card <?php echo $selectedClass == $class['id'] ? 'active' : ''; ?>" 
                                     onclick="window.location.href='?class=<?php echo $class['id']; ?>'">
                                    <div class="class-subject">
                                        <?php echo htmlspecialchars($class['subject_code']); ?>
                                    </div>
                                    <div class="class-name"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                    <div class="class-meta">
                                        <span class="meta-badge">
                                            📅 <?php echo htmlspecialchars($class['schedule_day']); ?>
                                        </span>
                                        <span class="meta-badge">
                                            👥 <?php echo $class['capacity_enrolled']; ?>
                                        </span>
                                        <?php if ($class['year_level']): ?>
                                            <span class="meta-badge badge-year">
                                                Y<?php echo $class['year_level']; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-state-icon">📚</div>
                            <h3>No Classes Assigned</h3>
                            <p>You don't have any classes assigned yet</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div>
                <?php if ($selectedClass > 0 && $selectedClassInfo): ?>
                    <div class="info-card">
                        <h3>📚 <?php echo htmlspecialchars($selectedClassInfo['subject_code'] . ' - ' . $selectedClassInfo['subject_name']); ?></h3>
                        <p><strong>Section:</strong> <?php echo htmlspecialchars($selectedClassInfo['section_name']); ?> &bull; <strong>Schedule:</strong> <?php echo htmlspecialchars($selectedClassInfo['schedule_day']); ?></p>
                        <?php if ($selectedClassInfo['course_name']): ?>
                            <p><strong>Program:</strong> <?php echo htmlspecialchars($selectedClassInfo['course_code'] . ' - ' . $selectedClassInfo['course_name']); ?></p>
                        <?php endif; ?>
                        <span class="help-text">💡 Enter grades (0-100). Overall grade is auto-calculated. Save frequently.</span>
                    </div>
                    
                    <div class="section">
                        <div class="section-header">
                            <h2 class="section-title">Class Performance</h2>
                        </div>
                        <div class="stats-grid">
                            <div class="stat-card">
                                <div class="stat-label">Total Students</div>
                                <div class="stat-value" style="color: #3498db;"><?php echo $stats['total_students']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Finalized</div>
                                <div class="stat-value graded-value"><?php echo $stats['graded_count']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Pending</div>
                                <div class="stat-value pending-value"><?php echo $stats['pending_count']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Average</div>
                                <div class="stat-value average-value"><?php echo $stats['average_grade']; ?></div>
                            </div>
                        </div>
                    </div>
                    
                    <?php if ($canFinalize): ?>
                        <div class="alert alert-info">
                            <span>ℹ️</span>
                            <div>
                                <strong>Ready to Finalize</strong>
                                <span style="font-size: 13px; display: block;">All grades are entered. You can now finalize to publish grades.</span>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <div class="section">
                        <div class="section-header">
                            <h2 class="section-title">Grade Entry</h2>
                        </div>
                        
                        <form class="filter-bar" method="GET" action="">
                            <input type="hidden" name="class" value="<?php echo $selectedClass; ?>">
                            <input type="text" name="search" placeholder="Search student..." 
                                   value="<?php echo htmlspecialchars($searchQuery); ?>">
                            <select name="status">
                                <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Students</option>
                                <option value="graded" <?php echo $filterStatus === 'graded' ? 'selected' : ''; ?>>Finalized Only</option>
                                <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending Only</option>
                                <option value="incomplete" <?php echo $filterStatus === 'incomplete' ? 'selected' : ''; ?>>Incomplete Only</option>
                            </select>
                            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                        </form>
                        
                        <?php if (count($students) > 0): ?>
                            <form method="POST" action="" class="grades-form">
                                <input type="hidden" name="class_id" value="<?php echo $selectedClass; ?>">
                                
                                <div class="table-container">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>Student</th>
                                                <th>Program/Section</th>
                                                <th>Midterm</th>
                                                <th>Final</th>
                                                <th>Overall</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($students as $index => $student): ?>
                                                <?php 
                                                $isFinalized = $student['is_finalized'];
                                                $overall = $student['overall_grade'];
                                                $isPassing = $overall && $overall >= 75;
                                                ?>
                                                <tr>
                                                    <td><?php echo $index + 1; ?></td>
                                                    <td>
                                                        <div style="font-weight: 500;"><?php echo htmlspecialchars($student['full_name']); ?></div>
                                                        <div style="font-size: 11px; color: var(--text-light);"><?php echo htmlspecialchars($student['student_number'] ?? ""); ?></div>
                                                    </td>
                                                    <td>
                                                        <div style="font-size: 12px;"><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></div>
                                                        <div style="font-size: 11px;">
                                                            <span class="badge badge-year">Y<?php echo $student['year_level']; ?></span>
                                                            <?php echo htmlspecialchars($student['course_section'] ?? 'N/A'); ?>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <input type="number" 
                                                               name="grades[<?php echo $student['enrollment_id']; ?>][midterm]"
                                                               class="grade-input"
                                                               min="0" max="100" step="0.01"
                                                               value="<?php echo $student['midterm_grade'] ?? ''; ?>"
                                                               <?php echo $isFinalized ? 'disabled' : ''; ?>
                                                               placeholder="-">
                                                    </td>
                                                    <td>
                                                        <input type="number" 
                                                               name="grades[<?php echo $student['enrollment_id']; ?>][final]"
                                                               class="grade-input"
                                                               min="0" max="100" step="0.01"
                                                               value="<?php echo $student['final_grade'] ?? ''; ?>"
                                                               <?php echo $isFinalized ? 'disabled' : ''; ?>
                                                               placeholder="-">
                                                    </td>
                                                    <td>
                                                        <span class="grade-display <?php echo $overall ? ($isPassing ? 'passing' : 'failing') : ''; ?>">
                                                            <?php echo $overall ? number_format($overall, 2) : '--'; ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <?php if ($isFinalized): ?>
                                                            <span class="badge badge-finalized">Locked</span>
                                                        <?php elseif (!$student['midterm_grade'] || !$student['final_grade']): ?>
                                                            <span class="badge badge-incomplete">Incomplete</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-pending">Pending</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                
                                <div class="form-actions">
                                    <button type="submit" name="save_grades" class="btn btn-primary">
                                        💾 Save Draft
                                    </button>
                                    
                                    <?php if ($canFinalize): ?>
                                        <button type="submit" name="finalize_grades" class="btn btn-success"
                                                onclick="return confirm('Finalize grades? This will lock them and make them visible to students.');">
                                            🔒 Finalize & Publish
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="btn" disabled title="Complete all grades first">
                                            🔒 Finalize & Publish
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </form>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-state-icon">🔍</div>
                                <h3>No Students Found</h3>
                                <p>Try adjusting your search or filters.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                <?php else: ?>
                    <div class="section" style="min-height: 400px;">
                        <div class="empty-state">
                            <div class="empty-state-icon">👈</div>
                            <h3>Select a Class</h3>
                            <p>Choose a class from the list to start grading.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <script>
        // Auto-calculate overall grade
        document.addEventListener('DOMContentLoaded', function() {
            const inputs = document.querySelectorAll('.grade-input');
            
            inputs.forEach(input => {
                input.addEventListener('input', function() {
                    const row = this.closest('tr');
                    const midtermInput = row.querySelector('input[name*="[midterm]"]');
                    const finalInput = row.querySelector('input[name*="[final]"]');
                    const overallDisplay = row.querySelector('.grade-display');
                    
                    const midterm = parseFloat(midtermInput.value);
                    const final = parseFloat(finalInput.value);
                    
                    if (!isNaN(midterm) && !isNaN(final)) {
                        const overall = (midterm + final) / 2;
                        overallDisplay.textContent = overall.toFixed(2);
                        overallDisplay.classList.remove('passing', 'failing');
                        if (overall >= 75) overallDisplay.classList.add('passing');
                        else overallDisplay.classList.add('failing');
                    } else {
                        overallDisplay.textContent = '--';
                        overallDisplay.classList.remove('passing', 'failing');
                    }
                });
            });
            
            // Unsaved changes warning
            let formChanged = false;
            const form = document.querySelector('.grades-form');
            if (form) {
                form.addEventListener('change', () => formChanged = true);
                form.addEventListener('submit', () => formChanged = false);
                window.addEventListener('beforeunload', (e) => {
                    if (formChanged) {
                        e.preventDefault();
                        e.returnValue = '';
                    }
                });
            }
        });
    </script>
</body>
</html>