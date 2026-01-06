<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$user = getCurrentUser();

// Safe HTML helper
function h($value) {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// Initialize
$message = '';
$messageType = '';
$totalUnits = 0;

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = ($activeYearResult && $activeYearResult->num_rows > 0) ? $activeYearResult->fetch_assoc() : null;

// Get Sidebar Badge Counts (for consistent UI)
$applicationStatsQuery = "SELECT 
    SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) as pending_applications,
    SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_exams,
    SUM(CASE WHEN exam_status = 'passed' AND application_status = 'approved' AND student_number IS NULL THEN 1 ELSE 0 END) as ready_to_migrate
    FROM student_applications";
$applicationStatsResult = $db->query($applicationStatsQuery);
$applicationStats = $applicationStatsResult->fetch_assoc();

// Get student ID
$studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;

$studentDetails = null;
$enrollmentData = [];

// Fetch student details and enrollment with proper course join
if ($studentId > 0 && $activeYear) {
    $studentQuery = "
        SELECT 
            u.*, 
            col.college_name,
            col.college_code,
            sa.assigned_course_id,
            c.course_name,
            c.course_code,
            c.department AS course_department,
            sas.total_units_enrolled,
            sas.is_enrolled
        FROM users u
        LEFT JOIN colleges col ON u.college_id = col.id
        LEFT JOIN student_applications sa ON u.student_number = sa.student_number
        LEFT JOIN courses c ON sa.assigned_course_id = c.id
        LEFT JOIN student_academic_status sas 
            ON u.id = sas.student_id 
            AND sas.school_year_id = '" . $activeYear['id'] . "'
        WHERE u.id = '$studentId' AND u.role = 'student'
    ";

    $studentResult = $db->query($studentQuery);
    if ($studentResult && $studentResult->num_rows > 0) {
        $studentDetails = $studentResult->fetch_assoc();

        // Get enrolled subjects
        $enrollmentQuery = "
            SELECT 
                cs.section_name,
                s.subject_code,
                s.subject_name,
                s.units,
                s.lecture_hours,
                s.lab_hours,
                cs.room,
                cs.schedule_day,
                cs.schedule_time_start,
                cs.schedule_time_end,
                cs.class_type,
                CONCAT(t.first_name, ' ', t.last_name) AS teacher_name,
                e.enrollment_date,
                e.is_approved
            FROM enrollments e
            LEFT JOIN class_sections cs ON e.class_section_id = cs.id
            LEFT JOIN subjects s ON cs.subject_id = s.id
            LEFT JOIN users t ON cs.teacher_id = t.id
            WHERE e.student_id = '$studentId'
                AND cs.school_year_id = '" . $activeYear['id'] . "'
                AND e.status = 'enrolled'
                AND e.is_approved = 1
            ORDER BY s.subject_code ASC
        ";

        $enrollmentResult = $db->query($enrollmentQuery);
        while ($row = $enrollmentResult->fetch_assoc()) {
            $enrollmentData[] = $row;
            $totalUnits += (float)($row['units'] ?? 0);
        }
    }
}

// Filters
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$yearLevelFilter = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$searchQuery = trim($_GET['search'] ?? '');

// Build WHERE clause
$whereClause = "WHERE u.role = 'student' AND u.is_active = 1 AND sas.is_enrolled = 1";
if ($collegeFilter > 0) $whereClause .= " AND u.college_id = '$collegeFilter'";
if ($yearLevelFilter > 0) $whereClause .= " AND u.year_level = '$yearLevelFilter'";
if ($searchQuery !== '') {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.student_number LIKE '%$searchEscaped%' 
        OR u.first_name LIKE '%$searchEscaped%' 
        OR u.last_name LIKE '%$searchEscaped%')";
}

// Fetch enrolled students with proper course join
$studentsResult = null;
if ($activeYear) {
    $studentsQuery = "
        SELECT 
            u.id,
            u.student_number,
            CONCAT(u.first_name, ' ', u.last_name) AS full_name,
            u.year_level,
            u.semester,
            col.college_code,
            sa.assigned_course_id,
            c.course_code,
            sas.total_units_enrolled,
            COUNT(e.id) AS enrolled_subjects
        FROM users u
        INNER JOIN student_academic_status sas 
            ON u.id = sas.student_id 
            AND sas.school_year_id = '" . $activeYear['id'] . "'
        LEFT JOIN colleges col ON u.college_id = col.id
        LEFT JOIN student_applications sa ON u.student_number = sa.student_number
        LEFT JOIN courses c ON sa.assigned_course_id = c.id
        LEFT JOIN enrollments e ON u.id = e.student_id 
            AND e.status = 'enrolled' 
            AND e.is_approved = 1
        LEFT JOIN class_sections cs ON e.class_section_id = cs.id 
            AND cs.school_year_id = '" . $activeYear['id'] . "'
        $whereClause
        GROUP BY u.id
        ORDER BY u.student_number ASC
    ";
    $studentsResult = $db->query($studentsQuery);
}

// Get colleges for dropdown
$colleges = [];
$collegesResult = $db->query("SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name");
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Generate COR - <?php echo SITE_NAME; ?></title>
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

        .sidebar-container:hover ~ .body-overlay {
            opacity: 1;
            pointer-events: auto;
        }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
            position: relative;
        }
        .side-link:hover {
            background: rgba(255,255,255,0.05);
            border-left-color: var(--primary);
        }
        .side-icon { width: 25px; margin-right: 10px; text-align: center; }
        .side-badge {
            position: absolute;
            right: 15px;
            background: #e74c3c;
            color: white;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: 600;
        }
        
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

        .page-header {
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
        }
        .page-meta {
            font-size: 13px;
            color: var(--text-light);
        }

        /* Cards */
        .card {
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
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        
        /* Filters */
        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            align-items: flex-end;
            background: var(--white);
        }
        .filter-group { display: flex; flex-direction: column; gap: 5px; flex: 1; min-width: 150px; }
        .filter-group label { font-size: 12px; font-weight: 600; color: var(--text-light); }
        .filter-select, .filter-input {
            width: 100%;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            color: var(--text-dark);
        }
        .filter-select:focus, .filter-input:focus { border-color: var(--primary); outline: none; }

        /* Tables */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .table th { 
            text-align: left; 
            padding: 15px 25px; 
            color: var(--text-light); 
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
        }
        .table td { 
            padding: 15px 25px; 
            color: var(--text-dark);
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td { border-bottom: none; }
        .table tbody tr:hover { background: #f8f9ff; }

        /* Buttons */
        .btn {
            padding: 8px 16px;
            border-radius: 5px;
            border: none;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s;
        }
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-warning { background: #f39c12; color: white; }
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-outline:hover { background: #f8f9ff; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }

        /* ================= COR Document Styles ================= */
        .cor-container {
            display: flex;
            justify-content: center;
        }
        .cor-document { 
            background: white; 
            padding: 40px; 
            width: 100%; 
            max-width: 850px; 
            box-shadow: 0 0 20px rgba(0,0,0,0.05); 
            border: 1px solid var(--border);
        }        
        .cor-header { text-align: center; margin-bottom: 30px; border-bottom: 3px double #333; padding-bottom: 20px; }        
        .cor-header h1 { font-size: 24px; color: var(--primary); margin-bottom: 5px; }        
        .cor-header h2 { font-size: 18px; color: #333; margin-bottom: 10px; }        
        .cor-header p { font-size: 14px; color: #666; margin: 3px 0; }        
        .cor-title { text-align: center; font-size: 18px; font-weight: bold; color: #333; margin: 20px 0; text-transform: uppercase; letter-spacing: 1px; }        
        .student-info-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; margin-bottom: 30px; padding: 20px; background: #f8f9fa; border-radius: 8px; border: 1px solid #eee; }        
        .info-row-cor { display: flex; gap: 10px; font-size: 13px; }        
        .info-label-cor { font-weight: 600; color: #555; min-width: 110px; }        
        .info-value-cor { color: #333; font-weight: 500; }        
        .cor-table { width: 100%; border-collapse: collapse; margin-bottom: 30px; border: 1px solid #ccc; }        
        .cor-table th { background-color: #f2f2f2; color: #333; padding: 10px; text-align: left; font-size: 12px; border: 1px solid #ccc; font-weight: 700; }        
        .cor-table td { padding: 8px 10px; border: 1px solid #ccc; font-size: 12px; }        
        .cor-summary { display: flex; justify-content: space-between; padding: 20px; background: #f9fbfd; border: 1px solid #e0e0e0; border-radius: 5px; margin-bottom: 30px; }        
        .summary-item { text-align: center; }        
        .summary-label { font-size: 11px; color: #666; text-transform: uppercase; margin-bottom: 5px; font-weight: 600; }        
        .summary-value { font-size: 18px; font-weight: bold; color: var(--primary); }        
        .cor-footer { margin-top: 50px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 30px; }        
        .signature-box { text-align: center; }        
        .signature-line { border-top: 1px solid #333; margin-top: 50px; padding-top: 5px; }        
        .signature-title { font-weight: 600; color: #333; font-size: 13px; }        
        .signature-subtitle { font-size: 11px; color: #666; }        
        .print-actions { display: flex; gap: 15px; justify-content: space-between; align-items: center; margin-bottom: 20px; }  
        
        .no-data { text-align: center; padding: 60px 20px; color: #999; font-style: italic; }

        /* Print Override */
        @media print { 
            @page { margin: 0.5cm; }
            body { background: white; -webkit-print-color-adjust: exact; } 
            .navbar, .sidebar-container, .print-actions, .filter-bar, .page-header { display: none !important; } 
            .main-wrapper { margin: 0; padding: 0; max-width: none; }
            .cor-document { box-shadow: none; border: none; padding: 0; margin: 0 auto; width: 100%; max-width: 100%; }
            .cor-header h1 { color: #16a085 !important; } /* Force color print */
            .cor-table th { background-color: #f2f2f2 !important; }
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
            <span><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>

        <div class="sidebar-content">
            <div class="sidebar-header">Quick Actions</div>
            
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
            <a href="review_applications.php" class="side-link">
                <span class="side-icon">📋</span> Review Applications
                <?php if (($applicationStats['pending_applications'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['pending_applications']; ?></span>
                <?php endif; ?>
            </a>
            <a href="exam_management.php" class="side-link">
                <span class="side-icon">📝</span> Exam Management
                <?php if (($applicationStats['scheduled_exams'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['scheduled_exams']; ?></span>
                <?php endif; ?>
            </a>
            <a href="migrate_students.php" class="side-link">
                <span class="side-icon">🎓</span> Migrate Students
                <?php if (($applicationStats['ready_to_migrate'] ?? 0) > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['ready_to_migrate']; ?></span>
                <?php endif; ?>
            </a>
            <a href="batch_promotion.php" class="side-link">
                <span class="side-icon">📈</span> Batch Promotion
            </a>
            <a href="section_management.php" class="side-link">
                <span class="side-icon">📚</span> Section Management
            </a>
            <a href="student_records.php" class="side-link">
                <span class="side-icon">📋</span> Student Records
            </a>
            <a href="generate_cor.php" class="side-link" style="border-left-color: var(--primary); background: rgba(255,255,255,0.05);">
                <span class="side-icon">🖨️</span> Generate COR
            </a>
            <a href="reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <?php if (!$studentId): ?>
            <div class="page-header">
                <div>
                    <h1 class="page-title">Generate COR</h1>
                    <div class="page-meta">
                        <?php echo $activeYear ? h($activeYear['year_name'] . ' - ' . $activeYear['semester']) : 'No active school year'; ?>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="card-title">Filter Enrolled Students</div>
                </div>

                <form method="GET" action="" class="filter-bar">
                    <div class="filter-group">
                        <label>College</label>
                        <select name="college" class="filter-select" onchange="this.form.submit()">
                            <option value="0">All Colleges</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>" <?php echo ($collegeFilter == $college['id']) ? 'selected' : ''; ?>>
                                    <?php echo h($college['college_code']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label>Year Level</label>
                        <select name="year_level" class="filter-select" onchange="this.form.submit()">
                            <option value="0">All Levels</option>
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <option value="<?php echo $i; ?>" <?php echo ($yearLevelFilter == $i) ? 'selected' : ''; ?>>
                                    Year <?php echo $i; ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="filter-group" style="flex: 2;">
                        <label>Search</label>
                        <div style="display:flex; gap: 5px;">
                            <input type="text" name="search" class="filter-input" placeholder="Name or Student #" value="<?php echo h($searchQuery); ?>">
                            <button type="submit" class="btn btn-primary">Filter</button>
                            <a href="generate_cor.php" class="btn btn-outline">Clear</a>
                        </div>
                    </div>
                </form>

                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student Number</th>
                                <th>Name</th>
                                <th>College & Course</th>
                                <th>Year Level</th>
                                <th>Subjects</th>
                                <th>Total Units</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($studentsResult && $studentsResult->num_rows > 0): ?>
                                <?php while ($student = $studentsResult->fetch_assoc()): ?>
                                    <tr>
                                        <td><code style="color: var(--primary); font-weight: bold;"><?php echo h($student['student_number']); ?></code></td>
                                        <td><?php echo h($student['full_name']); ?></td>
                                        <td>
                                            <div><?php echo h($student['course_code']); ?></div>
                                            <small style="color: var(--text-light);"><?php echo h($student['college_code']); ?></small>
                                        </td>
                                        <td>Year <?php echo h($student['year_level']); ?></td>
                                        <td><?php echo h($student['enrolled_subjects']); ?></td>
                                        <td><?php echo h($student['total_units_enrolled']); ?> units</td>
                                        <td>
                                            <a href="?student_id=<?php echo $student['id']; ?>" class="btn btn-primary btn-sm">Generate</a>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="no-data">No enrolled students found matching your criteria.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php else: ?>
            <?php if ($studentDetails && count($enrollmentData) > 0): ?>
                <div class="print-actions">
                    <a href="generate_cor.php" class="btn btn-outline">← Back to List</a> 
                    <button onclick="window.print()" class="btn btn-primary">🖨️ Print Certificate</button>
                </div>
             
                <div class="cor-container">
                    <div class="cor-document">
                        <div class="cor-header">
                            <h1><?php echo defined('SITE_NAME') ? SITE_NAME : 'Registrar Portal'; ?></h1>
                            <h2><?php echo h($studentDetails['college_name']); ?></h2>
                            <p>Registrar's Office</p>
                            <p>Official Student Records</p>
                        </div>
                        
                        <div class="cor-title">Certificate of Registration</div>
                        <p style="text-align:center; color:#666; margin-bottom:25px; font-weight: 500;">
                            <?php echo h($activeYear['year_name']); ?> • <?php echo h($activeYear['semester']); ?>
                        </p>
                        
                        <div class="student-info-grid">
                            <div class="info-row-cor">
                                <div class="info-label-cor">Student No:</div>
                                <div class="info-value-cor"><?php echo h($studentDetails['student_number']); ?></div>
                            </div>
                            <div class="info-row-cor">
                                <div class="info-label-cor">Year & Sem:</div>
                                <div class="info-value-cor">Year <?php echo h($studentDetails['year_level']); ?>, Sem <?php echo h($studentDetails['semester']); ?></div>
                            </div>
                            <div class="info-row-cor">
                                <div class="info-label-cor">Name:</div>
                                <div class="info-value-cor"><?php echo strtoupper(h($studentDetails['first_name'] . ' ' . $studentDetails['last_name'])); ?></div>
                            </div>
                            <div class="info-row-cor">
                                <div class="info-label-cor">Course:</div>
                                <div class="info-value-cor"><?php echo h($studentDetails['course_code']); ?></div>
                            </div>
                            <div class="info-row-cor">
                                <div class="info-label-cor">College:</div>
                                <div class="info-value-cor"><?php echo h($studentDetails['college_code']); ?></div>
                            </div>
                            <div class="info-row-cor">
                                <div class="info-label-cor">Date:</div>
                                <div class="info-value-cor"><?php echo date('F d, Y'); ?></div>
                            </div>
                        </div>

                        <table class="cor-table">
                            <thead>
                                <tr>
                                    <th style="width:90px;">Code</th>
                                    <th>Subject Description</th>
                                    <th style="width:50px; text-align:center;">Unit</th>
                                    <th style="width:50px; text-align:center;">Lec</th>
                                    <th style="width:50px; text-align:center;">Lab</th>
                                    <th style="width:100px;">Section</th>
                                    <th>Schedule</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($enrollmentData as $subject): ?>
                                    <tr>
                                        <td><strong><?php echo h($subject['subject_code']); ?></strong></td>
                                        <td><?php echo h($subject['subject_name']); ?></td>
                                        <td style="text-align:center;"><?php echo h($subject['units']); ?></td>
                                        <td style="text-align:center;"><?php echo h($subject['lecture_hours']); ?></td>
                                        <td style="text-align:center;"><?php echo h($subject['lab_hours']); ?></td>
                                        <td><?php echo h($subject['section_name']); ?></td>
                                        <td>
                                            <?php echo h($subject['schedule_day']); ?> 
                                            <?php echo date('g:i A', strtotime($subject['schedule_time_start'])); ?>-<?php echo date('g:i A', strtotime($subject['schedule_time_end'])); ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <div class="cor-summary">
                            <div class="summary-item">
                                <div class="summary-label">Total Subjects</div>
                                <div class="summary-value"><?php echo count($enrollmentData); ?></div>
                            </div>
                            <div class="summary-item">
                                <div class="summary-label">Total Units</div>
                                <div class="summary-value"><?php echo h($totalUnits); ?></div>
                            </div>
                            <div class="summary-item">
                                <div class="summary-label">Status</div>
                                <div class="summary-value" style="font-size:16px; color: #27ae60;">ENROLLED</div>
                            </div>
                        </div>

                        <div style="background:#fffcf5; border:1px solid #faeccc; padding:15px; margin-bottom:30px; border-radius:5px;">
                            <strong style="color:#f39c12; font-size: 12px;">IMPORTANT NOTES:</strong>
                            <ul style="margin:5px 0 0 20px; color:#666; font-size:11px;">
                                <li>This Certificate of Registration is valid only for the specified academic period.</li>
                                <li>Any changes in enrollment must be processed officially through the Registrar.</li>
                                <li>This document serves as temporary identification until the ID is issued.</li>
                            </ul>
                        </div>

                        <div class="cor-footer">
                            <div class="signature-box">
                                <div class="signature-line">
                                    <div class="signature-title"><?php echo h($user['first_name'] . ' ' . $user['last_name']); ?></div>
                                    <div class="signature-subtitle">University Registrar</div>
                                </div>
                            </div>
                            <div class="signature-box">
                                <div class="signature-line">
                                    <div class="signature-title">_____________________</div>
                                    <div class="signature-subtitle">College Dean</div>
                                </div>
                            </div>
                            <div class="signature-box">
                                <div class="signature-line">
                                    <div class="signature-title"><?php echo strtoupper(h($studentDetails['first_name'] . ' ' . $studentDetails['last_name'])); ?></div>
                                    <div class="signature-subtitle">Student's Signature</div>
                                </div>
                            </div>
                        </div>

                        <p style="text-align:center; margin-top:25px; font-size:10px; color:#aaa;">
                            System Generated Document • <?php echo date('Y-m-d H:i:s'); ?>
                        </p>
                    </div>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="no-data">
                        <p>No enrollment data found for this student.</p>
                        <a href="generate_cor.php" class="btn btn-primary">Back to List</a>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</body>
</html>