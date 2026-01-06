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

// Pagination settings
$itemsPerPage = 5;

// Get pagination parameters
$enrollmentPage = isset($_GET['enrollment_page']) ? max(1, intval($_GET['enrollment_page'])) : 1;
$collegePage = isset($_GET['college_page']) ? max(1, intval($_GET['college_page'])) : 1;

// Get enrollment statistics
$enrollmentStatsQuery = "SELECT 
    COUNT(DISTINCT e.student_id) as total_enrolled,
    COUNT(DISTINCT CASE WHEN e.is_approved = 0 THEN e.student_id END) as pending_approval,
    COUNT(DISTINCT CASE WHEN e.is_approved = 1 THEN e.student_id END) as approved,
    SUM(CASE WHEN e.is_approved = 0 THEN 1 ELSE 0 END) as pending_enrollments,
    COUNT(DISTINCT cs.id) as active_classes
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    WHERE cs.school_year_id = " . $activeYear['id'] . "
    AND e.status = 'enrolled'";
$enrollmentStatsResult = $db->query($enrollmentStatsQuery);
$enrollmentStats = $enrollmentStatsResult->fetch_assoc();

// Get application statistics - FIXED to match migrate_students.php logic
$applicationStatsQuery = "SELECT 
    COUNT(*) as total_applications,
    SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) as pending_applications,
    SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_exams,
    SUM(CASE WHEN exam_status = 'passed' 
             AND application_status = 'approved' 
             AND student_number IS NULL THEN 1 ELSE 0 END) as ready_to_migrate
    FROM student_applications";
$applicationStatsResult = $db->query($applicationStatsQuery);
$applicationStats = $applicationStatsResult->fetch_assoc();

// Get newly migrated students awaiting enrollment approval
$newStudentsQuery = "SELECT COUNT(DISTINCT u.id) as new_students
    FROM users u
    INNER JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.role = 'student'
    AND sas.is_enrolled = 0
    AND sas.curriculum_assigned = 1
    AND sas.school_year_id = " . $activeYear['id'];
$newStudentsResult = $db->query($newStudentsQuery);
$newStudentsCount = $newStudentsResult->fetch_assoc()['new_students'];

// ========== COLLEGE ENROLLMENT WITH PAGINATION ==========
$collegeOffset = ($collegePage - 1) * $itemsPerPage;

// Get total count
$collegeTotalQuery = "SELECT COUNT(*) as total
    FROM colleges col
    WHERE col.is_active = 1";
$collegeTotalResult = $db->query($collegeTotalQuery);
$collegeTotal = $collegeTotalResult->fetch_assoc()['total'];
$collegeTotalPages = ceil($collegeTotal / $itemsPerPage);

$collegeEnrollmentQuery = "SELECT 
    col.college_name,
    col.college_code,
    COUNT(DISTINCT u.id) as student_count,
    SUM(CASE WHEN sas.is_enrolled = 1 THEN 1 ELSE 0 END) as enrolled_count
    FROM colleges col
    LEFT JOIN users u ON col.id = u.college_id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id 
        AND sas.school_year_id = " . $activeYear['id'] . "
    WHERE col.is_active = 1
    GROUP BY col.id
    ORDER BY student_count DESC
    LIMIT $itemsPerPage OFFSET $collegeOffset";
$collegeEnrollmentResult = $db->query($collegeEnrollmentQuery);

// ========== RECENT ENROLLMENTS WITH PAGINATION ==========
$enrollmentOffset = ($enrollmentPage - 1) * $itemsPerPage;

// Get total count
$enrollmentTotalQuery = "SELECT COUNT(DISTINCT e.student_id) as total
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    WHERE cs.school_year_id = " . $activeYear['id'] . "
    AND e.status = 'enrolled'";
$enrollmentTotalResult = $db->query($enrollmentTotalQuery);
$enrollmentTotal = $enrollmentTotalResult->fetch_assoc()['total'];
$enrollmentTotalPages = ceil($enrollmentTotal / $itemsPerPage);

$recentEnrollmentsQuery = "SELECT 
    u.student_number,
    CONCAT(u.first_name, ' ', u.last_name) as student_name,
    c.course_code,
    u.year_level,
    u.semester,
    COUNT(e.id) as subjects_enrolled,
    MAX(e.enrollment_date) as enrollment_date,
    MAX(e.is_approved) as is_approved
    FROM enrollments e
    INNER JOIN users u ON e.student_id = u.id
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    LEFT JOIN courses c ON u.course_id = c.id
    WHERE cs.school_year_id = " . $activeYear['id'] . "
    AND e.status = 'enrolled'
    GROUP BY e.student_id
    ORDER BY MAX(e.enrollment_date) DESC
    LIMIT $itemsPerPage OFFSET $enrollmentOffset";
$recentEnrollmentsResult = $db->query($recentEnrollmentsQuery);

// Get year level distribution
$yearLevelQuery = "SELECT 
    u.year_level,
    COUNT(*) as count
    FROM users u
    INNER JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.role = 'student' 
    AND u.is_active = 1
    AND sas.is_enrolled = 1
    AND sas.school_year_id = " . $activeYear['id'] . "
    GROUP BY u.year_level
    ORDER BY u.year_level";
$yearLevelResult = $db->query($yearLevelQuery);

$yearLevelData = [];
while ($row = $yearLevelResult->fetch_assoc()) {
    $yearLevelData[$row['year_level']] = $row['count'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registrar Dashboard - <?php echo SITE_NAME; ?></title>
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

        /* Main Content Layout */
        .main-wrapper {
            margin-top: 60px;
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
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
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

        /* Year Distribution Bar */
        .year-dist-section {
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
        .year-chart {
            display: grid;
            gap: 15px;
        }
        .year-bar {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        .year-label {
            min-width: 80px;
            font-weight: 600;
            color: var(--text-dark);
            font-size: 14px;
        }
        .bar-container {
            flex: 1;
            height: 30px;
            background: #f5f5f5;
            border-radius: 15px;
            overflow: hidden;
            position: relative;
            border: 1px solid var(--border);
        }
        .bar-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--primary) 0%, var(--primary-dark) 100%);
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            font-size: 12px;
            transition: width 1s ease;
        }
        .bar-count {
            min-width: 100px;
            font-size: 13px;
            color: #666;
            text-align: right;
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
        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-approved { background: #d4edda; color: #155724; }
        .badge-pending { background: #fff3cd; color: #856404; }

        /* College Cards */
        .college-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
        }
        .college-item:last-child { border-bottom: none; }
        .college-name {
            font-weight: 600;
            color: var(--text-dark);
            margin-bottom: 8px;
            font-size: 14px;
        }
        .college-stats {
            display: flex;
            gap: 20px;
            font-size: 12px;
            color: var(--text-light);
        }
        .college-stat-value {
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
            .stats-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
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
            
            <a href="review_applications.php" class="side-link">
                <span class="side-icon">📋</span> Review Applications
                <?php if ($applicationStats['pending_applications'] > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['pending_applications']; ?></span>
                <?php endif; ?>
            </a>
            <a href="exam_management.php" class="side-link">
                <span class="side-icon">📝</span> Exam Management
                <?php if ($applicationStats['scheduled_exams'] > 0): ?>
                    <span class="side-badge"><?php echo $applicationStats['scheduled_exams']; ?></span>
                <?php endif; ?>
            </a>
            <a href="migrate_students.php" class="side-link">
                <span class="side-icon">🎓</span> Migrate Students
                <?php if ($applicationStats['ready_to_migrate'] > 0): ?>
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
            <a href="reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Dashboard</h1>
            <div class="welcome-meta">
                <strong><?php echo htmlspecialchars($activeYear['year_name']); ?></strong>
                <?php if ($activeYear['semester']): ?>
                    &nbsp;&bull;&nbsp; <?php echo htmlspecialchars($activeYear['semester']); ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($applicationStats['total_applications']); ?></div>
                <div class="stat-label">Total Applications</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($applicationStats['pending_applications']); ?></div>
                <div class="stat-label">Pending Review</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($applicationStats['scheduled_exams']); ?></div>
                <div class="stat-label">Scheduled Exams</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($applicationStats['ready_to_migrate']); ?></div>
                <div class="stat-label">Ready to Migrate</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($newStudentsCount); ?></div>
                <div class="stat-label">New Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($enrollmentStats['total_enrolled']); ?></div>
                <div class="stat-label">Total Enrolled</div>
            </div>
        </div>

        <div class="year-dist-section">
            <div class="section-title-mini">Students by Year Level</div>
            <div class="year-chart">
                <?php
                $maxCount = max(array_values($yearLevelData) ?: [1]);
                for ($year = 1; $year <= 5; $year++):
                    $count = $yearLevelData[$year] ?? 0;
                    $percentage = $maxCount > 0 ? ($count / $maxCount) * 100 : 0;
                ?>
                    <div class="year-bar">
                        <div class="year-label">Year <?php echo $year; ?></div>
                        <div class="bar-container">
                            <div class="bar-fill" style="width: <?php echo $percentage; ?>%;">
                                <?php if ($percentage > 20): ?>
                                    <?php echo $count; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="bar-count"><?php echo $count; ?> students</div>
                    </div>
                <?php endfor; ?>
            </div>
        </div>

        <div class="content-grid">
            
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Recent Enrollments</div>
                    <a href="student_records.php" class="btn-link">View All</a>
                </div>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student #</th>
                                <th>Name</th>
                                <th>Course</th>
                                <th>Year-Sem</th>
                                <th>Subjects</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($recentEnrollmentsResult->num_rows > 0): ?>
                                <?php while ($enrollment = $recentEnrollmentsResult->fetch_assoc()): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars($enrollment['student_number'] ?? ''); ?></code></td>
                                        <td><?php echo htmlspecialchars($enrollment['student_name']); ?></td>
                                        <td><?php echo htmlspecialchars($enrollment['course_code'] ?? 'N/A'); ?></td>
                                        <td><?php echo $enrollment['year_level']; ?>-<?php echo $enrollment['semester']; ?></td>
                                        <td><?php echo $enrollment['subjects_enrolled']; ?></td>
                                        <td>
                                            <span class="badge badge-<?php echo $enrollment['is_approved'] ? 'approved' : 'pending'; ?>">
                                                <?php echo $enrollment['is_approved'] ? 'Approved' : 'Pending'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="6" class="empty-state">No recent enrollments</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($enrollmentTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($enrollmentPage > 1): ?>
                            <a href="?enrollment_page=<?php echo $enrollmentPage - 1; ?>&college_page=<?php echo $collegePage; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $enrollmentPage; ?></span>
                        <?php if ($enrollmentPage < $enrollmentTotalPages): ?>
                            <a href="?enrollment_page=<?php echo $enrollmentPage + 1; ?>&college_page=<?php echo $collegePage; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="card-title">Enrollment by College</div>
                </div>
                <div class="college-list">
                    <?php if ($collegeEnrollmentResult->num_rows > 0): ?>
                        <?php while ($college = $collegeEnrollmentResult->fetch_assoc()): ?>
                            <div class="college-item">
                                <div class="college-name"><?php echo htmlspecialchars($college['college_name']); ?></div>
                                <div class="college-stats">
                                    <div>
                                        <span class="college-stat-value"><?php echo number_format($college['student_count']); ?></span> total
                                    </div>
                                    <div>
                                        <span class="college-stat-value"><?php echo number_format($college['enrolled_count']); ?></span> enrolled
                                    </div>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">No college data available</div>
                    <?php endif; ?>
                </div>
                <?php if ($collegeTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($collegePage > 1): ?>
                            <a href="?enrollment_page=<?php echo $enrollmentPage; ?>&college_page=<?php echo $collegePage - 1; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $collegePage; ?></span>
                        <?php if ($collegePage < $collegeTotalPages): ?>
                            <a href="?enrollment_page=<?php echo $enrollmentPage; ?>&college_page=<?php echo $collegePage + 1; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>

    </div>

</body>
</html>