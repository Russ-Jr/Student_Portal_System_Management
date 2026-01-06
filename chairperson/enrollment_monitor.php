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

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Get Chairperson's Course Info
$courseQuery = "
    SELECT 
        c.college_name, 
        c.college_code,
        co.id as course_id,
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

if (!$courseInfo) {
    die("Error: Invalid college/course assignment.");
}

// Get enrollment statistics by year level for this course
$enrollmentByYearQuery = "
    SELECT 
        u.year_level,
        COUNT(DISTINCT u.id) as total_students,
        COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_students,
        COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 OR sas.is_enrolled IS NULL THEN u.id END) as not_enrolled_students
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
    GROUP BY u.year_level
    ORDER BY u.year_level
";
$stmt = $conn->prepare($enrollmentByYearQuery);
$stmt->bind_param("iii", $schoolYearId, $chairCollegeId, $chairCourseId);
$stmt->execute();
$enrollmentByYearResult = $stmt->get_result();

// Get enrollment statistics by section for this course
$enrollmentBySectionQuery = "
    SELECT 
        cs.id as section_id,
        cs.section_code,
        cs.year_level,
        cs.max_students,
        cs.current_enrolled,
        (cs.max_students - cs.current_enrolled) as available_slots,
        ROUND((cs.current_enrolled / cs.max_students * 100), 2) as utilization_rate
    FROM course_sections cs
    WHERE cs.course_id = ?
    AND cs.college_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
    ORDER BY cs.year_level, cs.section_code
";
$stmt = $conn->prepare($enrollmentBySectionQuery);
$stmt->bind_param("iii", $chairCourseId, $chairCollegeId, $schoolYearId);
$stmt->execute();
$enrollmentBySectionResult = $stmt->get_result();

// Get students by section with enrollment status
$selectedSection = isset($_GET['section']) ? intval($_GET['section']) : 0;
$studentsInSection = [];
$selectedSectionInfo = null;

if ($selectedSection > 0) {
    // Get section info
    $sectionInfoQuery = "SELECT section_code, year_level FROM course_sections WHERE id = ?";
    $stmt = $conn->prepare($sectionInfoQuery);
    $stmt->bind_param("i", $selectedSection);
    $stmt->execute();
    $selectedSectionInfo = $stmt->get_result()->fetch_assoc();
    
    $studentsQuery = "
        SELECT 
            u.id,
            u.student_number,
            CONCAT(u.first_name, ' ', u.last_name) as full_name,
            u.year_level,
            u.semester,
            u.course_section,
            u.email,
            u.contact_number,
            sas.is_enrolled,
            sas.total_units_enrolled,
            sas.enrollment_date
        FROM users u
        INNER JOIN course_sections cs ON u.course_section = cs.section_code
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
        WHERE cs.id = ?
        AND u.role = 'student'
        AND u.is_active = 1
        AND u.college_id = ?
        AND u.course_id = ?
        ORDER BY u.last_name, u.first_name
    ";
    $stmt = $conn->prepare($studentsQuery);
    $stmt->bind_param("iiii", $schoolYearId, $selectedSection, $chairCollegeId, $chairCourseId);
    $stmt->execute();
    $studentsInSectionResult = $stmt->get_result();
    while ($row = $studentsInSectionResult->fetch_assoc()) {
        $studentsInSection[] = $row;
    }
}

// Calculate overall statistics
$overallStats = [
    'total_students' => 0,
    'enrolled_students' => 0,
    'not_enrolled' => 0,
    'enrollment_rate' => 0
];

$statsQuery = "
    SELECT 
        COUNT(DISTINCT u.id) as total_students,
        COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_students
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("iii", $schoolYearId, $chairCollegeId, $chairCourseId);
$stmt->execute();
$overallStats = $stmt->get_result()->fetch_assoc();
$overallStats['not_enrolled'] = $overallStats['total_students'] - $overallStats['enrolled_students'];
$overallStats['enrollment_rate'] = $overallStats['total_students'] > 0 
    ? round(($overallStats['enrolled_students'] / $overallStats['total_students']) * 100, 2) 
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrollment Monitor - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085;
            --primary-dark: #138d75;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --success: #27ae60;
            --warning: #f39c12;
            --danger: #e74c3c;
            --info: #3498db;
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

        .sidebar-container:hover {
            width: 250px;
        }
        .sidebar-container:hover .sidebar-content {
            left: 0;
        }
        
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
            transition: filter 0.3s;
        }

        .welcome-section {
            text-align: center;
            margin-bottom: 50px;
            position: relative;
        }
        .welcome-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .welcome-meta {
            font-size: 13px;
            color: var(--text-light);
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }
        .welcome-meta strong { color: var(--primary); }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 50px;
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
        .stat-card:nth-child(1) .stat-value { color: var(--info); }
        .stat-card:nth-child(2) .stat-value { color: var(--success); }
        .stat-card:nth-child(3) .stat-value { color: var(--danger); }
        .stat-card:nth-child(4) .stat-value { color: var(--warning); }
        
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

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
            background: #fafafa;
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

        .progress-bar {
            width: 100%;
            height: 6px;
            background: #ecf0f1;
            border-radius: 3px;
            overflow: hidden;
            margin-top: 4px;
        }
        .progress-fill {
            height: 100%;
            transition: width 0.3s;
        }
        .progress-fill.low { background: var(--danger); }
        .progress-fill.medium { background: var(--warning); }
        .progress-fill.high { background: var(--success); }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-enrolled { background: #d4edda; color: #155724; }
        .badge-not-enrolled { background: #f8d7da; color: #721c24; }
        .badge-year { background: #e3f2fd; color: #1976d2; }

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
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        .year-list {
            padding: 25px;
        }
        .year-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 20px;
            background: #fafafa;
            border-radius: 8px;
            margin-bottom: 12px;
            border-left: 3px solid var(--primary);
        }
        .year-label {
            font-weight: 600;
            font-size: 15px;
            color: var(--text-dark);
        }
        .year-stats {
            display: flex;
            gap: 25px;
            font-size: 13px;
            color: var(--text-light);
        }
        .year-stat {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .year-stat-label {
            font-size: 11px;
            margin-bottom: 3px;
        }
        .year-stat-value {
            font-weight: 700;
            font-size: 16px;
            color: var(--text-dark);
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .year-stats {
                flex-direction: column;
                gap: 10px;
            }
        }

        @media print {
            .navbar, .sidebar-container, .btn, .body-overlay { display: none !important; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: none !important; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Chairperson Portal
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
            <a href="manage_classes.php" class="side-link">
                <span class="side-icon">🏫</span> Manage Classes
            </a>
            <a href="student_list.php" class="side-link">
                <span class="side-icon">🧑‍🎓</span> Student List
            </a>
            <a href="manage_curriculum.php" class="side-link">
                <span class="side-icon">📜</span> Curriculum
            </a>
            <a href="enrollment_monitor.php" class="side-link">
                <span class="side-icon">📈</span> Enrollment Monitor
            </a>
            <a href="class_schedules.php" class="side-link">
                <span class="side-icon">📅</span> My Schedule
            </a>
            <a href="faculty_monitor.php" class="side-link">
                <span class="side-icon">👥</span> Faculty Monitor
            </a>
            <a href="department_reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Enrollment Monitor</h1>
            <div class="welcome-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?></strong>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($overallStats['total_students']); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($overallStats['enrolled_students']); ?></div>
                <div class="stat-label">Enrolled</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($overallStats['not_enrolled']); ?></div>
                <div class="stat-label">Not Enrolled</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo $overallStats['enrollment_rate']; ?>%</div>
                <div class="stat-label">Enrollment Rate</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Enrollment by Year Level</div>
            </div>
            <div class="year-list">
                <?php if ($enrollmentByYearResult->num_rows > 0): ?>
                    <?php while ($yearData = $enrollmentByYearResult->fetch_assoc()): ?>
                        <?php 
                        $yearRate = $yearData['total_students'] > 0 
                            ? round(($yearData['enrolled_students'] / $yearData['total_students']) * 100, 2) 
                            : 0;
                        $progressClass = $yearRate >= 80 ? 'high' : ($yearRate >= 50 ? 'medium' : 'low');
                        ?>
                        <div class="year-item">
                            <div class="year-label">Year <?php echo $yearData['year_level']; ?></div>
                            <div class="year-stats">
                                <div class="year-stat">
                                    <span class="year-stat-label">Total</span>
                                    <span class="year-stat-value"><?php echo $yearData['total_students']; ?></span>
                                </div>
                                <div class="year-stat">
                                    <span class="year-stat-label">Enrolled</span>
                                    <span class="year-stat-value" style="color: var(--success);"><?php echo $yearData['enrolled_students']; ?></span>
                                </div>
                                <div class="year-stat">
                                    <span class="year-stat-label">Pending</span>
                                    <span class="year-stat-value" style="color: var(--danger);"><?php echo $yearData['not_enrolled_students']; ?></span>
                                </div>
                                <div class="year-stat">
                                    <span class="year-stat-label">Rate</span>
                                    <span class="year-stat-value" style="color: var(--warning);"><?php echo $yearRate; ?>%</span>
                                </div>
                            </div>
                        </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <div class="empty-state">
                        <p>No enrollment data available</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Section Capacity</div>
                <?php if ($selectedSection > 0): ?>
                    <a href="enrollment_monitor.php" class="btn btn-secondary btn-sm">Clear Filter</a>
                <?php endif; ?>
            </div>
            
            <?php if ($enrollmentBySectionResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Section</th>
                                <th>Year</th>
                                <th>Enrolled</th>
                                <th>Capacity</th>
                                <th>Available</th>
                                <th>Utilization</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($section = $enrollmentBySectionResult->fetch_assoc()): ?>
                                <?php 
                                $utilizationClass = $section['utilization_rate'] >= 80 ? 'high' : ($section['utilization_rate'] >= 50 ? 'medium' : 'low');
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($section['section_code']); ?></strong></td>
                                    <td><span class="badge badge-year">Year <?php echo $section['year_level']; ?></span></td>
                                    <td><?php echo $section['current_enrolled']; ?></td>
                                    <td><?php echo $section['max_students']; ?></td>
                                    <td><?php echo $section['available_slots']; ?></td>
                                    <td>
                                        <div style="margin-bottom: 4px;"><?php echo $section['utilization_rate']; ?>%</div>
                                        <div class="progress-bar">
                                            <div class="progress-fill <?php echo $utilizationClass; ?>" 
                                                 style="width: <?php echo $section['utilization_rate']; ?>%"></div>
                                        </div>
                                    </td>
                                    <td>
                                        <a href="?section=<?php echo $section['section_id']; ?>" class="btn btn-primary btn-sm">
                                            View Students
                                        </a>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <p>No sections found</p>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($selectedSection > 0 && $selectedSectionInfo): ?>
            <div class="card">
                <div class="card-header">
                    <div class="card-title">
                        Students in <?php echo htmlspecialchars($selectedSectionInfo['section_code']); ?>
                    </div>
                </div>
                
                <?php if (count($studentsInSection) > 0): ?>
                    <div class="table-container">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Student Number</th>
                                    <th>Name</th>
                                    <th>Year/Section</th>
                                    <th>Contact</th>
                                    <th>Units</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($studentsInSection as $student): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($student['student_number']); ?></td>
                                        <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                        <td>
                                            Year <?php echo $student['year_level']; ?><br>
                                            <small style="color: #999;"><?php echo htmlspecialchars($student['course_section']); ?></small>
                                        </td>
                                        <td>
                                            <small><?php echo htmlspecialchars($student['email']); ?></small>
                                        </td>
                                        <td><?php echo $student['total_units_enrolled'] ?? 0; ?></td>
                                        <td>
                                            <span class="badge badge-<?php echo $student['is_enrolled'] ? 'enrolled' : 'not-enrolled'; ?>">
                                                <?php echo $student['is_enrolled'] ? 'Enrolled' : 'Pending'; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <small>
                                                <?php echo $student['enrollment_date'] 
                                                    ? date('M d, Y', strtotime($student['enrollment_date'])) 
                                                    : 'N/A'; ?>
                                            </small>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <p>No students assigned to this section</p>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>