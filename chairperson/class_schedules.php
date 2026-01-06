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
        co.course_name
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

// Filter parameters
$filterDay = isset($_GET['day']) ? $_GET['day'] : '';
$filterYearLevel = isset($_GET['year']) ? intval($_GET['year']) : 0;

// Get Chairperson's personally assigned classes (as a teacher)
$myClassesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        s.units,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.class_type,
        cs.year_level,
        cs.semester,
        cs.capacity_enrolled,
        cs.max_students,
        coursec.course_code,
        coursec.course_name
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses coursec ON cs.course_id = coursec.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";

// Add filters
$params = [$user['id'], $schoolYearId];
$types = "ii";

if ($filterDay) {
    $myClassesQuery .= " AND cs.schedule_day = ?";
    $params[] = $filterDay;
    $types .= "s";
}

if ($filterYearLevel > 0) {
    $myClassesQuery .= " AND cs.year_level = ?";
    $params[] = $filterYearLevel;
    $types .= "i";
}

$myClassesQuery .= " ORDER BY 
    CASE cs.schedule_day
        WHEN 'Monday' THEN 1
        WHEN 'Tuesday' THEN 2
        WHEN 'Wednesday' THEN 3
        WHEN 'Thursday' THEN 4
        WHEN 'Friday' THEN 5
        WHEN 'Saturday' THEN 6
        WHEN 'Sunday' THEN 7
    END,
    cs.schedule_time_start";

$stmt = $conn->prepare($myClassesQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$myClassesResult = $stmt->get_result();

// Group classes by day
$classesByDay = [];
while ($class = $myClassesResult->fetch_assoc()) {
    $day = $class['schedule_day'];
    if (!isset($classesByDay[$day])) {
        $classesByDay[$day] = [];
    }
    $classesByDay[$day][] = $class;
}

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(DISTINCT cs.id) as total_classes,
        SUM(cs.capacity_enrolled) as total_students,
        SUM(s.units) as total_units,
        COUNT(DISTINCT cs.schedule_day) as days_teaching
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Days of the week
$daysOfWeek = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

// Get year levels for this chairperson's course
$yearLevelsQuery = "
    SELECT DISTINCT year_level 
    FROM class_sections 
    WHERE teacher_id = ? 
    AND school_year_id = ?
    AND is_active = 1
    ORDER BY year_level
";
$stmt = $conn->prepare($yearLevelsQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$yearLevelsResult = $stmt->get_result();
$availableYearLevels = [];
while ($row = $yearLevelsResult->fetch_assoc()) {
    $availableYearLevels[] = $row['year_level'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Class Schedules - <?php echo SITE_NAME; ?></title>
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
            --warning: #f39c12;
            --danger: #e74c3c;
            --info: #3498db;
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
        }
        .stat-value {
            font-size: 32px;
            font-weight: 700;
            margin-bottom: 5px;
        }
        .stat-card:nth-child(1) .stat-value { color: var(--info); }
        .stat-card:nth-child(2) .stat-value { color: var(--success); }
        .stat-card:nth-child(3) .stat-value { color: var(--warning); }
        .stat-card:nth-child(4) .stat-value { color: var(--danger); }
        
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
        .btn-success {
            background: var(--success);
            color: white;
        }
        .btn-success:hover {
            background: #229954;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        .schedule-grid {
            display: grid;
            gap: 20px;
            padding: 25px;
        }
        
        .day-section {
            border: 1px solid var(--border);
            border-radius: 8px;
            overflow: hidden;
        }
        .day-header {
            background: #fafafa;
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .day-title {
            font-size: 15px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .day-count {
            background: var(--primary);
            color: white;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .class-list {
            padding: 15px;
        }
        .class-card {
            background: #fafafa;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 12px;
            border-left: 3px solid var(--primary);
            transition: all 0.2s;
        }
        .class-card:hover {
            background: #f8f9ff;
            border-left-color: var(--info);
        }
        .class-card:last-child {
            margin-bottom: 0;
        }
        
        .class-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 12px;
        }
        .subject-code {
            font-size: 15px;
            font-weight: 600;
            color: var(--primary);
            margin-bottom: 4px;
        }
        .subject-name {
            font-size: 13px;
            color: var(--text-dark);
            margin-bottom: 10px;
        }
        
        .class-meta {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 10px;
            font-size: 12px;
            color: var(--text-light);
        }
        .meta-item {
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .meta-item strong {
            color: var(--text-dark);
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            margin-left: 5px;
        }
        .badge-lecture { background: #e3f2fd; color: #1976d2; }
        .badge-laboratory { background: #fff3e0; color: #e65100; }
        .badge-lecture-lab { background: #f3e5f5; color: #7b1fa2; }
        .badge-year { background: #e8f5e9; color: #2e7d32; }

        .info-box {
            background: #f8f9fa;
            border: 1px dashed var(--border);
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            color: var(--text-light);
            font-size: 13px;
        }
        .info-box a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        .info-box a:hover {
            text-decoration: underline;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }
        .empty-state a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .class-meta {
                grid-template-columns: 1fr;
            }
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select, .filter-bar .btn {
                width: 100%;
            }
        }

        @media print {
            .navbar, .filter-bar, .btn, .info-box { display: none !important; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: none !important; }
            .class-card { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            My Class Schedules
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">My Teaching Schedule</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo htmlspecialchars($courseInfo['course_code']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_classes'] ?? 0); ?></div>
                <div class="stat-label">Total Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_students'] ?? 0); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_units'] ?? 0); ?></div>
                <div class="stat-label">Total Units</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['days_teaching'] ?? 0); ?></div>
                <div class="stat-label">Teaching Days</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Filter Schedule</div>
                <button onclick="window.print()" class="btn btn-success btn-sm">
                    Print Schedule
                </button>
            </div>
            
            <form method="GET" class="filter-bar">
                <select name="day" onchange="this.form.submit()">
                    <option value="">All Days</option>
                    <?php foreach ($daysOfWeek as $day): ?>
                        <option value="<?php echo $day; ?>" <?php echo $filterDay === $day ? 'selected' : ''; ?>>
                            <?php echo $day; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <select name="year" onchange="this.form.submit()">
                    <option value="0">All Years</option>
                    <?php foreach ($availableYearLevels as $year): ?>
                        <option value="<?php echo $year; ?>" <?php echo $filterYearLevel === $year ? 'selected' : ''; ?>>
                            Year <?php echo $year; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <?php if ($filterDay || $filterYearLevel): ?>
                    <a href="class_schedules.php" class="btn btn-secondary">Clear</a>
                <?php endif; ?>
            </form>

            <?php if (count($classesByDay) > 0): ?>
                <div class="schedule-grid">
                    <?php 
                    // Sort by day of week
                    $sortedDays = [];
                    foreach ($daysOfWeek as $day) {
                        if (isset($classesByDay[$day])) {
                            $sortedDays[$day] = $classesByDay[$day];
                        }
                    }
                    
                    foreach ($sortedDays as $day => $classes): 
                    ?>
                        <div class="day-section">
                            <div class="day-header">
                                <span class="day-title"><?php echo $day; ?></span>
                                <span class="day-count"><?php echo count($classes); ?> <?php echo count($classes) === 1 ? 'Class' : 'Classes'; ?></span>
                            </div>
                            <div class="class-list">
                                <?php foreach ($classes as $class): ?>
                                    <div class="class-card">
                                        <div class="class-header">
                                            <div>
                                                <div class="subject-code">
                                                    <?php echo htmlspecialchars($class['subject_code']); ?>
                                                    <span class="badge badge-<?php echo strtolower(str_replace('_', '-', $class['class_type'])); ?>">
                                                        <?php echo ucfirst(str_replace('_', ' ', $class['class_type'])); ?>
                                                    </span>
                                                    <?php if ($class['year_level']): ?>
                                                        <span class="badge badge-year">Year <?php echo $class['year_level']; ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="subject-name"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                            </div>
                                        </div>
                                        
                                        <div class="class-meta">
                                            <div class="meta-item">
                                                <strong>Time:</strong>
                                                <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                                <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                            </div>
                                            
                                            <div class="meta-item">
                                                <strong>Room:</strong> <?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?>
                                            </div>
                                            
                                            <div class="meta-item">
                                                <strong>Students:</strong> <?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?>
                                            </div>
                                            
                                            <div class="meta-item">
                                                <strong>Section:</strong> <?php echo htmlspecialchars($class['section_name']); ?>
                                            </div>
                                            
                                            <div class="meta-item">
                                                <strong>Units:</strong> <?php echo $class['units']; ?>
                                            </div>
                                            
                                            <?php if ($class['semester']): ?>
                                                <div class="meta-item">
                                                    <strong>Semester:</strong> <?php echo $class['semester']; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <p>No classes assigned</p>
                    <?php if ($filterDay || $filterYearLevel): ?>
                        <p style="margin-top: 15px;">
                            <a href="class_schedules.php">Clear filters to see all classes</a>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (count($classesByDay) > 0): ?>
            <div class="info-box">
                This schedule shows only classes where you are assigned as the teacher. 
                To view all faculty schedules in your course, visit the 
                <a href="faculty_monitor.php">Faculty Monitor</a> page.
            </div>
        <?php endif; ?>
    </div>
</body>
</html>