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

// Get Dean's College Info
$collegeInfoQuery = "SELECT college_name, college_code FROM colleges WHERE id = ?";
$stmt = $conn->prepare($collegeInfoQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Get all courses in dean's college for filter dropdown
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name";
$stmt = $conn->prepare($coursesQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$coursesResult = $stmt->get_result();

// Filter parameters
$filterCourse = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$viewMode = isset($_GET['view']) ? $_GET['view'] : 'course'; // 'course' or 'section'

// Get overall enrollment statistics for the college
$overallStatsQuery = "
    SELECT 
        COUNT(DISTINCT u.id) as total_students,
        COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_students,
        COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 THEN u.id END) as not_enrolled_students,
        COUNT(DISTINCT c.id) as total_courses,
        COUNT(DISTINCT cs.id) as total_sections,
        COUNT(DISTINCT cls.id) as total_classes
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    LEFT JOIN courses c ON u.course_id = c.id
    LEFT JOIN course_sections cs ON u.course_section = cs.section_code
    LEFT JOIN class_sections cls ON cls.college_id = u.college_id AND cls.school_year_id = ?
    WHERE u.college_id = ?
    AND u.role = 'student'
    AND u.is_active = 1
";
$stmt = $conn->prepare($overallStatsQuery);
$stmt->bind_param("iii", $schoolYearId, $schoolYearId, $deanCollegeId);
$stmt->execute();
$overallStats = $stmt->get_result()->fetch_assoc();

// Get enrollment data by course
if ($viewMode === 'course') {
    $enrollmentQuery = "
        SELECT 
            c.id as course_id,
            c.course_code,
            c.course_name,
            c.program_duration,
            COUNT(DISTINCT u.id) as total_students,
            COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_count,
            COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 THEN u.id END) as not_enrolled_count,
            COUNT(DISTINCT CASE WHEN u.year_level = 1 THEN u.id END) as year1_count,
            COUNT(DISTINCT CASE WHEN u.year_level = 2 THEN u.id END) as year2_count,
            COUNT(DISTINCT CASE WHEN u.year_level = 3 THEN u.id END) as year3_count,
            COUNT(DISTINCT CASE WHEN u.year_level = 4 THEN u.id END) as year4_count,
            COUNT(DISTINCT CASE WHEN u.year_level = 5 THEN u.id END) as year5_count,
            COUNT(DISTINCT cs.id) as section_count
        FROM courses c
        LEFT JOIN users u ON c.id = u.course_id AND u.role = 'student' AND u.is_active = 1 AND u.college_id = ?
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
        LEFT JOIN course_sections cs ON c.id = cs.course_id AND cs.school_year_id = ?
        WHERE c.college_id = ?
        AND c.is_active = 1
    ";
    
    $params = [$deanCollegeId, $schoolYearId, $schoolYearId, $deanCollegeId];
    $types = "iiii";
    
    if ($filterCourse > 0) {
        $enrollmentQuery .= " AND c.id = ?";
        $params[] = $filterCourse;
        $types .= "i";
    }
    
    $enrollmentQuery .= " GROUP BY c.id ORDER BY c.course_name";
    
    $stmt = $conn->prepare($enrollmentQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $enrollmentResult = $stmt->get_result();
} else {
    // Get enrollment data by section
    $enrollmentQuery = "
        SELECT 
            cs.id as section_id,
            cs.section_code,
            cs.year_level,
            cs.max_students,
            cs.current_enrolled,
            c.course_code,
            c.course_name,
            COUNT(DISTINCT u.id) as total_students,
            COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_count,
            COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 THEN u.id END) as not_enrolled_count,
            COUNT(DISTINCT cls.id) as class_count
        FROM course_sections cs
        INNER JOIN courses c ON cs.course_id = c.id
        LEFT JOIN users u ON cs.section_code = u.course_section AND u.role = 'student' AND u.is_active = 1
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
        LEFT JOIN class_sections cls ON cls.course_section_id = cs.id AND cls.school_year_id = ?
        WHERE cs.college_id = ?
        AND cs.school_year_id = ?
        AND cs.is_active = 1
    ";
    
    $params = [$schoolYearId, $schoolYearId, $deanCollegeId, $schoolYearId];
    $types = "iiii";
    
    if ($filterCourse > 0) {
        $enrollmentQuery .= " AND cs.course_id = ?";
        $params[] = $filterCourse;
        $types .= "i";
    }
    
    $enrollmentQuery .= " GROUP BY cs.id ORDER BY c.course_name, cs.year_level, cs.section_code";
    
    $stmt = $conn->prepare($enrollmentQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $enrollmentResult = $stmt->get_result();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrollment Monitor - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 30px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 4px 15px rgba(22, 160, 133, 0.3); }
        .page-title { font-size: 28px; margin-bottom: 10px; }
        .page-subtitle { font-size: 16px; opacity: 0.9; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #16a085; transition: transform 0.3s; }
        .stat-card:hover { transform: translateY(-5px); }
        .stat-card.enrolled { border-left-color: #27ae60; }
        .stat-card.pending { border-left-color: #f39c12; }
        .stat-card.courses { border-left-color: #3498db; }
        .stat-label { font-size: 14px; color: #666; text-transform: uppercase; margin-bottom: 10px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #16a085; }
        .stat-value.enrolled-value { color: #27ae60; }
        .stat-value.pending-value { color: #f39c12; }
        .stat-value.courses-value { color: #3498db; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; flex-wrap: wrap; gap: 15px; }
        .section-title { font-size: 20px; color: #333; font-weight: 600; }
        
        .filter-group { display: flex; gap: 15px; align-items: center; flex-wrap: wrap; }
        .filter-group select { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; min-width: 200px; }
        
        .view-tabs { display: flex; gap: 10px; }
        .view-tab { padding: 8px 16px; border-radius: 5px; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; transition: all 0.3s; background: #ecf0f1; color: #555; }
        .view-tab.active { background: #16a085; color: white; }
        .view-tab:hover { background: #16a085; color: white; }
        
        .btn { padding: 8px 16px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #16a085; color: white; }
        .btn-primary:hover { background-color: #138d75; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1000px; }
        .table thead { background-color: #f8f9fa; }
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        
        .enrollment-bar { width: 100%; height: 10px; background: #e0e0e0; border-radius: 5px; overflow: hidden; margin-top: 8px; }
        .enrollment-fill { height: 100%; background: linear-gradient(90deg, #27ae60, #229954); transition: width 0.3s; }
        .enrollment-fill.warning { background: linear-gradient(90deg, #f39c12, #e67e22); }
        .enrollment-fill.danger { background: linear-gradient(90deg, #e74c3c, #c0392b); }
        .enrollment-text { font-size: 12px; color: #666; margin-top: 5px; }
        
        .year-breakdown { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 8px; }
        .year-badge { padding: 4px 10px; border-radius: 15px; font-size: 11px; font-weight: 600; background: #ecf0f1; color: #555; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        .badge-info { background-color: #d1ecf1; color: #0c5460; }
        .badge-danger { background-color: #f8d7da; color: #721c24; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        @media (max-width: 768px) {
            .filter-group { flex-direction: column; align-items: stretch; }
            .view-tabs { flex-direction: column; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Dean Portal</h1>
        </div>
        <div class="navbar-right">
            <div class="user-info">
                <span>Welcome, <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            </div>
            <a href="dashboard.php" class="logout-btn">Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">📈 Enrollment Monitor - <?php echo htmlspecialchars($collegeInfo['college_name']); ?></div>
            <div class="page-subtitle">
                <strong>College:</strong> <?php echo htmlspecialchars($collegeInfo['college_code']); ?>
                | <strong>Academic Year:</strong> <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?>
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Students</div>
                <div class="stat-value"><?php echo number_format($overallStats['total_students']); ?></div>
            </div>
            <div class="stat-card enrolled">
                <div class="stat-label">Enrolled Students</div>
                <div class="stat-value enrolled-value"><?php echo number_format($overallStats['enrolled_students']); ?></div>
            </div>
            <div class="stat-card pending">
                <div class="stat-label">Not Enrolled</div>
                <div class="stat-value pending-value"><?php echo number_format($overallStats['not_enrolled_students']); ?></div>
            </div>
            <div class="stat-card courses">
                <div class="stat-label">Active Courses</div>
                <div class="stat-value courses-value"><?php echo number_format($overallStats['total_courses']); ?></div>
            </div>
            <div class="stat-card courses">
                <div class="stat-label">Course Sections</div>
                <div class="stat-value courses-value"><?php echo number_format($overallStats['total_sections']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Active Classes</div>
                <div class="stat-value"><?php echo number_format($overallStats['total_classes']); ?></div>
            </div>
        </div>
        
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">Enrollment Overview</h2>
                <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                    <div class="view-tabs">
                        <a href="?view=course<?php echo $filterCourse > 0 ? '&course_id='.$filterCourse : ''; ?>" 
                           class="view-tab <?php echo $viewMode === 'course' ? 'active' : ''; ?>">
                            By Course
                        </a>
                        <a href="?view=section<?php echo $filterCourse > 0 ? '&course_id='.$filterCourse : ''; ?>" 
                           class="view-tab <?php echo $viewMode === 'section' ? 'active' : ''; ?>">
                            By Section
                        </a>
                    </div>
                    
                    <form method="GET" class="filter-group">
                        <input type="hidden" name="view" value="<?php echo htmlspecialchars($viewMode); ?>">
                        <select name="course_id" onchange="this.form.submit()">
                            <option value="0">All Courses</option>
                            <?php 
                            $coursesResult->data_seek(0);
                            while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $filterCourse == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                        
                        <?php if ($filterCourse > 0): ?>
                            <a href="?view=<?php echo htmlspecialchars($viewMode); ?>" class="btn btn-secondary btn-sm">Clear Filter</a>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
            
            <div class="table-container">
                <?php if ($enrollmentResult->num_rows > 0): ?>
                    <?php if ($viewMode === 'course'): ?>
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Total Students</th>
                                    <th>Enrolled</th>
                                    <th>Not Enrolled</th>
                                    <th>Year Level Breakdown</th>
                                    <th>Sections</th>
                                    <th>Enrollment Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($row = $enrollmentResult->fetch_assoc()): 
                                    $enrollmentRate = $row['total_students'] > 0 
                                        ? ($row['enrolled_count'] / $row['total_students']) * 100 
                                        : 0;
                                    $fillClass = '';
                                    if ($enrollmentRate < 50) $fillClass = 'danger';
                                    elseif ($enrollmentRate < 80) $fillClass = 'warning';
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo htmlspecialchars($row['course_code']); ?></strong><br>
                                            <small><?php echo htmlspecialchars($row['course_name']); ?></small><br>
                                            <small style="color: #666;"><?php echo $row['program_duration']; ?> years</small>
                                        </td>
                                        <td><strong><?php echo number_format($row['total_students']); ?></strong></td>
                                        <td>
                                            <span class="badge badge-success">
                                                <?php echo number_format($row['enrolled_count']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($row['not_enrolled_count'] > 0): ?>
                                                <span class="badge badge-warning">
                                                    <?php echo number_format($row['not_enrolled_count']); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge badge-success">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="year-breakdown">
                                                <?php if ($row['year1_count'] > 0): ?>
                                                    <span class="year-badge">1st: <?php echo $row['year1_count']; ?></span>
                                                <?php endif; ?>
                                                <?php if ($row['year2_count'] > 0): ?>
                                                    <span class="year-badge">2nd: <?php echo $row['year2_count']; ?></span>
                                                <?php endif; ?>
                                                <?php if ($row['year3_count'] > 0): ?>
                                                    <span class="year-badge">3rd: <?php echo $row['year3_count']; ?></span>
                                                <?php endif; ?>
                                                <?php if ($row['year4_count'] > 0): ?>
                                                    <span class="year-badge">4th: <?php echo $row['year4_count']; ?></span>
                                                <?php endif; ?>
                                                <?php if ($row['year5_count'] > 0): ?>
                                                    <span class="year-badge">5th: <?php echo $row['year5_count']; ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge badge-info"><?php echo $row['section_count']; ?> sections</span>
                                        </td>
                                        <td>
                                            <strong><?php echo number_format($enrollmentRate, 1); ?>%</strong>
                                            <div class="enrollment-bar">
                                                <div class="enrollment-fill <?php echo $fillClass; ?>" 
                                                     style="width: <?php echo $enrollmentRate; ?>%;"></div>
                                            </div>
                                            <div class="enrollment-text">
                                                <?php echo $row['enrolled_count']; ?> of <?php echo $row['total_students']; ?> enrolled
                                            </div>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Section</th>
                                    <th>Year Level</th>
                                    <th>Total Students</th>
                                    <th>Enrolled</th>
                                    <th>Not Enrolled</th>
                                    <th>Classes</th>
                                    <th>Capacity</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($row = $enrollmentResult->fetch_assoc()): 
                                    $capacityRate = $row['max_students'] > 0 
                                        ? ($row['current_enrolled'] / $row['max_students']) * 100 
                                        : 0;
                                    $fillClass = '';
                                    if ($capacityRate >= 90) $fillClass = 'danger';
                                    elseif ($capacityRate >= 75) $fillClass = 'warning';
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo htmlspecialchars($row['course_code']); ?></strong><br>
                                            <small><?php echo htmlspecialchars($row['course_name']); ?></small>
                                        </td>
                                        <td><strong><?php echo htmlspecialchars($row['section_code']); ?></strong></td>
                                        <td>
                                            <span class="badge badge-info">Year <?php echo $row['year_level']; ?></span>
                                        </td>
                                        <td><strong><?php echo number_format($row['total_students']); ?></strong></td>
                                        <td>
                                            <span class="badge badge-success">
                                                <?php echo number_format($row['enrolled_count']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($row['not_enrolled_count'] > 0): ?>
                                                <span class="badge badge-warning">
                                                    <?php echo number_format($row['not_enrolled_count']); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge badge-success">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge badge-info"><?php echo $row['class_count']; ?> classes</span>
                                        </td>
                                        <td>
                                            <strong><?php echo $row['current_enrolled']; ?></strong> / <?php echo $row['max_students']; ?>
                                            <div class="enrollment-bar">
                                                <div class="enrollment-fill <?php echo $fillClass; ?>" 
                                                     style="width: <?php echo min($capacityRate, 100); ?>%;"></div>
                                            </div>
                                            <div class="enrollment-text">
                                                <?php echo number_format($capacityRate, 1); ?>% capacity
                                            </div>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📊</div>
                        <h3>No Enrollment Data Found</h3>
                        <p>
                            <?php if ($filterCourse > 0): ?>
                                No enrollment data available for the selected course.
                            <?php else: ?>
                                No students enrolled in any courses for this academic year.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>