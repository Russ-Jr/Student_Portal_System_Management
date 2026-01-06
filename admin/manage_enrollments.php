<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle enrollment creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_enrollment'])) {
    $studentId = intval($_POST['student_id']);
    $classSectionId = intval($_POST['class_section_id']);
    $enrollmentDate = sanitize($_POST['enrollment_date']);
    $enrollmentType = sanitize($_POST['enrollment_type']);
    $isApproved = isset($_POST['is_approved']) ? 1 : 0;
    
    if (empty($studentId) || empty($classSectionId) || empty($enrollmentDate)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        // Check if already enrolled
        $checkQuery = "SELECT id FROM enrollments WHERE student_id = '$studentId' AND class_section_id = '$classSectionId'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'Student is already enrolled in this class.';
            $messageType = 'error';
        } else {
            // Check class capacity
            $capacityQuery = "SELECT cs.max_students, COUNT(e.id) as current_count
                FROM class_sections cs
                LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
                WHERE cs.id = '$classSectionId'
                GROUP BY cs.id";
            $capacityResult = $db->query($capacityQuery);
            $capacity = $capacityResult->fetch_assoc();
            
            if ($capacity['current_count'] >= $capacity['max_students']) {
                $message = 'Class is already full.';
                $messageType = 'error';
            } else {
                // Get subject units
                $unitsQuery = "SELECT s.units FROM class_sections cs 
                              INNER JOIN subjects s ON cs.subject_id = s.id 
                              WHERE cs.id = '$classSectionId'";
                $unitsResult = $db->query($unitsQuery);
                $unitsData = $unitsResult->fetch_assoc();
                $totalUnits = $unitsData['units'];
                
                $approvedBy = $isApproved ? $user['id'] : null;
                $approvedAt = $isApproved ? "NOW()" : "NULL";
                
                $insertQuery = "INSERT INTO enrollments (
                    student_id, class_section_id, enrollment_date, status, 
                    enrollment_type, is_approved, approved_by, approved_at, total_units
                ) VALUES (
                    '$studentId', 
                    '$classSectionId', 
                    '" . $db->escape($enrollmentDate) . "', 
                    'enrolled',
                    '" . $db->escape($enrollmentType) . "',
                    '$isApproved',
                    " . ($approvedBy ? "'$approvedBy'" : "NULL") . ",
                    $approvedAt,
                    '$totalUnits'
                )";
                
                if ($db->query($insertQuery)) {
                    $message = 'Student enrolled successfully!';
                    $messageType = 'success';
                    logAction('Created Enrollment', 'enrollments', $db->getLastInsertId());
                } else {
                    $message = 'Error enrolling student: ' . $db->getConnection()->error;
                    $messageType = 'error';
                }
            }
        }
    }
}

// Handle enrollment approval
if (isset($_GET['approve'])) {
    $enrollmentId = intval($_GET['approve']);
    $updateQuery = "UPDATE enrollments SET 
        is_approved = 1, 
        approved_by = '{$user['id']}', 
        approved_at = NOW() 
        WHERE id = '$enrollmentId'";
    if ($db->query($updateQuery)) {
        $message = 'Enrollment approved successfully!';
        $messageType = 'success';
        logAction('Approved Enrollment', 'enrollments', $enrollmentId);
    }
    header('Location: manage_enrollments.php');
    exit();
}

// Handle status change
if (isset($_GET['change_status'])) {
    $enrollmentId = intval($_GET['change_status']);
    $newStatus = sanitize($_GET['status']);
    
    if (in_array($newStatus, ['enrolled', 'dropped', 'completed'])) {
        $updateQuery = "UPDATE enrollments SET status = '" . $db->escape($newStatus) . "' WHERE id = '$enrollmentId'";
        if ($db->query($updateQuery)) {
            logAction('Changed Enrollment Status', 'enrollments', $enrollmentId);
        }
    }
    header('Location: manage_enrollments.php');
    exit();
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM enrollments WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted Enrollment', 'enrollments', $deleteId);
    }
    header('Location: manage_enrollments.php');
    exit();
}

// Get filter parameters
$classFilter = isset($_GET['class']) ? intval($_GET['class']) : 0;
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : '';
$typeFilter = isset($_GET['type']) ? sanitize($_GET['type']) : '';
$approvalFilter = isset($_GET['approval']) ? sanitize($_GET['approval']) : '';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query
$whereClause = "WHERE 1=1";
if ($classFilter > 0) {
    $whereClause .= " AND e.class_section_id = '$classFilter'";
}
if ($statusFilter && in_array($statusFilter, ['enrolled', 'dropped', 'completed'])) {
    $whereClause .= " AND e.status = '" . $db->escape($statusFilter) . "'";
}
if ($typeFilter && in_array($typeFilter, ['regular', 'irregular', 'overload', 'special'])) {
    $whereClause .= " AND e.enrollment_type = '" . $db->escape($typeFilter) . "'";
}
if ($approvalFilter === 'pending') {
    $whereClause .= " AND e.is_approved = 0";
} elseif ($approvalFilter === 'approved') {
    $whereClause .= " AND e.is_approved = 1";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.user_id LIKE '%$searchEscaped%' OR u.first_name LIKE '%$searchEscaped%' OR u.last_name LIKE '%$searchEscaped%' OR u.student_number LIKE '%$searchEscaped%')";
}

$enrollmentsQuery = "SELECT 
    e.*,
    u.user_id as student_code,
    u.student_number,
    CONCAT(u.first_name, ' ', u.last_name) as student_name,
    u.email as student_email,
    u.year_level as student_year,
    s.subject_code,
    s.subject_name,
    s.units as subject_units,
    cs.section_name,
    CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
    sy.year_name,
    sy.semester,
    CONCAT(approver.first_name, ' ', approver.last_name) as approved_by_name
FROM enrollments e
INNER JOIN users u ON e.student_id = u.id
INNER JOIN class_sections cs ON e.class_section_id = cs.id
INNER JOIN subjects s ON cs.subject_id = s.id
INNER JOIN users t ON cs.teacher_id = t.id
INNER JOIN school_years sy ON cs.school_year_id = sy.id
LEFT JOIN users approver ON e.approved_by = approver.id
$whereClause
ORDER BY e.is_approved ASC, e.enrollment_date DESC, u.last_name, u.first_name";

$enrollmentsResult = $db->query($enrollmentsQuery);

// Get students for dropdown
$studentsQuery = "SELECT id, user_id, student_number, first_name, last_name, year_level FROM users WHERE role = 'student' AND is_active = 1 ORDER BY last_name, first_name";
$studentsResult = $db->query($studentsQuery);
$students = [];
while ($row = $studentsResult->fetch_assoc()) {
    $students[] = $row;
}

// Get classes for dropdown
$classesQuery = "SELECT cs.id, s.subject_code, s.subject_name, s.units, cs.section_name, sy.year_name, sy.semester,
    CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
    cs.max_students,
    COUNT(e.id) as enrolled_count
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users t ON cs.teacher_id = t.id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.status = 'enrolled'
    WHERE cs.is_active = 1
    GROUP BY cs.id
    ORDER BY sy.start_date DESC, s.subject_code, cs.section_name";
$classesResult = $db->query($classesQuery);
$classes = [];
while ($row = $classesResult->fetch_assoc()) {
    $classes[] = $row;
}

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN is_approved = 0 THEN 1 ELSE 0 END) as pending_approval,
    SUM(CASE WHEN is_approved = 1 THEN 1 ELSE 0 END) as approved,
    SUM(CASE WHEN status = 'enrolled' THEN 1 ELSE 0 END) as enrolled,
    SUM(CASE WHEN enrollment_type = 'irregular' THEN 1 ELSE 0 END) as irregular
    FROM enrollments";
$statsResult = $db->query($statsQuery);
$stats = $statsResult->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Enrollments - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        .navbar { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display:flex; align-items:center; gap:10px; }
        .navbar-right a { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }
        .container { margin: 30px; }
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; }
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; transition: all 0.3s; text-decoration: none; display: inline-block; }
        .btn-primary { background-color: #667eea; color: white; }  
        .btn-primary:hover { background-color: #5568d3; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }
        .stat-box { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 8px; text-align: center; }
        .stat-label { font-size: 12px; opacity: 0.9; margin-bottom: 5px; text-transform: uppercase; }
        .stat-value { font-size: 32px; font-weight: bold; }
        .filter-section { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; align-items: end; }
        .filter-group { flex: 1; min-width: 180px; }
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: 14px; }
        .filter-group input, .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1200px; }
        .table thead { background-color: #f8f9fa; }
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        .table tbody tr.pending-approval { background-color: #fff3cd; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-enrolled { background-color: #d4edda; color: #155724; }
        .badge-dropped { background-color: #f8d7da; color: #721c24; }
        .badge-completed { background-color: #d1ecf1; color: #0c5460; }
        .badge-regular { background-color: #cce5ff; color: #004085; }
        .badge-irregular { background-color: #fff3cd; color: #856404; }
        .badge-overload { background-color: #f8d7da; color: #721c24; }
        .badge-special { background-color: #e7e7ff; color: #4a4a9f; }
        .badge-approved { background-color: #d4edda; color: #155724; }
        .badge-pending { background-color: #fff3cd; color: #856404; }
        .action-buttons { display: flex; gap: 5px; flex-wrap: wrap; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 700px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close-btn:hover { color: #000; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }
        .form-group input, .form-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus { outline: none; border-color: #667eea; }
        .required { color: #e74c3c; }
        .checkbox-group { display: flex; align-items: center; gap: 10px; }
        .checkbox-group input[type="checkbox"] { width: auto; }
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Enrollments (Enhanced)</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Enrollment Management</h1>
                <p style="color: #666;">Enroll students with approval workflow and enrollment types</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="stats-grid">
                <div class="stat-box">
                    <div class="stat-label">Total Enrollments</div>
                    <div class="stat-value"><?php echo $stats['total']; ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Pending Approval</div>
                    <div class="stat-value"><?php echo $stats['pending_approval']; ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Approved</div>
                    <div class="stat-value"><?php echo $stats['approved']; ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Currently Enrolled</div>
                    <div class="stat-value"><?php echo $stats['enrolled']; ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Irregular Students</div>
                    <div class="stat-value"><?php echo $stats['irregular']; ?></div>
                </div>
            </div>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                Enroll Student
            </button>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Class:</label>
                        <select name="class" onchange="this.form.submit()">
                            <option value="0">All Classes</option>
                            <?php foreach ($classes as $class): ?>
                                <option value="<?php echo $class['id']; ?>" <?php echo $classFilter == $class['id'] ? 'selected' : ''; ?>>
                                    <?php echo $class['subject_code']; ?> - <?php echo $class['section_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Status:</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">All Status</option>
                            <option value="enrolled" <?php echo $statusFilter === 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                            <option value="dropped" <?php echo $statusFilter === 'dropped' ? 'selected' : ''; ?>>Dropped</option>
                            <option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Type:</label>
                        <select name="type" onchange="this.form.submit()">
                            <option value="">All Types</option>
                            <option value="regular" <?php echo $typeFilter === 'regular' ? 'selected' : ''; ?>>Regular</option>
                            <option value="irregular" <?php echo $typeFilter === 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                            <option value="overload" <?php echo $typeFilter === 'overload' ? 'selected' : ''; ?>>Overload</option>
                            <option value="special" <?php echo $typeFilter === 'special' ? 'selected' : ''; ?>>Special</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Approval:</label>
                        <select name="approval" onchange="this.form.submit()">
                            <option value="">All</option>
                            <option value="pending" <?php echo $approvalFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="approved" <?php echo $approvalFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="Student ID or name" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Search</button>
                        <a href="manage_enrollments.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- Enrollments Table -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">All Enrollments (<?php echo $enrollmentsResult->num_rows; ?>)</h3>
            
            <?php if ($enrollmentsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Subject</th>
                                <th>Section</th>
                                <th>Teacher</th>
                                <th>School Year</th>
                                <th>Type</th>
                                <th>Units</th>
                                <th>Status</th>
                                <th>Approval</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($enrollment = $enrollmentsResult->fetch_assoc()): ?>
                                <tr class="<?php echo $enrollment['is_approved'] ? '' : 'pending-approval'; ?>">
                                    <td>
                                        <strong><?php echo $enrollment['student_number'] ?: $enrollment['student_code']; ?></strong><br>
                                        <small><?php echo $enrollment['student_name']; ?></small>
                                        <?php if ($enrollment['student_year']): ?>
                                            <br><small style="color: #666;">Year <?php echo $enrollment['student_year']; ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $enrollment['subject_code']; ?><br><small><?php echo $enrollment['subject_name']; ?></small></td>
                                    <td><?php echo $enrollment['section_name']; ?></td>
                                    <td><small><?php echo $enrollment['teacher_name']; ?></small></td>
                                    <td><small><?php echo $enrollment['year_name']; ?><br><?php echo $enrollment['semester']; ?></small></td>
                                    <td>
                                        <span class="badge badge-<?php echo $enrollment['enrollment_type']; ?>">
                                            <?php echo strtoupper($enrollment['enrollment_type']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $enrollment['total_units']; ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $enrollment['status']; ?>">
                                            <?php echo strtoupper($enrollment['status']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($enrollment['is_approved']): ?>
                                            <span class="badge badge-approved">APPROVED</span>
                                            <?php if ($enrollment['approved_by_name']): ?>
                                                <br><small style="color: #666;">by <?php echo $enrollment['approved_by_name']; ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge badge-pending">PENDING</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <?php if (!$enrollment['is_approved']): ?>
                                                <a href="?approve=<?php echo $enrollment['id']; ?>" 
                                                   class="btn btn-success btn-sm"
                                                   onclick="return confirm('Approve this enrollment?')">
                                                    Approve
                                                </a>
                                            <?php endif; ?>
                                            <select class="btn btn-sm" style="padding: 6px;" 
                                                    onchange="if(this.value) window.location.href='?change_status=<?php echo $enrollment['id']; ?>&status=' + this.value">
                                                <option value="">Change Status</option>
                                                <option value="enrolled">Enrolled</option>
                                                <option value="dropped">Dropped</option>
                                                <option value="completed">Completed</option>
                                            </select>
                                            <a href="?delete=<?php echo $enrollment['id']; ?>" 
                                               class="btn btn-danger btn-sm"
                                               onclick="return confirm('Delete this enrollment?')">
                                                Delete
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 40px;">No enrollments found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create Enrollment Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Enroll Student</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-group">
                    <label>Student <span class="required">*</span></label>
                    <select name="student_id" required id="student_select">
                        <option value="">Select Student</option>
                        <?php foreach ($students as $student): ?>
                            <option value="<?php echo $student['id']; ?>">
                                <?php echo $student['student_number'] ?: $student['user_id']; ?> - 
                                <?php echo $student['last_name']; ?>, <?php echo $student['first_name']; ?>
                                <?php if ($student['year_level']): ?>(Year <?php echo $student['year_level']; ?>)<?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Class Section <span class="required">*</span></label>
                    <select name="class_section_id" required id="class_select">
                        <option value="">Select Class Section</option>
                        <?php foreach ($classes as $class): ?>
                            <option value="<?php echo $class['id']; ?>" 
                                    data-units="<?php echo $class['units']; ?>"
                                    data-capacity="<?php echo $class['enrolled_count']; ?>/<?php echo $class['max_students']; ?>">
                                <?php echo $class['subject_code']; ?> - <?php echo $class['section_name']; ?> 
                                (<?php echo $class['teacher_name']; ?>) - 
                                <?php echo $class['year_name']; ?> <?php echo $class['semester']; ?>
                                [<?php echo $class['enrolled_count']; ?>/<?php echo $class['max_students']; ?>]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Enrollment Type <span class="required">*</span></label>
                    <select name="enrollment_type" required>
                        <option value="regular">Regular</option>
                        <option value="irregular">Irregular</option>
                        <option value="overload">Overload</option>
                        <option value="special">Special</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Enrollment Date <span class="required">*</span></label>
                    <input type="date" name="enrollment_date" required value="<?php echo date('Y-m-d'); ?>">
                </div>
                
                <div class="form-group">
                    <div class="checkbox-group">
                        <input type="checkbox" name="is_approved" id="create_is_approved" checked>
                        <label for="create_is_approved" style="margin: 0;">Approve Immediately</label>
                    </div>
                </div>
                
                <div class="info-badge">
                    <strong>Enrollment Types:</strong><br>
                    • <strong>Regular:</strong> Following standard curriculum<br>
                    • <strong>Irregular:</strong> Not following standard year/semester flow<br>
                    • <strong>Overload:</strong> Taking more than standard unit load<br>
                    • <strong>Special:</strong> Special cases (returning students, shifters, etc.)
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_enrollment" class="btn btn-success">Enroll Student</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        function openCreateModal() {
            document.getElementById('createModal').style.display = 'block';
        }
        
        function closeCreateModal() {
            document.getElementById('createModal').style.display = 'none';
            document.querySelector('#createModal form').reset();
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const createModal = document.getElementById('createModal');
            if (event.target == createModal) {
                closeCreateModal();
            }
        }
        
        // Show capacity warning
        document.getElementById('class_select')?.addEventListener('change', function() {
            const selectedOption = this.options[this.selectedIndex];
            const capacity = selectedOption.getAttribute('data-capacity');
            if (capacity) {
                const [enrolled, max] = capacity.split('/').map(Number);
                if (enrolled >= max) {
                    alert('Warning: This class is at full capacity!');
                }
            }
        });
    </script>
</body>
</html>