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

// Pagination settings
$itemsPerPage = 5;

// Get pagination parameters
$studentPage = isset($_GET['student_page']) ? max(1, intval($_GET['student_page'])) : 1;
$classPage = isset($_GET['class_page']) ? max(1, intval($_GET['class_page'])) : 1;
$facultyPage = isset($_GET['faculty_page']) ? max(1, intval($_GET['faculty_page'])) : 1;

// Get Chairperson's College and Course Info
$assignmentQuery = "
    SELECT 
        c.college_name, 
        c.college_code,
        co.course_code,
        co.course_name,
        co.program_duration
    FROM colleges c
    INNER JOIN courses co ON c.id = co.college_id
    WHERE c.id = ? AND co.id = ?
";
$stmt = $conn->prepare($assignmentQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$assignment = $stmt->get_result()->fetch_assoc();

if (!$assignment) {
    die("Error: Invalid college/course assignment.");
}

// Get Statistics (scoped to chairperson's course)
$statsQuery = "
    SELECT 
        (SELECT COUNT(DISTINCT u.id) 
         FROM users u 
         WHERE u.role = 'student' 
         AND u.is_active = 1 
         AND u.college_id = ? 
         AND u.course_id = ?) as total_students,
        
        (SELECT COUNT(DISTINCT u.id)
         FROM users u 
         WHERE u.role IN ('teacher', 'professor', 'chairperson') 
         AND u.is_active = 1 
         AND u.college_id = ?) as total_faculty,
        
        (SELECT COUNT(DISTINCT cs.id)
         FROM class_sections cs
         WHERE cs.college_id = ? 
         AND cs.course_id = ?
         AND cs.is_active = 1 
         AND cs.school_year_id = ?) as total_classes,
        
        (SELECT COUNT(DISTINCT cs.id)
         FROM class_sections cs
         WHERE cs.teacher_id = ?
         AND cs.is_active = 1 
         AND cs.school_year_id = ?) as my_classes,
        
        (SELECT COUNT(DISTINCT e.id)
         FROM enrollments e
         INNER JOIN users u ON e.student_id = u.id
         WHERE u.college_id = ? 
         AND u.course_id = ?
         AND e.is_approved = 1 
         AND e.status = 'enrolled') as total_enrollments,
        
        (SELECT COUNT(DISTINCT sec.id)
         FROM course_sections sec
         WHERE sec.college_id = ?
         AND sec.course_id = ?
         AND sec.school_year_id = ?
         AND sec.is_active = 1) as total_sections
";

$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("iiiiiiiiiiiii", 
    $chairCollegeId, $chairCourseId,
    $chairCollegeId,
    $chairCollegeId, $chairCourseId, $schoolYearId,
    $user['id'], $schoolYearId,
    $chairCollegeId, $chairCourseId,
    $chairCollegeId, $chairCourseId, $schoolYearId
);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Get student distribution by year level
$yearDistQuery = "
    SELECT 
        year_level,
        COUNT(*) as student_count
    FROM users
    WHERE role = 'student'
    AND is_active = 1
    AND college_id = ?
    AND course_id = ?
    GROUP BY year_level
    ORDER BY year_level
";
$stmt = $conn->prepare($yearDistQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$yearDistResult = $stmt->get_result();

// ========== RECENT STUDENTS WITH PAGINATION ==========
$studentOffset = ($studentPage - 1) * $itemsPerPage;

// Get total count
$studentTotalQuery = "SELECT COUNT(*) as total
    FROM users u
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?";
$stmt = $conn->prepare($studentTotalQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$studentTotalResult = $stmt->get_result();
$studentTotal = $studentTotalResult->fetch_assoc()['total'];
$studentTotalPages = ceil($studentTotal / $itemsPerPage);

$recentStudentsQuery = "
    SELECT 
        u.id,
        u.student_number,
        CONCAT(u.first_name, ' ', u.last_name) as full_name,
        u.year_level,
        u.semester,
        u.course_section,
        sas.is_enrolled
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
    ORDER BY u.created_at DESC
    LIMIT ? OFFSET ?
";
$stmt = $conn->prepare($recentStudentsQuery);
$stmt->bind_param("iiiii", $schoolYearId, $chairCollegeId, $chairCourseId, $itemsPerPage, $studentOffset);
$stmt->execute();
$recentStudentsResult = $stmt->get_result();

// ========== MY ASSIGNED CLASSES WITH PAGINATION ==========
$classOffset = ($classPage - 1) * $itemsPerPage;

// Get total count
$classTotalQuery = "SELECT COUNT(*) as total
    FROM class_sections cs
    WHERE cs.teacher_id = ?
    AND cs.is_active = 1
    AND cs.school_year_id = ?";
$stmt = $conn->prepare($classTotalQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$classTotalResult = $stmt->get_result();
$classTotal = $classTotalResult->fetch_assoc()['total'];
$classTotalPages = ceil($classTotal / $itemsPerPage);

$myClassesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.capacity_enrolled,
        cs.max_students
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    WHERE cs.teacher_id = ?
    AND cs.is_active = 1
    AND cs.school_year_id = ?
    ORDER BY cs.schedule_day, cs.schedule_time_start
    LIMIT ? OFFSET ?
";
$stmt = $conn->prepare($myClassesQuery);
$stmt->bind_param("iiii", $user['id'], $schoolYearId, $itemsPerPage, $classOffset);
$stmt->execute();
$myClassesResult = $stmt->get_result();

// ========== FACULTY WITH PAGINATION ==========
$facultyOffset = ($facultyPage - 1) * $itemsPerPage;

// Get total count
$facultyTotalQuery = "SELECT COUNT(DISTINCT u.id) as total
    FROM users u
    WHERE u.role IN ('teacher', 'professor', 'chairperson')
    AND u.is_active = 1
    AND u.college_id = ?";
$stmt = $conn->prepare($facultyTotalQuery);
$stmt->bind_param("i", $chairCollegeId);
$stmt->execute();
$facultyTotalResult = $stmt->get_result();
$facultyTotal = $facultyTotalResult->fetch_assoc()['total'];
$facultyTotalPages = ceil($facultyTotal / $itemsPerPage);

$facultyQuery = "
    SELECT 
        u.id,
        CONCAT(u.first_name, ' ', u.last_name) as full_name,
        u.role,
        COUNT(DISTINCT cs.id) as class_count
    FROM users u
    LEFT JOIN class_sections cs ON u.id = cs.teacher_id AND cs.school_year_id = ?
    WHERE u.role IN ('teacher', 'professor', 'chairperson')
    AND u.is_active = 1
    AND u.college_id = ?
    GROUP BY u.id
    ORDER BY class_count DESC
    LIMIT ? OFFSET ?
";
$stmt = $conn->prepare($facultyQuery);
$stmt->bind_param("iiii", $schoolYearId, $chairCollegeId, $itemsPerPage, $facultyOffset);
$stmt->execute();
$facultyResult = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chairperson Dashboard - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #8e44ad;
            --primary-dark: #6c3483;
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
            grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
            gap: 15px;
        }
        .year-bar {
            background: #fafafa;
            border: 1px solid var(--border);
            padding: 20px;
            border-radius: 8px;
            text-align: center;
        }
        .year-bar strong {
            display: block;
            font-size: 28px;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 5px;
        }
        .year-bar small {
            font-size: 12px;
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
        .badge-enrolled { background: #d4edda; color: #155724; }
        .badge-not-enrolled { background: #fff3cd; color: #856404; }
        .badge-teacher { background: #e3f2fd; color: #1976d2; }
        .badge-professor { background: #f3e5f5; color: #7b1fa2; }
        .badge-chairperson { background: #fff3e0; color: #e65100; }

        /* Faculty List specific */
        .faculty-item {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .faculty-item:last-child { border-bottom: none; }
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
            
            <a href="manage_classes.php" class="side-link">
                <span class="side-icon">🏫</span> Manage Classes
            </a>
            <a href="student_list.php" class="side-link">
                <span class="side-icon">👨‍🎓</span> My Students
            </a>
            <a href="manage_curriculum.php" class="side-link">
                <span class="side-icon">📚</span> Manage Curriculum
            </a>
            <a href="enrollment_monitor.php" class="side-link">
                <span class="side-icon">📈</span> Enrollment Monitor
            </a>
            <a href="class_schedules.php" class="side-link">
                <span class="side-icon">📅</span> My Schedules
            </a>
            <a href="faculty_monitor.php" class="side-link">
                <span class="side-icon">👥</span> Faculty Monitor
            </a>
            <a href="department_reports.php" class="side-link">
                <span class="side-icon">📊</span> Course Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Dashboard</h1>
            <div class="welcome-meta">
                <?php echo htmlspecialchars($assignment['course_code'] . ' - ' . $assignment['course_name']); ?> 
                &nbsp;&bull;&nbsp; 
                <?php echo htmlspecialchars($assignment['college_name']); ?>
                &nbsp;&bull;&nbsp; 
                <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?></strong>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                <div class="stat-label">Course Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['total_enrollments']); ?></div>
                <div class="stat-label">Enrollments</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['total_classes']); ?></div>
                <div class="stat-label">Course Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['my_classes']); ?></div>
                <div class="stat-label">My Classes</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($stats['total_sections']); ?></div>
                <div class="stat-label">Course Sections</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_faculty']); ?></div>
                <div class="stat-label">College Faculty</div>
            </div>
        </div>

        <div class="year-dist-section">
            <div class="section-title-mini">Student Distribution by Year Level</div>
            <div class="year-chart">
                <?php 
                $yearData = [];
                while ($row = $yearDistResult->fetch_assoc()) {
                    $yearData[$row['year_level']] = $row['student_count'];
                }
                for ($i = 1; $i <= $assignment['program_duration']; $i++):
                    $count = $yearData[$i] ?? 0;
                ?>
                    <div class="year-bar">
                        <strong><?php echo $count; ?></strong>
                        <small>Year <?php echo $i; ?></small>
                    </div>
                <?php endfor; ?>
            </div>
        </div>

        <div class="content-grid">
            
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Recent Students</div>
                    <a href="student_list.php" class="btn-link">View All</a>
                </div>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student #</th>
                                <th>Name</th>
                                <th>Year/Section</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($recentStudentsResult->num_rows > 0): ?>
                                <?php while ($student = $recentStudentsResult->fetch_assoc()): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars($student['student_number']); ?></code></td>
                                        <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                        <td>
                                            Year <?php echo $student['year_level']; ?><br>
                                            <small style="color: #999;"><?php echo htmlspecialchars($student['course_section'] ?? 'No section'); ?></small>
                                        </td>
                                        <td>
                                            <span class="badge badge-<?php echo $student['is_enrolled'] ? 'enrolled' : 'not-enrolled'; ?>">
                                                <?php echo $student['is_enrolled'] ? 'Enrolled' : 'Not Enrolled'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="4" class="empty-state">No students found</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($studentTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($studentPage > 1): ?>
                            <a href="?student_page=<?php echo $studentPage - 1; ?>&class_page=<?php echo $classPage; ?>&faculty_page=<?php echo $facultyPage; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $studentPage; ?></span>
                        <?php if ($studentPage < $studentTotalPages): ?>
                            <a href="?student_page=<?php echo $studentPage + 1; ?>&class_page=<?php echo $classPage; ?>&faculty_page=<?php echo $facultyPage; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-header">
                    <div class="card-title">Faculty Overview</div>
                    <a href="faculty_monitor.php" class="btn-link">View All</a>
                </div>
                <div class="faculty-list">
                    <?php if ($facultyResult->num_rows > 0): ?>
                        <?php while ($faculty = $facultyResult->fetch_assoc()): ?>
                            <div class="faculty-item">
                                <div>
                                    <div class="faculty-name"><?php echo htmlspecialchars($faculty['full_name']); ?></div>
                                    <span class="badge badge-<?php echo strtolower($faculty['role']); ?>" style="margin-top: 5px;">
                                        <?php echo ucfirst($faculty['role']); ?>
                                    </span>
                                </div>
                                <div class="faculty-meta">
                                    <?php echo $faculty['class_count']; ?> Classes
                                </div>
                            </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="empty-state">No faculty found</div>
                    <?php endif; ?>
                </div>
                <?php if ($facultyTotalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($facultyPage > 1): ?>
                            <a href="?student_page=<?php echo $studentPage; ?>&class_page=<?php echo $classPage; ?>&faculty_page=<?php echo $facultyPage - 1; ?>" class="page-link">&laquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&laquo;</span>
                        <?php endif; ?>
                        <span class="page-link active"><?php echo $facultyPage; ?></span>
                        <?php if ($facultyPage < $facultyTotalPages): ?>
                            <a href="?student_page=<?php echo $studentPage; ?>&class_page=<?php echo $classPage; ?>&faculty_page=<?php echo $facultyPage + 1; ?>" class="page-link">&raquo;</a>
                        <?php else: ?>
                            <span class="page-link disabled">&raquo;</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">My Assigned Classes</div>
                <a href="class_schedules.php" class="btn-link">View All</a>
            </div>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Subject</th>
                            <th>Section</th>
                            <th>Schedule</th>
                            <th>Room</th>
                            <th>Enrolled</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($myClassesResult->num_rows > 0): ?>
                            <?php while ($class = $myClassesResult->fetch_assoc()): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($class['subject_code']); ?></strong><br>
                                        <small style="color: #999;"><?php echo htmlspecialchars($class['subject_name']); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($class['section_name']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($class['schedule_day']); ?><br>
                                        <small style="color: #999;"><?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($class['room']); ?></td>
                                    <td><?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?></td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No classes assigned</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($classTotalPages > 1): ?>
                <div class="pagination">
                    <?php if ($classPage > 1): ?>
                        <a href="?student_page=<?php echo $studentPage; ?>&class_page=<?php echo $classPage - 1; ?>&faculty_page=<?php echo $facultyPage; ?>" class="page-link">&laquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&laquo;</span>
                    <?php endif; ?>
                    <span class="page-link active"><?php echo $classPage; ?></span>
                    <?php if ($classPage < $classTotalPages): ?>
                        <a href="?student_page=<?php echo $studentPage; ?>&class_page=<?php echo $classPage + 1; ?>&faculty_page=<?php echo $facultyPage; ?>" class="page-link">&raquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&raquo;</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

    </div>

</body>
</html>