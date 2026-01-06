<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get active school year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    
    try {
        // Approve enrollment
        if ($_POST['action'] === 'approve') {
            $enrollmentId = intval($_POST['enrollment_id']);
            
            $stmt = $conn->prepare("UPDATE enrollments SET is_approved = 1, approved_by = ?, approved_at = NOW() WHERE id = ?");
            $stmt->bind_param("ii", $user['id'], $enrollmentId);
            
            if ($stmt->execute()) {
                logAction('Approved Enrollment', 'enrollments', $enrollmentId);
                echo json_encode(['success' => true, 'message' => 'Enrollment approved successfully']);
            } else {
                throw new Exception('Failed to approve enrollment');
            }
            exit;
        }
        
        // Reject enrollment
        if ($_POST['action'] === 'reject') {
            $enrollmentId = intval($_POST['enrollment_id']);
            
            $stmt = $conn->prepare("UPDATE enrollments SET is_approved = 0, approved_by = NULL, approved_at = NULL WHERE id = ?");
            $stmt->bind_param("i", $enrollmentId);
            
            if ($stmt->execute()) {
                logAction('Rejected Enrollment', 'enrollments', $enrollmentId);
                echo json_encode(['success' => true, 'message' => 'Enrollment rejected successfully']);
            } else {
                throw new Exception('Failed to reject enrollment');
            }
            exit;
        }
        
        // Change enrollment status
        if ($_POST['action'] === 'change_status') {
            $enrollmentId = intval($_POST['enrollment_id']);
            $status = $conn->real_escape_string($_POST['status']);
            
            $stmt = $conn->prepare("UPDATE enrollments SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $status, $enrollmentId);
            
            if ($stmt->execute()) {
                logAction('Changed Enrollment Status', 'enrollments', $enrollmentId, null, json_encode(['status' => $status]));
                echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
            } else {
                throw new Exception('Failed to update status');
            }
            exit;
        }
        
        // Update enrollment type
        if ($_POST['action'] === 'change_type') {
            $enrollmentId = intval($_POST['enrollment_id']);
            $type = $conn->real_escape_string($_POST['type']);
            
            $stmt = $conn->prepare("UPDATE enrollments SET enrollment_type = ? WHERE id = ?");
            $stmt->bind_param("si", $type, $enrollmentId);
            
            if ($stmt->execute()) {
                logAction('Changed Enrollment Type', 'enrollments', $enrollmentId, null, json_encode(['type' => $type]));
                echo json_encode(['success' => true, 'message' => 'Enrollment type updated successfully']);
            } else {
                throw new Exception('Failed to update enrollment type');
            }
            exit;
        }
        
        // Delete enrollment
        if ($_POST['action'] === 'delete') {
            $enrollmentId = intval($_POST['enrollment_id']);
            
            // Get enrollment info before deletion
            $stmt = $conn->prepare("SELECT * FROM enrollments WHERE id = ?");
            $stmt->bind_param("i", $enrollmentId);
            $stmt->execute();
            $enrollment = $stmt->get_result()->fetch_assoc();
            
            $stmt = $conn->prepare("DELETE FROM enrollments WHERE id = ?");
            $stmt->bind_param("i", $enrollmentId);
            
            if ($stmt->execute()) {
                logAction('Deleted Enrollment', 'enrollments', $enrollmentId, json_encode($enrollment));
                echo json_encode(['success' => true, 'message' => 'Enrollment deleted successfully']);
            } else {
                throw new Exception('Failed to delete enrollment');
            }
            exit;
        }
        
        // Bulk approve
        if ($_POST['action'] === 'bulk_approve') {
            $enrollmentIds = json_decode($_POST['enrollment_ids'], true);
            
            if (empty($enrollmentIds)) {
                throw new Exception('No enrollments selected');
            }
            
            $placeholders = implode(',', array_fill(0, count($enrollmentIds), '?'));
            $stmt = $conn->prepare("UPDATE enrollments SET is_approved = 1, approved_by = ?, approved_at = NOW() WHERE id IN ($placeholders)");
            
            $types = 'i' . str_repeat('i', count($enrollmentIds));
            $params = array_merge([$user['id']], $enrollmentIds);
            $stmt->bind_param($types, ...$params);
            
            if ($stmt->execute()) {
                logAction('Bulk Approved Enrollments', 'enrollments', null, null, json_encode(['count' => count($enrollmentIds)]));
                echo json_encode(['success' => true, 'message' => count($enrollmentIds) . ' enrollments approved successfully']);
            } else {
                throw new Exception('Failed to approve enrollments');
            }
            exit;
        }
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// Get filter parameters
$filterSchoolYear = isset($_GET['school_year']) ? intval($_GET['school_year']) : $schoolYearId;
$filterStatus = isset($_GET['status']) ? $conn->real_escape_string($_GET['status']) : '';
$filterApprovalStatus = isset($_GET['approval']) ? $conn->real_escape_string($_GET['approval']) : '';
$filterCollege = isset($_GET['college']) ? intval($_GET['college']) : 0;
$filterCourse = isset($_GET['course']) ? intval($_GET['course']) : 0;
$filterType = isset($_GET['type']) ? $conn->real_escape_string($_GET['type']) : '';
$searchTerm = isset($_GET['search']) ? $conn->real_escape_string($_GET['search']) : '';

// Build WHERE clause
$whereConditions = [];
$whereConditions[] = "cs.school_year_id = $filterSchoolYear";

if ($filterStatus) {
    $whereConditions[] = "e.status = '$filterStatus'";
}

if ($filterApprovalStatus === 'approved') {
    $whereConditions[] = "e.is_approved = 1";
} elseif ($filterApprovalStatus === 'pending') {
    $whereConditions[] = "e.is_approved = 0";
}

if ($filterCollege > 0) {
    $whereConditions[] = "u.college_id = $filterCollege";
}

if ($filterCourse > 0) {
    $whereConditions[] = "u.course_id = $filterCourse";
}

if ($filterType) {
    $whereConditions[] = "e.enrollment_type = '$filterType'";
}

if ($searchTerm) {
    $whereConditions[] = "(u.student_number LIKE '%$searchTerm%' OR u.first_name LIKE '%$searchTerm%' OR u.last_name LIKE '%$searchTerm%' OR s.subject_code LIKE '%$searchTerm%' OR s.subject_name LIKE '%$searchTerm%')";
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Get enrollments with full details
$query = "
    SELECT 
        e.*,
        u.student_number,
        CONCAT(u.first_name, ' ', u.last_name) as student_name,
        u.email,
        u.course_id,
        u.year_level,
        u.semester,
        u.course_section,
        co.course_name,
        co.course_code,
        col.college_name,
        col.college_code,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        s.units,
        CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
        sy.year_name,
        sy.semester as school_semester,
        CONCAT(approver.first_name, ' ', approver.last_name) as approved_by_name,
        (SELECT IFNULL(SUM(g.overall_grade), 0) FROM grades g WHERE g.enrollment_id = e.id) as current_grade
    FROM enrollments e
    INNER JOIN users u ON e.student_id = u.id
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users t ON cs.teacher_id = t.id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    LEFT JOIN courses co ON u.course_id = co.id
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN users approver ON e.approved_by = approver.id
    $whereClause
    ORDER BY e.created_at DESC
";

$enrollments = $conn->query($query);

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_enrollments,
        SUM(CASE WHEN e.is_approved = 1 THEN 1 ELSE 0 END) as approved_count,
        SUM(CASE WHEN e.is_approved = 0 THEN 1 ELSE 0 END) as pending_count,
        SUM(CASE WHEN e.status = 'enrolled' THEN 1 ELSE 0 END) as active_count,
        SUM(CASE WHEN e.status = 'dropped' THEN 1 ELSE 0 END) as dropped_count,
        SUM(CASE WHEN e.status = 'completed' THEN 1 ELSE 0 END) as completed_count,
        SUM(CASE WHEN e.enrollment_type = 'regular' THEN 1 ELSE 0 END) as regular_count,
        SUM(CASE WHEN e.enrollment_type = 'irregular' THEN 1 ELSE 0 END) as irregular_count,
        IFNULL(SUM(s.units), 0) as total_units
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users u ON e.student_id = u.id
    $whereClause
";

$stats = $conn->query($statsQuery)->fetch_assoc();

// Get school years for filter
$schoolYears = $conn->query("SELECT * FROM school_years ORDER BY start_date DESC");

// Get colleges for filter
$colleges = $conn->query("SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name");

// Get courses for filter
$coursesQuery = "SELECT * FROM courses WHERE is_active = 1";
if ($filterCollege > 0) {
    $coursesQuery .= " AND college_id = $filterCollege";
}
$coursesQuery .= " ORDER BY course_name";
$courses = $conn->query($coursesQuery);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Enrollments - Admin Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .user-info { display: flex; align-items: center; gap: 15px; }
        .back-btn, .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover, .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1400px; margin: 30px auto; padding: 0 20px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.approved { border-left-color: #27ae60; }
        .stat-card.pending { border-left-color: #f39c12; }
        .stat-card.dropped { border-left-color: #e74c3c; }
        .stat-card.completed { border-left-color: #9b59b6; }
        .stat-card.irregular { border-left-color: #e67e22; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 8px; }
        .stat-value { font-size: 28px; font-weight: bold; color: #2c3e50; }
        
        .filters-section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .filters-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 12px; color: #666; margin-bottom: 5px; font-weight: 600; }
        .filter-group select, .filter-group input { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .section-title { font-size: 20px; color: #2c3e50; font-weight: 600; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #f0f0f0; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; font-size: 12px; text-transform: uppercase; position: sticky; top: 0; z-index: 10; }
        tr:hover { background-color: #f8f9fa; }
        
        .btn { padding: 8px 16px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #d68910; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        .btn-group { display: flex; gap: 5px; }
        
        .badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-warning { background: #fff3cd; color: #856404; }
        .badge-danger { background: #f8d7da; color: #721c24; }
        .badge-info { background: #d1ecf1; color: #0c5460; }
        .badge-secondary { background: #e2e3e5; color: #383d41; }
        .badge-primary { background: #cfe2ff; color: #084298; }
        
        .checkbox-cell { text-align: center; }
        .checkbox-cell input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .alert-success { background: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        .alert-info { background: #d1ecf1; border-left: 4px solid #17a2b8; color: #0c5460; }
        
        .action-dropdown { position: relative; display: inline-block; }
        .dropdown-content { display: none; position: absolute; right: 0; background: white; min-width: 180px; box-shadow: 0 4px 15px rgba(0,0,0,0.15); border-radius: 8px; z-index: 100; }
        .dropdown-content a { color: #333; padding: 12px 16px; text-decoration: none; display: block; font-size: 13px; transition: background 0.2s; }
        .dropdown-content a:hover { background: #f8f9fa; }
        .action-dropdown:hover .dropdown-content { display: block; }
        
        @media (max-width: 768px) {
            .container { margin: 15px auto; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .filters-grid { grid-template-columns: 1fr; }
            .table-container { font-size: 12px; }
            th, td { padding: 8px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>📋 Manage Enrollments - Admin Portal</h1>
        </div>
        <div class="user-info">
            <span>Welcome, <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            <a href="dashboard.php" class="back-btn">← Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">📋 Enrollment Management</h1>
            <p class="page-subtitle">Comprehensive oversight and management of all student enrollments</p>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Enrollments</div>
                <div class="stat-value"><?php echo number_format($stats['total_enrollments'] ?? 0); ?></div>
            </div>
            <div class="stat-card approved">
                <div class="stat-label">Approved</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['approved_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card pending">
                <div class="stat-label">Pending Approval</div>
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['pending_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Active</div>
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['active_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card dropped">
                <div class="stat-label">Dropped</div>
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['dropped_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card completed">
                <div class="stat-label">Completed</div>
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($stats['completed_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Regular Type</div>
                <div class="stat-value" style="color: #1abc9c;"><?php echo number_format($stats['regular_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card irregular">
                <div class="stat-label">Irregular Type</div>
                <div class="stat-value" style="color: #e67e22;"><?php echo number_format($stats['irregular_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Units</div>
                <div class="stat-value" style="color: #34495e;"><?php echo number_format($stats['total_units'] ?? 0); ?></div>
            </div>
        </div>
        
        <div class="filters-section">
            <form method="GET" action="" id="filterForm">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label>School Year</label>
                        <select name="school_year" onchange="this.form.submit()">
                            <?php while ($sy = $schoolYears->fetch_assoc()): ?>
                                <option value="<?php echo $sy['id']; ?>" <?php echo $filterSchoolYear == $sy['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($sy['year_name'] . ' - ' . $sy['semester']); ?>
                                    <?php echo $sy['is_active'] ? '(Active)' : ''; ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>College</label>
                        <select name="college" onchange="this.form.submit()">
                            <option value="">All Colleges</option>
                            <?php while ($col = $colleges->fetch_assoc()): ?>
                                <option value="<?php echo $col['id']; ?>" <?php echo $filterCollege == $col['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($col['college_code'] . ' - ' . $col['college_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Course</label>
                        <select name="course" onchange="this.form.submit()">
                            <option value="">All Courses</option>
                            <?php while ($course = $courses->fetch_assoc()): ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $filterCourse == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Status</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">All Status</option>
                            <option value="enrolled" <?php echo $filterStatus === 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                            <option value="dropped" <?php echo $filterStatus === 'dropped' ? 'selected' : ''; ?>>Dropped</option>
                            <option value="completed" <?php echo $filterStatus === 'completed' ? 'selected' : ''; ?>>Completed</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Approval Status</label>
                        <select name="approval" onchange="this.form.submit()">
                            <option value="">All</option>
                            <option value="approved" <?php echo $filterApprovalStatus === 'approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="pending" <?php echo $filterApprovalStatus === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Enrollment Type</label>
                        <select name="type" onchange="this.form.submit()">
                            <option value="">All Types</option>
                            <option value="regular" <?php echo $filterType === 'regular' ? 'selected' : ''; ?>>Regular</option>
                            <option value="irregular" <?php echo $filterType === 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                            <option value="overload" <?php echo $filterType === 'overload' ? 'selected' : ''; ?>>Overload</option>
                            <option value="special" <?php echo $filterType === 'special' ? 'selected' : ''; ?>>Special</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Search</label>
                        <input type="text" name="search" placeholder="Student, Subject..." value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">🔍 Apply Filters</button>
                    <a href="manage_enrollments.php" class="btn btn-secondary">🔄 Clear Filters</a>
                    <button type="button" class="btn btn-success" onclick="bulkApprove()">✅ Bulk Approve Selected</button>
                    <button type="button" class="btn btn-primary" onclick="exportEnrollments()">📊 Export to CSV</button>
                </div>
            </form>
        </div>
        
        <div id="messageContainer"></div>
        
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">Enrollment Records (<?php echo number_format($enrollments->num_rows); ?>)</h2>
                <div class="btn-group">
                    <label class="btn btn-sm btn-secondary">
                        <input type="checkbox" id="selectAll" onchange="toggleSelectAll()" style="margin-right: 5px;">
                        Select All
                    </label>
                </div>
            </div>
            
            <?php if ($enrollments->num_rows > 0): ?>
                <div class="table-container">
                    <table id="enrollmentsTable">
                        <thead>
                            <tr>
                                <th class="checkbox-cell">
                                    <input type="checkbox" id="selectAllHeader" onchange="toggleSelectAll()">
                                </th>
                                <th>ID</th>
                                <th>Student</th>
                                <th>Course</th>
                                <th>College</th>
                                <th>Subject</th>
                                <th>Section</th>
                                <th>Teacher</th>
                                <th>Units</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Approval</th>
                                <th>Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($enrollment = $enrollments->fetch_assoc()): ?>
                                <tr>
                                    <td class="checkbox-cell">
                                        <input type="checkbox" class="enrollment-checkbox" value="<?php echo $enrollment['id']; ?>">
                                    </td>
                                    <td><?php echo $enrollment['id']; ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($enrollment['student_name']); ?></strong><br>
                                        <small style="color: #666;"><?php echo htmlspecialchars($enrollment['student_number']); ?></small><br>
                                        <small style="color: #999;">Y<?php echo $enrollment['year_level']; ?>-S<?php echo $enrollment['semester']; ?></small>
                                        <?php if ($enrollment['course_section']): ?>
                                            <br><small style="color: #3498db;">Section: <?php echo htmlspecialchars($enrollment['course_section']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($enrollment['course_code'] ?? 'N/A'); ?></strong><br>
                                        <small style="color: #666;"><?php echo htmlspecialchars(substr($enrollment['course_name'] ?? '', 0, 40)); ?></small>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($enrollment['college_code'] ?? 'N/A'); ?></strong><br>
                                        <small style="color: #666;"><?php echo htmlspecialchars(substr($enrollment['college_name'] ?? '', 0, 30)); ?></small>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($enrollment['subject_code']); ?></strong><br>
                                        <small style="color: #666;"><?php echo htmlspecialchars(substr($enrollment['subject_name'], 0, 40)); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($enrollment['section_name']); ?></td>
                                    <td>
                                        <small><?php echo htmlspecialchars($enrollment['teacher_name']); ?></small>
                                    </td>
                                    <td><strong><?php echo $enrollment['units']; ?></strong></td>
                                    <td>
                                        <span class="badge <?php 
                                            echo $enrollment['enrollment_type'] === 'regular' ? 'badge-success' : 
                                                ($enrollment['enrollment_type'] === 'irregular' ? 'badge-warning' : 
                                                ($enrollment['enrollment_type'] === 'overload' ? 'badge-danger' : 'badge-info')); 
                                        ?>">
                                            <?php echo strtoupper($enrollment['enrollment_type']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?php 
                                            echo $enrollment['status'] === 'enrolled' ? 'badge-success' : 
                                                ($enrollment['status'] === 'dropped' ? 'badge-danger' : 'badge-primary'); 
                                        ?>">
                                            <?php echo strtoupper($enrollment['status']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($enrollment['is_approved']): ?>
                                            <span class="badge badge-success">✓ APPROVED</span><br>
                                            <small style="color: #666;">by <?php echo htmlspecialchars($enrollment['approved_by_name'] ?? 'System'); ?></small><br>
                                            <small style="color: #999;"><?php echo date('M d, Y', strtotime($enrollment['approved_at'])); ?></small>
                                        <?php else: ?>
                                            <span class="badge badge-warning">⏳ PENDING</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <small><?php echo date('M d, Y', strtotime($enrollment['enrollment_date'])); ?></small>
                                    </td>
                                    <td>
                                        <div class="action-dropdown">
                                            <button class="btn btn-sm btn-secondary">⚙️ Actions ▼</button>
                                            <div class="dropdown-content">
                                                <?php if (!$enrollment['is_approved']): ?>
                                                    <a href="#" onclick="approveEnrollment(<?php echo $enrollment['id']; ?>); return false;">
                                                        ✅ Approve
                                                    </a>
                                                <?php else: ?>
                                                    <a href="#" onclick="rejectEnrollment(<?php echo $enrollment['id']; ?>); return false;">
                                                        ❌ Revoke Approval
                                                    </a>
                                                <?php endif; ?>
                                                <a href="#" onclick="changeStatus(<?php echo $enrollment['id']; ?>); return false;">
                                                    🔄 Change Status
                                                </a>
                                                <a href="#" onclick="changeType(<?php echo $enrollment['id']; ?>); return false;">
                                                    📝 Change Type
                                                </a>
                                                <a href="#" onclick="viewDetails(<?php echo $enrollment['id']; ?>); return false;">
                                                    👁️ View Details
                                                </a>
                                                <a href="#" onclick="deleteEnrollment(<?php echo $enrollment['id']; ?>); return false;" style="color: #e74c3c;">
                                                    🗑️ Delete
                                                </a>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">📋</div>
                    <p>No enrollments found matching your criteria</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function showMessage(message, type = 'success') {
            const container = document.getElementById('messageContainer');
            const alertClass = type === 'success' ? 'alert-success' : (type === 'error' ? 'alert-danger' : 'alert-info');
            
            container.innerHTML = `<div class="alert ${alertClass}">${message}</div>`;
            
            setTimeout(() => {
                container.innerHTML = '';
            }, 5000);
            
            // Scroll to message
            container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        
        function toggleSelectAll() {
            const selectAllCheckboxes = document.querySelectorAll('#selectAll, #selectAllHeader');
            const checkboxes = document.querySelectorAll('.enrollment-checkbox');
            const isChecked = selectAllCheckboxes[0].checked;
            
            selectAllCheckboxes.forEach(cb => cb.checked = isChecked);
            checkboxes.forEach(cb => cb.checked = isChecked);
        }
        
        function getSelectedEnrollments() {
            const checkboxes = document.querySelectorAll('.enrollment-checkbox:checked');
            return Array.from(checkboxes).map(cb => cb.value);
        }
        
        async function approveEnrollment(id) {
            if (!confirm('Approve this enrollment?')) return;
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=approve&enrollment_id=${id}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error approving enrollment: ' + error.message, 'error');
            }
        }
        
        async function rejectEnrollment(id) {
            if (!confirm('Revoke approval for this enrollment?')) return;
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=reject&enrollment_id=${id}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error revoking approval: ' + error.message, 'error');
            }
        }
        
        async function changeStatus(id) {
            const status = prompt('Enter new status (enrolled, dropped, completed):');
            if (!status) return;
            
            const validStatuses = ['enrolled', 'dropped', 'completed'];
            if (!validStatuses.includes(status.toLowerCase())) {
                showMessage('Invalid status. Must be: enrolled, dropped, or completed', 'error');
                return;
            }
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=change_status&enrollment_id=${id}&status=${status.toLowerCase()}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error changing status: ' + error.message, 'error');
            }
        }
        
        async function changeType(id) {
            const type = prompt('Enter new enrollment type (regular, irregular, overload, special):');
            if (!type) return;
            
            const validTypes = ['regular', 'irregular', 'overload', 'special'];
            if (!validTypes.includes(type.toLowerCase())) {
                showMessage('Invalid type. Must be: regular, irregular, overload, or special', 'error');
                return;
            }
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=change_type&enrollment_id=${id}&type=${type.toLowerCase()}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error changing type: ' + error.message, 'error');
            }
        }
        
        async function deleteEnrollment(id) {
            if (!confirm('⚠️ WARNING: This will permanently delete this enrollment record.\n\nThis action cannot be undone. Continue?')) return;
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=delete&enrollment_id=${id}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error deleting enrollment: ' + error.message, 'error');
            }
        }
        
        async function bulkApprove() {
            const selected = getSelectedEnrollments();
            
            if (selected.length === 0) {
                showMessage('Please select at least one enrollment', 'error');
                return;
            }
            
            if (!confirm(`Approve ${selected.length} selected enrollment(s)?`)) return;
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `ajax=1&action=bulk_approve&enrollment_ids=${JSON.stringify(selected)}`
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error bulk approving: ' + error.message, 'error');
            }
        }
        
        function viewDetails(id) {
            // Find the row
            const row = event.target.closest('tr');
            if (!row) return;
            
            // Get all cell data
            const cells = row.querySelectorAll('td');
            let details = 'Enrollment Details:\n\n';
            details += `ID: ${cells[1].textContent.trim()}\n`;
            details += `Student: ${cells[2].querySelector('strong').textContent.trim()}\n`;
            details += `Student Number: ${cells[2].querySelector('small').textContent.trim()}\n`;
            details += `Course: ${cells[3].querySelector('strong').textContent.trim()}\n`;
            details += `College: ${cells[4].querySelector('strong').textContent.trim()}\n`;
            details += `Subject: ${cells[5].querySelector('strong').textContent.trim()} - ${cells[5].querySelector('small').textContent.trim()}\n`;
            details += `Section: ${cells[6].textContent.trim()}\n`;
            details += `Teacher: ${cells[7].textContent.trim()}\n`;
            details += `Units: ${cells[8].textContent.trim()}\n`;
            details += `Type: ${cells[9].textContent.trim()}\n`;
            details += `Status: ${cells[10].textContent.trim()}\n`;
            details += `Approval: ${cells[11].textContent.trim()}\n`;
            details += `Date: ${cells[12].textContent.trim()}\n`;
            
            alert(details);
        }
        
        function exportEnrollments() {
            const table = document.getElementById('enrollmentsTable');
            let csv = [];
            
            // Get headers
            const headers = Array.from(table.querySelectorAll('thead th'))
                .slice(1) // Skip checkbox column
                .map(th => th.textContent.trim());
            csv.push(headers.join(','));
            
            // Get data rows
            const rows = table.querySelectorAll('tbody tr');
            rows.forEach(row => {
                const cells = Array.from(row.querySelectorAll('td'))
                    .slice(1) // Skip checkbox column
                    .map(td => {
                        let text = td.textContent.trim();
                        // Clean up text
                        text = text.replace(/\n/g, ' ').replace(/\s+/g, ' ');
                        // Escape commas
                        if (text.includes(',')) {
                            text = `"${text}"`;
                        }
                        return text;
                    });
                csv.push(cells.join(','));
            });
            
            // Download
            const csvContent = csv.join('\n');
            const blob = new Blob([csvContent], { type: 'text/csv' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `enrollments_${new Date().toISOString().split('T')[0]}.csv`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            window.URL.revokeObjectURL(url);
            
            showMessage('Enrollments exported successfully', 'success');
        }
        
        // Auto-sync select all checkboxes
        document.addEventListener('DOMContentLoaded', function() {
            const checkboxes = document.querySelectorAll('.enrollment-checkbox');
            const selectAllCheckboxes = document.querySelectorAll('#selectAll, #selectAllHeader');
            
            checkboxes.forEach(cb => {
                cb.addEventListener('change', function() {
                    const allChecked = Array.from(checkboxes).every(c => c.checked);
                    const noneChecked = Array.from(checkboxes).every(c => !c.checked);
                    
                    selectAllCheckboxes.forEach(sa => {
                        sa.checked = allChecked;
                        sa.indeterminate = !allChecked && !noneChecked;
                    });
                });
            });
        });
        
        // Keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            // Ctrl/Cmd + A = Select All
            if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
                e.preventDefault();
                const selectAll = document.getElementById('selectAll');
                selectAll.checked = !selectAll.checked;
                toggleSelectAll();
            }
            
            // Ctrl/Cmd + E = Export
            if ((e.ctrlKey || e.metaKey) && e.key === 'e') {
                e.preventDefault();
                exportEnrollments();
            }
        });
    </script>
</body>
</html>