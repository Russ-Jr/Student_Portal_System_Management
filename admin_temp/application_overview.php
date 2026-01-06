<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get filter parameters
$status_filter = isset($_GET['status']) ? $_GET['status'] : 'all';
$college_filter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$exam_status_filter = isset($_GET['exam_status']) ? $_GET['exam_status'] : 'all';
$search = isset($_GET['search']) ? $conn->real_escape_string($_GET['search']) : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$sort = isset($_GET['sort']) ? $_GET['sort'] : 'application_date';
$order = isset($_GET['order']) && $_GET['order'] === 'asc' ? 'asc' : 'desc';

// Pagination
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$per_page = 20;
$offset = ($page - 1) * $per_page;

// Build WHERE clause
$where_conditions = ["1=1"];

if ($status_filter !== 'all') {
    $where_conditions[] = "sa.application_status = '" . $conn->real_escape_string($status_filter) . "'";
}

if ($college_filter > 0) {
    $where_conditions[] = "sa.selected_college_id = " . $college_filter;
}

if ($exam_status_filter !== 'all') {
    $where_conditions[] = "sa.exam_status = '" . $conn->real_escape_string($exam_status_filter) . "'";
}

if (!empty($search)) {
    $where_conditions[] = "(
        sa.application_number LIKE '%$search%' OR
        sa.first_name LIKE '%$search%' OR
        sa.last_name LIKE '%$search%' OR
        sa.email LIKE '%$search%' OR
        sa.mobile_number LIKE '%$search%' OR
        CONCAT(sa.first_name, ' ', sa.last_name) LIKE '%$search%'
    )";
}

if (!empty($date_from)) {
    $where_conditions[] = "DATE(sa.application_date) >= '" . $conn->real_escape_string($date_from) . "'";
}

if (!empty($date_to)) {
    $where_conditions[] = "DATE(sa.application_date) <= '" . $conn->real_escape_string($date_to) . "'";
}

$where_clause = implode(' AND ', $where_conditions);

// Count total records
$count_query = "SELECT COUNT(*) as total FROM student_applications sa WHERE $where_clause";
$count_result = $conn->query($count_query);
$total_records = $count_result->fetch_assoc()['total'];
$total_pages = ceil($total_records / $per_page);

// Get applications
$applications_query = "
    SELECT 
        sa.*,
        col.college_name as selected_college_name,
        col.college_code as selected_college_code,
        fc.course_name as first_choice_name,
        fc.course_code as first_choice_code,
        sc.course_name as second_choice_name,
        sc.course_code as second_choice_code,
        tc.course_name as third_choice_name,
        tc.course_code as third_choice_code,
        CONCAT(reviewer.first_name, ' ', reviewer.last_name) as reviewer_name,
        CONCAT(grader.first_name, ' ', grader.last_name) as grader_name
    FROM student_applications sa
    LEFT JOIN colleges col ON sa.selected_college_id = col.id
    LEFT JOIN courses fc ON sa.first_choice_course_id = fc.id
    LEFT JOIN courses sc ON sa.second_choice_course_id = sc.id
    LEFT JOIN courses tc ON sa.third_choice_course_id = tc.id
    LEFT JOIN users reviewer ON sa.reviewed_by = reviewer.id
    LEFT JOIN users grader ON sa.exam_graded_by = grader.id
    WHERE $where_clause
    ORDER BY sa.$sort $order
    LIMIT $per_page OFFSET $offset
";
$applications_result = $conn->query($applications_query);

// Get statistics
$stats_query = "
    SELECT 
        COUNT(*) as total_applications,
        SUM(CASE WHEN application_status = 'pending' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN application_status = 'under_review' THEN 1 ELSE 0 END) as under_review,
        SUM(CASE WHEN application_status = 'approved' THEN 1 ELSE 0 END) as approved,
        SUM(CASE WHEN application_status = 'declined' THEN 1 ELSE 0 END) as declined,
        SUM(CASE WHEN application_status = 'enrolled' THEN 1 ELSE 0 END) as enrolled,
        SUM(CASE WHEN exam_status = 'not_scheduled' THEN 1 ELSE 0 END) as not_scheduled,
        SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as exam_scheduled,
        SUM(CASE WHEN exam_status = 'passed' THEN 1 ELSE 0 END) as exam_passed,
        SUM(CASE WHEN exam_status = 'failed' THEN 1 ELSE 0 END) as exam_failed
    FROM student_applications
    WHERE $where_clause
";
$stats = $conn->query($stats_query)->fetch_assoc();

// Get colleges for filter dropdown
$colleges_query = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$colleges_result = $conn->query($colleges_query);

// Get college-wise statistics
$college_stats_query = "
    SELECT 
        col.college_name,
        col.college_code,
        COUNT(sa.id) as application_count,
        SUM(CASE WHEN sa.application_status = 'enrolled' THEN 1 ELSE 0 END) as enrolled_count
    FROM colleges col
    LEFT JOIN student_applications sa ON col.id = sa.selected_college_id
    WHERE col.is_active = 1
    GROUP BY col.id
    ORDER BY application_count DESC
";
$college_stats_result = $conn->query($college_stats_query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Overview - Admin Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; display: flex; align-items: center; gap: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.pending { border-left-color: #f39c12; }
        .stat-card.review { border-left-color: #3498db; }
        .stat-card.approved { border-left-color: #27ae60; }
        .stat-card.declined { border-left-color: #e74c3c; }
        .stat-card.enrolled { border-left-color: #9b59b6; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 5px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        .stat-subtext { font-size: 11px; color: #999; margin-top: 5px; }
        
        .content-section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .section-title { font-size: 20px; color: #2c3e50; font-weight: 600; }
        
        .filter-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; gap: 5px; }
        .filter-label { font-size: 13px; color: #555; font-weight: 600; }
        .filter-input { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 15px; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        thead { background: #f8f9fa; }
        th { padding: 12px; text-align: left; font-weight: 600; color: #2c3e50; font-size: 13px; border-bottom: 2px solid #dee2e6; white-space: nowrap; }
        th.sortable { cursor: pointer; user-select: none; position: relative; }
        th.sortable:hover { background: #e9ecef; }
        th.sortable::after { content: ' ⇅'; color: #999; font-size: 12px; }
        th.sortable.asc::after { content: ' ↑'; color: #007bff; }
        th.sortable.desc::after { content: ' ↓'; color: #007bff; }
        td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .badge.pending { background: #fff3cd; color: #856404; }
        .badge.under_review { background: #cfe2ff; color: #084298; }
        .badge.approved { background: #d1e7dd; color: #0a3622; }
        .badge.declined { background: #f8d7da; color: #721c24; }
        .badge.enrolled { background: #e7d6f5; color: #5a1f7d; }
        .badge.not_scheduled { background: #e2e3e5; color: #41464b; }
        .badge.scheduled { background: #cfe2ff; color: #084298; }
        .badge.passed { background: #d1e7dd; color: #0a3622; }
        .badge.failed { background: #f8d7da; color: #721c24; }
        
        .btn { padding: 8px 16px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background: #007bff; color: white; }
        .btn-primary:hover { background: #0056b3; }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-secondary:hover { background: #5a6268; }
        .btn-success { background: #28a745; color: white; }
        .btn-success:hover { background: #218838; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        .btn-view { background: #17a2b8; color: white; }
        .btn-view:hover { background: #138496; }
        
        .pagination { display: flex; justify-content: center; align-items: center; gap: 10px; margin-top: 20px; }
        .pagination a, .pagination span { padding: 8px 12px; border: 1px solid #dee2e6; border-radius: 5px; text-decoration: none; color: #495057; }
        .pagination a:hover { background: #007bff; color: white; border-color: #007bff; }
        .pagination span.active { background: #007bff; color: white; border-color: #007bff; }
        
        .no-data { text-align: center; padding: 60px 20px; color: #999; }
        .no-data-icon { font-size: 64px; margin-bottom: 15px; opacity: 0.5; }
        
        .action-buttons { display: flex; gap: 5px; }
        
        .college-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; }
        .college-stat-card { background: #f8f9fa; padding: 15px; border-radius: 8px; border-left: 4px solid #007bff; }
        .college-stat-name { font-weight: 600; color: #2c3e50; margin-bottom: 8px; }
        .college-stat-data { display: flex; gap: 20px; font-size: 13px; color: #666; }
        
        .export-options { display: flex; gap: 10px; }
        
        .search-highlight { background: #ffeb3b; padding: 2px 4px; border-radius: 3px; }
        
        @media (max-width: 768px) {
            .container { margin: 15px; }
            .filter-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: 1fr; }
            .table-container { overflow-x: scroll; }
            .action-buttons { flex-direction: column; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Application Overview - Admin Portal</h1>
        </div>
        <div class="navbar-right">
            <div class="user-info">
                <span>👤 <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            </div>
            <a href="dashboard.php" class="logout-btn">← Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">
                📄 Student Application Overview
            </div>
            <div class="page-subtitle">
                Comprehensive view of all student applications - Read-only administrative oversight
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Applications</div>
                <div class="stat-value"><?php echo number_format($stats['total_applications']); ?></div>
                <div class="stat-subtext">All time submissions</div>
            </div>
            <div class="stat-card pending">
                <div class="stat-label">Pending Review</div>
                <div class="stat-value"><?php echo number_format($stats['pending']); ?></div>
                <div class="stat-subtext">Awaiting initial review</div>
            </div>
            <div class="stat-card review">
                <div class="stat-label">Under Review</div>
                <div class="stat-value"><?php echo number_format($stats['under_review']); ?></div>
                <div class="stat-subtext">Currently being reviewed</div>
            </div>
            <div class="stat-card approved">
                <div class="stat-label">Approved</div>
                <div class="stat-value"><?php echo number_format($stats['approved']); ?></div>
                <div class="stat-subtext">Application approved</div>
            </div>
            <div class="stat-card declined">
                <div class="stat-label">Declined</div>
                <div class="stat-value"><?php echo number_format($stats['declined']); ?></div>
                <div class="stat-subtext">Application declined</div>
            </div>
            <div class="stat-card enrolled">
                <div class="stat-label">Enrolled</div>
                <div class="stat-value"><?php echo number_format($stats['enrolled']); ?></div>
                <div class="stat-subtext">Successfully enrolled</div>
            </div>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">📊 Exam Statistics</div>
            </div>
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-label">Not Scheduled</div>
                    <div class="stat-value"><?php echo number_format($stats['not_scheduled']); ?></div>
                </div>
                <div class="stat-card review">
                    <div class="stat-label">Scheduled</div>
                    <div class="stat-value"><?php echo number_format($stats['exam_scheduled']); ?></div>
                </div>
                <div class="stat-card approved">
                    <div class="stat-label">Passed</div>
                    <div class="stat-value"><?php echo number_format($stats['exam_passed']); ?></div>
                </div>
                <div class="stat-card declined">
                    <div class="stat-label">Failed</div>
                    <div class="stat-value"><?php echo number_format($stats['exam_failed']); ?></div>
                </div>
            </div>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">🔍 Filter & Search Applications</div>
                <div class="export-options">
                    <button onclick="exportToCSV()" class="btn btn-success btn-sm">📥 Export CSV</button>
                    <button onclick="window.print()" class="btn btn-secondary btn-sm">🖨️ Print</button>
                </div>
            </div>
            
            <form method="GET" action="" class="filter-section">
                <div class="filter-grid">
                    <div class="filter-group">
                        <label class="filter-label">Search</label>
                        <input type="text" name="search" class="filter-input" placeholder="Name, email, app number..." value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">Application Status</label>
                        <select name="status" class="filter-input">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="under_review" <?php echo $status_filter === 'under_review' ? 'selected' : ''; ?>>Under Review</option>
                            <option value="approved" <?php echo $status_filter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="declined" <?php echo $status_filter === 'declined' ? 'selected' : ''; ?>>Declined</option>
                            <option value="enrolled" <?php echo $status_filter === 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">College</label>
                        <select name="college" class="filter-input">
                            <option value="0">All Colleges</option>
                            <?php while ($college = $colleges_result->fetch_assoc()): ?>
                                <option value="<?php echo $college['id']; ?>" <?php echo $college_filter == $college['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($college['college_code']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">Exam Status</label>
                        <select name="exam_status" class="filter-input">
                            <option value="all" <?php echo $exam_status_filter === 'all' ? 'selected' : ''; ?>>All Exam Status</option>
                            <option value="not_scheduled" <?php echo $exam_status_filter === 'not_scheduled' ? 'selected' : ''; ?>>Not Scheduled</option>
                            <option value="scheduled" <?php echo $exam_status_filter === 'scheduled' ? 'selected' : ''; ?>>Scheduled</option>
                            <option value="passed" <?php echo $exam_status_filter === 'passed' ? 'selected' : ''; ?>>Passed</option>
                            <option value="failed" <?php echo $exam_status_filter === 'failed' ? 'selected' : ''; ?>>Failed</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">Date From</label>
                        <input type="date" name="date_from" class="filter-input" value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label class="filter-label">Date To</label>
                        <input type="date" name="date_to" class="filter-input" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">🔍 Apply Filters</button>
                    <a href="application_overview.php" class="btn btn-secondary">🔄 Reset</a>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">
                    📋 Applications List 
                    <span style="font-size: 14px; color: #666; font-weight: normal;">
                        (<?php echo number_format($total_records); ?> records found)
                    </span>
                </div>
            </div>
            
            <?php if ($applications_result->num_rows > 0): ?>
                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th class="sortable <?php echo $sort === 'application_number' ? $order : ''; ?>" onclick="sortTable('application_number')">
                                    App Number
                                </th>
                                <th class="sortable <?php echo $sort === 'last_name' ? $order : ''; ?>" onclick="sortTable('last_name')">
                                    Applicant Name
                                </th>
                                <th>Contact</th>
                                <th class="sortable <?php echo $sort === 'selected_college_id' ? $order : ''; ?>" onclick="sortTable('selected_college_id')">
                                    College
                                </th>
                                <th>Course Choices</th>
                                <th class="sortable <?php echo $sort === 'application_status' ? $order : ''; ?>" onclick="sortTable('application_status')">
                                    Status
                                </th>
                                <th class="sortable <?php echo $sort === 'exam_status' ? $order : ''; ?>" onclick="sortTable('exam_status')">
                                    Exam Status
                                </th>
                                <th>Exam Score</th>
                                <th class="sortable <?php echo $sort === 'application_date' ? $order : ''; ?>" onclick="sortTable('application_date')">
                                    Applied Date
                                </th>
                                <th>Reviewer</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($app = $applications_result->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($app['application_number']); ?></strong></td>
                                    <td>
                                        <?php 
                                        $full_name = htmlspecialchars($app['first_name'] . ' ' . ($app['middle_name'] ? $app['middle_name'] . ' ' : '') . $app['last_name'] . ($app['suffix'] ? ' ' . $app['suffix'] : ''));
                                        if (!empty($search)) {
                                            $full_name = str_ireplace($search, '<span class="search-highlight">' . $search . '</span>', $full_name);
                                        }
                                        echo $full_name;
                                        ?>
                                    </td>
                                    <td>
                                        📧 <?php echo htmlspecialchars($app['email']); ?><br>
                                        📱 <?php echo htmlspecialchars($app['mobile_number']); ?>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($app['selected_college_code'] ?? 'N/A'); ?></strong>
                                    </td>
                                    <td style="font-size: 12px;">
                                        1️⃣ <?php echo htmlspecialchars($app['first_choice_code'] ?? 'N/A'); ?><br>
                                        2️⃣ <?php echo htmlspecialchars($app['second_choice_code'] ?? 'N/A'); ?><br>
                                        3️⃣ <?php echo htmlspecialchars($app['third_choice_code'] ?? 'N/A'); ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo $app['application_status']; ?>">
                                            <?php echo ucfirst(str_replace('_', ' ', $app['application_status'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo $app['exam_status']; ?>">
                                            <?php echo ucfirst(str_replace('_', ' ', $app['exam_status'])); ?>
                                        </span>
                                        <?php if ($app['exam_scheduled'] && $app['exam_date']): ?>
                                            <div style="font-size: 11px; color: #666; margin-top: 3px;">
                                                📅 <?php echo date('M d, Y', strtotime($app['exam_date'])); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($app['exam_score'] !== null): ?>
                                            <strong style="color: <?php echo $app['exam_status'] === 'passed' ? '#27ae60' : '#e74c3c'; ?>;">
                                                <?php echo $app['exam_score']; ?>/<?php echo $app['exam_total_score']; ?>
                                            </strong>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 12px;">
                                        <?php echo date('M d, Y', strtotime($app['application_date'])); ?>
                                    </td>
                                    <td style="font-size: 12px;">
                                        <?php echo htmlspecialchars($app['reviewer_name'] ?? 'Not assigned'); ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button onclick="viewApplication(<?php echo $app['id']; ?>)" class="btn btn-view btn-sm">👁️ View</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                
                <?php if ($total_pages > 1): ?>
                    <div class="pagination">
                        <?php if ($page > 1): ?>
                            <a href="?page=1<?php echo $status_filter !== 'all' ? '&status='.$status_filter : ''; ?><?php echo $college_filter > 0 ? '&college='.$college_filter : ''; ?><?php echo $exam_status_filter !== 'all' ? '&exam_status='.$exam_status_filter : ''; ?><?php echo !empty($search) ? '&search='.$search : ''; ?><?php echo !empty($date_from) ? '&date_from='.$date_from : ''; ?><?php echo !empty($date_to) ? '&date_to='.$date_to : ''; ?>&sort=<?php echo $sort; ?>&order=<?php echo $order; ?>">« First</a>
                            <a href="?page=<?php echo $page-1; ?><?php echo $status_filter !== 'all' ? '&status='.$status_filter : ''; ?><?php echo $college_filter > 0 ? '&college='.$college_filter : ''; ?><?php echo $exam_status_filter !== 'all' ? '&exam_status='.$exam_status_filter : ''; ?><?php echo !empty($search) ? '&search='.$search : ''; ?><?php echo !empty($date_from) ? '&date_from='.$date_from : ''; ?><?php echo !empty($date_to) ? '&date_to='.$date_to : ''; ?>&sort=<?php echo $sort; ?>&order=<?php echo $order; ?>">‹ Previous</a>
                        <?php endif; ?>
                        
                        <?php
                        $start_page = max(1, $page - 2);
                        $end_page = min($total_pages, $page + 2);
                        
                        for ($i = $start_page; $i <= $end_page; $i++):
                        ?>
                            <?php if ($i == $page): ?>
                                <span class="active"><?php echo $i; ?></span>
                            <?php else: ?>
                                <a href="?page=<?php echo $i; ?><?php echo $status_filter !== 'all' ? '&status='.$status_filter : ''; ?><?php echo $college_filter > 0 ? '&college='.$college_filter : ''; ?><?php echo $exam_status_filter !== 'all' ? '&exam_status='.$exam_status_filter : ''; ?><?php echo !empty($search) ? '&search='.$search : ''; ?><?php echo !empty($date_from) ? '&date_from='.$date_from : ''; ?><?php echo !empty($date_to) ? '&date_to='.$date_to : ''; ?>&sort=<?php echo $sort; ?>&order=<?php echo $order; ?>"><?php echo $i; ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>
                        
                        <?php if ($page < $total_pages): ?>
                            <a href="?page=<?php echo $page+1; ?><?php echo $status_filter !== 'all' ? '&status='.$status_filter : ''; ?><?php echo $college_filter > 0 ? '&college='.$college_filter : ''; ?><?php echo $exam_status_filter !== 'all' ? '&exam_status='.$exam_status_filter : ''; ?><?php echo !empty($search) ? '&search='.$search : ''; ?><?php echo !empty($date_from) ? '&date_from='.$date_from : ''; ?><?php echo !empty($date_to) ? '&date_to='.$date_to : ''; ?>&sort=<?php echo $sort; ?>&order=<?php echo $order; ?>">Next ›</a>
                            <a href="?page=<?php echo $total_pages; ?><?php echo $status_filter !== 'all' ? '&status='.$status_filter : ''; ?><?php echo $college_filter > 0 ? '&college='.$college_filter : ''; ?><?php echo $exam_status_filter !== 'all' ? '&exam_status='.$exam_status_filter : ''; ?><?php echo !empty($search) ? '&search='.$search : ''; ?><?php echo !empty($date_from) ? '&date_from='.$date_from : ''; ?><?php echo !empty($date_to) ? '&date_to='.$date_to : ''; ?>&sort=<?php echo $sort; ?>&order=<?php echo $order; ?>">Last »</a>
                        <?php endif; ?>
                        
                        <span style="color: #666; margin-left: 15px;">
                            Page <?php echo $page; ?> of <?php echo $total_pages; ?>
                        </span>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="no-data">
                    <div class="no-data-icon">📭</div>
                    <p><strong>No applications found</strong></p>
                    <p style="font-size: 14px; color: #999; margin-top: 5px;">
                        Try adjusting your filters or search criteria
                    </p>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">🏛️ College-wise Application Statistics</div>
            </div>
            <div class="college-stats">
                <?php while ($college_stat = $college_stats_result->fetch_assoc()): ?>
                    <?php if ($college_stat['application_count'] > 0): ?>
                        <div class="college-stat-card">
                            <div class="college-stat-name">
                                <?php echo htmlspecialchars($college_stat['college_code']); ?>
                            </div>
                            <div style="font-size: 12px; color: #666; margin-bottom: 8px;">
                                <?php echo htmlspecialchars($college_stat['college_name']); ?>
                            </div>
                            <div class="college-stat-data">
                                <span>📝 <?php echo $college_stat['application_count']; ?> Applications</span>
                                <span>✅ <?php echo $college_stat['enrolled_count']; ?> Enrolled</span>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endwhile; ?>
            </div>
        </div>
    </div>
    
    <!-- Application Detail Modal -->
    <div id="applicationModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; overflow-y: auto;">
        <div style="background: white; max-width: 1200px; margin: 50px auto; border-radius: 10px; box-shadow: 0 4px 20px rgba(0,0,0,0.2);">
            <div style="padding: 25px; border-bottom: 2px solid #f0f0f0; display: flex; justify-content: space-between; align-items: center; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border-radius: 10px 10px 0 0;">
                <h2 style="margin: 0;">📄 Application Details</h2>
                <button onclick="closeModal()" style="background: rgba(255,255,255,0.2); border: none; color: white; font-size: 24px; cursor: pointer; width: 40px; height: 40px; border-radius: 50%; transition: background 0.3s;">&times;</button>
            </div>
            <div id="applicationDetails" style="padding: 25px; max-height: 70vh; overflow-y: auto;">
                <!-- Content will be loaded here -->
            </div>
        </div>
    </div>
    
    <script>
        function sortTable(column) {
            const currentUrl = new URL(window.location.href);
            const currentSort = currentUrl.searchParams.get('sort');
            const currentOrder = currentUrl.searchParams.get('order');
            
            let newOrder = 'asc';
            if (currentSort === column && currentOrder === 'asc') {
                newOrder = 'desc';
            }
            
            currentUrl.searchParams.set('sort', column);
            currentUrl.searchParams.set('order', newOrder);
            window.location.href = currentUrl.toString();
        }
        
        function viewApplication(appId) {
            document.getElementById('applicationModal').style.display = 'block';
            document.getElementById('applicationDetails').innerHTML = '<div style="text-align: center; padding: 40px;"><div style="font-size: 48px; color: #007bff; animation: spin 1s linear infinite;">⏳</div><p style="margin-top: 15px; color: #666;">Loading application details...</p></div>';
            
            fetch('get_application_details.php?id=' + appId)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displayApplicationDetails(data.application);
                    } else {
                        document.getElementById('applicationDetails').innerHTML = '<div style="text-align: center; padding: 40px; color: #e74c3c;"><div style="font-size: 48px;">❌</div><p style="margin-top: 15px;">Error loading application details</p></div>';
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    document.getElementById('applicationDetails').innerHTML = '<div style="text-align: center; padding: 40px; color: #e74c3c;"><div style="font-size: 48px;">❌</div><p style="margin-top: 15px;">Error loading application details</p></div>';
                });
        }
        
        function displayApplicationDetails(app) {
            const statusColors = {
                'pending': '#f39c12',
                'under_review': '#3498db',
                'approved': '#27ae60',
                'declined': '#e74c3c',
                'enrolled': '#9b59b6'
            };
            
            const examStatusColors = {
                'not_scheduled': '#6c757d',
                'scheduled': '#3498db',
                'passed': '#27ae60',
                'failed': '#e74c3c'
            };
            
            let html = `
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px;">
                    <div>
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin-bottom: 15px;">👤 Personal Information</h3>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 40%;">Application Number:</td><td style="padding: 8px 0;"><strong>${app.application_number}</strong></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Full Name:</td><td style="padding: 8px 0;"><strong>${app.first_name} ${app.middle_name || ''} ${app.last_name} ${app.suffix || ''}</strong></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Date of Birth:</td><td style="padding: 8px 0;">${app.date_of_birth ? new Date(app.date_of_birth).toLocaleDateString() : 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Place of Birth:</td><td style="padding: 8px 0;">${app.place_of_birth || 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Gender:</td><td style="padding: 8px 0;">${app.gender}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Civil Status:</td><td style="padding: 8px 0;">${app.civil_status}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Nationality:</td><td style="padding: 8px 0;">${app.nationality}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Religion:</td><td style="padding: 8px 0;">${app.religion || 'N/A'}</td></tr>
                        </table>
                        
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin: 25px 0 15px;">📞 Contact Information</h3>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 40%;">Email:</td><td style="padding: 8px 0;">${app.email}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Mobile:</td><td style="padding: 8px 0;">${app.mobile_number}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Telephone:</td><td style="padding: 8px 0;">${app.telephone_number || 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666; vertical-align: top;">Current Address:</td><td style="padding: 8px 0;">${app.current_address}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666; vertical-align: top;">Permanent Address:</td><td style="padding: 8px 0;">${app.permanent_address}</td></tr>
                        </table>
                        
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin: 25px 0 15px;">🆘 Emergency Contact</h3>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 40%;">Name:</td><td style="padding: 8px 0;">${app.emergency_contact_name}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Relationship:</td><td style="padding: 8px 0;">${app.emergency_contact_relationship}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Contact Number:</td><td style="padding: 8px 0;">${app.emergency_contact_number}</td></tr>
                        </table>
                    </div>
                    
                    <div>
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin-bottom: 15px;">📚 Academic Background</h3>
                        <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 15px;">
                            <strong>Senior High School</strong>
                            <table style="width: 100%; font-size: 13px; margin-top: 8px;">
                                <tr><td style="padding: 5px 0; color: #666;">School:</td><td style="padding: 5px 0;">${app.senior_high_school || 'N/A'}</td></tr>
                                <tr><td style="padding: 5px 0; color: #666;">Year Graduated:</td><td style="padding: 5px 0;">${app.senior_high_year_graduated || 'N/A'}</td></tr>
                                <tr><td style="padding: 5px 0; color: #666;">Track:</td><td style="padding: 5px 0;">${app.senior_high_track || 'N/A'}</td></tr>
                                <tr><td style="padding: 5px 0; color: #666;">Strand:</td><td style="padding: 5px 0;"><strong>${app.senior_high_strand || 'N/A'}</strong></td></tr>
                            </table>
                        </div>
                        
                        <h4 style="color: #2c3e50; margin: 15px 0 10px;">📊 Academic Performance</h4>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 50%;">Grade 10 Average:</td><td style="padding: 8px 0;"><strong>${app.grade_10_average || 'N/A'}</strong></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Grade 11 Average:</td><td style="padding: 8px 0;"><strong>${app.grade_11_average || 'N/A'}</strong></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Grade 12 Average:</td><td style="padding: 8px 0;"><strong>${app.grade_12_average || 'N/A'}</strong></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">General Average:</td><td style="padding: 8px 0;"><strong style="color: #27ae60; font-size: 16px;">${app.general_average || 'N/A'}</strong></td></tr>
                        </table>
                        
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin: 25px 0 15px;">🎯 Course Preferences</h3>
                        <div style="background: #f8f9fa; padding: 12px; border-radius: 8px; margin-bottom: 8px; border-left: 4px solid #27ae60;">
                            <strong>1️⃣ First Choice:</strong> ${app.first_choice_code || 'N/A'}<br>
                            <span style="font-size: 12px; color: #666;">${app.first_choice_name || ''}</span>
                        </div>
                        <div style="background: #f8f9fa; padding: 12px; border-radius: 8px; margin-bottom: 8px; border-left: 4px solid #3498db;">
                            <strong>2️⃣ Second Choice:</strong> ${app.second_choice_code || 'N/A'}<br>
                            <span style="font-size: 12px; color: #666;">${app.second_choice_name || ''}</span>
                        </div>
                        <div style="background: #f8f9fa; padding: 12px; border-radius: 8px; border-left: 4px solid #f39c12;">
                            <strong>3️⃣ Third Choice:</strong> ${app.third_choice_code || 'N/A'}<br>
                            <span style="font-size: 12px; color: #666;">${app.third_choice_name || ''}</span>
                        </div>
                        
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin: 25px 0 15px;">📋 Application Status</h3>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 40%;">Status:</td><td style="padding: 8px 0;"><span style="background: ${statusColors[app.application_status]}; color: white; padding: 4px 12px; border-radius: 12px; font-size: 12px; font-weight: 600;">${app.application_status.toUpperCase().replace('_', ' ')}</span></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Applied Date:</td><td style="padding: 8px 0;">${new Date(app.application_date).toLocaleDateString()}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Reviewed By:</td><td style="padding: 8px 0;">${app.reviewer_name || 'Not reviewed yet'}</td></tr>
                            ${app.reviewed_at ? `<tr><td style="padding: 8px 0; color: #666;">Reviewed Date:</td><td style="padding: 8px 0;">${new Date(app.reviewed_at).toLocaleDateString()}</td></tr>` : ''}
                            ${app.student_number ? `<tr><td style="padding: 8px 0; color: #666;">Student Number:</td><td style="padding: 8px 0;"><strong>${app.student_number}</strong></td></tr>` : ''}
                        </table>
                        
                        ${app.exam_scheduled ? `
                        <h3 style="color: #2c3e50; border-bottom: 2px solid #007bff; padding-bottom: 10px; margin: 25px 0 15px;">📝 Entrance Examination</h3>
                        <table style="width: 100%; font-size: 14px;">
                            <tr><td style="padding: 8px 0; color: #666; width: 40%;">Exam Status:</td><td style="padding: 8px 0;"><span style="background: ${examStatusColors[app.exam_status]}; color: white; padding: 4px 12px; border-radius: 12px; font-size: 12px; font-weight: 600;">${app.exam_status.toUpperCase().replace('_', ' ')}</span></td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Exam Date:</td><td style="padding: 8px 0;">${app.exam_date ? new Date(app.exam_date).toLocaleDateString() : 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Exam Time:</td><td style="padding: 8px 0;">${app.exam_time || 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Exam Room:</td><td style="padding: 8px 0;">${app.exam_room || 'N/A'}</td></tr>
                            <tr><td style="padding: 8px 0; color: #666;">Exam Batch:</td><td style="padding: 8px 0;">${app.exam_batch || 'N/A'}</td></tr>
                            ${app.exam_score ? `<tr><td style="padding: 8px 0; color: #666;">Exam Score:</td><td style="padding: 8px 0;"><strong style="color: ${app.exam_status === 'passed' ? '#27ae60' : '#e74c3c'}; font-size: 18px;">${app.exam_score}/${app.exam_total_score}</strong> (Passing: ${app.exam_passing_score})</td></tr>` : ''}
                            ${app.grader_name ? `<tr><td style="padding: 8px 0; color: #666;">Graded By:</td><td style="padding: 8px 0;">${app.grader_name}</td></tr>` : ''}
                        </table>
                        ` : ''}
                    </div>
                </div>
                
                <div style="margin-top: 30px; padding-top: 20px; border-top: 2px solid #f0f0f0; text-align: right;">
                    <button onclick="closeModal()" class="btn btn-secondary">Close</button>
                </div>
            `;
            
            document.getElementById('applicationDetails').innerHTML = html;
        }
        
        function closeModal() {
            document.getElementById('applicationModal').style.display = 'none';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('applicationModal');
            if (event.target == modal) {
                closeModal();
            }
        }
        
        // Close modal on ESC key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeModal();
            }
        });
        
        function exportToCSV() {
            window.location.href = 'export_applications.php?' + window.location.search.substring(1);
        }
        
        // Add spinning animation for loading
        const style = document.createElement('style');
        style.textContent = `
            @keyframes spin {
                0% { transform: rotate(0deg); }
                100% { transform: rotate(360deg); }
            }
        `;
        document.head.appendChild(style);
    </script>
</body>
</html>