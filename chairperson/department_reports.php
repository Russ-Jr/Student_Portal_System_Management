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

// Get all school years for dropdown
$schoolYearsQuery = "SELECT * FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $conn->query($schoolYearsQuery);
$schoolYears = [];
while ($row = $schoolYearsResult->fetch_assoc()) {
    $schoolYears[] = $row;
}

// Get selected parameters
$selectedYearId = isset($_GET['school_year']) ? intval($_GET['school_year']) : $schoolYearId;
$selectedReport = isset($_GET['report_type']) ? sanitize($_GET['report_type']) : 'enrollment_summary';

$reportData = [];
$reportTitle = '';

// Generate Reports
if ($selectedYearId > 0) {
    if ($selectedReport === 'enrollment_summary') {
        $reportTitle = "Enrollment Summary by Year Level";
        
        $query = "
            SELECT 
                u.year_level,
                COUNT(DISTINCT u.id) as total_students,
                COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) as enrolled_students,
                COUNT(DISTINCT CASE WHEN sas.is_enrolled = 0 OR sas.is_enrolled IS NULL THEN u.id END) as not_enrolled,
                ROUND((COUNT(DISTINCT CASE WHEN sas.is_enrolled = 1 THEN u.id END) / NULLIF(COUNT(DISTINCT u.id), 0) * 100), 2) as enrollment_rate
            FROM users u
            LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
            WHERE u.role = 'student'
            AND u.is_active = 1
            AND u.college_id = ?
            AND u.course_id = ?
            GROUP BY u.year_level
            ORDER BY u.year_level
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iii", $selectedYearId, $chairCollegeId, $chairCourseId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $reportData[] = $row;
        }
        
    } elseif ($selectedReport === 'subject_performance') {
        $reportTitle = "Subject Performance Summary";
        
        $query = "
            SELECT 
                s.subject_code,
                s.subject_name,
                COUNT(DISTINCT g.id) as total_grades,
                ROUND(AVG(g.overall_grade), 2) as average_grade,
                SUM(CASE WHEN g.overall_grade >= 75 THEN 1 ELSE 0 END) as passing_count,
                SUM(CASE WHEN g.overall_grade < 75 THEN 1 ELSE 0 END) as failing_count,
                ROUND((SUM(CASE WHEN g.overall_grade >= 75 THEN 1 ELSE 0 END) / NULLIF(COUNT(g.id), 0) * 100), 2) as passing_rate
            FROM grades g
            INNER JOIN enrollments e ON g.enrollment_id = e.id
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN subjects s ON cs.subject_id = s.id
            WHERE cs.school_year_id = ?
            AND cs.college_id = ?
            AND cs.course_id = ?
            AND g.is_finalized = 1
            GROUP BY s.id
            ORDER BY s.subject_code
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iii", $selectedYearId, $chairCollegeId, $chairCourseId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $reportData[] = $row;
        }
        
    } elseif ($selectedReport === 'student_performance') {
        $reportTitle = "Student Performance List";
        
        $query = "
            SELECT 
                u.student_number,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                u.year_level,
                u.course_section,
                u.academic_status,
                sas.gpa,
                sas.total_units_earned
            FROM users u
            LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
            WHERE u.role = 'student'
            AND u.is_active = 1
            AND u.college_id = ?
            AND u.course_id = ?
            ORDER BY u.year_level, u.last_name, u.first_name
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iii", $selectedYearId, $chairCollegeId, $chairCourseId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $reportData[] = $row;
        }
        
    } elseif ($selectedReport === 'class_sections') {
        $reportTitle = "Class Sections Overview";
        
        $query = "
            SELECT 
                cs.section_name,
                s.subject_code,
                s.subject_name,
                CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
                cs.schedule_day,
                cs.schedule_time_start,
                cs.schedule_time_end,
                cs.room,
                cs.capacity_enrolled,
                cs.max_students,
                ROUND((cs.capacity_enrolled / cs.max_students * 100), 2) as utilization_rate
            FROM class_sections cs
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN users u ON cs.teacher_id = u.id
            WHERE cs.school_year_id = ?
            AND cs.college_id = ?
            AND cs.course_id = ?
            AND cs.is_active = 1
            ORDER BY cs.section_name, s.subject_code
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iii", $selectedYearId, $chairCollegeId, $chairCourseId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $reportData[] = $row;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Reports - <?php echo SITE_NAME; ?></title>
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
            gap: 15px;
            flex-wrap: wrap;
            align-items: center;
        }
        .filter-bar select {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 180px;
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
        .btn-success {
            background: var(--success);
            color: white;
        }
        .btn-success:hover {
            background: #229954;
        }

        .table-container {
            overflow-x: auto;
        }
        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .table th {
            text-align: left;
            padding: 12px 20px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
            white-space: nowrap;
        }
        .table td {
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td {
            border-bottom: none;
        }
        .table tbody tr:hover {
            background: #f8f9ff;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-warning { background: #fff3cd; color: #856404; }
        .badge-danger { background: #f8d7da; color: #721c24; }
        .badge-info { background: #d1ecf1; color: #0c5460; }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        .report-summary {
            padding: 20px 25px;
            text-align: center;
            color: var(--text-light);
            font-size: 13px;
            border-top: 1px solid var(--border);
        }
        .report-summary strong {
            color: var(--text-dark);
        }

        @media (max-width: 768px) {
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select, .filter-bar .btn {
                width: 100%;
            }
        }

        @media print {
            .navbar, .filter-bar, .btn { display: none !important; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: none !important; }
            .table th { background: #f0f0f0 !important; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Course Reports
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">Course Reports</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Generate Report</div>
                <button onclick="window.print()" class="btn btn-success">Print Report</button>
            </div>
            
            <form method="GET" class="filter-bar">
                <select name="school_year" required>
                    <option value="">Select School Year</option>
                    <?php foreach ($schoolYears as $year): ?>
                        <option value="<?php echo $year['id']; ?>" <?php echo $selectedYearId == $year['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($year['year_name'] . ' - ' . $year['semester']); ?>
                            <?php echo $year['is_active'] ? ' (Active)' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <select name="report_type" required>
                    <option value="enrollment_summary" <?php echo $selectedReport === 'enrollment_summary' ? 'selected' : ''; ?>>
                        Enrollment Summary
                    </option>
                    <option value="subject_performance" <?php echo $selectedReport === 'subject_performance' ? 'selected' : ''; ?>>
                        Subject Performance
                    </option>
                    <option value="student_performance" <?php echo $selectedReport === 'student_performance' ? 'selected' : ''; ?>>
                        Student Performance
                    </option>
                    <option value="class_sections" <?php echo $selectedReport === 'class_sections' ? 'selected' : ''; ?>>
                        Class Sections
                    </option>
                </select>
                
                <button type="submit" class="btn btn-primary">Generate</button>
            </form>

            <?php if ($selectedYearId > 0 && !empty($reportData)): ?>
                <div style="padding: 20px 25px; border-bottom: 1px solid var(--border);">
                    <h3 style="font-size: 15px; font-weight: 600; color: var(--text-dark);">
                        <?php echo htmlspecialchars($reportTitle); ?>
                    </h3>
                </div>
                
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <?php if ($selectedReport === 'enrollment_summary'): ?>
                                <tr>
                                    <th>Year Level</th>
                                    <th>Total Students</th>
                                    <th>Enrolled</th>
                                    <th>Not Enrolled</th>
                                    <th>Rate</th>
                                </tr>
                            <?php elseif ($selectedReport === 'subject_performance'): ?>
                                <tr>
                                    <th>Subject Code</th>
                                    <th>Subject Name</th>
                                    <th>Total Grades</th>
                                    <th>Average</th>
                                    <th>Passing</th>
                                    <th>Failing</th>
                                    <th>Pass Rate</th>
                                </tr>
                            <?php elseif ($selectedReport === 'student_performance'): ?>
                                <tr>
                                    <th>Student Number</th>
                                    <th>Name</th>
                                    <th>Year</th>
                                    <th>Section</th>
                                    <th>Status</th>
                                    <th>GPA</th>
                                    <th>Units Earned</th>
                                </tr>
                            <?php elseif ($selectedReport === 'class_sections'): ?>
                                <tr>
                                    <th>Section</th>
                                    <th>Subject</th>
                                    <th>Teacher</th>
                                    <th>Schedule</th>
                                    <th>Room</th>
                                    <th>Enrolled</th>
                                    <th>Capacity</th>
                                    <th>Rate</th>
                                </tr>
                            <?php endif; ?>
                        </thead>
                        <tbody>
                            <?php foreach ($reportData as $row): ?>
                                <tr>
                                    <?php if ($selectedReport === 'enrollment_summary'): ?>
                                        <td><strong>Year <?php echo $row['year_level']; ?></strong></td>
                                        <td><?php echo $row['total_students']; ?></td>
                                        <td><span class="badge badge-success"><?php echo $row['enrolled_students']; ?></span></td>
                                        <td><span class="badge badge-warning"><?php echo $row['not_enrolled']; ?></span></td>
                                        <td>
                                            <?php 
                                            $rate = $row['enrollment_rate'] ?? 0;
                                            $badgeClass = $rate >= 80 ? 'badge-success' : ($rate >= 50 ? 'badge-warning' : 'badge-danger');
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo number_format($rate, 1); ?>%</span>
                                        </td>
                                    <?php elseif ($selectedReport === 'subject_performance'): ?>
                                        <td><strong><?php echo htmlspecialchars($row['subject_code']); ?></strong></td>
                                        <td><?php echo htmlspecialchars($row['subject_name']); ?></td>
                                        <td><?php echo $row['total_grades']; ?></td>
                                        <td>
                                            <?php 
                                            $avg = $row['average_grade'] ?? 0;
                                            $badgeClass = $avg >= 75 ? 'badge-success' : 'badge-danger';
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo number_format($avg, 2); ?></span>
                                        </td>
                                        <td><?php echo $row['passing_count']; ?></td>
                                        <td><?php echo $row['failing_count']; ?></td>
                                        <td>
                                            <?php 
                                            $rate = $row['passing_rate'] ?? 0;
                                            $badgeClass = $rate >= 75 ? 'badge-success' : ($rate >= 60 ? 'badge-warning' : 'badge-danger');
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo number_format($rate, 1); ?>%</span>
                                        </td>
                                    <?php elseif ($selectedReport === 'student_performance'): ?>
                                        <td><?php echo htmlspecialchars($row['student_number']); ?></td>
                                        <td><?php echo htmlspecialchars($row['student_name']); ?></td>
                                        <td>Year <?php echo $row['year_level']; ?></td>
                                        <td><?php echo htmlspecialchars($row['course_section'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($row['academic_status']); ?></td>
                                        <td>
                                            <?php 
                                            $gpa = $row['gpa'] ?? 0;
                                            $badgeClass = $gpa >= 2.5 ? 'badge-success' : 'badge-warning';
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo $gpa > 0 ? number_format($gpa, 2) : 'N/A'; ?></span>
                                        </td>
                                        <td><?php echo $row['total_units_earned'] ?? 0; ?></td>
                                    <?php elseif ($selectedReport === 'class_sections'): ?>
                                        <td><strong><?php echo htmlspecialchars($row['section_name']); ?></strong></td>
                                        <td>
                                            <?php echo htmlspecialchars($row['subject_code']); ?><br>
                                            <small style="color: #999;"><?php echo htmlspecialchars($row['subject_name']); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($row['teacher_name']); ?></td>
                                        <td>
                                            <?php echo htmlspecialchars($row['schedule_day']); ?><br>
                                            <small style="color: #999;">
                                                <?php echo date('g:i A', strtotime($row['schedule_time_start'])); ?> - 
                                                <?php echo date('g:i A', strtotime($row['schedule_time_end'])); ?>
                                            </small>
                                        </td>
                                        <td><?php echo htmlspecialchars($row['room'] ?? 'TBA'); ?></td>
                                        <td><?php echo $row['capacity_enrolled']; ?></td>
                                        <td><?php echo $row['max_students']; ?></td>
                                        <td>
                                            <?php 
                                            $rate = $row['utilization_rate'] ?? 0;
                                            $badgeClass = $rate >= 80 ? 'badge-success' : ($rate >= 50 ? 'badge-warning' : 'badge-info');
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo number_format($rate, 1); ?>%</span>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div class="report-summary">
                    Total Records: <strong><?php echo count($reportData); ?></strong>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <p>No data available for the selected report</p>
                    <p style="margin-top: 10px; font-size: 12px;">
                        Select a school year and report type, then click Generate
                    </p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>