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

// Handle report generation
$reportType = isset($_GET['report_type']) ? $_GET['report_type'] : '';
$reportFormat = isset($_GET['format']) ? $_GET['format'] : 'view';
$filterSchoolYear = isset($_GET['school_year_id']) ? (int)$_GET['school_year_id'] : $schoolYearId;
$filterCollege = isset($_GET['college_id']) ? (int)$_GET['college_id'] : null;
$filterCourse = isset($_GET['course_id']) ? (int)$_GET['course_id'] : null;
$filterStatus = isset($_GET['status']) ? trim($_GET['status']) : '';
$filterDateFrom = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$filterDateTo = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
$filterYearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : null;

// Get all school years for filter
$schoolYearsQuery = "SELECT * FROM school_years ORDER BY start_date DESC";
$schoolYearsResult = $conn->query($schoolYearsQuery);

// Get all colleges for filter
$collegesQuery = "SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $conn->query($collegesQuery);

// Get all courses for filter
$coursesQuery = "SELECT c.*, col.college_name 
                 FROM courses c 
                 LEFT JOIN colleges col ON c.college_id = col.id 
                 WHERE c.is_active = 1 
                 ORDER BY col.college_name, c.course_name";
$coursesResult = $conn->query($coursesQuery);

// Report generation logic
$reportData = [];
$reportTitle = '';
$reportColumns = [];
$reportSummary = [];

if ($reportType && $reportFormat === 'view') {
    switch ($reportType) {
        case 'enrollment_summary':
            $reportTitle = 'Enrollment Summary Report';
            $reportColumns = ['College', 'Course', 'Total Students', 'Enrolled', 'Pending', 'Dropped'];
            
            $query = "
                SELECT 
                    col.college_name,
                    c.course_name,
                    COUNT(DISTINCT u.id) as total_students,
                    COUNT(DISTINCT CASE WHEN e.status = 'enrolled' AND e.is_approved = 1 THEN e.id END) as enrolled_count,
                    COUNT(DISTINCT CASE WHEN e.status = 'enrolled' AND e.is_approved = 0 THEN e.id END) as pending_count,
                    COUNT(DISTINCT CASE WHEN e.status = 'dropped' THEN e.id END) as dropped_count
                FROM users u
                LEFT JOIN enrollments e ON u.id = e.student_id
                LEFT JOIN class_sections cs ON e.class_section_id = cs.id
                LEFT JOIN courses c ON u.course_id = c.id
                LEFT JOIN colleges col ON u.college_id = col.id
                WHERE u.role = 'student' 
                    AND u.is_active = 1
                    AND cs.school_year_id = ?
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND u.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            if ($filterCourse) {
                $query .= " AND u.course_id = ?";
                $params[] = $filterCourse;
                $types .= 'i';
            }
            
            $query .= " GROUP BY col.college_name, c.course_name ORDER BY col.college_name, c.course_name";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalStudents = 0;
            $totalEnrolled = 0;
            $totalPending = 0;
            $totalDropped = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['college_name'] ?? 'N/A',
                    $row['course_name'] ?? 'N/A',
                    $row['total_students'],
                    $row['enrolled_count'],
                    $row['pending_count'],
                    $row['dropped_count']
                ];
                $totalStudents += $row['total_students'];
                $totalEnrolled += $row['enrolled_count'];
                $totalPending += $row['pending_count'];
                $totalDropped += $row['dropped_count'];
            }
            
            $reportSummary = [
                'Total Students' => $totalStudents,
                'Total Enrolled' => $totalEnrolled,
                'Total Pending' => $totalPending,
                'Total Dropped' => $totalDropped
            ];
            break;
            
        case 'student_demographics':
            $reportTitle = 'Student Demographics Report';
            $reportColumns = ['College', 'Course', 'Year Level', 'Male', 'Female', 'Total'];
            
            $query = "
                SELECT 
                    col.college_name,
                    c.course_name,
                    u.year_level,
                    COUNT(CASE WHEN sa.gender = 'Male' THEN 1 END) as male_count,
                    COUNT(CASE WHEN sa.gender = 'Female' THEN 1 END) as female_count,
                    COUNT(*) as total
                FROM users u
                LEFT JOIN courses c ON u.course_id = c.id
                LEFT JOIN colleges col ON u.college_id = col.id
                LEFT JOIN student_applications sa ON u.student_number = sa.student_number
                WHERE u.role = 'student' AND u.is_active = 1
            ";
            
            $params = [];
            $types = '';
            
            if ($filterCollege) {
                $query .= " AND u.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            if ($filterCourse) {
                $query .= " AND u.course_id = ?";
                $params[] = $filterCourse;
                $types .= 'i';
            }
            
            if ($filterYearLevel) {
                $query .= " AND u.year_level = ?";
                $params[] = $filterYearLevel;
                $types .= 'i';
            }
            
            $query .= " GROUP BY col.college_name, c.course_name, u.year_level ORDER BY col.college_name, c.course_name, u.year_level";
            
            if (!empty($params)) {
                $stmt = $conn->prepare($query);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $result = $stmt->get_result();
            } else {
                $result = $conn->query($query);
            }
            
            $totalMale = 0;
            $totalFemale = 0;
            $grandTotal = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['college_name'] ?? 'N/A',
                    $row['course_name'] ?? 'N/A',
                    'Year ' . ($row['year_level'] ?? 'N/A'),
                    $row['male_count'],
                    $row['female_count'],
                    $row['total']
                ];
                $totalMale += $row['male_count'];
                $totalFemale += $row['female_count'];
                $grandTotal += $row['total'];
            }
            
            $reportSummary = [
                'Total Male' => $totalMale,
                'Total Female' => $totalFemale,
                'Grand Total' => $grandTotal,
                'Male %' => $grandTotal > 0 ? round(($totalMale / $grandTotal) * 100, 2) . '%' : '0%',
                'Female %' => $grandTotal > 0 ? round(($totalFemale / $grandTotal) * 100, 2) . '%' : '0%'
            ];
            break;
            
        case 'faculty_load':
            $reportTitle = 'Faculty Teaching Load Report';
            $reportColumns = ['Faculty Name', 'Role', 'College', 'Total Classes', 'Total Students', 'Total Units'];
            
            $query = "
                SELECT 
                    u.id as faculty_id,
                    CONCAT(u.first_name, ' ', u.last_name) as faculty_name,
                    u.role,
                    col.college_name,
                    COUNT(DISTINCT cs.id) as total_classes,
                    SUM(cs.capacity_enrolled) as total_students,
                    SUM(s.units) as total_units
                FROM users u
                INNER JOIN class_sections cs ON u.id = cs.teacher_id
                INNER JOIN subjects s ON cs.subject_id = s.id
                LEFT JOIN colleges col ON cs.college_id = col.id
                WHERE u.role IN ('teacher', 'professor', 'chairperson', 'dean')
                    AND cs.is_active = 1
                    AND cs.school_year_id = ?
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND cs.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            $query .= " GROUP BY u.id ORDER BY total_units DESC";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalClasses = 0;
            $totalStudents = 0;
            $totalUnits = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['faculty_name'],
                    ucfirst($row['role']),
                    $row['college_name'] ?? 'N/A',
                    $row['total_classes'],
                    $row['total_students'],
                    $row['total_units']
                ];
                $totalClasses += $row['total_classes'];
                $totalStudents += $row['total_students'];
                $totalUnits += $row['total_units'];
            }
            
            $reportSummary = [
                'Total Faculty' => count($reportData),
                'Total Classes' => $totalClasses,
                'Total Students' => $totalStudents,
                'Total Units' => $totalUnits,
                'Avg Units/Faculty' => count($reportData) > 0 ? round($totalUnits / count($reportData), 2) : 0
            ];
            break;
            
        case 'class_utilization':
            $reportTitle = 'Class Utilization Report';
            $reportColumns = ['Section', 'Subject', 'Teacher', 'Max Students', 'Enrolled', 'Available', 'Utilization %'];
            
            $query = "
                SELECT 
                    cs.section_name,
                    CONCAT(s.subject_code, ' - ', s.subject_name) as subject,
                    CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
                    cs.max_students,
                    cs.capacity_enrolled,
                    (cs.max_students - cs.capacity_enrolled) as available,
                    ROUND((cs.capacity_enrolled / cs.max_students * 100), 2) as utilization
                FROM class_sections cs
                INNER JOIN subjects s ON cs.subject_id = s.id
                INNER JOIN users u ON cs.teacher_id = u.id
                WHERE cs.is_active = 1 AND cs.school_year_id = ?
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND cs.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            $query .= " ORDER BY utilization DESC";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalMax = 0;
            $totalEnrolled = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['section_name'],
                    $row['subject'],
                    $row['teacher_name'],
                    $row['max_students'],
                    $row['capacity_enrolled'],
                    $row['available'],
                    number_format($row['utilization'], 2) . '%'
                ];
                $totalMax += $row['max_students'];
                $totalEnrolled += $row['capacity_enrolled'];
            }
            
            $overallUtilization = $totalMax > 0 ? round(($totalEnrolled / $totalMax) * 100, 2) : 0;
            
            $reportSummary = [
                'Total Classes' => count($reportData),
                'Total Capacity' => $totalMax,
                'Total Enrolled' => $totalEnrolled,
                'Total Available' => $totalMax - $totalEnrolled,
                'Overall Utilization' => $overallUtilization . '%'
            ];
            break;
            
        case 'application_statistics':
            $reportTitle = 'Application Statistics Report';
            $reportColumns = ['College', 'Course', 'Pending', 'Under Review', 'Scheduled', 'Passed', 'Failed', 'Enrolled', 'Total'];
            
            $query = "
                SELECT 
                    col.college_name,
                    c.course_name,
                    COUNT(CASE WHEN sa.application_status = 'pending' THEN 1 END) as pending,
                    COUNT(CASE WHEN sa.application_status = 'under_review' THEN 1 END) as under_review,
                    COUNT(CASE WHEN sa.exam_status = 'scheduled' THEN 1 END) as scheduled,
                    COUNT(CASE WHEN sa.exam_status = 'passed' THEN 1 END) as passed,
                    COUNT(CASE WHEN sa.exam_status = 'failed' THEN 1 END) as failed,
                    COUNT(CASE WHEN sa.application_status = 'enrolled' THEN 1 END) as enrolled,
                    COUNT(*) as total
                FROM student_applications sa
                LEFT JOIN colleges col ON sa.selected_college_id = col.id
                LEFT JOIN courses c ON sa.first_choice_course_id = c.id
                WHERE 1=1
            ";
            
            $params = [];
            $types = '';
            
            if ($filterCollege) {
                $query .= " AND sa.selected_college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            if ($filterDateFrom) {
                $query .= " AND DATE(sa.application_date) >= ?";
                $params[] = $filterDateFrom;
                $types .= 's';
            }
            
            if ($filterDateTo) {
                $query .= " AND DATE(sa.application_date) <= ?";
                $params[] = $filterDateTo;
                $types .= 's';
            }
            
            $query .= " GROUP BY col.college_name, c.course_name ORDER BY total DESC";
            
            if (!empty($params)) {
                $stmt = $conn->prepare($query);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $result = $stmt->get_result();
            } else {
                $result = $conn->query($query);
            }
            
            $sumPending = 0;
            $sumUnderReview = 0;
            $sumScheduled = 0;
            $sumPassed = 0;
            $sumFailed = 0;
            $sumEnrolled = 0;
            $sumTotal = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['college_name'] ?? 'N/A',
                    $row['course_name'] ?? 'N/A',
                    $row['pending'],
                    $row['under_review'],
                    $row['scheduled'],
                    $row['passed'],
                    $row['failed'],
                    $row['enrolled'],
                    $row['total']
                ];
                $sumPending += $row['pending'];
                $sumUnderReview += $row['under_review'];
                $sumScheduled += $row['scheduled'];
                $sumPassed += $row['passed'];
                $sumFailed += $row['failed'];
                $sumEnrolled += $row['enrolled'];
                $sumTotal += $row['total'];
            }
            
            $reportSummary = [
                'Total Applications' => $sumTotal,
                'Pending' => $sumPending,
                'Under Review' => $sumUnderReview,
                'Scheduled' => $sumScheduled,
                'Passed' => $sumPassed,
                'Failed' => $sumFailed,
                'Enrolled' => $sumEnrolled,
                'Pass Rate' => $sumTotal > 0 ? round(($sumPassed / $sumTotal) * 100, 2) . '%' : '0%'
            ];
            break;
            
        case 'grade_distribution':
            $reportTitle = 'Grade Distribution Report';
            $reportColumns = ['Subject', 'Section', 'Teacher', 'Students', 'Average Grade', 'Passing Rate'];
            
            $query = "
                SELECT 
                    CONCAT(s.subject_code, ' - ', s.subject_name) as subject,
                    cs.section_name,
                    CONCAT(u.first_name, ' ', u.last_name) as teacher_name,
                    COUNT(DISTINCT e.student_id) as student_count,
                    ROUND(AVG(g.overall_grade), 2) as avg_grade,
                    ROUND((COUNT(CASE WHEN g.overall_grade >= 75 THEN 1 END) / COUNT(*) * 100), 2) as passing_rate
                FROM class_sections cs
                INNER JOIN subjects s ON cs.subject_id = s.id
                INNER JOIN users u ON cs.teacher_id = u.id
                INNER JOIN enrollments e ON cs.id = e.class_section_id
                LEFT JOIN grades g ON e.id = g.enrollment_id
                WHERE cs.school_year_id = ?
                    AND g.is_finalized = 1
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND cs.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            $query .= " GROUP BY cs.id HAVING avg_grade IS NOT NULL ORDER BY avg_grade DESC";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalStudents = 0;
            $totalGrade = 0;
            $classCount = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['subject'],
                    $row['section_name'],
                    $row['teacher_name'],
                    $row['student_count'],
                    number_format($row['avg_grade'], 2),
                    number_format($row['passing_rate'], 2) . '%'
                ];
                $totalStudents += $row['student_count'];
                $totalGrade += $row['avg_grade'];
                $classCount++;
            }
            
            $reportSummary = [
                'Total Classes' => $classCount,
                'Total Students' => $totalStudents,
                'Overall Average' => $classCount > 0 ? number_format($totalGrade / $classCount, 2) : '0.00',
                'Avg Students/Class' => $classCount > 0 ? round($totalStudents / $classCount, 2) : 0
            ];
            break;
            
        case 'student_progress':
            $reportTitle = 'Student Academic Progress Report';
            $reportColumns = ['Student Number', 'Student Name', 'Course', 'Year Level', 'GPA', 'Units Earned', 'Status'];
            
            $query = "
                SELECT 
                    u.student_number,
                    CONCAT(u.first_name, ' ', u.last_name) as student_name,
                    c.course_name,
                    u.year_level,
                    sas.gpa,
                    sas.total_units_earned,
                    u.academic_status
                FROM users u
                LEFT JOIN courses c ON u.course_id = c.id
                LEFT JOIN student_academic_status sas ON u.id = sas.student_id
                WHERE u.role = 'student' 
                    AND u.is_active = 1
                    AND sas.school_year_id = ?
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND u.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            if ($filterCourse) {
                $query .= " AND u.course_id = ?";
                $params[] = $filterCourse;
                $types .= 'i';
            }
            
            if ($filterStatus) {
                $query .= " AND u.academic_status = ?";
                $params[] = $filterStatus;
                $types .= 's';
            }
            
            $query .= " ORDER BY c.course_name, u.year_level, u.student_number";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalGPA = 0;
            $totalUnits = 0;
            $studentCount = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['student_number'] ?? 'N/A',
                    $row['student_name'],
                    $row['course_name'] ?? 'N/A',
                    'Year ' . ($row['year_level'] ?? 'N/A'),
                    number_format($row['gpa'] ?? 0, 2),
                    $row['total_units_earned'] ?? 0,
                    ucfirst($row['academic_status'])
                ];
                $totalGPA += $row['gpa'] ?? 0;
                $totalUnits += $row['total_units_earned'] ?? 0;
                $studentCount++;
            }
            
            $reportSummary = [
                'Total Students' => $studentCount,
                'Average GPA' => $studentCount > 0 ? number_format($totalGPA / $studentCount, 2) : '0.00',
                'Total Units Earned' => $totalUnits,
                'Avg Units/Student' => $studentCount > 0 ? round($totalUnits / $studentCount, 2) : 0
            ];
            break;
            
        case 'section_distribution':
            $reportTitle = 'Course Section Distribution Report';
            $reportColumns = ['College', 'Course', 'Section', 'Year Level', 'Max Students', 'Enrolled', 'Available', 'Utilization %'];
            
            $query = "
                SELECT 
                    col.college_name,
                    c.course_name,
                    cs.section_code,
                    cs.year_level,
                    cs.max_students,
                    cs.current_enrolled,
                    (cs.max_students - cs.current_enrolled) as available,
                    ROUND((cs.current_enrolled / cs.max_students * 100), 2) as utilization
                FROM course_sections cs
                INNER JOIN courses c ON cs.course_id = c.id
                INNER JOIN colleges col ON cs.college_id = col.id
                WHERE cs.is_active = 1 AND cs.school_year_id = ?
            ";
            
            $params = [$filterSchoolYear];
            $types = 'i';
            
            if ($filterCollege) {
                $query .= " AND cs.college_id = ?";
                $params[] = $filterCollege;
                $types .= 'i';
            }
            
            if ($filterCourse) {
                $query .= " AND cs.course_id = ?";
                $params[] = $filterCourse;
                $types .= 'i';
            }
            
            $query .= " ORDER BY col.college_name, c.course_name, cs.year_level";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $totalMax = 0;
            $totalEnrolled = 0;
            $sectionCount = 0;
            
            while ($row = $result->fetch_assoc()) {
                $reportData[] = [
                    $row['college_name'],
                    $row['course_name'],
                    $row['section_code'],
                    'Year ' . $row['year_level'],
                    $row['max_students'],
                    $row['current_enrolled'],
                    $row['available'],
                    number_format($row['utilization'], 2) . '%'
                ];
                $totalMax += $row['max_students'];
                $totalEnrolled += $row['current_enrolled'];
                $sectionCount++;
            }
            
            $overallUtilization = $totalMax > 0 ? round(($totalEnrolled / $totalMax) * 100, 2) : 0;
            
            $reportSummary = [
                'Total Sections' => $sectionCount,
                'Total Capacity' => $totalMax,
                'Total Enrolled' => $totalEnrolled,
                'Total Available' => $totalMax - $totalEnrolled,
                'Overall Utilization' => $overallUtilization . '%'
            ];
            break;
    }
}

// CSV Export
if ($reportType && $reportFormat === 'csv' && !empty($reportData)) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . strtolower(str_replace(' ', '_', $reportTitle)) . '_' . date('Y-m-d_His') . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Add report header info
    fputcsv($output, ['Report:', $reportTitle]);
    fputcsv($output, ['Generated:', date('F d, Y h:i A')]);
    fputcsv($output, ['School Year:', $activeSchoolYear ? $activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester'] : 'N/A']);
    fputcsv($output, []); // Empty line
    
    // Column headers
    fputcsv($output, $reportColumns);
    
    // Data rows
    foreach ($reportData as $row) {
        fputcsv($output, $row);
    }
    
    // Summary
    if (!empty($reportSummary)) {
        fputcsv($output, []); // Empty line
        fputcsv($output, ['Summary']);
        foreach ($reportSummary as $key => $value) {
            fputcsv($output, [$key, $value]);
        }
    }
    
    fclose($output);
    exit();
}

// PDF Export (HTML print version)
if ($reportType && $reportFormat === 'pdf' && !empty($reportData)) {
    header('Content-Type: text/html');
    echo '<!DOCTYPE html>
    <html>
    <head>
        <title>' . htmlspecialchars($reportTitle) . '</title>
        <style>
            @media print {
                body { margin: 0; padding: 20px; }
                .no-print { display: none; }
            }
            body { font-family: Arial, sans-serif; font-size: 11px; }
            h1 { text-align: center; margin-bottom: 10px; font-size: 18px; }
            .header-info { text-align: center; margin-bottom: 20px; font-size: 10px; color: #666; }
            table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            th { background: #2c3e50; color: white; padding: 8px; text-align: left; font-size: 10px; }
            td { padding: 6px; border-bottom: 1px solid #ddd; font-size: 10px; }
            tr:nth-child(even) { background: #f8f9fa; }
            .summary { margin-top: 30px; padding: 15px; background: #f8f9fa; border-left: 4px solid #2c3e50; }
            .summary h3 { margin-top: 0; font-size: 14px; }
            .summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; }
            .summary-item { padding: 10px; background: white; border-radius: 4px; }
            .summary-label { font-size: 9px; color: #666; text-transform: uppercase; }
            .summary-value { font-size: 16px; font-weight: bold; color: #2c3e50; }
            @page { size: landscape; }
        </style>
    </head>
    <body>
        <h1>' . htmlspecialchars($reportTitle) . '</h1>
        <div class="header-info">
            <p><strong>Generated:</strong> ' . date('F d, Y h:i A') . ' | <strong>School Year:</strong> ' . ($activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A') . '</p>
        </div>
        <table>
            <thead>
                <tr>';
    foreach ($reportColumns as $col) {
        echo '<th>' . htmlspecialchars($col) . '</th>';
    }
    echo '</tr>
            </thead>
            <tbody>';
    foreach ($reportData as $row) {
        echo '<tr>';
        foreach ($row as $cell) {
            echo '<td>' . htmlspecialchars($cell) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody>
        </table>';
    
    if (!empty($reportSummary)) {
        echo '<div class="summary">
            <h3>Summary</h3>
            <div class="summary-grid">';
        foreach ($reportSummary as $key => $value) {
            echo '<div class="summary-item">
                <div class="summary-label">' . htmlspecialchars($key) . '</div>
                <div class="summary-value">' . htmlspecialchars($value) . '</div>
            </div>';
        }
        echo '</div></div>';
    }
    
    echo '<script>window.onload = function() { window.print(); }</script>
    </body>
    </html>';
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Reports - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1600px; margin: 30px auto; padding: 0 20px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; display: flex; align-items: center; gap: 10px; }
        .page-subtitle { color: #7f8c8d; font-size: 14px; }
        
        .report-selector { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-title { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; }
        
        .report-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .report-card { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); padding: 25px; border-radius: 10px; color: white; cursor: pointer; transition: transform 0.3s, box-shadow 0.3s; text-decoration: none; display: block; }
        .report-card:hover { transform: translateY(-5px); box-shadow: 0 8px 20px rgba(0,0,0,0.2); }
        .report-card.enrollment { background: linear-gradient(135deg, #3498db 0%, #2980b9 100%); }
        .report-card.demographics { background: linear-gradient(135deg, #27ae60 0%, #229954 100%); }
        .report-card.faculty { background: linear-gradient(135deg, #f39c12 0%, #e67e22 100%); }
        .report-card.utilization { background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%); }
        .report-card.applications { background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%); }
        .report-card.grades { background: linear-gradient(135deg, #1abc9c 0%, #16a085 100%); }
        .report-card.progress { background: linear-gradient(135deg, #34495e 0%, #2c3e50 100%); }
        .report-card.sections { background: linear-gradient(135deg, #e67e22 0%, #d35400 100%); }
        .report-icon { font-size: 40px; margin-bottom: 15px; }
        .report-name { font-size: 20px; font-weight: 600; margin-bottom: 10px; }
        .report-desc { font-size: 13px; opacity: 0.9; }
        
        .filter-section { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 12px; font-weight: 600; color: #555; margin-bottom: 5px; text-transform: uppercase; }
        .form-group select, .form-group input { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group select:focus, .form-group input:focus { outline: none; border-color: #3498db; }
        .filter-actions { display: flex; gap: 10px; margin-top: 15px; }
        
        .report-content { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .report-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #ecf0f1; }
        .report-title-display { font-size: 24px; font-weight: 600; color: #2c3e50; }
        .report-meta { font-size: 13px; color: #7f8c8d; margin-bottom: 20px; }
        .export-actions { display: flex; gap: 10px; }
        
        .report-table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        .report-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; font-size: 12px; font-weight: 600; text-transform: uppercase; }
        .report-table td { padding: 12px; border-bottom: 1px solid #ecf0f1; font-size: 14px; color: #2c3e50; }
        .report-table tr:hover { background-color: #f8f9fa; }
        .report-table tr:nth-child(even) { background-color: #f8f9fa; }
        
        .summary-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-top: 30px; border-left: 4px solid #2c3e50; }
        .summary-title { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 15px; }
        .summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; }
        .summary-item { background: white; padding: 15px; border-radius: 8px; text-align: center; }
        .summary-label { font-size: 11px; color: #7f8c8d; text-transform: uppercase; font-weight: 600; margin-bottom: 8px; }
        .summary-value { font-size: 24px; font-weight: bold; color: #2c3e50; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        .empty-state-text { font-size: 18px; margin-bottom: 10px; }
        .empty-state-subtext { font-size: 14px; }
        
        @media (max-width: 768px) {
            .report-grid { grid-template-columns: 1fr; }
            .filter-grid { grid-template-columns: 1fr; }
            .summary-grid { grid-template-columns: repeat(2, 1fr); }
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
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">
                📈 Generate System Reports
            </div>
            <div class="page-subtitle">
                Generate comprehensive reports for enrollment, demographics, faculty, applications, and more
            </div>
        </div>
        
        <?php if (!$reportType): ?>
        <div class="report-selector">
            <div class="section-title">Select a Report Type</div>
            
            <div class="report-grid">
                <a href="?report_type=enrollment_summary" class="report-card enrollment">
                    <div class="report-icon">📊</div>
                    <div class="report-name">Enrollment Summary</div>
                    <div class="report-desc">View enrollment statistics by college and course</div>
                </a>
                
                <a href="?report_type=student_demographics" class="report-card demographics">
                    <div class="report-icon">👥</div>
                    <div class="report-name">Student Demographics</div>
                    <div class="report-desc">Analyze student distribution by gender and year level</div>
                </a>
                
                <a href="?report_type=faculty_load" class="report-card faculty">
                    <div class="report-icon">👨‍🏫</div>
                    <div class="report-name">Faculty Teaching Load</div>
                    <div class="report-desc">Review faculty workload and class assignments</div>
                </a>
                
                <a href="?report_type=class_utilization" class="report-card utilization">
                    <div class="report-icon">🏫</div>
                    <div class="report-name">Class Utilization</div>
                    <div class="report-desc">Monitor classroom capacity and enrollment rates</div>
                </a>
                
                <a href="?report_type=application_statistics" class="report-card applications">
                    <div class="report-icon">📝</div>
                    <div class="report-name">Application Statistics</div>
                    <div class="report-desc">Track application statuses and conversion rates</div>
                </a>
                
                <a href="?report_type=grade_distribution" class="report-card grades">
                    <div class="report-icon">📋</div>
                    <div class="report-name">Grade Distribution</div>
                    <div class="report-desc">Analyze academic performance across classes</div>
                </a>
                
                <a href="?report_type=student_progress" class="report-card progress">
                    <div class="report-icon">📈</div>
                    <div class="report-name">Student Progress</div>
                    <div class="report-desc">Monitor individual student academic progress</div>
                </a>
                
                <a href="?report_type=section_distribution" class="report-card sections">
                    <div class="report-icon">🔢</div>
                    <div class="report-name">Section Distribution</div>
                    <div class="report-desc">View course section allocation and utilization</div>
                </a>
            </div>
        </div>
        <?php else: ?>
        
        <div class="filter-section">
            <form method="GET" action="">
                <input type="hidden" name="report_type" value="<?php echo htmlspecialchars($reportType); ?>">
                
                <div class="filter-grid">
                    <div class="form-group">
                        <label>School Year</label>
                        <select name="school_year_id">
                            <?php 
                            $schoolYearsResult->data_seek(0);
                            while ($sy = $schoolYearsResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $sy['id']; ?>" <?php echo $filterSchoolYear == $sy['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($sy['year_name'] . ' - ' . $sy['semester']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>College (Optional)</label>
                        <select name="college_id">
                            <option value="">All Colleges</option>
                            <?php 
                            $collegesResult->data_seek(0);
                            while ($col = $collegesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $col['id']; ?>" <?php echo $filterCollege == $col['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($col['college_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <?php if (in_array($reportType, ['enrollment_summary', 'student_demographics', 'student_progress', 'section_distribution'])): ?>
                    <div class="form-group">
                        <label>Course (Optional)</label>
                        <select name="course_id">
                            <option value="">All Courses</option>
                            <?php 
                            $coursesResult->data_seek(0);
                            while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $filterCourse == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($reportType === 'student_demographics'): ?>
                    <div class="form-group">
                        <label>Year Level (Optional)</label>
                        <select name="year_level">
                            <option value="">All Years</option>
                            <option value="1" <?php echo $filterYearLevel == 1 ? 'selected' : ''; ?>>Year 1</option>
                            <option value="2" <?php echo $filterYearLevel == 2 ? 'selected' : ''; ?>>Year 2</option>
                            <option value="3" <?php echo $filterYearLevel == 3 ? 'selected' : ''; ?>>Year 3</option>
                            <option value="4" <?php echo $filterYearLevel == 4 ? 'selected' : ''; ?>>Year 4</option>
                            <option value="5" <?php echo $filterYearLevel == 5 ? 'selected' : ''; ?>>Year 5</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (in_array($reportType, ['application_statistics'])): ?>
                    <div class="form-group">
                        <label>Date From (Optional)</label>
                        <input type="date" name="date_from" value="<?php echo htmlspecialchars($filterDateFrom); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Date To (Optional)</label>
                        <input type="date" name="date_to" value="<?php echo htmlspecialchars($filterDateTo); ?>">
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($reportType === 'student_progress'): ?>
                    <div class="form-group">
                        <label>Academic Status (Optional)</label>
                        <select name="status">
                            <option value="">All Statuses</option>
                            <option value="regular" <?php echo $filterStatus == 'regular' ? 'selected' : ''; ?>>Regular</option>
                            <option value="irregular" <?php echo $filterStatus == 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                            <option value="probation" <?php echo $filterStatus == 'probation' ? 'selected' : ''; ?>>Probation</option>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Generate Report</button>
                    <a href="?report_type=<?php echo htmlspecialchars($reportType); ?>" class="btn btn-secondary">Reset Filters</a>
                    <a href="reports.php" class="btn btn-secondary">← Back to Reports</a>
                </div>
            </form>
        </div>
        
        <?php if (!empty($reportData)): ?>
        <div class="report-content">
            <div class="report-header">
                <div class="report-title-display"><?php echo htmlspecialchars($reportTitle); ?></div>
                <div class="export-actions">
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['format' => 'csv'])); ?>" class="btn btn-success">📥 Export CSV</a>
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['format' => 'pdf'])); ?>" class="btn btn-warning" target="_blank">📄 Print PDF</a>
                </div>
            </div>
            
            <div class="report-meta">
                <strong>Generated:</strong> <?php echo date('F d, Y h:i A'); ?> | 
                <strong>School Year:</strong> <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?> |
                <strong>Records:</strong> <?php echo count($reportData); ?>
            </div>
            
            <table class="report-table">
                <thead>
                    <tr>
                        <?php foreach ($reportColumns as $col): ?>
                            <th><?php echo htmlspecialchars($col); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reportData as $row): ?>
                        <tr>
                            <?php foreach ($row as $cell): ?>
                                <td><?php echo htmlspecialchars($cell); ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            
            <?php if (!empty($reportSummary)): ?>
            <div class="summary-section">
                <div class="summary-title">📊 Report Summary</div>
                <div class="summary-grid">
                    <?php foreach ($reportSummary as $label => $value): ?>
                        <div class="summary-item">
                            <div class="summary-label"><?php echo htmlspecialchars($label); ?></div>
                            <div class="summary-value"><?php echo htmlspecialchars($value); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="report-content">
            <div class="empty-state">
                <div class="empty-state-icon">📊</div>
                <div class="empty-state-text">No Data Available</div>
                <div class="empty-state-subtext">Try adjusting your filters to see results</div>
            </div>
        </div>
        <?php endif; ?>
        
        <?php endif; ?>
    </div>
</body>
</html>