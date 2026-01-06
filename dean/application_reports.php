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

// Get Dean's College Info
$collegeInfoQuery = "SELECT college_name, college_code FROM colleges WHERE id = ?";
$stmt = $conn->prepare($collegeInfoQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Filter parameters
$filterStatus = isset($_GET['status']) ? $_GET['status'] : 'all';
$filterCourse = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';
$dateFrom = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$dateTo = isset($_GET['date_to']) ? $_GET['date_to'] : '';

// Get courses for filter
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name";
$stmt = $conn->prepare($coursesQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$coursesResult = $stmt->get_result();

// Get application statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_applications,
        COUNT(CASE WHEN application_status = 'pending' THEN 1 END) as pending_count,
        COUNT(CASE WHEN application_status = 'under_review' THEN 1 END) as under_review_count,
        COUNT(CASE WHEN application_status = 'approved' THEN 1 END) as approved_count,
        COUNT(CASE WHEN application_status = 'declined' THEN 1 END) as declined_count,
        COUNT(CASE WHEN application_status = 'enrolled' THEN 1 END) as enrolled_count,
        COUNT(CASE WHEN exam_status = 'passed' THEN 1 END) as exam_passed,
        COUNT(CASE WHEN exam_status = 'failed' THEN 1 END) as exam_failed,
        AVG(CASE WHEN exam_score IS NOT NULL THEN exam_score END) as avg_exam_score,
        AVG(general_average) as avg_gpa
    FROM student_applications
    WHERE selected_college_id = ?
";

$params = [$deanCollegeId];
$types = "i";

if (!empty($dateFrom)) {
    $statsQuery .= " AND DATE(application_date) >= ?";
    $params[] = $dateFrom;
    $types .= "s";
}
if (!empty($dateTo)) {
    $statsQuery .= " AND DATE(application_date) <= ?";
    $params[] = $dateTo;
    $types .= "s";
}

$stmt = $conn->prepare($statsQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Build applications query
$applicationsQuery = "
    SELECT 
        sa.id,
        sa.application_number,
        sa.first_name,
        sa.middle_name,
        sa.last_name,
        sa.email,
        sa.mobile_number,
        sa.application_date,
        sa.application_status,
        sa.exam_status,
        sa.exam_score,
        sa.general_average,
        sa.senior_high_strand,
        fc.course_code as first_choice_code,
        fc.course_name as first_choice_name,
        sc.course_code as second_choice_code,
        tc.course_code as third_choice_code,
        sa.student_number,
        sa.assigned_section
    FROM student_applications sa
    LEFT JOIN courses fc ON sa.first_choice_course_id = fc.id
    LEFT JOIN courses sc ON sa.second_choice_course_id = sc.id
    LEFT JOIN courses tc ON sa.third_choice_course_id = tc.id
    WHERE sa.selected_college_id = ?
";

$params = [$deanCollegeId];
$types = "i";

if ($filterStatus !== 'all') {
    $applicationsQuery .= " AND sa.application_status = ?";
    $params[] = $filterStatus;
    $types .= "s";
}

if ($filterCourse > 0) {
    $applicationsQuery .= " AND (sa.first_choice_course_id = ? OR sa.second_choice_course_id = ? OR sa.third_choice_course_id = ?)";
    $params = array_merge($params, [$filterCourse, $filterCourse, $filterCourse]);
    $types .= "iii";
}

if (!empty($searchTerm)) {
    $applicationsQuery .= " AND (
        sa.application_number LIKE ? OR
        sa.first_name LIKE ? OR
        sa.last_name LIKE ? OR
        sa.email LIKE ?
    )";
    $searchWildcard = "%$searchTerm%";
    $params = array_merge($params, [$searchWildcard, $searchWildcard, $searchWildcard, $searchWildcard]);
    $types .= "ssss";
}

if (!empty($dateFrom)) {
    $applicationsQuery .= " AND DATE(sa.application_date) >= ?";
    $params[] = $dateFrom;
    $types .= "s";
}

if (!empty($dateTo)) {
    $applicationsQuery .= " AND DATE(sa.application_date) <= ?";
    $params[] = $dateTo;
    $types .= "s";
}

$applicationsQuery .= " ORDER BY sa.application_date DESC";

$stmt = $conn->prepare($applicationsQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$applicationsResult = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Reports - <?php echo SITE_NAME; ?></title>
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
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); transition: transform 0.3s; }
        .stat-card:hover { transform: translateY(-5px); }
        .stat-card.pending { border-left: 4px solid #f39c12; }
        .stat-card.review { border-left: 4px solid #3498db; }
        .stat-card.approved { border-left: 4px solid #27ae60; }
        .stat-card.declined { border-left: 4px solid #e74c3c; }
        .stat-card.enrolled { border-left: 4px solid #9b59b6; }
        .stat-card.exam { border-left: 4px solid #16a085; }
        .stat-label { font-size: 14px; color: #666; text-transform: uppercase; margin-bottom: 10px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        .stat-subtext { font-size: 12px; color: #7f8c8d; margin-top: 5px; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; flex-wrap: wrap; gap: 15px; }
        .section-title { font-size: 20px; color: #333; font-weight: 600; }
        
        .filters-container { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
        .filters-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { margin-bottom: 5px; font-weight: 600; color: #555; font-size: 14px; }
        .filter-group select, .filter-group input { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        
        .btn { padding: 8px 16px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #16a085; color: white; }
        .btn-primary:hover { background-color: #138d75; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-export { background-color: #27ae60; color: white; }
        .btn-export:hover { background-color: #229954; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1200px; }
        .table thead { background-color: #f8f9fa; }
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; white-space: nowrap; }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; white-space: nowrap; }
        .badge-pending { background-color: #fff3cd; color: #856404; }
        .badge-under_review { background-color: #d1ecf1; color: #0c5460; }
        .badge-approved { background-color: #d4edda; color: #155724; }
        .badge-declined { background-color: #f8d7da; color: #721c24; }
        .badge-enrolled { background-color: #e7e3ff; color: #5a3a7c; }
        .badge-passed { background-color: #d4edda; color: #155724; }
        .badge-failed { background-color: #f8d7da; color: #721c24; }
        .badge-not_scheduled { background-color: #e2e3e5; color: #383d41; }
        
        .applicant-info { display: flex; flex-direction: column; gap: 3px; }
        .applicant-name { font-weight: 600; color: #2c3e50; }
        .applicant-details { font-size: 12px; color: #7f8c8d; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        @media print {
            .navbar, .filters-container, .btn { display: none; }
            .section { box-shadow: none; }
        }
        
        @media (max-width: 768px) {
            .filters-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: 1fr; }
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
            <div class="page-title">📊 Application Reports - <?php echo htmlspecialchars($collegeInfo['college_name']); ?></div>
            <div class="page-subtitle">
                <strong>College:</strong> <?php echo htmlspecialchars($collegeInfo['college_code']); ?>
                | Detailed student application analytics and reports
            </div>
        </div>
        
        <!-- Statistics Cards -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Applications</div>
                <div class="stat-value"><?php echo number_format($stats['total_applications']); ?></div>
                <div class="stat-subtext">All time applications</div>
            </div>
            <div class="stat-card pending">
                <div class="stat-label">Pending</div>
                <div class="stat-value"><?php echo number_format($stats['pending_count']); ?></div>
                <div class="stat-subtext">Awaiting review</div>
            </div>
            <div class="stat-card review">
                <div class="stat-label">Under Review</div>
                <div class="stat-value"><?php echo number_format($stats['under_review_count']); ?></div>
                <div class="stat-subtext">Being processed</div>
            </div>
            <div class="stat-card approved">
                <div class="stat-label">Approved</div>
                <div class="stat-value"><?php echo number_format($stats['approved_count']); ?></div>
                <div class="stat-subtext">Accepted applicants</div>
            </div>
            <div class="stat-card declined">
                <div class="stat-label">Declined</div>
                <div class="stat-value"><?php echo number_format($stats['declined_count']); ?></div>
                <div class="stat-subtext">Not accepted</div>
            </div>
            <div class="stat-card enrolled">
                <div class="stat-label">Enrolled</div>
                <div class="stat-value"><?php echo number_format($stats['enrolled_count']); ?></div>
                <div class="stat-subtext">Successfully enrolled</div>
            </div>
            <div class="stat-card exam">
                <div class="stat-label">Exam Pass Rate</div>
                <div class="stat-value">
                    <?php 
                    $totalExams = $stats['exam_passed'] + $stats['exam_failed'];
                    $passRate = $totalExams > 0 ? ($stats['exam_passed'] / $totalExams) * 100 : 0;
                    echo number_format($passRate, 1); ?>%
                </div>
                <div class="stat-subtext"><?php echo $stats['exam_passed']; ?> passed / <?php echo $totalExams; ?> total</div>
            </div>
            <div class="stat-card exam">
                <div class="stat-label">Avg Exam Score</div>
                <div class="stat-value"><?php echo $stats['avg_exam_score'] ? number_format($stats['avg_exam_score'], 1) : 'N/A'; ?></div>
                <div class="stat-subtext">Out of 100</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Avg GPA</div>
                <div class="stat-value"><?php echo $stats['avg_gpa'] ? number_format($stats['avg_gpa'], 2) : 'N/A'; ?></div>
                <div class="stat-subtext">General average</div>
            </div>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">🔍 Filter Applications</h2>
            </div>
            
            <form method="GET" class="filters-container">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label>Status:</label>
                        <select name="status">
                            <option value="all" <?php echo $filterStatus === 'all' ? 'selected' : ''; ?>>All Status</option>
                            <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="under_review" <?php echo $filterStatus === 'under_review' ? 'selected' : ''; ?>>Under Review</option>
                            <option value="approved" <?php echo $filterStatus === 'approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="declined" <?php echo $filterStatus === 'declined' ? 'selected' : ''; ?>>Declined</option>
                            <option value="enrolled" <?php echo $filterStatus === 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Course:</label>
                        <select name="course_id">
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
                    </div>
                    
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="Name, email, app #..." value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label>Date From:</label>
                        <input type="date" name="date_from" value="<?php echo htmlspecialchars($dateFrom); ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label>Date To:</label>
                        <input type="date" name="date_to" value="<?php echo htmlspecialchars($dateTo); ?>">
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Apply Filters</button>
                    <a href="application_reports.php" class="btn btn-secondary">Clear All</a>
                    <button type="button" class="btn btn-export" onclick="window.print()">📄 Print Report</button>
                </div>
            </form>
        </div>
        
        <!-- Applications Table -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">📋 Applications List (<?php echo $applicationsResult->num_rows; ?> records)</h2>
            </div>
            
            <div class="table-container">
                <?php if ($applicationsResult->num_rows > 0): ?>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>App #</th>
                                <th>Applicant</th>
                                <th>Contact</th>
                                <th>SHS Strand</th>
                                <th>Course Choices</th>
                                <th>GPA</th>
                                <th>Exam</th>
                                <th>Status</th>
                                <th>Date</th>
                                <th>Enrolled As</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($app = $applicationsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($app['application_number']); ?></strong></td>
                                    <td>
                                        <div class="applicant-info">
                                            <span class="applicant-name">
                                                <?php echo htmlspecialchars($app['first_name'] . ' ' . ($app['middle_name'] ? $app['middle_name'] . ' ' : '') . $app['last_name']); ?>
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="applicant-details">
                                            📧 <?php echo htmlspecialchars($app['email']); ?><br>
                                            📱 <?php echo htmlspecialchars($app['mobile_number']); ?>
                                        </div>
                                    </td>
                                    <td><?php echo htmlspecialchars($app['senior_high_strand'] ?? 'N/A'); ?></td>
                                    <td>
                                        <div class="applicant-details">
                                            <strong>1st:</strong> <?php echo htmlspecialchars($app['first_choice_code'] ?? 'N/A'); ?><br>
                                            <?php if ($app['second_choice_code']): ?>
                                                <strong>2nd:</strong> <?php echo htmlspecialchars($app['second_choice_code']); ?><br>
                                            <?php endif; ?>
                                            <?php if ($app['third_choice_code']): ?>
                                                <strong>3rd:</strong> <?php echo htmlspecialchars($app['third_choice_code']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><strong><?php echo $app['general_average'] ? number_format($app['general_average'], 2) : 'N/A'; ?></strong></td>
                                    <td>
                                        <?php if ($app['exam_score']): ?>
                                            <strong><?php echo number_format($app['exam_score'], 0); ?></strong>/100<br>
                                            <span class="badge badge-<?php echo $app['exam_status']; ?>">
                                                <?php echo ucfirst($app['exam_status']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge badge-not_scheduled">Not Taken</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $app['application_status']; ?>">
                                            <?php echo ucfirst(str_replace('_', ' ', $app['application_status'])); ?>
                                        </span>
                                    </td>
                                    <td><?php echo date('M d, Y', strtotime($app['application_date'])); ?></td>
                                    <td>
                                        <?php if ($app['student_number']): ?>
                                            <strong><?php echo htmlspecialchars($app['student_number']); ?></strong><br>
                                            <?php if ($app['assigned_section']): ?>
                                                <small><?php echo htmlspecialchars($app['assigned_section']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📋</div>
                        <h3>No Applications Found</h3>
                        <p>
                            <?php if ($filterStatus !== 'all' || $filterCourse > 0 || !empty($searchTerm)): ?>
                                No applications match your current filters. Try adjusting your search criteria.
                            <?php else: ?>
                                No applications have been submitted to this college yet.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>