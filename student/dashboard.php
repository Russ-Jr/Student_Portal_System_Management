<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$user = getCurrentUser();

// ✅ CRITICAL FIX: Verify student has proper credentials
if (empty($user['student_number'])) {
    echo '<script>alert("Invalid student account. Please contact the registrar."); window.location.href="../logout.php";</script>';
    exit();
}

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// ✅ PRIMARY SOURCE: Get student's course from student_applications
$courseQuery = "SELECT 
    c.*,
    col.college_name,
    col.college_code,
    sa.application_status,
    sa.enrollment_date as app_enrollment_date
    FROM student_applications sa
    INNER JOIN courses c ON sa.assigned_course_id = c.id
    LEFT JOIN colleges col ON c.college_id = col.id
    WHERE sa.student_number = '" . $db->escape($user['student_number']) . "'
    AND sa.application_status = 'enrolled'
    ORDER BY sa.id DESC
    LIMIT 1"; 
$courseResult = $db->query($courseQuery);
$studentCourse = $courseResult->fetch_assoc();

// Show warning if no course found
$noCourseWarning = false;
if (!$studentCourse) {
    $noCourseWarning = true;
    // Try fallback from users table
    $fallbackQuery = "SELECT 
        c.*,
        col.college_name,
        col.college_code
        FROM users u
        LEFT JOIN courses c ON u.course_id = c.id
        LEFT JOIN colleges col ON c.college_id = col.id
        WHERE u.id = '" . $user['id'] . "'
        LIMIT 1";
    $fallbackResult = $db->query($fallbackQuery);
    $studentCourse = $fallbackResult->fetch_assoc();
}

// Get academic status
$statusQuery = "SELECT * FROM student_academic_status 
                WHERE student_id = '" . $user['id'] . "' 
                ORDER BY id DESC LIMIT 1";
$statusResult = $db->query($statusQuery);
$studentStatus = $statusResult->fetch_assoc();

// Check if curriculum is assigned
$curriculumAssigned = ($studentStatus && $studentStatus['curriculum_assigned'] == 1);
$isEnrolled = ($studentStatus && $studentStatus['is_enrolled'] == 1);

// Get enrolled subjects count for current term
$enrolledCountQuery = "SELECT COUNT(DISTINCT e.id) as count, SUM(DISTINCT s.units) as total_units
                       FROM enrollments e
                       INNER JOIN class_sections cs ON e.class_section_id = cs.id
                       INNER JOIN subjects s ON cs.subject_id = s.id
                       WHERE e.student_id = '" . $user['id'] . "' 
                       AND e.status = 'enrolled'";
                       
if ($activeYear) {
    $enrolledCountQuery .= " AND cs.school_year_id = '" . $activeYear['id'] . "'";
}

$enrolledCountResult = $db->query($enrolledCountQuery);
$enrolledCount = $enrolledCountResult->fetch_assoc();

// Get today's classes
$today = date('l'); // Day name
$todayClassesQuery = "SELECT 
    s.subject_code,
    s.subject_name,
    cs.section_name,
    cs.room,
    cs.schedule_time_start,
    cs.schedule_time_end,
    CONCAT(t.first_name, ' ', t.last_name) as teacher_name
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users t ON cs.teacher_id = t.id
    WHERE e.student_id = '" . $user['id'] . "' 
    AND cs.schedule_day LIKE '%" . $db->escape($today) . "%'
    AND e.status = 'enrolled'
    ORDER BY cs.schedule_time_start";
$todayClassesResult = $db->query($todayClassesQuery);

// Get recent grades
$recentGradesQuery = "SELECT 
    s.subject_code,
    s.subject_name,
    g.midterm_grade,
    g.final_grade,
    g.overall_grade,
    g.letter_grade,
    sy.year_name,
    sy.semester
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN grades g ON e.id = g.enrollment_id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    WHERE e.student_id = '" . $user['id'] . "' 
    AND g.is_finalized = 1
    ORDER BY sy.id DESC, g.updated_at DESC
    LIMIT 5";
$recentGradesResult = $db->query($recentGradesQuery);

// Calculate GPA
$gpaQuery = "SELECT AVG(g.overall_grade) as gpa, COUNT(*) as subjects_count
             FROM enrollments e
             INNER JOIN grades g ON e.id = g.enrollment_id
             WHERE e.student_id = '" . $user['id'] . "' 
             AND g.overall_grade IS NOT NULL
             AND g.overall_grade >= 75
             AND e.status = 'completed'";
$gpaResult = $db->query($gpaQuery);
$gpaData = $gpaResult->fetch_assoc();
$currentGPA = $gpaData['gpa'] ? number_format($gpaData['gpa'], 2) : 'N/A';

// Get announcements
$announcementsQuery = "SELECT a.*, CONCAT(u.first_name, ' ', u.last_name) as posted_by_name
                       FROM announcements a
                       INNER JOIN users u ON a.posted_by = u.id
                       WHERE a.is_active = 1 
                       AND (a.target_role = 'all' OR a.target_role = 'student')
                       ORDER BY a.created_at DESC
                       LIMIT 3";
$announcementsResult = $db->query($announcementsQuery);

// Get curriculum progress (only if course exists)
$totalSubjectsData = ['total' => 0, 'total_units' => 0];
$completedSubjectsData = ['completed' => 0, 'completed_units' => 0];
$progressPercentage = 0;

if ($studentCourse && isset($studentCourse['id'])) {
    $totalSubjectsQuery = "SELECT COUNT(*) as total, SUM(s.units) as total_units
                           FROM curriculum curr
                           INNER JOIN subjects s ON curr.subject_id = s.id
                           WHERE curr.course_id = '" . $studentCourse['id'] . "' 
                           AND curr.is_active = 1";
    $totalSubjectsResult = $db->query($totalSubjectsQuery);
    $totalSubjectsData = $totalSubjectsResult->fetch_assoc();

    $completedSubjectsQuery = "SELECT COUNT(DISTINCT s.id) as completed, SUM(DISTINCT s.units) as completed_units
                               FROM enrollments e
                               INNER JOIN class_sections cs ON e.class_section_id = cs.id
                               INNER JOIN subjects s ON cs.subject_id = s.id
                               INNER JOIN grades g ON e.id = g.enrollment_id
                               WHERE e.student_id = '" . $user['id'] . "' 
                               AND g.overall_grade >= 75
                               AND e.status = 'completed'";
    $completedSubjectsResult = $db->query($completedSubjectsQuery);
    $completedSubjectsData = $completedSubjectsResult->fetch_assoc();

    $progressPercentage = $totalSubjectsData['total'] > 0 
        ? round(($completedSubjectsData['completed'] / $totalSubjectsData['total']) * 100, 1)
        : 0;
}

$hasCompleteInfo = !empty($user['course_id']) && 
                   !empty($user['year_level']) && 
                   !empty($user['course_section']);

// Check for error message from redirect
$showIncompleteError = isset($_GET['error']) && $_GET['error'] === 'incomplete_info';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #27ae60;
            --primary-dark: #219150;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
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
            top: 60px;
            bottom: 0;
            width: 15px;
            z-index: 2000;
            transition: width 0.3s ease;
        }
        .sidebar-content {
            background: var(--text-dark);
            height: 100%;
            width: var(--sidebar-width);
            position: absolute;
            left: calc(0px - var(--sidebar-width));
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
        .sidebar-container:hover { width: var(--sidebar-width); }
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

        /* Main Content Layout */
        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Minimal Welcome Banner */
        .welcome-section {
            text-align: center;
            margin-bottom: 50px;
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

        /* Minimal Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        .stat-card {
            background: var(--white);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.05);
            border-color: var(--primary);
        }
        .stat-value {
            font-size: 28px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 5px;
            line-height: 1;
        }
        .stat-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }
        .stat-sub { font-size: 11px; color: #999; margin-top: 5px; }

        /* Sections */
        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 30px;
        }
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
        .section-title { font-size: 16px; font-weight: 600; color: var(--text-dark); }
        .btn-link { font-size: 12px; color: var(--primary); text-decoration: none; font-weight: 600; }

        /* Today's Classes */
        .class-list { padding: 0; }
        .class-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .class-item:last-child { border-bottom: none; }
        .class-time { font-size: 13px; font-weight: 600; color: var(--primary); width: 140px; }
        .class-info { flex: 1; }
        .class-subject { font-weight: 600; font-size: 14px; color: var(--text-dark); }
        .class-details { font-size: 12px; color: var(--text-light); margin-top: 3px; }

        /* Recent Grades */
        .grade-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .grade-subject { font-weight: 500; font-size: 13px; color: var(--text-dark); }
        .grade-meta { font-size: 11px; color: var(--text-light); }
        .grade-badge { 
            background: #f0fff4; 
            color: var(--primary); 
            padding: 4px 10px; 
            border-radius: 15px; 
            font-size: 12px; 
            font-weight: 600; 
            border: 1px solid #c6f6d5;
        }

        /* Announcements */
        .announcement-item {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
        }
        .announcement-title { font-weight: 600; font-size: 14px; color: var(--text-dark); margin-bottom: 5px; }
        .announcement-text { font-size: 13px; color: #555; line-height: 1.5; margin-bottom: 8px; }
        .announcement-date { font-size: 11px; color: #999; }

        /* Alerts */
        .alert { padding: 15px 20px; border-radius: 6px; margin-bottom: 25px; font-size: 13px; display: flex; align-items: center; gap: 10px; }
        .alert-warning { background: #fffaf0; border: 1px solid #fbd38d; color: #9c4221; }
        .alert-danger { background: #fff5f5; border: 1px solid #feb2b2; color: #c53030; }
        .alert-success { background: #f0fff4; border: 1px solid #9ae6b4; color: #276749; }

        /* Empty States */
        .empty-state { text-align: center; padding: 40px 20px; color: #999; }
        .empty-icon { font-size: 32px; margin-bottom: 10px; }
        .empty-text { font-size: 13px; }

        /* Progress Bar */
        .progress-container { width: 100%; background: #edf2f7; height: 6px; border-radius: 3px; margin-top: 10px; overflow: hidden; }
        .progress-bar { height: 100%; background: var(--primary); border-radius: 3px; }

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
            Student Portal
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
            
            <a href="enroll.php" class="side-link">
                <span class="side-icon">📝</span> Enroll Subjects
            </a>
            <a href="enrollment_status.php" class="side-link">
                <span class="side-icon">📚</span> My Schedule
            </a>
            <a href="curriculum_checklist.php" class="side-link">
                <span class="side-icon">📋</span> Curriculum
            </a>
            <a href="print_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Print COR
            </a>
            <a href="profile.php" class="side-link">
                <span class="side-icon">👤</span> My Profile
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Hello, <?php echo htmlspecialchars($user['first_name']); ?></h1>
            <div class="welcome-meta">
                <?php if ($studentCourse): ?>
                    <?php echo htmlspecialchars($studentCourse['course_code']); ?> 
                    &nbsp;&bull;&nbsp; Year <?php echo $user['year_level']; ?>
                    &nbsp;&bull;&nbsp; <strong><?php echo $activeYear ? htmlspecialchars($activeYear['year_name']) : 'N/A'; ?></strong>
                <?php else: ?>
                    Student #: <?php echo htmlspecialchars($user['student_number']); ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($noCourseWarning): ?>
            <div class="alert alert-danger">
                <span>⚠️</span> <strong>Action Required:</strong> Course information missing. Contact Registrar.
            </div>
        <?php endif; ?>
        
        <?php if ($studentStatus): ?>
            <?php if (!$isEnrolled): ?>
                <div class="alert alert-warning">
                    <span>⚠️</span> 
                    <div style="flex:1;"><strong>Not Enrolled:</strong> You are not officially enrolled for this semester yet.</div>
                    <a href="enroll.php" class="btn-link">Enroll Now →</a>
                </div>
            <?php else: ?>
                <div class="alert alert-success">
                    <span>✅</span> <strong>Officially Enrolled</strong> for the current semester.
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo $currentGPA; ?></div>
                <div class="stat-label">General Weighted Average</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo $enrolledCount['count'] ?? 0; ?></div>
                <div class="stat-label">Enrolled Subjects</div>
                <div class="stat-sub"><?php echo $enrolledCount['total_units'] ?? 0; ?> Units</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e67e22;"><?php echo $progressPercentage; ?>%</div>
                <div class="stat-label">Program Progress</div>
                <div class="progress-container">
                    <div class="progress-bar" style="width: <?php echo $progressPercentage; ?>%;"></div>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo ucfirst($user['academic_status']); ?></div>
                <div class="stat-label">Academic Status</div>
            </div>
        </div>

        <div class="content-grid">
            <div>
                <div class="section">
                    <div class="section-header">
                        <div class="section-title">📅 Today's Schedule (<?php echo $today; ?>)</div>
                        <a href="enrollment_status.php" class="btn-link">Full Schedule</a>
                    </div>
                    <div class="class-list">
                        <?php if ($todayClassesResult->num_rows > 0): ?>
                            <?php while ($class = $todayClassesResult->fetch_assoc()): ?>
                                <div class="class-item">
                                    <div class="class-time">
                                        <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                        <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                    </div>
                                    <div class="class-info">
                                        <div class="class-subject"><?php echo htmlspecialchars($class['subject_code']); ?></div>
                                        <div class="class-details">
                                            <?php echo htmlspecialchars($class['room']); ?> &bull; 
                                            <?php echo htmlspecialchars($class['teacher_name']); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-icon">☕</div>
                                <div class="empty-text">No classes scheduled for today.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="section">
                    <div class="section-header">
                        <div class="section-title">📊 Recent Grades</div>
                        <a href="curriculum_checklist.php" class="btn-link">View All</a>
                    </div>
                    <div class="class-list">
                        <?php if ($recentGradesResult->num_rows > 0): ?>
                            <?php while ($grade = $recentGradesResult->fetch_assoc()): ?>
                                <div class="grade-item">
                                    <div>
                                        <div class="grade-subject"><?php echo htmlspecialchars($grade['subject_code']); ?></div>
                                        <div class="grade-meta"><?php echo htmlspecialchars($grade['subject_name']); ?></div>
                                    </div>
                                    <div class="grade-badge">
                                        <?php echo number_format($grade['overall_grade'], 2); ?>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-icon">📝</div>
                                <div class="empty-text">No grades available yet.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div>
                <div class="section">
                    <div class="section-header">
                        <div class="section-title">📢 Announcements</div>
                    </div>
                    <?php if ($announcementsResult->num_rows > 0): ?>
                        <?php while ($announcement = $announcementsResult->fetch_assoc()): ?>
                            <div class="announcement-item">
                                <div class="announcement-title"><?php echo htmlspecialchars($announcement['title']); ?></div>
                                <div class="announcement-text">
                                    <?php echo htmlspecialchars(substr($announcement['content'], 0, 100)) . (strlen($announcement['content']) > 100 ? '...' : ''); ?>
                                </div>
                                <div class="announcement-date">
                                    <?php echo date('M d, Y', strtotime($announcement['created_at'])); ?>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-icon">📭</div>
                            <div class="empty-text">No new announcements.</div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="section">
                    <div class="section-header">
                        <div class="section-title">👤 My Information</div>
                        <a href="profile.php" class="btn-link">Edit</a>
                    </div>
                    <div style="padding: 20px; font-size: 13px; color: #555; line-height: 1.8;">
                        <div style="margin-bottom: 5px;">
                            <strong>Student ID:</strong> <?php echo htmlspecialchars($user['student_number']); ?>
                        </div>
                        <div style="margin-bottom: 5px;">
                            <strong>Email:</strong> <?php echo htmlspecialchars($user['email']); ?>
                        </div>
                        <div style="margin-bottom: 5px;">
                            <strong>College:</strong> <?php echo htmlspecialchars($studentCourse['college_code'] ?? 'N/A'); ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

</body>
</html>