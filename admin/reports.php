<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$reportType = isset($_GET['type']) ? sanitize($_GET['type']) : '';
$schoolYearFilter = isset($_GET['school_year']) ? intval($_GET['school_year']) : 0;

// Get school years for filter
$schoolYearsQuery = "SELECT id, year_name, semester FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $db->query($schoolYearsQuery);
$schoolYears = [];
while ($row = $schoolYearsResult->fetch_assoc()) {
    $schoolYears[] = $row;
}

$reportData = [];
$reportTitle = '';

if ($reportType) {
    $yearCondition = $schoolYearFilter > 0 ? "AND cs.school_year_id = '$schoolYearFilter'" : "";
    
    switch ($reportType) {
        case 'failing_students':
            $reportTitle = 'Failing Students Report';
            $query = "SELECT 
                u.user_id,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                u.email,
                s.subject_code,
                s.subject_name,
                cs.section_name,
                g.overall_grade,
                g.letter_grade,
                sy.year_name,
                sy.semester
            FROM grades g
            INNER JOIN enrollments e ON g.enrollment_id = e.id
            INNER JOIN users u ON e.student_id = u.id
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            WHERE g.overall_grade < 70 AND g.is_finalized = 1 $yearCondition
            ORDER BY u.last_name, u.first_name, s.subject_code";
            $reportData = $db->query($query);
            break;
            
        case 'grade_summary':
            $reportTitle = 'Grade Summary Report';
            $query = "SELECT 
                u.user_id,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                COUNT(g.id) as total_subjects,
                AVG(g.overall_grade) as gpa,
                SUM(CASE WHEN g.overall_grade >= 70 THEN 1 ELSE 0 END) as passed_subjects,
                SUM(CASE WHEN g.overall_grade < 70 THEN 1 ELSE 0 END) as failed_subjects,
                sy.year_name,
                sy.semester
            FROM enrollments e
            INNER JOIN users u ON e.student_id = u.id
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            LEFT JOIN grades g ON e.id = g.enrollment_id AND g.is_finalized = 1
            WHERE e.status = 'enrolled' $yearCondition
            GROUP BY u.id, sy.id
            HAVING total_subjects > 0
            ORDER BY gpa DESC";
            $reportData = $db->query($query);
            break;
            
        case 'enrollment_summary':
            $reportTitle = 'Enrollment Summary Report';
            $query = "SELECT 
                s.subject_code,
                s.subject_name,
                cs.section_name,
                CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
                cs.max_students,
                COUNT(e.id) as enrolled_count,
                (cs.max_students - COUNT(e.id)) as available_slots,
                sy.year_name,
                sy.semester
            FROM class_sections cs
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN users t ON cs.teacher_id = t.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
            WHERE cs.is_active = 1 $yearCondition
            GROUP BY cs.id
            ORDER BY s.subject_code, cs.section_name";
            $reportData = $db->query($query);
            break;
            
        case 'teacher_load':
            $reportTitle = 'Teacher Load Report';
            $query = "SELECT 
                t.user_id,
                CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
                t.email,
                COUNT(DISTINCT cs.id) as total_classes,
                COUNT(DISTINCT e.id) as total_students,
                SUM(s.units) as total_units,
                sy.year_name,
                sy.semester
            FROM users t
            INNER JOIN class_sections cs ON t.id = cs.teacher_id AND cs.is_active = 1
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
            WHERE t.role = 'teacher' AND t.is_active = 1 $yearCondition
            GROUP BY t.id, sy.id
            ORDER BY total_units DESC, teacher_name";
            $reportData = $db->query($query);
            break;
            
        case 'honor_students':
            $reportTitle = 'Honor Students (GPA ≥ 90)';
            $query = "SELECT 
                u.user_id,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                u.email,
                COUNT(g.id) as total_subjects,
                AVG(g.overall_grade) as gpa,
                sy.year_name,
                sy.semester
            FROM enrollments e
            INNER JOIN users u ON e.student_id = u.id
            INNER JOIN class_sections cs ON e.class_section_id = cs.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            INNER JOIN grades g ON e.id = g.enrollment_id AND g.is_finalized = 1
            WHERE e.status = 'enrolled' $yearCondition
            GROUP BY u.id, sy.id
            HAVING gpa >= 90
            ORDER BY gpa DESC";
            $reportData = $db->query($query);
            break;
            
        case 'class_performance':
            $reportTitle = 'Class Performance Report';
            $query = "SELECT 
                s.subject_code,
                s.subject_name,
                cs.section_name,
                CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
                COUNT(g.id) as total_graded,
                AVG(g.overall_grade) as class_average,
                MIN(g.overall_grade) as lowest_grade,
                MAX(g.overall_grade) as highest_grade,
                SUM(CASE WHEN g.overall_grade >= 70 THEN 1 ELSE 0 END) as passed_count,
                SUM(CASE WHEN g.overall_grade < 70 THEN 1 ELSE 0 END) as failed_count,
                sy.year_name,
                sy.semester
            FROM class_sections cs
            INNER JOIN subjects s ON cs.subject_id = s.id
            INNER JOIN users t ON cs.teacher_id = t.id
            INNER JOIN school_years sy ON cs.school_year_id = sy.id
            INNER JOIN enrollments e ON cs.id = e.class_section_id
            INNER JOIN grades g ON e.id = g.enrollment_id AND g.is_finalized = 1
            WHERE cs.is_active = 1 $yearCondition
            GROUP BY cs.id
            ORDER BY class_average DESC";
            $reportData = $db->query($query);
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - <?php echo SITE_NAME; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f5f7fa;
        }
        
        .navbar {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 20px;
        }
        
        .navbar-left {
            display:flex; 
            align-items:center; 
            gap:10px;
        }

        .navbar-right a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 8px 20px;
            border-radius: 5px;
            text-decoration: none;
            transition: background 0.3s;
        }
        
        .navbar-right a:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container { 
            margin: 30px;
        }
        
        .section {
            background: white;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        
        .page-header {
            margin-bottom: 30px;
        }
        
        .page-title {
            font-size: 28px;
            color: #333;
            margin-bottom: 10px;
        }
        
        .report-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }
        
        .report-card {
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            padding: 20px;
            transition: all 0.3s;
            cursor: pointer;
            text-decoration: none;
            color: inherit;
            display: block;
        }
        
        .report-card:hover {
            border-color: #e74c3c;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            transform: translateY(-3px);
        }
        
        .report-icon {
            font-size: 48px;
            margin-bottom: 15px;
        }
        
        .report-name {
            font-size: 18px;
            font-weight: 600;
            color: #333;
            margin-bottom: 8px;
        }
        
        .report-desc {
            font-size: 14px;
            color: #666;
        }
        
        .filter-section {
            display: flex;
            gap: 15px;
            margin-bottom: 20px;
            flex-wrap: wrap;
            align-items: end;
        }
        
        .filter-group {
            flex: 1;
            min-width: 200px;
        }
        
        .filter-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 500;
            font-size: 14px;
        }
        
        .filter-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        
        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            display: inline-block;
        }
        
        .btn-primary { background-color: #0D6EFD; color: white; }  
        .btn-primary:hover { background-color: #0051cbff; }
        
        .btn-success {
            background-color: #27ae60;
            color: white;
        }
        
        .btn-success:hover {
            background-color: #229954;
        }
        
        .table-container {
            overflow-x: auto;
        }
        
        .table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }
        
        .table thead {
            background-color: #f8f9fa;
        }
        
        .table th {
            padding: 12px;
            text-align: left;
            font-weight: 600;
            color: #555;
            font-size: 14px;
            border-bottom: 2px solid #dee2e6;
        }
        
        .table td {
            padding: 12px;
            border-bottom: 1px solid #f0f0f0;
            font-size: 14px;
        }
        
        .table tbody tr:hover {
            background-color: #f8f9ff;
        }
        
        .badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .badge-excellent { background-color: #d4edda; color: #155724; }
        .badge-good { background-color: #d1ecf1; color: #0c5460; }
        .badge-average { background-color: #fff3cd; color: #856404; }
        .badge-poor { background-color: #f8d7da; color: #721c24; }
        
        .stat-highlight {
            font-weight: 600;
            font-size: 16px;
        }
        
        .no-data {
            text-align: center;
            padding: 40px;
            color: #999;
        }
        
        @media print {
            .navbar, .filter-section, .btn { display: none !important; }
            body { background: white; }
            .section { box-shadow: none; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>📊 System Reports</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <?php if (!$reportType): ?>
            <div class="section">
                <div class="page-header">
                    <h1 class="page-title">Generate Reports</h1>
                    <p style="color: #666;">Select a report type to view system analytics</p>
                </div>
                
                <div class="report-grid">
                    <a href="?type=failing_students" class="report-card">
                        <div class="report-icon">📉</div>
                        <div class="report-name">Failing Students</div>
                        <div class="report-desc">List of students with grades below 70%</div>
                    </a>
                    
                    <a href="?type=grade_summary" class="report-card">
                        <div class="report-icon">📋</div>
                        <div class="report-name">Grade Summary</div>
                        <div class="report-desc">Overall student performance with GPA</div>
                    </a>
                    
                    <a href="?type=enrollment_summary" class="report-card">
                        <div class="report-icon">📝</div>
                        <div class="report-name">Enrollment Summary</div>
                        <div class="report-desc">Class enrollment status and capacity</div>
                    </a>
                    
                    <a href="?type=teacher_load" class="report-card">
                        <div class="report-icon">👨‍🏫</div>
                        <div class="report-name">Teacher Load</div>
                        <div class="report-desc">Teaching assignments and student count</div>
                    </a>
                    
                    <a href="?type=honor_students" class="report-card">
                        <div class="report-icon">🏆</div>
                        <div class="report-name">Honor Students</div>
                        <div class="report-desc">Students with GPA of 90 or higher</div>
                    </a>
                    
                    <a href="?type=class_performance" class="report-card">
                        <div class="report-icon">📊</div>
                        <div class="report-name">Class Performance</div>
                        <div class="report-desc">Average grades per class section</div>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <div class="section">
                <div class="page-header">
                    <h1 class="page-title"><?php echo $reportTitle; ?></h1>
                    <p style="color: #666;">Generated on <?php echo date('F d, Y g:i A'); ?></p>
                </div>
                
                <form method="GET" action="">
                    <input type="hidden" name="type" value="<?php echo htmlspecialchars($reportType); ?>">
                    <div class="filter-section">
                        <div class="filter-group">
                            <label>Filter by School Year:</label>
                            <select name="school_year" onchange="this.form.submit()">
                                <option value="0">All School Years</option>
                                <?php foreach ($schoolYears as $year): ?>
                                    <option value="<?php echo $year['id']; ?>" <?php echo $schoolYearFilter == $year['id'] ? 'selected' : ''; ?>>
                                        <?php echo $year['year_name']; ?> - <?php echo $year['semester']; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <button type="button" onclick="window.print()" class="btn btn-success">🖨️ Print Report</button>
                            <a href="reports.php" class="btn btn-primary">← Back to Reports</a>
                        </div>
                    </div>
                </form>
            </div>
            
            <div class="section">
                <?php if ($reportData && $reportData->num_rows > 0): ?>
                    <div class="table-container">
                        <table class="table">
                            <thead>
                                <tr>
                                    <?php
                                    // Get column names
                                    $firstRow = $reportData->fetch_assoc();
                                    $reportData->data_seek(0);
                                    foreach (array_keys($firstRow) as $column) {
                                        echo '<th>' . ucwords(str_replace('_', ' ', $column)) . '</th>';
                                    }
                                    ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($row = $reportData->fetch_assoc()): ?>
                                    <tr>
                                        <?php foreach ($row as $key => $value): ?>
                                            <td>
                                                <?php
                                                if (in_array($key, ['gpa', 'overall_grade', 'class_average', 'lowest_grade', 'highest_grade'])) {
                                                    $grade = floatval($value);
                                                    $badgeClass = '';
                                                    if ($grade >= 90) $badgeClass = 'badge-excellent';
                                                    elseif ($grade >= 80) $badgeClass = 'badge-good';
                                                    elseif ($grade >= 70) $badgeClass = 'badge-average';
                                                    else $badgeClass = 'badge-poor';
                                                    echo '<span class="badge ' . $badgeClass . '">' . number_format($grade, 2) . '</span>';
                                                } else {
                                                    echo htmlspecialchars($value ?? '-');
                                                }
                                                ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                        <p style="margin-top: 20px; text-align: center; color: #666;">
                            Total Records: <strong><?php echo $reportData->num_rows; ?></strong>
                        </p>
                    </div>
                <?php else: ?>
                    <div class="no-data">No data available for this report</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>