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
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';

// Build schedules query
$schedulesQuery = "
    SELECT 
        cs.id as class_id,
        cs.section_name,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.max_students,
        cs.capacity_enrolled,
        cs.year_level,
        cs.semester,
        s.subject_code,
        s.subject_name,
        s.units,
        CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
        u.role as teacher_role,
        c.course_code,
        c.course_name,
        sec.section_code
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users u ON cs.teacher_id = u.id
    LEFT JOIN courses c ON cs.course_id = c.id
    LEFT JOIN course_sections sec ON cs.course_section_id = sec.id
    WHERE cs.college_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";

$params = [$deanCollegeId, $schoolYearId];
$types = "ii";

if ($filterCourse > 0) {
    $schedulesQuery .= " AND cs.course_id = ?";
    $params[] = $filterCourse;
    $types .= "i";
}

if (!empty($searchTerm)) {
    $schedulesQuery .= " AND (
        s.subject_code LIKE ? OR 
        s.subject_name LIKE ? OR 
        cs.section_name LIKE ? OR
        CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR
        c.course_code LIKE ?
    )";
    $searchWildcard = "%$searchTerm%";
    $params = array_merge($params, [$searchWildcard, $searchWildcard, $searchWildcard, $searchWildcard, $searchWildcard]);
    $types .= "sssss";
}

$schedulesQuery .= " ORDER BY c.course_name, cs.year_level, cs.semester, cs.section_name, cs.schedule_day, cs.schedule_time_start";

$stmt = $conn->prepare($schedulesQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$schedulesResult = $stmt->get_result();

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(DISTINCT cs.id) as total_classes,
        COUNT(DISTINCT cs.teacher_id) as total_teachers,
        COUNT(DISTINCT cs.course_id) as courses_with_classes,
        SUM(cs.capacity_enrolled) as total_students_enrolled,
        SUM(cs.max_students) as total_capacity
    FROM class_sections cs
    WHERE cs.college_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("ii", $deanCollegeId, $schoolYearId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Class Schedules - <?php echo SITE_NAME; ?></title>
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
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #16a085; }
        .stat-label { font-size: 14px; color: #666; text-transform: uppercase; margin-bottom: 10px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #16a085; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; flex-wrap: wrap; gap: 15px; }
        .section-title { font-size: 20px; color: #333; font-weight: 600; }
        
        .filter-group { display: flex; gap: 15px; align-items: center; flex-wrap: wrap; }
        .filter-group select, .filter-group input { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-group input[type="text"] { min-width: 250px; }
        
        .btn { padding: 8px 16px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #16a085; color: white; }
        .btn-primary:hover { background-color: #138d75; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1200px; }
        .table thead { background-color: #f8f9fa; }
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-teacher { background-color: #e3f2fd; color: #1976d2; }
        .badge-professor { background-color: #f3e5f5; color: #7b1fa2; }
        .badge-chairperson { background-color: #fff3e0; color: #e65100; }
        .badge-dean { background-color: #e8f5e9; color: #2e7d32; }
        
        .schedule-time { font-weight: 600; color: #16a085; }
        .enrollment-bar { width: 100%; height: 8px; background: #e0e0e0; border-radius: 4px; overflow: hidden; margin-top: 5px; }
        .enrollment-fill { height: 100%; background: linear-gradient(90deg, #16a085, #138d75); transition: width 0.3s; }
        .enrollment-text { font-size: 12px; color: #666; margin-top: 3px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        @media (max-width: 768px) {
            .filter-group { flex-direction: column; align-items: stretch; }
            .filter-group input[type="text"] { min-width: 100%; }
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
            <div class="page-title">📅 Class Schedules - <?php echo htmlspecialchars($collegeInfo['college_name']); ?></div>
            <div class="page-subtitle">
                <strong>College:</strong> <?php echo htmlspecialchars($collegeInfo['college_code']); ?>
                | <strong>Academic Year:</strong> <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?>
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Classes</div>
                <div class="stat-value"><?php echo number_format($stats['total_classes']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Active Teachers</div>
                <div class="stat-value"><?php echo number_format($stats['total_teachers']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Courses with Classes</div>
                <div class="stat-value"><?php echo number_format($stats['courses_with_classes']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Enrolled</div>
                <div class="stat-value"><?php echo number_format($stats['total_students_enrolled']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Capacity</div>
                <div class="stat-value"><?php echo number_format($stats['total_capacity']); ?></div>
            </div>
        </div>
        
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">All Class Schedules</h2>
                <form method="GET" class="filter-group">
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
                    
                    <input type="text" name="search" placeholder="🔍 Search subject, teacher, section..." 
                           value="<?php echo htmlspecialchars($searchTerm); ?>">
                    
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                    <?php if ($filterCourse > 0 || !empty($searchTerm)): ?>
                        <a href="class_schedules.php" class="btn btn-secondary btn-sm">Clear</a>
                    <?php endif; ?>
                </form>
            </div>
            
            <div class="table-container">
                <?php if ($schedulesResult->num_rows > 0): ?>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Subject</th>
                                <th>Course/Section</th>
                                <th>Class Section</th>
                                <th>Teacher</th>
                                <th>Schedule</th>
                                <th>Room</th>
                                <th>Enrollment</th>
                                <th>Year/Sem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($schedule = $schedulesResult->fetch_assoc()): 
                                $enrollmentPercent = $schedule['max_students'] > 0 
                                    ? ($schedule['capacity_enrolled'] / $schedule['max_students']) * 100 
                                    : 0;
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($schedule['subject_code']); ?></strong><br>
                                        <small><?php echo htmlspecialchars($schedule['subject_name']); ?></small><br>
                                        <small style="color: #666;"><?php echo $schedule['units']; ?> units</small>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($schedule['course_code'] ?? 'N/A'); ?></strong><br>
                                        <small><?php echo htmlspecialchars($schedule['section_code'] ?? 'No section'); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($schedule['section_name']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars($schedule['teacher_name']); ?><br>
                                        <span class="badge badge-<?php echo strtolower($schedule['teacher_role']); ?>">
                                            <?php echo ucfirst($schedule['teacher_role']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="schedule-time">
                                            <?php echo htmlspecialchars($schedule['schedule_day']); ?>
                                        </div>
                                        <small>
                                            <?php 
                                            echo date('g:i A', strtotime($schedule['schedule_time_start'])) . ' - ' . 
                                                 date('g:i A', strtotime($schedule['schedule_time_end'])); 
                                            ?>
                                        </small>
                                    </td>
                                    <td><?php echo htmlspecialchars($schedule['room'] ?? 'TBA'); ?></td>
                                    <td>
                                        <strong><?php echo $schedule['capacity_enrolled']; ?></strong> / <?php echo $schedule['max_students']; ?>
                                        <div class="enrollment-bar">
                                            <div class="enrollment-fill" style="width: <?php echo min($enrollmentPercent, 100); ?>%;"></div>
                                        </div>
                                        <div class="enrollment-text"><?php echo number_format($enrollmentPercent, 1); ?>% filled</div>
                                    </td>
                                    <td>
                                        Year <?php echo $schedule['year_level']; ?><br>
                                        <small>Sem <?php echo $schedule['semester']; ?></small>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📅</div>
                        <h3>No Class Schedules Found</h3>
                        <p>
                            <?php if ($filterCourse > 0 || !empty($searchTerm)): ?>
                                No schedules match your search criteria. Try adjusting your filters.
                            <?php else: ?>
                                No class schedules have been created for this college yet.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>