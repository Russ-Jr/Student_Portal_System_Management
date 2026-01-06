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
$selectedFaculty = isset($_GET['faculty']) ? intval($_GET['faculty']) : 0;
$filterDay = isset($_GET['day']) ? $_GET['day'] : '';

// Get all faculty in the same college teaching courses for this specific course
$facultyQuery = "
    SELECT DISTINCT
        u.id,
        CONCAT(u.first_name, ' ', u.last_name) as full_name,
        u.role,
        u.email,
        u.contact_number,
        COUNT(DISTINCT cs.id) as class_count,
        SUM(s.units) as total_units,
        SUM(cs.capacity_enrolled) as total_students
    FROM users u
    LEFT JOIN class_sections cs ON u.id = cs.teacher_id 
        AND cs.school_year_id = ? 
        AND cs.is_active = 1
        AND cs.college_id = ?
        AND (cs.course_id = ? OR cs.course_id IS NULL)
    LEFT JOIN subjects s ON cs.subject_id = s.id
    WHERE u.role IN ('teacher', 'professor', 'chairperson')
    AND u.is_active = 1
    AND u.college_id = ?
    GROUP BY u.id
    ORDER BY u.role DESC, u.last_name, u.first_name
";
$stmt = $conn->prepare($facultyQuery);
$stmt->bind_param("iiii", $schoolYearId, $chairCollegeId, $chairCourseId, $chairCollegeId);
$stmt->execute();
$facultyResult = $stmt->get_result();
$facultyList = [];
while ($row = $facultyResult->fetch_assoc()) {
    $facultyList[] = $row;
}

// Get detailed schedule for selected faculty
$facultySchedule = [];
if ($selectedFaculty > 0) {
    $scheduleQuery = "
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
        AND cs.college_id = ?
        AND (cs.course_id = ? OR cs.course_id IS NULL)
    ";
    
    $params = [$selectedFaculty, $schoolYearId, $chairCollegeId, $chairCourseId];
    $types = "iiii";
    
    if ($filterDay) {
        $scheduleQuery .= " AND cs.schedule_day = ?";
        $params[] = $filterDay;
        $types .= "s";
    }
    
    $scheduleQuery .= " ORDER BY 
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
    
    $stmt = $conn->prepare($scheduleQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $scheduleResult = $stmt->get_result();
    
    while ($class = $scheduleResult->fetch_assoc()) {
        $day = $class['schedule_day'];
        if (!isset($facultySchedule[$day])) {
            $facultySchedule[$day] = [];
        }
        $facultySchedule[$day][] = $class;
    }
}

// Get selected faculty details
$selectedFacultyInfo = null;
if ($selectedFaculty > 0) {
    foreach ($facultyList as $faculty) {
        if ($faculty['id'] == $selectedFaculty) {
            $selectedFacultyInfo = $faculty;
            break;
        }
    }
}

// Calculate overall statistics
$totalFaculty = count($facultyList);
$totalClasses = 0;
$totalStudents = 0;
$totalUnits = 0;

foreach ($facultyList as $faculty) {
    $totalClasses += $faculty['class_count'];
    $totalStudents += $faculty['total_students'] ?? 0;
    $totalUnits += $faculty['total_units'] ?? 0;
}

// Days of the week
$daysOfWeek = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faculty Monitor - <?php echo SITE_NAME; ?></title>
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
        .stat-card:nth-child(1) .stat-value { color: var(--danger); }
        .stat-card:nth-child(2) .stat-value { color: var(--info); }
        .stat-card:nth-child(3) .stat-value { color: var(--success); }
        .stat-card:nth-child(4) .stat-value { color: var(--warning); }
        
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        .content-grid {
            display: grid;
            grid-template-columns: 350px 1fr;
            gap: 25px;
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
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }

        .faculty-list {
            max-height: 600px;
            overflow-y: auto;
            padding: 15px;
        }
        .faculty-card {
            padding: 15px;
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 12px;
            cursor: pointer;
            transition: all 0.2s;
            background: #fafafa;
        }
        .faculty-card:hover {
            background: #f8f9ff;
            border-color: var(--primary);
        }
        .faculty-card.active {
            border-color: var(--primary);
            background: #f8f4fd;
            border-width: 2px;
        }
        .faculty-name {
            font-weight: 600;
            color: var(--text-dark);
            font-size: 15px;
            margin-bottom: 5px;
        }
        .faculty-stats {
            display: flex;
            gap: 15px;
            font-size: 12px;
            color: var(--text-light);
            margin-top: 8px;
        }
        .faculty-stat strong {
            color: var(--text-dark);
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            margin-bottom: 8px;
        }
        .badge-chairperson { background: #fff3e0; color: #e65100; }
        .badge-professor { background: #f3e5f5; color: #7b1fa2; }
        .badge-teacher { background: #e3f2fd; color: #1976d2; }
        .badge-lecture { background: #e3f2fd; color: #1976d2; }
        .badge-laboratory { background: #fff3e0; color: #e65100; }
        .badge-lecture-lab { background: #f3e5f5; color: #7b1fa2; }
        .badge-year { background: #e8f5e9; color: #2e7d32; }

        .info-box {
            background: #fafafa;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 20px 25px;
            margin-bottom: 20px;
        }
        .info-box h3 {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
            margin-bottom: 12px;
        }
        .info-box p {
            font-size: 13px;
            color: var(--text-light);
            margin-bottom: 6px;
        }
        .info-box strong {
            color: var(--text-dark);
        }

        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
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
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        .btn-secondary:hover {
            background: #7f8c8d;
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
        .meta-item strong {
            color: var(--text-dark);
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

        @media (max-width: 1024px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
            .class-meta {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Faculty Monitor
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">Faculty Teaching Load</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($totalFaculty); ?></div>
                <div class="stat-label">Total Faculty</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($totalClasses); ?></div>
                <div class="stat-label">Total Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($totalStudents); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($totalUnits); ?></div>
                <div class="stat-label">Total Units</div>
            </div>
        </div>

        <div class="content-grid">
            <div>
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">Faculty List</div>
                    </div>
                    
                    <?php if (count($facultyList) > 0): ?>
                        <div class="faculty-list">
                            <?php foreach ($facultyList as $faculty): ?>
                                <div class="faculty-card <?php echo $selectedFaculty == $faculty['id'] ? 'active' : ''; ?>" 
                                     onclick="window.location.href='?faculty=<?php echo $faculty['id']; ?>'">
                                    <div class="faculty-name"><?php echo htmlspecialchars($faculty['full_name']); ?></div>
                                    <span class="badge badge-<?php echo strtolower($faculty['role']); ?>">
                                        <?php echo ucfirst($faculty['role']); ?>
                                    </span>
                                    <div class="faculty-stats">
                                        <span><strong><?php echo $faculty['class_count']; ?></strong> classes</span>
                                        <span><strong><?php echo $faculty['total_students'] ?? 0; ?></strong> students</span>
                                        <span><strong><?php echo $faculty['total_units'] ?? 0; ?></strong> units</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <p>No faculty found</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div>
                <?php if ($selectedFaculty > 0 && $selectedFacultyInfo): ?>
                    <div class="info-box">
                        <h3><?php echo htmlspecialchars($selectedFacultyInfo['full_name']); ?></h3>
                        <p><strong>Role:</strong> <?php echo ucfirst($selectedFacultyInfo['role']); ?></p>
                        <p><strong>Email:</strong> <?php echo htmlspecialchars($selectedFacultyInfo['email']); ?></p>
                        <?php if ($selectedFacultyInfo['contact_number']): ?>
                            <p><strong>Contact:</strong> <?php echo htmlspecialchars($selectedFacultyInfo['contact_number']); ?></p>
                        <?php endif; ?>
                        <p><strong>Teaching Load:</strong> <?php echo $selectedFacultyInfo['class_count']; ?> classes, <?php echo $selectedFacultyInfo['total_units'] ?? 0; ?> units</p>
                        <p><strong>Total Students:</strong> <?php echo $selectedFacultyInfo['total_students'] ?? 0; ?></p>
                    </div>
                    
                    <div class="card">
                        <div class="card-header">
                            <div class="card-title">Teaching Schedule</div>
                        </div>
                        
                        <div class="filter-bar">
                            <select onchange="window.location.href='?faculty=<?php echo $selectedFaculty; ?>&day=' + this.value">
                                <option value="">All Days</option>
                                <?php foreach ($daysOfWeek as $day): ?>
                                    <option value="<?php echo $day; ?>" <?php echo $filterDay === $day ? 'selected' : ''; ?>>
                                        <?php echo $day; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($filterDay): ?>
                                <a href="?faculty=<?php echo $selectedFaculty; ?>" class="btn btn-secondary">Clear</a>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (count($facultySchedule) > 0): ?>
                            <div class="schedule-grid">
                                <?php 
                                $sortedDays = [];
                                foreach ($daysOfWeek as $day) {
                                    if (isset($facultySchedule[$day])) {
                                        $sortedDays[$day] = $facultySchedule[$day];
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
                                                    
                                                    <div class="class-meta">
                                                        <div><strong>Time:</strong> <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?></div>
                                                        <div><strong>Room:</strong> <?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?></div>
                                                        <div><strong>Students:</strong> <?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?></div>
                                                        <div><strong>Section:</strong> <?php echo htmlspecialchars($class['section_name']); ?></div>
                                                        <div><strong>Units:</strong> <?php echo $class['units']; ?></div>
                                                        <?php if ($class['semester']): ?>
                                                            <div><strong>Semester:</strong> <?php echo $class['semester']; ?></div>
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
                                <?php if ($filterDay): ?>
                                    <p style="margin-top: 15px;">
                                        <a href="?faculty=<?php echo $selectedFaculty; ?>">Clear filter</a>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="card">
                        <div class="empty-state">
                            <p>Select a faculty member from the list to view their teaching schedule</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>