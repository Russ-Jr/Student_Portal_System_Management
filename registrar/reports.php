<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Get selected school year for reports (default to active)
$selectedYearId = isset($_GET['school_year']) ? intval($_GET['school_year']) : ($activeYear['id'] ?? 0);

// Get Sidebar Badge Counts (for consistent UI)
$applicationStatsQuery = "SELECT 
    SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) as pending_applications,
    SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_exams,
    SUM(CASE WHEN exam_status = 'passed' AND application_status = 'approved' AND student_number IS NULL THEN 1 ELSE 0 END) as ready_to_migrate
    FROM student_applications";
$applicationStatsResult = $db->query($applicationStatsQuery);
$applicationStats = $applicationStatsResult->fetch_assoc();

// Get all school years for dropdown
$schoolYearsQuery = "SELECT * FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $db->query($schoolYearsQuery);
$schoolYears = [];
while ($row = $schoolYearsResult->fetch_assoc()) {
    $schoolYears[] = $row;
}

// REPORT 1: Enrollment Statistics by College
$enrollmentByCollegeQuery = "SELECT 
    col.college_name,
    col.college_code,
    COUNT(DISTINCT u.id) as total_students,
    COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_students,
    COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 THEN u.id END) as not_enrolled,
    SUM(CASE WHEN sas.is_enrolled = 1 THEN sas.total_units_enrolled ELSE 0 END) as total_units
    FROM colleges col
    LEFT JOIN users u ON col.id = u.college_id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id 
        AND sas.school_year_id = '$selectedYearId'
    WHERE col.is_active = 1
    GROUP BY col.id
    ORDER BY total_students DESC";
$enrollmentByCollegeResult = $db->query($enrollmentByCollegeQuery);

// REPORT 2: Enrollment by Year Level
$enrollmentByYearQuery = "SELECT 
    u.year_level,
    COUNT(DISTINCT u.id) as student_count,
    COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_count,
    SUM(CASE WHEN sas.is_enrolled = 1 THEN sas.total_units_enrolled ELSE 0 END) as total_units
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id 
        AND sas.school_year_id = '$selectedYearId'
    WHERE u.role = 'student' AND u.is_active = 1
    GROUP BY u.year_level
    ORDER BY u.year_level ASC";
$enrollmentByYearResult = $db->query($enrollmentByYearQuery);

// REPORT 3: Academic Status Distribution
$statusDistributionQuery = "SELECT 
    u.academic_status,
    COUNT(*) as count
    FROM users u
    WHERE u.role = 'student' AND u.is_active = 1
    GROUP BY u.academic_status
    ORDER BY count DESC";
$statusDistributionResult = $db->query($statusDistributionQuery);

// REPORT 4: Top Enrolled Subjects
$topSubjectsQuery = "SELECT 
    s.subject_code,
    s.subject_name,
    s.units,
    COUNT(DISTINCT e.student_id) as enrollment_count,
    COUNT(DISTINCT cs.id) as sections_offered
    FROM subjects s
    INNER JOIN class_sections cs ON s.id = cs.subject_id 
        AND cs.school_year_id = '$selectedYearId' AND cs.is_active = 1
    LEFT JOIN enrollments e ON cs.id = e.class_section_id 
        AND e.status = 'enrolled' AND e.is_approved = 1
    GROUP BY s.id
    ORDER BY enrollment_count DESC
    LIMIT 10";
$topSubjectsResult = $db->query($topSubjectsQuery);

// REPORT 5: Class Section Statistics
$classSectionsQuery = "SELECT 
    cs.section_name,
    s.subject_code,
    s.subject_name,
    col.college_code,
    CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
    cs.max_students,
    COUNT(e.id) as enrolled_count,
    (cs.max_students - COUNT(e.id)) as available_slots,
    ROUND((COUNT(e.id) / cs.max_students * 100), 2) as utilization_rate
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN colleges col ON cs.college_id = col.id
    LEFT JOIN users t ON cs.teacher_id = t.id
    LEFT JOIN enrollments e ON cs.id = e.class_section_id 
        AND e.status = 'enrolled' AND e.is_approved = 1
    WHERE cs.school_year_id = '$selectedYearId' AND cs.is_active = 1
    GROUP BY cs.id
    ORDER BY utilization_rate DESC";
$classSectionsResult = $db->query($classSectionsQuery);

// REPORT 6: Overall Statistics
$overallStatsQuery = "SELECT 
    (SELECT COUNT(*) FROM users WHERE role = 'student' AND is_active = 1) as total_students,
    (SELECT COUNT(DISTINCT student_id) FROM student_academic_status 
     WHERE school_year_id = '$selectedYearId' AND is_enrolled = 1) as enrolled_students,
    (SELECT COUNT(DISTINCT id) FROM class_sections 
     WHERE school_year_id = '$selectedYearId' AND is_active = 1) as total_sections,
    (SELECT COUNT(DISTINCT teacher_id) FROM class_sections 
     WHERE school_year_id = '$selectedYearId' AND is_active = 1) as active_teachers,
    (SELECT SUM(total_units_enrolled) FROM student_academic_status 
     WHERE school_year_id = '$selectedYearId' AND is_enrolled = 1) as total_units_enrolled,
    (SELECT COUNT(*) FROM enrollments e
     INNER JOIN class_sections cs ON e.class_section_id = cs.id
     WHERE cs.school_year_id = '$selectedYearId' 
     AND e.status = 'enrolled' AND e.is_approved = 0) as pending_approvals";
$overallStatsResult = $db->query($overallStatsQuery);
$overallStats = $overallStatsResult->fetch_assoc();

// Get selected school year info
$selectedYearInfo = null;
foreach ($schoolYears as $sy) {
    if ($sy['id'] == $selectedYearId) {
        $selectedYearInfo = $sy;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics - <?php echo SITE_NAME; ?></title>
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
            margin-bottom: 8px;
        }
        .page-meta {
            font-size: 13px;
            color: var(--text-light);
        }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 40px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.03);
            border-color: var(--primary);
        }
        .stat-value {
            font-size: 32px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 5px;
            line-height: 1;
        }
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        /* Card */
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
        .card-body {
            padding: 25px;
        }

        /* Filter Bar */
        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            background: var(--white);
        }
        .filter-select {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 250px;
            color: var(--text-dark);
        }
        .filter-select:focus { outline: none; border-color: var(--primary); }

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

        /* Progress Bars */
        .progress-bar {
            width: 100%;
            height: 8px;
            background: #edf2f7;
            border-radius: 4px;
            overflow: hidden;
            margin-top: 5px;
        }
        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--primary) 0%, var(--primary-dark) 100%);
            border-radius: 4px;
        }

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
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-outline:hover { background: #f8f9ff; }

        /* Badge/Util Colors */
        .util-badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; display: inline-block; }
        .util-low { background: #d4edda; color: #155724; }
        .util-medium { background: #fff3cd; color: #856404; }
        .util-high { background: #fed7d7; color: #742a2a; }
        .util-full { background: #e2e8f0; color: #2d3748; }

        @media print {
            @page { margin: 1cm; }
            .navbar, .sidebar-container, .btn { display: none !important; }
            .main-wrapper { margin: 0; padding: 0; }
            .card { border: none; box-shadow: none; margin-bottom: 20px; page-break-inside: avoid; }
            .card-header { padding-left: 0; padding-right: 0; border-bottom: 2px solid #333; }
            .table th { background: #f0f0f0 !important; color: #000; }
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
            <a href="generate_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Generate COR
            </a>
            <a href="reports.php" class="side-link" style="border-left-color: var(--primary); background: rgba(255,255,255,0.05);">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <div>
                <h1 class="page-title">Reports & Analytics</h1>
                <div class="page-meta">Overview for <?php echo htmlspecialchars($selectedYearInfo['year_name']); ?></div>
            </div>
            <div>
                <button onclick="window.print()" class="btn btn-outline">🖨️ Print Report</button>
            </div>
        </div>
        
        <div class="card">
            <div class="filter-bar">
                <label style="margin-right: 15px; font-size: 13px; font-weight: 600; color: var(--text-light);">Select Academic Year:</label>
                <select onchange="window.location.href='?school_year=' + this.value" class="filter-select">
                    <?php foreach ($schoolYears as $sy): ?>
                        <option value="<?php echo $sy['id']; ?>" <?php echo $sy['id'] == $selectedYearId ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sy['year_name']); ?> - <?php echo htmlspecialchars($sy['semester']); ?>
                            <?php echo $sy['is_active'] ? '(Active)' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($overallStats['total_students']); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($overallStats['enrolled_students']); ?></div>
                <div class="stat-label">Enrolled Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($overallStats['total_sections']); ?></div>
                <div class="stat-label">Active Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($overallStats['active_teachers']); ?></div>
                <div class="stat-label">Active Teachers</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($overallStats['total_units_enrolled'] ?? 0); ?></div>
                <div class="stat-label">Total Units</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($overallStats['pending_approvals']); ?></div>
                <div class="stat-label">Pending Approvals</div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">
                <div class="card-title">Enrollment by College</div>
            </div>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>College</th>
                            <th>Total Students</th>
                            <th>Enrolled</th>
                            <th>Not Enrolled</th>
                            <th>Total Units</th>
                            <th style="width: 200px;">Enrollment Rate</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($college = $enrollmentByCollegeResult->fetch_assoc()): 
                            $enrollmentRate = $college['total_students'] > 0 
                                ? round(($college['enrolled_students'] / $college['total_students']) * 100, 2) 
                                : 0;
                        ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($college['college_name']); ?></strong></td>
                                <td><?php echo $college['total_students']; ?></td>
                                <td style="color: #27ae60; font-weight: 600;"><?php echo $college['enrolled_students']; ?></td>
                                <td style="color: #e74c3c;"><?php echo $college['not_enrolled']; ?></td>
                                <td><?php echo number_format($college['total_units'] ?? 0); ?></td>
                                <td>
                                    <div style="display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 2px;">
                                        <span><?php echo $enrollmentRate; ?>%</span>
                                    </div>
                                    <div class="progress-bar">
                                        <div class="progress-fill" style="width: <?php echo $enrollmentRate; ?>%;"></div>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px;">
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Enrollment by Year Level</div>
                </div>
                <div class="card-body">
                    <?php 
                    $maxCount = 0;
                    $yearData = [];
                    while ($year = $enrollmentByYearResult->fetch_assoc()) {
                        $yearData[] = $year;
                        if ($year['student_count'] > $maxCount) {
                            $maxCount = $year['student_count'];
                        }
                    }
                    ?>
                    
                    <?php foreach ($yearData as $year): 
                        $percentage = $maxCount > 0 ? ($year['student_count'] / $maxCount) * 100 : 0;
                    ?>
                        <div style="margin-bottom: 15px;">
                            <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 5px;">
                                <span style="font-weight: 600;">Year <?php echo $year['year_level']; ?></span>
                                <span style="color: var(--text-light);">
                                    <?php echo $year['enrolled_count']; ?> / <?php echo $year['student_count']; ?> enrolled
                                </span>
                            </div>
                            <div class="progress-bar" style="height: 12px; background: #f1f3f5;">
                                <div class="progress-fill" style="width: <?php echo $percentage; ?>%;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="card-title">Academic Status Distribution</div>
                </div>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Status</th>
                                <th>Count</th>
                                <th>Percentage</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $totalStatusStudents = 0;
                            $statusData = [];
                            while ($status = $statusDistributionResult->fetch_assoc()) {
                                $statusData[] = $status;
                                $totalStatusStudents += $status['count'];
                            }
                            ?>
                            
                            <?php foreach ($statusData as $status): 
                                $statusPercentage = $totalStatusStudents > 0 
                                    ? round(($status['count'] / $totalStatusStudents) * 100, 2) 
                                    : 0;
                            ?>
                                <tr>
                                    <td>
                                        <span style="text-transform: capitalize; font-weight: 500;">
                                            <?php echo htmlspecialchars($status['academic_status']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $status['count']; ?></td>
                                    <td style="width: 40%;">
                                        <div style="display: flex; align-items: center; gap: 10px;">
                                            <div class="progress-bar" style="flex: 1;">
                                                <div class="progress-fill" style="width: <?php echo $statusPercentage; ?>%;"></div>
                                            </div>
                                            <span style="font-size: 11px; color: var(--text-light); min-width: 35px;"><?php echo $statusPercentage; ?>%</span>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">
                <div class="card-title">Top 10 Enrolled Subjects</div>
            </div>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 60px;">#</th>
                            <th>Subject Code</th>
                            <th>Subject Name</th>
                            <th>Units</th>
                            <th>Sections</th>
                            <th>Total Enrolled</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $rank = 1;
                        while ($subject = $topSubjectsResult->fetch_assoc()): 
                        ?>
                            <tr>
                                <td><span style="color: var(--text-light);"><?php echo $rank++; ?></span></td>
                                <td><strong style="color: var(--primary);"><?php echo htmlspecialchars($subject['subject_code']); ?></strong></td>
                                <td><?php echo htmlspecialchars($subject['subject_name']); ?></td>
                                <td><?php echo $subject['units']; ?></td>
                                <td><?php echo $subject['sections_offered']; ?></td>
                                <td style="font-weight: 600;"><?php echo number_format($subject['enrollment_count']); ?></td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">
                <div class="card-title">Class Section Utilization</div>
            </div>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Section</th>
                            <th>Subject</th>
                            <th>College</th>
                            <th>Teacher</th>
                            <th>Capacity</th>
                            <th>Enrolled</th>
                            <th>Available</th>
                            <th>Utilization</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($section = $classSectionsResult->fetch_assoc()): 
                            $utilRate = floatval($section['utilization_rate']);
                            $utilClass = 'util-low';
                            if ($utilRate >= 100) $utilClass = 'util-high'; // Full/Overloaded
                            elseif ($utilRate >= 80) $utilClass = 'util-medium'; // Getting full
                            elseif ($utilRate < 50) $utilClass = 'util-low'; // Low enrollment
                        ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($section['section_name']); ?></strong></td>
                                <td>
                                    <div><?php echo htmlspecialchars($section['subject_code']); ?></div>
                                    <small style="color: var(--text-light);"><?php echo htmlspecialchars($section['subject_name']); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($section['college_code'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($section['teacher_name']); ?></td>
                                <td><?php echo $section['max_students']; ?></td>
                                <td><?php echo $section['enrolled_count']; ?></td>
                                <td><?php echo $section['available_slots']; ?></td>
                                <td>
                                    <?php 
                                        $badgeClass = ($utilRate >= 100) ? 'util-high' : (($utilRate >= 75) ? 'util-medium' : 'util-low');
                                    ?>
                                    <span class="util-badge <?php echo $badgeClass; ?>">
                                        <?php echo $section['utilization_rate']; ?>%
                                    </span>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</body>
</html>