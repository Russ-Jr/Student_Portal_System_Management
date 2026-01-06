<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Dean's College ID
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0) {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Pagination settings
$itemsPerPage = 10;

// Get pagination parameters
$coursePage = isset($_GET['course_page']) ? max(1, intval($_GET['course_page'])) : 1;
$appPage = isset($_GET['app_page']) ? max(1, intval($_GET['app_page'])) : 1;
$teacherPage = isset($_GET['teacher_page']) ? max(1, intval($_GET['teacher_page'])) : 1;

// ========== GET DEAN'S COLLEGE INFO ==========
$collegeInfoQuery = "SELECT college_name, college_code, total_departments FROM colleges WHERE id = ?";
$stmt = $conn->prepare($collegeInfoQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$collegeInfoResult = $stmt->get_result();
$collegeInfo = $collegeInfoResult->fetch_assoc();

// ========== GET STATISTICS (SCOPED TO DEAN'S COLLEGE) ==========
$statsQuery = "SELECT 
    (SELECT COUNT(DISTINCT u.id) 
     FROM users u 
     WHERE u.role = 'student' AND u.is_active = 1 AND u.college_id = ?) as total_students,
    
    (SELECT COUNT(DISTINCT u.id)
     FROM users u 
     WHERE u.role IN ('teacher', 'professor', 'chairperson') 
     AND u.is_active = 1 AND u.college_id = ?) as total_faculty,
    
    (SELECT COUNT(DISTINCT c.id)
     FROM courses c
     WHERE c.college_id = ? AND c.is_active = 1) as total_courses,
    
    (SELECT COUNT(DISTINCT cs.id)
     FROM class_sections cs
     WHERE cs.college_id = ? AND cs.is_active = 1 AND cs.school_year_id = ?) as total_classes,
    
    (SELECT COUNT(DISTINCT sa.id)
     FROM student_applications sa
     WHERE sa.selected_college_id = ? AND sa.application_status = 'pending') as pending_applications,
    
    (SELECT COUNT(DISTINCT sa.id)
     FROM student_applications sa
     WHERE sa.selected_college_id = ?
     AND sa.application_status = 'under_review') as under_review,
    
    (SELECT COUNT(DISTINCT e.id)
     FROM enrollments e
     INNER JOIN users u ON e.student_id = u.id
     WHERE u.college_id = ? AND e.is_approved = 1 AND e.status = 'enrolled') as total_enrollments";

$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("iiiiiiii", $deanCollegeId, $deanCollegeId, $deanCollegeId, $deanCollegeId, 
                  $schoolYearId, $deanCollegeId, $deanCollegeId, $deanCollegeId);
$stmt->execute();
$statsResult = $stmt->get_result();
$stats = $statsResult->fetch_assoc();

// ========== GET COURSE-WISE ENROLLMENT STATISTICS WITH PAGINATION ==========
$courseOffset = ($coursePage - 1) * $itemsPerPage;

// Get total count
$courseTotalQuery = "SELECT COUNT(DISTINCT c.id) as total
    FROM courses c
    WHERE c.college_id = ? AND c.is_active = 1";
$stmt = $conn->prepare($courseTotalQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$courseTotalResult = $stmt->get_result();
$courseTotal = $courseTotalResult->fetch_assoc()['total'];
$courseTotalPages = ceil($courseTotal / $itemsPerPage);

$courseStatsQuery = "SELECT 
    c.course_code,
    c.course_name,
    COUNT(DISTINCT u.id) as student_count,
    COUNT(DISTINCT cs.id) as class_count,
    COUNT(DISTINCT e.id) as enrollment_count
    FROM courses c
    LEFT JOIN users u ON c.id = u.course_id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN class_sections cs ON cs.college_id = c.college_id AND cs.is_active = 1
    LEFT JOIN enrollments e ON e.class_section_id = cs.id AND e.is_approved = 1
    WHERE c.college_id = ?
    AND c.is_active = 1
    GROUP BY c.id
    ORDER BY student_count DESC
    LIMIT ? OFFSET ?";

$stmt = $conn->prepare($courseStatsQuery);
$stmt->bind_param("iii", $deanCollegeId, $itemsPerPage, $courseOffset);
$stmt->execute();
$courseStatsResult = $stmt->get_result();

// ========== GET RECENT APPLICATIONS WITH PAGINATION ==========
$appOffset = ($appPage - 1) * $itemsPerPage;

// Get total count
$appTotalQuery = "SELECT COUNT(*) as total
    FROM student_applications sa
    WHERE sa.selected_college_id = ?";
$stmt = $conn->prepare($appTotalQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$appTotalResult = $stmt->get_result();
$appTotal = $appTotalResult->fetch_assoc()['total'];
$appTotalPages = ceil($appTotal / $itemsPerPage);

$recentAppsQuery = "SELECT sa.*, 
    c.course_code, c.course_name
    FROM student_applications sa
    LEFT JOIN courses c ON sa.first_choice_course_id = c.id
    WHERE sa.selected_college_id = ?
    ORDER BY sa.application_date DESC
    LIMIT ? OFFSET ?";

$stmt = $conn->prepare($recentAppsQuery);
$stmt->bind_param("iii", $deanCollegeId, $itemsPerPage, $appOffset);
$stmt->execute();
$recentAppsResult = $stmt->get_result();

// ========== GET TOP TEACHERS BY CLASS COUNT WITH PAGINATION ==========
$teacherOffset = ($teacherPage - 1) * $itemsPerPage;

// Get total count
$teacherTotalQuery = "SELECT COUNT(DISTINCT u.id) as total
    FROM users u
    INNER JOIN class_sections cs ON u.id = cs.teacher_id
    WHERE u.college_id = ?
    AND u.role IN ('teacher', 'professor', 'chairperson')
    AND cs.is_active = 1
    AND cs.school_year_id = ?";
$stmt = $conn->prepare($teacherTotalQuery);
$stmt->bind_param("ii", $deanCollegeId, $schoolYearId);
$stmt->execute();
$teacherTotalResult = $stmt->get_result();
$teacherTotal = $teacherTotalResult->fetch_assoc()['total'];
$teacherTotalPages = ceil($teacherTotal / $itemsPerPage);

$topTeachersQuery = "SELECT 
    u.id, 
    CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
    u.role,
    COUNT(DISTINCT cs.id) as class_count,
    SUM(cs.capacity_enrolled) as total_students
    FROM users u
    INNER JOIN class_sections cs ON u.id = cs.teacher_id
    WHERE u.college_id = ?
    AND u.role IN ('teacher', 'professor', 'chairperson')
    AND cs.is_active = 1
    AND cs.school_year_id = ?
    GROUP BY u.id
    ORDER BY class_count DESC
    LIMIT ? OFFSET ?";

$stmt = $conn->prepare($topTeachersQuery);
$stmt->bind_param("iiii", $deanCollegeId, $schoolYearId, $itemsPerPage, $teacherOffset);
$stmt->execute();
$topTeachersResult = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dean Dashboard - <?php echo SITE_NAME; ?></title>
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
            background: var(--text-dark);
            height: 100%;
            width: 250px;
            position: absolute;
            left: -250px; /* Hidden by default */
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
            width: 250px;
        }
        .sidebar-container:hover .sidebar-content {
            left: 0;
        }
        
        /* The Overlay */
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
            transition: filter 0.3s;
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
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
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
        
        /* Minimal Table */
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
        
        /* Badges */
        .status-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; }
        .status-pending { background-color: #f1c40f; }
        .status-under_review { background-color: #3498db; }
        .status-enrolled { background-color: #9b59b6; }
        .status-approved { background-color: #2ecc71; }
        .status-declined { background-color: #e74c3c; }

        /* Faculty List specific */
        .faculty-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .faculty-name { font-weight: 500; font-size: 14px; }
        .faculty-meta { font-size: 12px; color: var(--text-light); }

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

        @media (max-width: 1000px) {
            .content-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Dean Portal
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
            
            <a href="manage_courses.php" class="side-link">
                <span class="side-icon">📚</span> Manage Courses
            </a>
            <a href="manage_classes.php" class="side-link">
                <span class="side-icon">🏫</span> Manage Classes
            </a>
            <a href="student_list.php" class="side-link">
                <span class="side-icon">🧑‍🎓</span> Student List
            </a>
            <a href="professor_list.php" class="side-link">
                <span class="side-icon">🧑‍🏫</span> Faculty List
            </a>
            <a href="class_schedules.php" class="side-link">
                <span class="side-icon">📅</span> Class Schedules
            </a>
            <a href="enrollment_monitor.php" class="side-link">
                <span class="side-icon">📈</span> Enrollment Monitor
            </a>
            <a href="manage_curriculum.php" class="side-link">
                <span class="side-icon">📜</span> Curriculum
            </a>
            <a href="manage_users.php" class="side-link">
                <span class="side-icon">👤</span> Manage Users
            </a>
            <a href="application_reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Dashboard</h1>
            <div class="welcome-meta">
                <?php echo htmlspecialchars($collegeInfo['college_name']); ?> 
                &nbsp;&bull;&nbsp; 
                <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?></strong>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                <div class="stat-label">Active Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['total_enrollments']); ?></div>
                <div class="stat-label">Enrollments</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['pending_applications']); ?></div>
                <div class="stat-label">Pending Apps</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_faculty']); ?></div>
                <div class="stat-label">Faculty</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_classes']); ?></div>
                <div class="stat-label">Classes</div>
            </div>
        </div>

        <div class="content-grid">
            
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Course Enrollment</div>
                    <a href="view_courses.php" class="btn-link">View All</a>
                </div>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Course Name</th>
                                <th>Students</th>
                                <th>Classes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($courseStatsResult->num_rows > 0): ?>
                                <?php while ($course = $courseStatsResult->fetch_assoc()): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($course['course_code']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($course['course_name']); ?></td>
                                        <td><?php echo number_format($course['student_count']); ?></td>
                                        <td><?php echo number_format($course['class_count']); ?></td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="4" style="text-align:center; color:#ccc;">No data available</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($courseTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($coursePage > 1): ?>
                            <a href="?course_page=<?php echo $coursePage - 1; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $coursePage; ?></span>
                        <?php if ($coursePage < $courseTotalPages): ?>
                            <a href="?course_page=<?php echo $coursePage + 1; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="card-title">Top Faculty</div>
                    <a href="manage_faculty.php" class="btn-link">View All</a>
                </div>
                <div class="faculty-list">
                    <?php if ($topTeachersResult->num_rows > 0): ?>
                        <?php while ($teacher = $topTeachersResult->fetch_assoc()): ?>
                            <div class="faculty-item">
                                <div class="faculty-name"><?php echo htmlspecialchars($teacher['teacher_name']); ?></div>
                                <div class="faculty-meta">
                                    <?php echo $teacher['class_count']; ?> Classes
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div style="padding:20px; text-align:center; color:#ccc;">No faculty assigned</div>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Recent Applications</div>
                <a href="application_reports.php" class="btn-link">View All</a>
            </div>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>App ID</th>
                            <th>Name</th>
                            <th>Course</th>
                            <th>Date</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($recentAppsResult->num_rows > 0): ?>
                            <?php while ($app = $recentAppsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars($app['application_number']); ?></code></td>
                                    <td><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?></td>
                                    <td><?php echo htmlspecialchars($app['course_code'] ?? '-'); ?></td>
                                    <td><?php echo date('M d', strtotime($app['application_date'])); ?></td>
                                    <td>
                                        <span class="status-dot status-<?php echo $app['application_status']; ?>"></span>
                                        <?php echo ucfirst(str_replace('_', ' ', $app['application_status'])); ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align:center; color:#ccc;">No recent applications</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
             <?php if ($appTotalPages > 1): ?>
                <div class="pagination">
                    <?php if ($appPage > 1): ?>
                        <a href="?app_page=<?php echo $appPage - 1; ?>" class="page-link">&laquo;</a>
                    <?php endif; ?>
                    <span class="page-link active"><?php echo $appPage; ?></span>
                    <?php if ($appPage < $appTotalPages): ?>
                        <a href="?app_page=<?php echo $appPage + 1; ?>" class="page-link">&raquo;</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

    </div>

</body>
</html>