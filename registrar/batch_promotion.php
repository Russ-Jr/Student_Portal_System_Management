<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// ========== HANDLE BATCH PROMOTION ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch_promote'])) {
    $selectedStudents = isset($_POST['selected_students']) ? $_POST['selected_students'] : [];
    $promotionType = sanitize($_POST['promotion_type']);
    $newYearLevel = intval($_POST['new_year_level']);
    $newSemester = intval($_POST['new_semester']);
    $newStatus = sanitize($_POST['new_status']);
    
    if (count($selectedStudents) > 0) {
        $conn->begin_transaction();
        
        try {
            $promotedCount = 0;
            $errorStudents = [];
            
            foreach ($selectedStudents as $studentId) {
                $studentId = intval($studentId);
                
                // Get current student info
                $studentQuery = "SELECT id, student_number, year_level, semester, academic_status 
                                FROM users 
                                WHERE id = $studentId AND role = 'student'";
                $studentResult = $db->query($studentQuery);
                
                if (!$studentResult || $studentResult->num_rows === 0) {
                    $errorStudents[] = "Student ID $studentId not found";
                    continue;
                }
                
                $student = $studentResult->fetch_assoc();
                
                // Calculate new year/semester based on promotion type
                $finalYearLevel = $newYearLevel;
                $finalSemester = $newSemester;
                
                if ($promotionType === 'auto') {
                    $currentYear = $student['year_level'];
                    $currentSem = $student['semester'];
                    
                    if ($currentSem == 1) {
                        $finalYearLevel = $currentYear;
                        $finalSemester = 2;
                    } else {
                        $finalYearLevel = $currentYear + 1;
                        $finalSemester = 1;
                    }
                }
                
                // Update users table
                $updateUserQuery = "UPDATE users SET
                    year_level = $finalYearLevel,
                    semester = $finalSemester,
                    academic_status = '" . $db->escape($newStatus) . "'
                    WHERE id = $studentId";
                
                if (!$db->query($updateUserQuery)) {
                    $errorStudents[] = "{$student['student_number']} - Failed to update user";
                    continue;
                }
                
                // Check if record exists first
                $checkStatusQuery = "SELECT id FROM student_academic_status 
                                    WHERE student_id = $studentId 
                                    AND school_year_id = '{$activeYear['id']}'";
                $statusExists = $db->query($checkStatusQuery);
                
                if ($statusExists && $statusExists->num_rows > 0) {
                    // UPDATE existing record
                    $updateStatusQuery = "UPDATE student_academic_status 
                        SET current_year_level = $finalYearLevel,
                            current_semester = $finalSemester,
                            academic_status = '" . $db->escape($newStatus) . "',
                            is_enrolled = 0,
                            updated_at = NOW()
                        WHERE student_id = $studentId
                        AND school_year_id = '{$activeYear['id']}'";
                    
                    if ($db->query($updateStatusQuery)) {
                        $promotedCount++;
                    } else {
                        $errorStudents[] = "{$student['student_number']} - Failed to update status";
                    }
                } else {
                    // INSERT new record
                    $insertStatusQuery = "INSERT INTO student_academic_status 
                        (student_id, school_year_id, current_year_level, current_semester, 
                         academic_status, is_enrolled, updated_at)
                        VALUES 
                        ($studentId, '{$activeYear['id']}', $finalYearLevel, $finalSemester,
                         '" . $db->escape($newStatus) . "', 0, NOW())";
                    
                    if ($db->query($insertStatusQuery)) {
                        $promotedCount++;
                    } else {
                        $errorStudents[] = "{$student['student_number']} - Failed to insert status";
                    }
                }
            }
            
            $conn->commit();
            
            if ($promotedCount > 0) {
                $message = "✅ Successfully promoted $promotedCount student(s)!";
                if (count($errorStudents) > 0) {
                    $message .= "<br>⚠️ With some errors.";
                }
                $messageType = 'success';
                
                logAudit($conn, $_SESSION['user_id'], 'Batch Promotion', 'users', null, null, json_encode(['count' => $promotedCount]));
            } else {
                $message = "❌ No students were promoted.";
                $messageType = 'error';
            }
            
        } catch (Exception $e) {
            $conn->rollback();
            $message = '❌ Error: ' . $e->getMessage();
            $messageType = 'error';
        }
    } else {
        $message = '⚠️ Please select at least one student.';
        $messageType = 'error';
    }
}

// ========== GET FILTERS ==========
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$yearLevelFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$semesterFilter = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : 'regular';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// ========== BUILD WHERE CLAUSE ==========
$whereClause = "WHERE u.role = 'student' AND u.is_active = 1";

if ($collegeFilter > 0) $whereClause .= " AND u.college_id = $collegeFilter";
if ($courseFilter > 0) $whereClause .= " AND u.course_id = $courseFilter";
if ($yearLevelFilter > 0) $whereClause .= " AND u.year_level = $yearLevelFilter";
if ($semesterFilter > 0) $whereClause .= " AND u.semester = $semesterFilter";
if ($statusFilter && $statusFilter !== 'all') $whereClause .= " AND u.academic_status = '" . $db->escape($statusFilter) . "'";
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.student_number LIKE '%$searchEscaped%' OR u.first_name LIKE '%$searchEscaped%' OR u.last_name LIKE '%$searchEscaped%')";
}

// ========== GET STUDENTS ==========
$studentsQuery = "SELECT DISTINCT
    u.id as student_id,
    u.student_number,
    CONCAT(u.first_name, ' ', u.last_name) as student_name,
    u.year_level,
    u.semester,
    u.academic_status,
    col.college_code,
    c.course_code,
    sas.gpa,
    sas.total_units_earned,
    (SELECT COUNT(*) FROM enrollments e WHERE e.student_id = u.id AND e.status = 'enrolled') as total_enrollments,
    (SELECT COUNT(*) FROM grades g INNER JOIN enrollments e ON g.enrollment_id = e.id WHERE e.student_id = u.id AND g.overall_grade >= 75 AND g.is_finalized = 1) as passed_subjects
    FROM users u
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN courses c ON u.course_id = c.id
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = '" . ($activeYear['id'] ?? 0) . "'
    $whereClause
    ORDER BY col.college_name, c.course_code, u.year_level, u.student_number";

$studentsResult = $db->query($studentsQuery);

// ========== DROPDOWNS ==========
$colleges = $db->query("SELECT id, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name");
$courses = $db->query("SELECT id, course_code, college_id FROM courses WHERE is_active = 1 ORDER BY course_code");

$totalStudents = $db->query("SELECT COUNT(*) as count FROM users WHERE role = 'student' AND is_active = 1")->fetch_assoc()['count'];
$filteredCount = $studentsResult->num_rows;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Batch Promotion - Registrar Portal</title>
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
            overflow-x: hidden;
        }

        /* Navbar */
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
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .logout-link { color: #e74c3c; text-decoration: none; font-weight: 500; }

        /* Sidebar */
        .sidebar-container {
            position: fixed;
            left: 0;
            top: 60px;
            bottom: 0;
            width: 15px;
            z-index: 2000;
            transition: width 0.3s ease;
        }
        .sidebar-content {
            background: var(--text-dark);
            height: 100%;
            width: 250px;
            position: absolute;
            left: -250px;
            transition: left 0.3s ease;
            padding: 20px 0;
            overflow-y: auto;
            box-shadow: 5px 0 15px rgba(0,0,0,0.1);
        }
        .sidebar-header {
            color: #bdc3c7;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 1px;
            padding: 10px 25px;
            margin-bottom: 10px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }
        .sidebar-container:hover { width: 250px; }
        .sidebar-container:hover .sidebar-content { left: 0; }
        
        .body-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.6);
            z-index: 1500;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s ease;
        }
        .sidebar-container:hover ~ .body-overlay { opacity: 1; pointer-events: auto; }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
        }
        .side-link:hover {
            background: rgba(255,255,255,0.05);
            border-left-color: var(--primary);
        }
        .side-icon { width: 25px; margin-right: 10px; text-align: center; }
        .sidebar-trigger-cue {
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 40px;
            background: var(--primary);
            border-radius: 0 4px 4px 0;
            opacity: 0.6;
        }

        /* Main Content */
        .main-wrapper { 
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Page Header */
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 24px; font-weight: 300; color: var(--text-dark); margin-bottom: 5px; }
        .page-subtitle { font-size: 13px; color: var(--text-light); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s;
        }
        .stat-card:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0,0,0,0.05); border-color: var(--primary); }
        .stat-value { font-size: 32px; font-weight: 700; color: var(--text-dark); margin-bottom: 5px; line-height: 1; }
        .stat-label { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-light); }
        .stat-card.total .stat-value { color: #3498db; }
        .stat-card.filtered .stat-value { color: #16a085; }

        /* Cards */
        .section-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
            overflow: hidden;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .card-title { font-size: 16px; font-weight: 600; color: var(--text-dark); }
        .card-body { padding: 25px; }

        /* Filter Section */
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 12px; font-weight: 600; margin-bottom: 5px; color: var(--text-light); text-transform: uppercase; }
        .filter-control { padding: 10px; border: 1px solid var(--border); border-radius: 4px; font-size: 14px; width: 100%; }
        
        /* Promotion Panel */
        .promotion-panel { 
            background: #f0fdf4; 
            padding: 20px; 
            border-radius: 8px; 
            border: 1px solid #bbf7d0; 
            margin-bottom: 20px; 
        }
        .promotion-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        
        /* Alerts */
        .alert { padding: 15px; border-radius: 6px; margin-bottom: 20px; font-size: 14px; }
        .alert-success { background: #e6f7ef; border: 1px solid #27ae60; color: #155724; }
        .alert-error { background: #fbe9e7; border: 1px solid #c0392b; color: #c0392b; }
        .info-note { background: #e0f2fe; padding: 15px; border-radius: 6px; color: #0284c7; font-size: 13px; line-height: 1.5; margin-bottom: 20px; border-left: 4px solid #0ea5e9; }

        /* Table */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .table th { 
            text-align: left; padding: 12px 15px; 
            color: var(--text-light); font-weight: 600; 
            border-bottom: 1px solid var(--border); background: #fafafa; 
            white-space: nowrap;
        }
        .table td { 
            padding: 12px 15px; 
            border-bottom: 1px solid var(--border); 
            color: var(--text-dark); 
            vertical-align: middle;
        }
        .table tr:hover { background-color: #f9fbfd; }

        /* Buttons */
        .btn { padding: 10px 20px; border-radius: 4px; border: none; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; transition: all 0.2s; }
        .btn-primary { background: var(--text-dark); color: white; }
        .btn-primary:hover { background: var(--text-light); }
        .btn-success { background: var(--primary); color: white; }
        .btn-success:hover { background: var(--primary-dark); }
        .btn-warning { background: #f59e0b; color: white; }
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-sm { padding: 6px 12px; font-size: 12px; }

        /* Badges */
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .badge-regular { background: #d1fae5; color: #065f46; }
        .badge-irregular { background: #fee2e2; color: #991b1b; }
        
        .bulk-header {
            display: flex; justify-content: space-between; align-items: center;
            padding: 15px; background: #f8fafc; border-bottom: 1px solid var(--border);
        }

        @media (max-width: 1000px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Registrar Portal
        </div>
        <div class="user-menu">
            <span><?php echo htmlspecialchars($user['first_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>
        <div class="sidebar-content">
            <div class="sidebar-header">Quick Actions</div>
            <a href="review_applications.php" class="side-link"><span class="side-icon">📋</span> Review Applications</a>
            <a href="exam_management.php" class="side-link"><span class="side-icon">📝</span> Exam Management</a>
            <a href="migrate_students.php" class="side-link"><span class="side-icon">🎓</span> Migrate Students</a>
            <a href="batch_promotion.php" class="side-link"><span class="side-icon">📈</span> Batch Promotion</a>
            <a href="section_management.php" class="side-link"><span class="side-icon">📚</span> Section Management</a>
            <a href="student_records.php" class="side-link"><span class="side-icon">📋</span> Student Records</a>
            <a href="generate_cor.php" class="side-link"><span class="side-icon">🖨️</span> Generate COR</a>
            <a href="reports.php" class="side-link"><span class="side-icon">📊</span> Reports</a>
            <a href="dashboard.php" class="side-link"><span class="side-icon">🏠</span> Dashboard</a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <h1 class="page-title">Batch Promotion</h1>
            <div class="page-subtitle">
                Promote students to next term
                <?php if ($activeYear): ?>
                    • <strong><?php echo htmlspecialchars($activeYear['year_name']); ?></strong>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType === 'success' ? 'success' : 'error'; ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-value"><?php echo number_format($totalStudents); ?></div>
                <div class="stat-label">Total Active Students</div>
            </div>
            <div class="stat-card filtered">
                <div class="stat-value"><?php echo number_format($filteredCount); ?></div>
                <div class="stat-label">Filtered Students</div>
            </div>
        </div>

        <div class="info-note">
            <strong>ℹ️ How Batch Promotion Works:</strong><br>
            Select students using the filters below. Choose "Auto Promotion" to automatically increment their Year/Semester, or "Manual" to set a specific level. This action resets their enrollment status for the new term.
        </div>

        <div class="section-card">
            <div class="card-header">
                <div class="card-title">🔍 Filter Students</div>
            </div>
            <div class="card-body">
                <form method="GET" action="">
                    <div class="filter-grid">
                        <div class="filter-group">
                            <label>College</label>
                            <select name="college" class="filter-control" onchange="this.form.submit()">
                                <option value="0">All Colleges</option>
                                <?php while ($col = $colleges->fetch_assoc()): ?>
                                    <option value="<?php echo $col['id']; ?>" <?php echo $collegeFilter == $col['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($col['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Course</label>
                            <select name="course" class="filter-control" onchange="this.form.submit()">
                                <option value="0">All Courses</option>
                                <?php while ($course = $courses->fetch_assoc()): ?>
                                    <?php if ($collegeFilter == 0 || $course['college_id'] == $collegeFilter): ?>
                                        <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($course['course_code']); ?>
                                        </option>
                                    <?php endif; ?>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Year Level</label>
                            <select name="year_level" class="filter-control" onchange="this.form.submit()">
                                <option value="0">All Levels</option>
                                <?php for($i=1; $i<=5; $i++): ?>
                                    <option value="<?php echo $i; ?>" <?php echo $yearLevelFilter == $i ? 'selected' : ''; ?>>Year <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Semester</label>
                            <select name="semester" class="filter-control" onchange="this.form.submit()">
                                <option value="0">All Semesters</option>
                                <option value="1" <?php echo $semesterFilter == 1 ? 'selected' : ''; ?>>1st Sem</option>
                                <option value="2" <?php echo $semesterFilter == 2 ? 'selected' : ''; ?>>2nd Sem</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>Search</label>
                            <input type="text" name="search" class="filter-control" placeholder="ID or Name" value="<?php echo htmlspecialchars($searchQuery); ?>">
                        </div>
                    </div>
                    <div style="display:flex; gap:10px;">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="batch_promotion.php" class="btn btn-outline">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($studentsResult->num_rows > 0): ?>
        <form method="POST" action="" id="promotionForm">
            
            <div class="section-card">
                <div class="card-header">
                    <div class="card-title">⚙️ Promotion Settings</div>
                </div>
                <div class="card-body">
                    <div class="promotion-panel">
                        <div class="filter-grid">
                            <div class="filter-group">
                                <label>Action Type</label>
                                <select name="promotion_type" id="promotionType" class="filter-control" onchange="toggleManualFields()" required>
                                    <option value="auto">Auto (Next Term)</option>
                                    <option value="manual">Manual Assignment</option>
                                </select>
                            </div>
                            
                            <div class="filter-group" id="manualYearField" style="display: none;">
                                <label>New Year</label>
                                <select name="new_year_level" class="filter-control">
                                    <?php for($i=1; $i<=5; $i++) echo "<option value='$i'>Year $i</option>"; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group" id="manualSemField" style="display: none;">
                                <label>New Semester</label>
                                <select name="new_semester" class="filter-control">
                                    <option value="1">1st Sem</option>
                                    <option value="2">2nd Sem</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <label>New Status</label>
                                <select name="new_status" class="filter-control" required>
                                    <option value="regular">Regular</option>
                                    <option value="irregular">Irregular</option>
                                    <option value="probation">Probation</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="section-card">
                <div class="bulk-header">
                    <div>
                        <button type="button" onclick="selectAll()" class="btn btn-outline btn-sm">Select All</button>
                        <button type="button" onclick="deselectAll()" class="btn btn-outline btn-sm">Deselect</button>
                        <span style="margin-left:15px; font-weight:600; color:var(--primary); font-size:13px;">
                            <span id="selectedCount">0</span> selected
                        </span>
                    </div>
                    <button type="submit" name="batch_promote" class="btn btn-success" 
                            onclick="return confirm('Promote selected students? This will reset their enrollment status.')">
                        ✅ Confirm Promotion
                    </button>
                </div>
                
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:40px;"><input type="checkbox" id="selectAllCheckbox" onclick="toggleSelectAll()"></th>
                                <th>Student ID</th>
                                <th>Name</th>
                                <th>Program</th>
                                <th>Current Level</th>
                                <th>GPA</th>
                                <th>Units</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($student = $studentsResult->fetch_assoc()): ?>
                            <tr>
                                <td>
                                    <input type="checkbox" name="selected_students[]" 
                                           value="<?php echo $student['student_id']; ?>" 
                                           class="student-checkbox" onchange="updateSelectedCount()">
                                </td>
                                <td style="font-family:monospace; font-weight:600;"><?php echo htmlspecialchars($student['student_number'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($student['student_name']); ?></td>
                                <td>
                                    <?php echo htmlspecialchars($student['course_code'] ?? ''); ?>
                                    <div style="font-size:11px; color:var(--text-light);"><?php echo htmlspecialchars($student['college_code']); ?></div>
                                </td>
                                <td>Year <?php echo $student['year_level']; ?> - Sem <?php echo $student['semester']; ?></td>
                                <td style="color:var(--primary); font-weight:700;">
                                    <?php echo $student['gpa'] ? number_format($student['gpa'], 2) : '-'; ?>
                                </td>
                                <td><?php echo $student['total_units_earned'] ?? 0; ?></td>
                                <td>
                                    <span class="badge badge-<?php echo strtolower($student['academic_status']); ?>">
                                        <?php echo ucfirst($student['academic_status']); ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </form>
        <?php else: ?>
            <div class="section-card">
                <div class="card-body" style="text-align:center; padding:50px; color:#ccc;">
                    <div style="font-size:40px; margin-bottom:10px;">🎓</div>
                    <p>No students found matching your filters.</p>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <script>
        function updateSelectedCount() {
            const count = document.querySelectorAll('.student-checkbox:checked').length;
            document.getElementById('selectedCount').textContent = count;
            
            const all = document.querySelectorAll('.student-checkbox');
            document.getElementById('selectAllCheckbox').checked = (count === all.length && count > 0);
        }
        
        function selectAll() {
            document.querySelectorAll('.student-checkbox').forEach(cb => cb.checked = true);
            updateSelectedCount();
        }
        
        function deselectAll() {
            document.querySelectorAll('.student-checkbox').forEach(cb => cb.checked = false);
            updateSelectedCount();
        }
        
        function toggleSelectAll() {
            const master = document.getElementById('selectAllCheckbox');
            document.querySelectorAll('.student-checkbox').forEach(cb => cb.checked = master.checked);
            updateSelectedCount();
        }
        
        function toggleManualFields() {
            const isManual = document.getElementById('promotionType').value === 'manual';
            document.getElementById('manualYearField').style.display = isManual ? 'flex' : 'none';
            document.getElementById('manualSemField').style.display = isManual ? 'flex' : 'none';
        }
    </script>
</body>
</html>