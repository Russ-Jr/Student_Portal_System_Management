<?php
// teacher portal
require_once '../config.php';
startSecureSession();
requireRole(['teacher', 'professor']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Get Teacher's College Info
$collegeQuery = "
    SELECT 
        c.college_name, 
        c.college_code
    FROM colleges c
    WHERE c.id = ?
";
$stmt = $conn->prepare($collegeQuery);
$stmt->bind_param("i", $user['college_id']);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Get Teacher's Statistics
$statsQuery = "
    SELECT 
        COUNT(DISTINCT cs.id) as total_classes,
        SUM(cs.capacity_enrolled) as total_students,
        SUM(s.units) as total_units,
        COUNT(DISTINCT cs.schedule_day) as teaching_days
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

// Get classes by day for quick overview
$classesByDayQuery = "
    SELECT 
        cs.schedule_day,
        COUNT(DISTINCT cs.id) as class_count
    FROM class_sections cs
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
    GROUP BY cs.schedule_day
    ORDER BY 
        CASE cs.schedule_day
            WHEN 'Monday' THEN 1
            WHEN 'Tuesday' THEN 2
            WHEN 'Wednesday' THEN 3
            WHEN 'Thursday' THEN 4
            WHEN 'Friday' THEN 5
            WHEN 'Saturday' THEN 6
            WHEN 'Sunday' THEN 7
        END
";
$stmt = $conn->prepare($classesByDayQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$classesByDayResult = $stmt->get_result();

// Get today's classes
$today = date('l'); // Monday, Tuesday, etc.
$todayClassesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.capacity_enrolled,
        cs.max_students,
        co.course_code,
        co.course_name
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses co ON cs.course_id = co.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.schedule_day = ?
    AND cs.is_active = 1
    ORDER BY cs.schedule_time_start
";
$stmt = $conn->prepare($todayClassesQuery);
$stmt->bind_param("iis", $user['id'], $schoolYearId, $today);
$stmt->execute();
$todayClassesResult = $stmt->get_result();

// Get recent classes (5 most recent by time)
$recentClassesQuery = "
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
        cs.capacity_enrolled,
        cs.max_students,
        cs.year_level,
        co.course_code
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses co ON cs.course_id = co.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
    ORDER BY cs.schedule_day, cs.schedule_time_start
    LIMIT 5
";
$stmt = $conn->prepare($recentClassesQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$recentClassesResult = $stmt->get_result();

// Get grading statistics
$gradingStatsQuery = "
    SELECT 
        COUNT(DISTINCT e.id) as total_enrollments,
        COUNT(DISTINCT CASE WHEN g.is_finalized = 1 THEN e.id END) as graded_count,
        COUNT(DISTINCT CASE WHEN g.is_finalized = 0 OR g.id IS NULL THEN e.id END) as pending_count
    FROM class_sections cs
    INNER JOIN enrollments e ON cs.id = e.class_section_id AND e.is_approved = 1
    LEFT JOIN grades g ON e.id = g.enrollment_id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";
$stmt = $conn->prepare($gradingStatsQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$gradingStats = $stmt->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Dashboard - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085; /* Soft Green */
            --primary-dark: #138d75;
            --text-dark: #2c3e50; /* Dark Blue */
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd; /* Very Light Grey/Blue */
            --white: #ffffff;
            --border: #eaedf0;
            --sidebar-width: 250px;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            overflow-x: hidden;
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
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .logout-link { color: #e74c3c; text-decoration: none; font-weight: 500; }

        /* Sidebar & Overlay Logic */
        .sidebar-container {
            position: fixed;
            left: 0;
            top: 60px; /* Below navbar */
            bottom: 0;
            width: 15px; /* Trigger zone width */
            z-index: 2000;
            transition: width 0.3s ease;
        }
        
        .sidebar-content {
            background: var(--text-dark); /* Dark background for sidebar */
            height: 100%;
            width: var(--sidebar-width);
            position: absolute;
            left: calc(0px - var(--sidebar-width)); /* Hidden by default */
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

        /* Hover on the container triggers the expansion */
        .sidebar-container:hover {
            width: var(--sidebar-width);
        }
        .sidebar-container:hover .sidebar-content {
            left: 0;
        }
        
        /* The Overlay (Opacity Black Container) */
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

        /* When sidebar is hovered, activate overlay */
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

        /* Left visual cue for sidebar */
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

        /* Main Content Layout */
        .main-wrapper {
            margin-top: 60px; /* Navbar height */
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Minimal Welcome Banner (Smaller, Centered, No Padding) */
        .welcome-section {
            text-align: center;
            margin-bottom: 50px;
            padding: 0; /* Request: don't use padding */
            line-height: 1.2;
        }
        .welcome-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 5px;
        }
        .welcome-meta {
            font-size: 12px;
            color: var(--text-light);
            display: inline-block;
            background: white;
            padding: 4px 12px;
            border-radius: 15px;
            border: 1px solid var(--border);
        }
        .welcome-meta strong { color: var(--primary); font-weight: 600; }

        /* Minimal Stats Grid (Smaller/More Minimalist) */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 15px;
            margin-bottom: 50px;
        }
        .stat-card {
            background: var(--white);
            padding: 15px 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: left;
            transition: transform 0.2s, box-shadow 0.2s;
            line-height: 1.3;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.05);
            border-color: var(--primary);
        }
        .stat-value {
            font-size: 24px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 3px;
            line-height: 1;
        }
        .stat-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        /* General Card & Section Styling */
        .section {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            overflow: hidden;
            margin-bottom: 30px;
        }
        .section-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .section-title { font-size: 18px; font-weight: 600; color: var(--text-dark); }
        .btn-link { 
            font-size: 12px; 
            color: var(--primary); 
            text-decoration: none; 
            font-weight: 600; 
        }

        /* Day Chart Styling */
        .day-chart { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(70px, 1fr)); 
            gap: 10px; 
            padding: 20px 25px;
        }
        .day-item { 
            background: #f4f6f8; 
            padding: 10px; 
            border-radius: 6px; 
            text-align: center; 
            border: 1px solid var(--border);
        }
        .day-name { font-size: 10px; color: var(--text-light); margin-bottom: 2px; text-transform: uppercase; }
        .day-count { font-size: 20px; font-weight: bold; color: var(--text-dark); }

        /* Class Card Styling (For Today/Recent Classes) */
        .class-list { padding: 25px; }
        .class-card { 
            background: #ffffff; 
            border: 1px solid var(--border);
            border-radius: 6px; 
            padding: 15px; 
            margin-bottom: 15px; 
            transition: all 0.2s; 
            border-left: 3px solid var(--primary);
        }
        .class-card:last-child { margin-bottom: 0; }
        .class-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .subject-code { font-size: 15px; font-weight: 600; color: var(--text-dark); }
        .subject-name { font-size: 13px; color: var(--text-light); margin-bottom: 8px; }
        .class-meta { display: flex; flex-wrap: wrap; gap: 10px; font-size: 12px; color: #666; }
        .meta-item { display: flex; align-items: center; gap: 5px; }

        .badge-base { padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .time-badge { background: #e3f2fd; color: #1976d2; }
        .room-badge { background: #f3e5f5; color: #7b1fa2; }
        .enrollment-badge { background: #e8f5e9; color: #2e7d32; }
        .badge-year { background-color: #fce4ec; color: #ad1457; }
        
        .empty-state { text-align: center; padding: 40px 20px; color: #999; }
        .empty-state-icon { font-size: 40px; margin-bottom: 15px; }
        .empty-state h3 { font-size: 18px; color: var(--text-dark); margin-bottom: 5px; }
        .empty-state p { font-size: 13px; }

        .content-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 30px; }

        @media (max-width: 1000px) {
            .content-grid { grid-template-columns: 1fr; }
            .navbar { padding: 0 20px; }
            .main-wrapper { padding: 20px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Teacher Portal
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
            
            <a href="view_students.php" class="side-link">
                <span class="side-icon">👥</span> View My Students
            </a>
            <a href="manage_grades.php" class="side-link">
                <span class="side-icon">📝</span> Manage Grades
            </a>
            <a href="my_schedule.php" class="side-link">
                <span class="side-icon">📅</span> My Schedule
            </a>
            <a href="class_rosters.php" class="side-link">
                <span class="side-icon">📋</span> Class Rosters
            </a>
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard Home
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Welcome, <?php echo htmlspecialchars($user['first_name']); ?>!</h1>
            <div class="welcome-meta">
                <?php echo htmlspecialchars($collegeInfo['college_name'] ?? 'N/A'); ?> 
                &nbsp;&bull;&nbsp; 
                <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?></strong>
                &nbsp;&bull;&nbsp; 
                <?php echo ucfirst($user['role']); ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['total_classes'] ?? 0); ?></div>
                <div class="stat-label">My Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['total_students'] ?? 0); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['total_units'] ?? 0); ?></div>
                <div class="stat-label">Teaching Units</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['teaching_days'] ?? 0); ?></div>
                <div class="stat-label">Teaching Days</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($gradingStats['graded_count'] ?? 0); ?></div>
                <div class="stat-label">Graded Count</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e67e22;"><?php echo number_format($gradingStats['pending_count'] ?? 0); ?></div>
                <div class="stat-label">Pending Grades</div>
            </div>
        </div>
        
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">🗓️ Classes by Day</h2>
            </div>
            <div class="day-chart">
                <?php
                $dayClasses = [];
                while ($row = $classesByDayResult->fetch_assoc()) {
                    $dayClasses[$row['schedule_day']] = $row['class_count'];
                }
                $daysOfWeek = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
                foreach ($daysOfWeek as $day):
                    $count = $dayClasses[$day] ?? 0;
                ?>
                    <div class="day-item">
                        <div class="day-name"><?php echo substr($day, 0, 3); ?></div>
                        <div class="day-count"><?php echo $count; ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        
        <div class="content-grid">
            <div class="section">
                <div class="section-header">
                    <h2 class="section-title">🕒 Today's Classes (<?php echo $today; ?>)</h2>
                    <a href="my_schedule.php" class="btn-link">View Full Schedule</a>
                </div>
                <div class="class-list">
                    <?php if ($todayClassesResult->num_rows > 0): ?>
                        <?php while ($class = $todayClassesResult->fetch_assoc()): ?>
                            <div class="class-card">
                                <div class="class-header">
                                    <div>
                                        <div class="subject-code"><?php echo htmlspecialchars($class['subject_code']); ?></div>
                                        <div class="subject-name"><?php echo htmlspecialchars($class['subject_name']); ?> - Sec. <?php echo htmlspecialchars($class['section_name']); ?></div>
                                    </div>
                                </div>
                                <div class="class-meta">
                                    <span class="badge-base time-badge">
                                        <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                        <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                    </span>
                                    <span class="badge-base room-badge">
                                        Room: <?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?>
                                    </span>
                                    <span class="badge-base enrollment-badge">
                                        Students: <?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?>
                                    </span>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-state-icon">🎉</div>
                            <h3>No Classes Today</h3>
                            <p>You don't have any classes scheduled for today.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="section">
                <div class="section-header">
                    <h2 class="section-title">📚 My Classes</h2>
                    <a href="view_students.php" class="btn-link">Manage Roster</a>
                </div>
                <div class="class-list">
                    <?php if ($recentClassesResult->num_rows > 0): ?>
                        <?php while ($class = $recentClassesResult->fetch_assoc()): ?>
                            <div class="class-card">
                                <div class="subject-code">
                                    <?php echo htmlspecialchars($class['subject_code']); ?> - Sec. <?php echo htmlspecialchars($class['section_name']); ?>
                                    <?php if ($class['year_level']): ?>
                                        <span class="badge-base badge-year">Y<?php echo $class['year_level']; ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="subject-name"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                <div class="class-meta">
                                    <div class="meta-item">
                                        Day: <strong><?php echo htmlspecialchars($class['schedule_day']); ?></strong>
                                    </div>
                                    <div class="meta-item">
                                        Units: <strong><?php echo $class['units']; ?></strong>
                                    </div>
                                    <div class="meta-item">
                                        Enrolled: <strong><?php echo $class['capacity_enrolled']; ?></strong>
                                    </div>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-state-icon">📚</div>
                            <h3>No Classes Assigned</h3>
                            <p>You don't have any classes assigned yet.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</body>
</html>