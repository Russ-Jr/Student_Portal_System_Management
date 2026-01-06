<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Pagination settings
$itemsPerPage = 5;

// Get pagination parameters
$activityPage = isset($_GET['activity_page']) ? max(1, intval($_GET['activity_page'])) : 1;
$collegePage = isset($_GET['college_page']) ? max(1, intval($_GET['college_page'])) : 1;

// Get System-Wide Statistics
$statsQuery = "
    SELECT 
        (SELECT COUNT(*) FROM users WHERE role = 'student' AND is_active = 1) as total_students,
        (SELECT COUNT(*) FROM users WHERE role IN ('teacher', 'professor') AND is_active = 1) as total_faculty,
        (SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1) as total_admins,
        (SELECT COUNT(*) FROM colleges WHERE is_active = 1) as total_colleges,
        (SELECT COUNT(*) FROM courses WHERE is_active = 1) as total_courses,
        (SELECT COUNT(*) FROM subjects WHERE is_active = 1) as total_subjects,
        (SELECT COUNT(*) FROM class_sections WHERE is_active = 1 AND school_year_id = ?) as total_classes,
        (SELECT COUNT(*) FROM enrollments WHERE is_approved = 1) as total_enrollments,
        (SELECT COUNT(*) FROM student_applications WHERE application_status = 'pending') as pending_applications,
        (SELECT COUNT(*) FROM student_applications WHERE application_status = 'under_review') as under_review_applications,
        (SELECT COUNT(*) FROM course_sections WHERE is_active = 1 AND school_year_id = ?) as total_sections
";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("ii", $schoolYearId, $schoolYearId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Get enrollment statistics by status
$enrollmentStatsQuery = "
    SELECT 
        e.status,
        COUNT(*) as count
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    WHERE cs.school_year_id = ?
    GROUP BY e.status
";
$stmt = $conn->prepare($enrollmentStatsQuery);
$stmt->bind_param("i", $schoolYearId);
$stmt->execute();
$enrollmentStatsResult = $stmt->get_result();
$enrollmentStats = [];
while ($row = $enrollmentStatsResult->fetch_assoc()) {
    $enrollmentStats[$row['status']] = $row['count'];
}

// Get user statistics by role
$userStatsQuery = "
    SELECT 
        role,
        COUNT(*) as count
    FROM users
    WHERE is_active = 1
    GROUP BY role
";
$userStatsResult = $conn->query($userStatsQuery);
$userStats = [];
while ($row = $userStatsResult->fetch_assoc()) {
    $userStats[$row['role']] = $row['count'];
}

// ========== RECENT ACTIVITIES WITH PAGINATION ==========
$activityOffset = ($activityPage - 1) * $itemsPerPage;

// Get total count
$activityTotalQuery = "SELECT COUNT(*) as total FROM audit_logs";
$activityTotalResult = $conn->query($activityTotalQuery);
$activityTotal = $activityTotalResult->fetch_assoc()['total'];
$activityTotalPages = ceil($activityTotal / $itemsPerPage);

$recentActivitiesQuery = "
    SELECT 
        al.action,
        al.table_name,
        al.created_at,
        CONCAT(u.first_name, ' ', u.last_name) as user_name,
        u.role
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    ORDER BY al.created_at DESC
    LIMIT $itemsPerPage OFFSET $activityOffset
";
$recentActivitiesResult = $conn->query($recentActivitiesQuery);

// ========== COLLEGE STATISTICS WITH PAGINATION ==========
$collegeOffset = ($collegePage - 1) * $itemsPerPage;

// Get total count
$collegeTotalQuery = "SELECT COUNT(*) as total FROM colleges WHERE is_active = 1";
$collegeTotalResult = $conn->query($collegeTotalQuery);
$collegeTotal = $collegeTotalResult->fetch_assoc()['total'];
$collegeTotalPages = ceil($collegeTotal / $itemsPerPage);

$collegeStatsQuery = "
    SELECT 
        c.college_code,
        c.college_name,
        COUNT(DISTINCT co.id) as course_count,
        COUNT(DISTINCT u.id) as student_count
    FROM colleges c
    LEFT JOIN courses co ON c.id = co.college_id AND co.is_active = 1
    LEFT JOIN users u ON c.id = u.college_id AND u.role = 'student' AND u.is_active = 1
    WHERE c.is_active = 1
    GROUP BY c.id
    ORDER BY student_count DESC
    LIMIT $itemsPerPage OFFSET $collegeOffset
";
$collegeStatsResult = $conn->query($collegeStatsQuery);

// Get application statistics
$applicationStatsQuery = "
    SELECT 
        application_status,
        COUNT(*) as count
    FROM student_applications
    GROUP BY application_status
";
$applicationStatsResult = $conn->query($applicationStatsQuery);
$applicationStats = [];
while ($row = $applicationStatsResult->fetch_assoc()) {
    $applicationStats[$row['application_status']] = $row['count'];
}

// Get system health indicators
$systemHealthQuery = "
    SELECT 
        (SELECT COUNT(*) FROM users WHERE is_active = 0) as inactive_users,
        (SELECT COUNT(*) FROM class_sections WHERE capacity_enrolled >= max_students) as full_classes,
        (SELECT COUNT(*) FROM enrollments WHERE is_approved = 0) as pending_enrollments,
        (SELECT COUNT(*) FROM grades WHERE is_finalized = 0) as pending_grades
";
$systemHealth = $conn->query($systemHealthQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #2c3e50;
            --primary-dark: #1a252f;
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
            width: 280px;
            position: absolute;
            left: -280px;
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
            width: 280px;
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
            border-left-color: #3498db;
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
            transition: filter 0.3s;
        }

        /* Alert Boxes */
        .alert-box {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-box.warning {
            background: #fff3cd;
            border-left-color: #ffc107;
            color: #856404;
        }
        .alert-box.info {
            background: #d1ecf1;
            border-left-color: #17a2b8;
            color: #0c5460;
        }
        .alert-box a {
            color: inherit;
            font-weight: 600;
            text-decoration: underline;
        }

        /* Minimal Welcome Banner */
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

        /* Minimal Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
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
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        /* System Health Section */
        .health-section {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 25px;
            margin-bottom: 30px;
        }
        .section-title-mini {
            font-size: 14px;
            font-weight: 600;
            color: var(--text-light);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 20px;
        }
        .health-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 20px;
        }
        .health-item {
            text-align: center;
            padding: 15px;
            background: #fafafa;
            border-radius: 8px;
            border: 1px solid var(--border);
        }
        .health-value {
            font-size: 28px;
            font-weight: 700;
            color: #e74c3c;
            margin-bottom: 5px;
        }
        .health-value.good { color: #27ae60; }
        .health-label {
            font-size: 11px;
            color: var(--text-light);
            text-transform: uppercase;
            font-weight: 600;
        }

        /* User Distribution Grid */
        .user-dist-section {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 25px;
            margin-bottom: 30px;
        }
        .user-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 15px;
        }
        .user-item {
            text-align: center;
            padding: 20px 15px;
            background: #fafafa;
            border-radius: 8px;
            border: 1px solid var(--border);
        }
        .user-icon {
            font-size: 30px;
            margin-bottom: 10px;
        }
        .user-count {
            font-size: 24px;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 5px;
        }
        .user-role {
            font-size: 11px;
            color: var(--text-light);
            text-transform: uppercase;
            font-weight: 600;
        }

        /* Content Grid (Tables) */
        .content-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 30px;
            margin-bottom: 30px;
        }
        
        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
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
        .btn-link { 
            font-size: 12px; 
            color: var(--primary); 
            text-decoration: none; 
            font-weight: 600; 
        }
        
        /* Activity List */
        .activity-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
            padding: 20px;
        }
        .activity-item {
            padding: 15px;
            background: #fafafa;
            border-radius: 8px;
            border-left: 3px solid #3498db;
        }
        .activity-action {
            font-weight: 600;
            color: var(--text-dark);
            margin-bottom: 8px;
            font-size: 13px;
        }
        .activity-meta {
            font-size: 11px;
            color: var(--text-light);
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
        }

        /* College/Application Items */
        .info-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
        }
        .info-item:last-child { border-bottom: none; }
        .info-name {
            font-weight: 600;
            color: var(--text-dark);
            margin-bottom: 5px;
            font-size: 14px;
        }
        .info-detail {
            font-size: 12px;
            color: var(--text-light);
            margin-bottom: 8px;
        }
        .info-stats {
            display: flex;
            gap: 20px;
            font-size: 12px;
            color: var(--text-light);
        }
        .info-stat-value {
            font-weight: 600;
            color: var(--primary);
        }

        /* Pagination */
        .pagination { padding: 20px; display: flex; justify-content: flex-end; gap: 5px; }
        .page-link {
            padding: 5px 10px;
            border: 1px solid var(--border);
            border-radius: 4px;
            font-size: 12px;
            color: var(--text-dark);
            text-decoration: none;
        }
        .page-link.active { background: var(--primary); color: white; border-color: var(--primary); }
        .page-link.disabled { opacity: 0.5; pointer-events: none; }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #ccc;
        }

        @media (max-width: 1000px) {
            .content-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Admin Portal
        </div>
        <div class="user-menu">
            <span><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>

        <div class="sidebar-content">
            <div class="sidebar-header">Core Management</div>
            <a href="manage_users.php" class="side-link">
                <span class="side-icon">👥</span> Manage Users
            </a>
            <a href="manage_colleges.php" class="side-link">
                <span class="side-icon">🏛️</span> Manage Colleges
            </a>
            <a href="manage_courses.php" class="side-link">
                <span class="side-icon">🎓</span> Manage Courses
            </a>
            <a href="manage_subjects.php" class="side-link">
                <span class="side-icon">📚</span> Manage Subjects
            </a>
            <a href="manage_curriculum.php" class="side-link">
                <span class="side-icon">📋</span> Curriculum Design
            </a>
            <a href="manage_sections.php" class="side-link">
                <span class="side-icon">🔢</span> Course Sections
            </a>
            <a href="manage_classes.php" class="side-link">
                <span class="side-icon">🏫</span> Class Sections
            </a>
            <a href="manage_enrollments.php" class="side-link">
                <span class="side-icon">📝</span> Enrollments
            </a>
            <a href="manage_faculty.php" class="side-link">
                <span class="side-icon">👨‍🏫</span> Manage Faculty
            </a>
            
            <div class="sidebar-header">Student & Applications</div>
            <a href="student_records.php" class="side-link">
                <span class="side-icon">🎒</span> Student Records
            </a>
            <a href="application_overview.php" class="side-link">
                <span class="side-icon">📄</span> Applications
            </a>
            
            <div class="sidebar-header">System Administration</div>
            <a href="manage_school_years.php" class="side-link">
                <span class="side-icon">📅</span> School Years
            </a>
            <a href="exam_configuration.php" class="side-link">
                <span class="side-icon">📊</span> Exam Config
            </a>
            <a href="system_settings.php" class="side-link">
                <span class="side-icon">⚙️</span> System Settings
            </a>
            <a href="audit_logs.php" class="side-link">
                <span class="side-icon">📜</span> Audit Logs
            </a>
            <a href="reports.php" class="side-link">
                <span class="side-icon">📈</span> Reports
            </a>
            <a href="backup.php" class="side-link">
                <span class="side-icon">💾</span> Backup System
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <?php if (!$activeSchoolYear): ?>
            <div class="alert-box warning">
                <strong>⚠️ Warning:</strong> No active school year is set. Please configure the school year in <a href="manage_school_years.php">School Year Management</a>.
            </div>
        <?php endif; ?>
        
        <?php if ($stats['pending_applications'] > 0): ?>
            <div class="alert-box info">
                <strong>ℹ️ Notice:</strong> There are <strong><?php echo $stats['pending_applications']; ?></strong> pending student applications awaiting review.
                <a href="application_overview.php">View Applications →</a>
            </div>
        <?php endif; ?>

        <div class="welcome-section">
            <h1 class="welcome-title">System Administrator Dashboard</h1>
            <div class="welcome-meta">
                <?php echo ucfirst($user['role']); ?>
                &nbsp;&bull;&nbsp;
                <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'No Active Year'; ?></strong>
                <?php if ($activeSchoolYear && $activeSchoolYear['semester']): ?>
                    &nbsp;&bull;&nbsp; <?php echo htmlspecialchars($activeSchoolYear['semester']); ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['total_students'] ?? 0); ?></div>
                <div class="stat-label">Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['total_faculty'] ?? 0); ?></div>
                <div class="stat-label">Faculty</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['total_colleges'] ?? 0); ?></div>
                <div class="stat-label">Colleges</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['total_courses'] ?? 0); ?></div>
                <div class="stat-label">Programs</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($stats['total_subjects'] ?? 0); ?></div>
                <div class="stat-label">Subjects</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #16a085;"><?php echo number_format($stats['total_sections'] ?? 0); ?></div>
                <div class="stat-label">Sections</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #1abc9c;"><?php echo number_format($stats['total_classes'] ?? 0); ?></div>
                <div class="stat-label">Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_enrollments'] ?? 0); ?></div>
                <div class="stat-label">Enrollments</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e67e22;"><?php echo number_format($stats['pending_applications'] ?? 0); ?></div>
                <div class="stat-label">Pending Apps</div>
            </div>
        </div>

        <div class="health-section">
            <div class="section-title-mini">⚠️ System Health Indicators</div>
            <div class="health-grid">
                <div class="health-item">
                    <div class="health-value <?php echo $systemHealth['inactive_users'] == 0 ? 'good' : ''; ?>">
                        <?php echo $systemHealth['inactive_users']; ?>
                    </div>
                    <div class="health-label">Inactive Users</div>
                </div>
                <div class="health-item">
                    <div class="health-value <?php echo $systemHealth['full_classes'] < 5 ? 'good' : ''; ?>">
                        <?php echo $systemHealth['full_classes']; ?>
                    </div>
                    <div class="health-label">Full Classes</div>
                </div>
                <div class="health-item">
                    <div class="health-value <?php echo $systemHealth['pending_enrollments'] < 10 ? 'good' : ''; ?>">
                        <?php echo $systemHealth['pending_enrollments']; ?>
                    </div>
                    <div class="health-label">Pending Enrollments</div>
                </div>
                <div class="health-item">
                    <div class="health-value <?php echo $systemHealth['pending_grades'] < 20 ? 'good' : ''; ?>">
                        <?php echo $systemHealth['pending_grades']; ?>
                    </div>
                    <div class="health-label">Unfinalized Grades</div>
                </div>
            </div>
        </div>

        <div class="user-dist-section">
            <div class="section-title-mini">👥 User Distribution</div>
            <div class="user-grid">
                <?php 
                $roleIcons = [
                    'student' => '🎓',
                    'teacher' => '👨‍🏫',
                    'professor' => '👩‍🏫',
                    'admin' => '⚙️',
                    'dean' => '👑',
                    'chairperson' => '💼',
                    'registrar' => '📋',
                    'admission_officer' => '📝'
                ];
                
                foreach ($userStats as $role => $count): 
                    $icon = $roleIcons[$role] ?? '👤';
                ?>
                    <div class="user-item">
                        <div class="user-icon"><?php echo $icon; ?></div>
                        <div class="user-count"><?php echo $count; ?></div>
                        <div class="user-role"><?php echo ucfirst(str_replace('_', ' ', $role)); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="content-grid">
            
            <div class="card">
                <div class="card-header">
                    <div class="card-title">📜 Recent System Activities</div>
                    <a href="audit_logs.php" class="btn-link">View All</a>
                </div>
                <?php if ($recentActivitiesResult->num_rows > 0): ?>
                    <div class="activity-list">
                        <?php while ($activity = $recentActivitiesResult->fetch_assoc()): ?>
                            <div class="activity-item">
                                <div class="activity-action">
                                    <?php echo htmlspecialchars($activity['action']); ?>
                                    <?php if ($activity['table_name']): ?>
                                        <span style="color: #999;">in <?php echo htmlspecialchars($activity['table_name']); ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="activity-meta">
                                    <span>👤 <?php echo htmlspecialchars($activity['user_name'] ?? 'System'); ?></span>
                                    <span>🏷️ <?php echo htmlspecialchars($activity['role'] ?? 'N/A'); ?></span>
                                    <span>🕐 <?php echo date('M d, Y g:i A', strtotime($activity['created_at'])); ?></span>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <div class="empty-state">No recent activities</div>
                <?php endif; ?>
                <?php if ($activityTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($activityPage > 1): ?>
                            <a href="?activity_page=<?php echo $activityPage - 1; ?>&college_page=<?php echo $collegePage; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $activityPage; ?></span>
                        <?php if ($activityPage < $activityTotalPages): ?>
                            <a href="?activity_page=<?php echo $activityPage + 1; ?>&college_page=<?php echo $collegePage; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div>
                <div class="card">
                    <div class="card-header">
                        <div class="card-title">🏛️ Top Colleges</div>
                    </div>
                    <?php if ($collegeStatsResult->num_rows > 0): ?>
                        <div>
                            <?php while ($college = $collegeStatsResult->fetch_assoc()): ?>
                                <div class="info-item">
                                    <div class="info-name"><?php echo htmlspecialchars($college['college_code']); ?></div>
                                    <div class="info-detail"><?php echo htmlspecialchars($college['college_name']); ?></div>
                                    <div class="info-stats">
                                        <span><span class="info-stat-value"><?php echo $college['course_count']; ?></span> Programs</span>
                                        <span><span class="info-stat-value"><?php echo $college['student_count']; ?></span> Students</span>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">No college data</div>
                    <?php endif; ?>
                    <?php if ($collegeTotalPages > 1): ?>
                        <div class="pagination">
                            <?php if ($collegePage > 1): ?>
                                <a href="?activity_page=<?php echo $activityPage; ?>&college_page=<?php echo $collegePage - 1; ?>" class="page-link">&laquo;</a>
                            <?php else: ?>
                                <span class="page-link disabled">&laquo;</span>
                            <?php endif; ?>
                            <span class="page-link active"><?php echo $collegePage; ?></span>
                            <?php if ($collegePage < $collegeTotalPages): ?>
                                <a href="?activity_page=<?php echo $activityPage; ?>&college_page=<?php echo $collegePage + 1; ?>" class="page-link">&raquo;</a>
                            <?php else: ?>
                                <span class="page-link disabled">&raquo;</span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="card" style="margin-top: 20px;">
                    <div class="card-header">
                        <div class="card-title">📊 Application Status</div>
                    </div>
                    <div>
                        <?php 
                        $statusLabels = [
                            'pending' => 'Pending Review',
                            'under_review' => 'Under Review',
                            'approved' => 'Approved',
                            'declined' => 'Declined',
                            'enrolled' => 'Enrolled'
                        ];
                        foreach ($applicationStats as $status => $count): 
                        ?>
                            <div class="info-item">
                                <div class="info-name"><?php echo $statusLabels[$status] ?? ucfirst($status); ?></div>
                                <div class="info-stats">
                                    <span style="font-size: 20px;"><span class="info-stat-value"><?php echo $count; ?></span> applications</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

        </div>

        <div class="health-section">
            <div class="section-title-mini">📈 Enrollment Statistics</div>
            <div class="health-grid">
                <?php 
                $enrollmentLabels = [
                    'enrolled' => ['label' => 'Enrolled', 'icon' => '✅'],
                    'dropped' => ['label' => 'Dropped', 'icon' => '❌'],
                    'completed' => ['label' => 'Completed', 'icon' => '🎓']
                ];
                
                foreach ($enrollmentLabels as $status => $info): 
                    $count = $enrollmentStats[$status] ?? 0;
                ?>
                    <div class="health-item">
                        <div style="font-size: 30px; margin-bottom: 8px;"><?php echo $info['icon']; ?></div>
                        <div class="health-value good"><?php echo $count; ?></div>
                        <div class="health-label"><?php echo $info['label']; ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

    </div>

</body>
</html>