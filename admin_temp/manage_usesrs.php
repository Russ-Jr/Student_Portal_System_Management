<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    
    try {
        // Create new user
        if ($_POST['action'] === 'create') {
            $userId = $conn->real_escape_string($_POST['user_id']);
            $email = $conn->real_escape_string($_POST['email']);
            $firstName = $conn->real_escape_string($_POST['first_name']);
            $lastName = $conn->real_escape_string($_POST['last_name']);
            $role = $conn->real_escape_string($_POST['role']);
            $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
            
            // Optional fields
            $studentNumber = isset($_POST['student_number']) ? "'" . $conn->real_escape_string($_POST['student_number']) . "'" : "NULL";
            $schoolEmail = isset($_POST['school_email']) ? "'" . $conn->real_escape_string($_POST['school_email']) . "'" : "NULL";
            $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : "NULL";
            $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : "NULL";
            $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : "NULL";
            $courseSection = isset($_POST['course_section']) ? "'" . $conn->real_escape_string($_POST['course_section']) . "'" : "NULL";
            $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : "NULL";
            $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : "NULL";
            $academicStatus = isset($_POST['academic_status']) ? "'" . $conn->real_escape_string($_POST['academic_status']) . "'" : "'regular'";
            $admissionYear = !empty($_POST['admission_year']) ? intval($_POST['admission_year']) : "NULL";
            $contactNumber = isset($_POST['contact_number']) ? "'" . $conn->real_escape_string($_POST['contact_number']) . "'" : "NULL";
            $address = isset($_POST['address']) ? "'" . $conn->real_escape_string($_POST['address']) . "'" : "NULL";
            $dateOfBirth = isset($_POST['date_of_birth']) ? "'" . $conn->real_escape_string($_POST['date_of_birth']) . "'" : "NULL";
            
            // Check if user_id or email already exists
            $checkQuery = "SELECT id FROM users WHERE user_id = '$userId' OR email = '$email'";
            if ($conn->query($checkQuery)->num_rows > 0) {
                throw new Exception('User ID or email already exists');
            }
            
            $query = "INSERT INTO users (
                user_id, email, school_email, password, first_name, last_name, role,
                student_number, college_id, department_id, course_id, course_section,
                year_level, semester, academic_status, admission_year, contact_number,
                address, date_of_birth, is_active
            ) VALUES (
                '$userId', '$email', $schoolEmail, '$password', '$firstName', '$lastName', '$role',
                $studentNumber, $collegeId, $departmentId, $courseId, $courseSection,
                $yearLevel, $semester, $academicStatus, $admissionYear, $contactNumber,
                $address, $dateOfBirth, 1
            )";
            
            if ($conn->query($query)) {
                $newUserId = $conn->insert_id;
                logAction('Created User', 'users', $newUserId, null, json_encode(['user_id' => $userId, 'role' => $role]));
                echo json_encode(['success' => true, 'message' => 'User created successfully']);
            } else {
                throw new Exception('Failed to create user: ' . $conn->error);
            }
            exit;
        }
        
        // Update user
        if ($_POST['action'] === 'update') {
            $id = intval($_POST['id']);
            $email = $conn->real_escape_string($_POST['email']);
            $firstName = $conn->real_escape_string($_POST['first_name']);
            $lastName = $conn->real_escape_string($_POST['last_name']);
            $role = $conn->real_escape_string($_POST['role']);
            
            $studentNumber = isset($_POST['student_number']) ? "'" . $conn->real_escape_string($_POST['student_number']) . "'" : "NULL";
            $schoolEmail = isset($_POST['school_email']) ? "'" . $conn->real_escape_string($_POST['school_email']) . "'" : "NULL";
            $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : "NULL";
            $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : "NULL";
            $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : "NULL";
            $courseSection = isset($_POST['course_section']) ? "'" . $conn->real_escape_string($_POST['course_section']) . "'" : "NULL";
            $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : "NULL";
            $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : "NULL";
            $academicStatus = isset($_POST['academic_status']) ? "'" . $conn->real_escape_string($_POST['academic_status']) . "'" : "'regular'";
            $admissionYear = !empty($_POST['admission_year']) ? intval($_POST['admission_year']) : "NULL";
            $contactNumber = isset($_POST['contact_number']) ? "'" . $conn->real_escape_string($_POST['contact_number']) . "'" : "NULL";
            $address = isset($_POST['address']) ? "'" . $conn->real_escape_string($_POST['address']) . "'" : "NULL";
            $dateOfBirth = isset($_POST['date_of_birth']) ? "'" . $conn->real_escape_string($_POST['date_of_birth']) . "'" : "NULL";
            
            // Get old values for audit log
            $oldData = $conn->query("SELECT * FROM users WHERE id = $id")->fetch_assoc();
            
            $query = "UPDATE users SET
                email = '$email',
                school_email = $schoolEmail,
                first_name = '$firstName',
                last_name = '$lastName',
                role = '$role',
                student_number = $studentNumber,
                college_id = $collegeId,
                department_id = $departmentId,
                course_id = $courseId,
                course_section = $courseSection,
                year_level = $yearLevel,
                semester = $semester,
                academic_status = $academicStatus,
                admission_year = $admissionYear,
                contact_number = $contactNumber,
                address = $address,
                date_of_birth = $dateOfBirth
            WHERE id = $id";
            
            if ($conn->query($query)) {
                logAction('Updated User', 'users', $id, json_encode($oldData), json_encode($_POST));
                echo json_encode(['success' => true, 'message' => 'User updated successfully']);
            } else {
                throw new Exception('Failed to update user: ' . $conn->error);
            }
            exit;
        }
        
        // Reset password
        if ($_POST['action'] === 'reset_password') {
            $id = intval($_POST['id']);
            $newPassword = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
            
            $query = "UPDATE users SET password = '$newPassword' WHERE id = $id";
            
            if ($conn->query($query)) {
                logAction('Reset User Password', 'users', $id);
                echo json_encode(['success' => true, 'message' => 'Password reset successfully']);
            } else {
                throw new Exception('Failed to reset password');
            }
            exit;
        }
        
        // Toggle active status
        if ($_POST['action'] === 'toggle_status') {
            $id = intval($_POST['id']);
            
            $query = "UPDATE users SET is_active = NOT is_active WHERE id = $id";
            
            if ($conn->query($query)) {
                logAction('Toggled User Status', 'users', $id);
                echo json_encode(['success' => true, 'message' => 'User status updated successfully']);
            } else {
                throw new Exception('Failed to update status');
            }
            exit;
        }
        
        // Delete user
        if ($_POST['action'] === 'delete') {
            $id = intval($_POST['id']);
            
            // Prevent deleting own account
            if ($id == $user['id']) {
                throw new Exception('Cannot delete your own account');
            }
            
            // Get user data before deletion
            $userData = $conn->query("SELECT * FROM users WHERE id = $id")->fetch_assoc();
            
            // Check if user has dependencies (enrollments, grades, etc.)
            $enrollmentCheck = $conn->query("SELECT COUNT(*) as count FROM enrollments WHERE student_id = $id")->fetch_assoc();
            
            if ($enrollmentCheck['count'] > 0) {
                throw new Exception('Cannot delete user with existing enrollments. Please deactivate instead.');
            }
            
            $query = "DELETE FROM users WHERE id = $id";
            
            if ($conn->query($query)) {
                logAction('Deleted User', 'users', $id, json_encode($userData));
                echo json_encode(['success' => true, 'message' => 'User deleted successfully']);
            } else {
                throw new Exception('Failed to delete user: ' . $conn->error);
            }
            exit;
        }
        
        // Bulk activate
        if ($_POST['action'] === 'bulk_activate') {
            $userIds = json_decode($_POST['user_ids'], true);
            
            if (empty($userIds)) {
                throw new Exception('No users selected');
            }
            
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $stmt = $conn->prepare("UPDATE users SET is_active = 1 WHERE id IN ($placeholders)");
            
            $types = str_repeat('i', count($userIds));
            $stmt->bind_param($types, ...$userIds);
            
            if ($stmt->execute()) {
                logAction('Bulk Activated Users', 'users', null, null, json_encode(['count' => count($userIds)]));
                echo json_encode(['success' => true, 'message' => count($userIds) . ' users activated successfully']);
            } else {
                throw new Exception('Failed to activate users');
            }
            exit;
        }
        
        // Bulk deactivate
        if ($_POST['action'] === 'bulk_deactivate') {
            $userIds = json_decode($_POST['user_ids'], true);
            
            if (empty($userIds)) {
                throw new Exception('No users selected');
            }
            
            // Prevent deactivating own account
            if (in_array($user['id'], $userIds)) {
                throw new Exception('Cannot deactivate your own account');
            }
            
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $stmt = $conn->prepare("UPDATE users SET is_active = 0 WHERE id IN ($placeholders)");
            
            $types = str_repeat('i', count($userIds));
            $stmt->bind_param($types, ...$userIds);
            
            if ($stmt->execute()) {
                logAction('Bulk Deactivated Users', 'users', null, null, json_encode(['count' => count($userIds)]));
                echo json_encode(['success' => true, 'message' => count($userIds) . ' users deactivated successfully']);
            } else {
                throw new Exception('Failed to deactivate users');
            }
            exit;
        }
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// Get filter parameters
$filterRole = isset($_GET['role']) ? $conn->real_escape_string($_GET['role']) : '';
$filterStatus = isset($_GET['status']) ? $conn->real_escape_string($_GET['status']) : '';
$filterCollege = isset($_GET['college']) ? intval($_GET['college']) : 0;
$filterDepartment = isset($_GET['department']) ? intval($_GET['department']) : 0;
$filterCourse = isset($_GET['course']) ? intval($_GET['course']) : 0;
$searchTerm = isset($_GET['search']) ? $conn->real_escape_string($_GET['search']) : '';

// Build WHERE clause
$whereConditions = [];

if ($filterRole) {
    $whereConditions[] = "u.role = '$filterRole'";
}

if ($filterStatus === 'active') {
    $whereConditions[] = "u.is_active = 1";
} elseif ($filterStatus === 'inactive') {
    $whereConditions[] = "u.is_active = 0";
}

if ($filterCollege > 0) {
    $whereConditions[] = "u.college_id = $filterCollege";
}

if ($filterDepartment > 0) {
    $whereConditions[] = "u.department_id = $filterDepartment";
}

if ($filterCourse > 0) {
    $whereConditions[] = "u.course_id = $filterCourse";
}

if ($searchTerm) {
    $whereConditions[] = "(u.user_id LIKE '%$searchTerm%' OR u.student_number LIKE '%$searchTerm%' OR u.first_name LIKE '%$searchTerm%' OR u.last_name LIKE '%$searchTerm%' OR u.email LIKE '%$searchTerm%')";
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Get users with full details
$query = "
    SELECT 
        u.*,
        col.college_name,
        col.college_code,
        d.department_name,
        co.course_name,
        co.course_code,
        (SELECT COUNT(*) FROM enrollments e WHERE e.student_id = u.id) as enrollment_count,
        (SELECT COUNT(*) FROM class_sections cs WHERE cs.teacher_id = u.id AND cs.is_active = 1) as teaching_count
    FROM users u
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN departments d ON u.department_id = d.id
    LEFT JOIN courses co ON u.course_id = co.id
    $whereClause
    ORDER BY u.created_at DESC
";

$users = $conn->query($query);

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_users,
        SUM(CASE WHEN role = 'student' THEN 1 ELSE 0 END) as student_count,
        SUM(CASE WHEN role = 'teacher' THEN 1 ELSE 0 END) as teacher_count,
        SUM(CASE WHEN role = 'professor' THEN 1 ELSE 0 END) as professor_count,
        SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) as admin_count,
        SUM(CASE WHEN role = 'dean' THEN 1 ELSE 0 END) as dean_count,
        SUM(CASE WHEN role = 'chairperson' THEN 1 ELSE 0 END) as chairperson_count,
        SUM(CASE WHEN role = 'registrar' THEN 1 ELSE 0 END) as registrar_count,
        SUM(CASE WHEN role = 'admission_officer' THEN 1 ELSE 0 END) as admission_count,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_count
    FROM users u
    $whereClause
";

$stats = $conn->query($statsQuery)->fetch_assoc();

// Get colleges for filter
$colleges = $conn->query("SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name");

// Get departments for filter
$departmentsQuery = "SELECT * FROM departments WHERE is_active = 1";
if ($filterCollege > 0) {
    $departmentsQuery .= " AND college_id = $filterCollege";
}
$departmentsQuery .= " ORDER BY department_name";
$departments = $conn->query($departmentsQuery);

// Get courses for filter
$coursesQuery = "SELECT * FROM courses WHERE is_active = 1";
if ($filterCollege > 0) {
    $coursesQuery .= " AND college_id = $filterCollege";
}
$coursesQuery .= " ORDER BY course_name";
$courses = $conn->query($coursesQuery);

// Get all colleges, departments, and courses for modal
$allColleges = $conn->query("SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name");
$allDepartments = $conn->query("SELECT d.*, c.college_name FROM departments d LEFT JOIN colleges c ON d.college_id = c.id WHERE d.is_active = 1 ORDER BY d.department_name");
$allCourses = $conn->query("SELECT co.*, col.college_name FROM courses co LEFT JOIN colleges col ON co.college_id = col.id WHERE co.is_active = 1 ORDER BY co.course_name");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - Admin Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .user-info { display: flex; align-items: center; gap: 15px; }
        .back-btn, .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover, .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1600px; margin: 30px auto; padding: 0 20px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.students { border-left-color: #3498db; }
        .stat-card.teachers { border-left-color: #27ae60; }
        .stat-card.admins { border-left-color: #e74c3c; }
        .stat-card.deans { border-left-color: #f39c12; }
        .stat-card.chairs { border-left-color: #9b59b6; }
        .stat-card.registrars { border-left-color: #1abc9c; }
        .stat-card.active { border-left-color: #2ecc71; }
        .stat-card.inactive { border-left-color: #95a5a6; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 8px; }
        .stat-value { font-size: 28px; font-weight: bold; color: #2c3e50; }
        
        .filters-section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .filters-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; }
        .filter-group label { font-size: 12px; color: #666; margin-bottom: 5px; font-weight: 600; }
        .filter-group select, .filter-group input { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; flex-wrap: wrap; gap: 10px; }
        .section-title { font-size: 20px; color: #2c3e50; font-weight: 600; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 1200px; }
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
        .btn-group { display: flex; gap: 5px; flex-wrap: wrap; }
        
        .badge { padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #d4edda; color: #155724; }
        .badge-warning { background: #fff3cd; color: #856404; }
        .badge-danger { background: #f8d7da; color: #721c24; }
        .badge-info { background: #d1ecf1; color: #0c5460; }
        .badge-secondary { background: #e2e3e5; color: #383d41; }
        .badge-primary { background: #cfe2ff; color: #084298; }
        
        .checkbox-cell { text-align: center; }
        .checkbox-cell input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: white; margin: 2% auto; padding: 0; border-radius: 10px; width: 90%; max-width: 800px; box-shadow: 0 4px 20px rgba(0,0,0,0.2); max-height: 90vh; overflow-y: auto; }
        .modal-header { padding: 20px 25px; border-bottom: 2px solid #f0f0f0; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h2 { font-size: 22px; color: #2c3e50; }
        .modal-body { padding: 25px; }
        .modal-footer { padding: 20px 25px; border-top: 2px solid #f0f0f0; display: flex; justify-content: flex-end; gap: 10px; }
        .close { color: #aaa; font-size: 28px; font-weight: bold; cursor: pointer; }
        .close:hover { color: #000; }
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 13px; color: #666; margin-bottom: 5px; font-weight: 600; }
        .form-group input, .form-group select, .form-group textarea { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #3498db; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-group-full { grid-column: 1 / -1; }
        
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .alert-success { background: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        .alert-info { background: #d1ecf1; border-left: 4px solid #17a2b8; color: #0c5460; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .action-dropdown { position: relative; display: inline-block; }
        .dropdown-content { display: none; position: absolute; right: 0; background: white; min-width: 180px; box-shadow: 0 4px 15px rgba(0,0,0,0.15); border-radius: 8px; z-index: 100; }
        .dropdown-content a { color: #333; padding: 12px 16px; text-decoration: none; display: block; font-size: 13px; transition: background 0.2s; }
        .dropdown-content a:hover { background: #f8f9fa; }
        .action-dropdown:hover .dropdown-content { display: block; }
        
        .role-indicator { display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 10px; font-weight: 600; text-transform: uppercase; }
        .role-student { background: #cfe2ff; color: #084298; }
        .role-teacher { background: #d1e7dd; color: #0f5132; }
        .role-admin { background: #f8d7da; color: #721c24; }
        .role-dean { background: #fff3cd; color: #856404; }
        .role-chair { background: #e2d9f3; color: #5a1e70; }
        .role-registrar { background: #d1f0e8; color: #0a4032; }
        
        @media (max-width: 768px) {
            .container { margin: 15px auto; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .filters-grid { grid-template-columns: 1fr; }
            .form-grid { grid-template-columns: 1fr; }
            table { font-size: 12px; }
            th, td { padding: 8px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>👥 Manage Users - Admin Portal</h1>
        </div>
        <div class="user-info">
            <span>Welcome, <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            <a href="dashboard.php" class="back-btn">← Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">👥 User Account Management</h1>
            <p class="page-subtitle">Complete control over all user accounts - create, edit, and manage all roles</p>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Users</div>
                <div class="stat-value"><?php echo number_format($stats['total_users'] ?? 0); ?></div>
            </div>
            <div class="stat-card students">
                <div class="stat-label">Students</div>
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['student_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card teachers">
                <div class="stat-label">Teachers/Professors</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format(($stats['teacher_count'] ?? 0) + ($stats['professor_count'] ?? 0)); ?></div>
            </div>
            <div class="stat-card admins">
                <div class="stat-label">Admins</div>
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['admin_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card deans">
                <div class="stat-label">Deans</div>
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['dean_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card chairs">
                <div class="stat-label">Chairpersons</div>
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($stats['chairperson_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card registrars">
                <div class="stat-label">Registrars</div>
                <div class="stat-value" style="color: #1abc9c;"><?php echo number_format($stats['registrar_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Admission Officers</div>
                <div class="stat-value" style="color: #34495e;"><?php echo number_format($stats['admission_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card active">
                <div class="stat-label">Active</div>
                <div class="stat-value" style="color: #2ecc71;"><?php echo number_format($stats['active_count'] ?? 0); ?></div>
            </div>
            <div class="stat-card inactive">
                <div class="stat-label">Inactive</div>
                <div class="stat-value" style="color: #95a5a6;"><?php echo number_format($stats['inactive_count'] ?? 0); ?></div>
            </div>
        </div>
        
        <div class="filters-section">
            <form method="GET" action="" id="filterForm">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label>Role</label>
                        <select name="role" onchange="this.form.submit()">
                            <option value="">All Roles</option>
                            <option value="student" <?php echo $filterRole === 'student' ? 'selected' : ''; ?>>Student</option>
                            <option value="teacher" <?php echo $filterRole === 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                            <option value="professor" <?php echo $filterRole === 'professor' ? 'selected' : ''; ?>>Professor</option>
                            <option value="chairperson" <?php echo $filterRole === 'chairperson' ? 'selected' : ''; ?>>Chairperson</option>
                            <option value="dean" <?php echo $filterRole === 'dean' ? 'selected' : ''; ?>>Dean</option>
                            <option value="registrar" <?php echo $filterRole === 'registrar' ? 'selected' : ''; ?>>Registrar</option>
                            <option value="admission_officer" <?php echo $filterRole === 'admission_officer' ? 'selected' : ''; ?>>Admission Officer</option>
                            <option value="admin" <?php echo $filterRole === 'admin' ? 'selected' : ''; ?>>Admin</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Status</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">All Status</option>
                            <option value="active" <?php echo $filterStatus === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo $filterStatus === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>College</label>
                        <select name="college" onchange="this.form.submit()">
                            <option value="">All Colleges</option>
                            <?php $colleges->data_seek(0); while ($col = $colleges->fetch_assoc()): ?>
                                <option value="<?php echo $col['id']; ?>" <?php echo $filterCollege == $col['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($col['college_code']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Department</label>
                        <select name="department" onchange="this.form.submit()">
                            <option value="">All Departments</option>
                            <?php while ($dept = $departments->fetch_assoc()): ?>
                                <option value="<?php echo $dept['id']; ?>" <?php echo $filterDepartment == $dept['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($dept['department_code']); ?>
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
                        <label>Search</label>
                        <input type="text" name="search" placeholder="User ID, Name, Email..." value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">🔍 Apply Filters</button>
                    <a href="manage_users.php" class="btn btn-secondary">🔄 Clear Filters</a>
                    <button type="button" class="btn btn-success" onclick="openCreateModal()">➕ Create New User</button>
                    <button type="button" class="btn btn-success" onclick="bulkActivate()">✅ Activate Selected</button>
                    <button type="button" class="btn btn-warning" onclick="bulkDeactivate()">⛔ Deactivate Selected</button>
                    <button type="button" class="btn btn-primary" onclick="exportUsers()">📊 Export to CSV</button>
                </div>
            </form>
        </div>
        
        <div id="messageContainer"></div>
        
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">User Accounts (<?php echo number_format($users->num_rows); ?>)</h2>
                <div class="btn-group">
                    <label class="btn btn-sm btn-secondary">
                        <input type="checkbox" id="selectAll" onchange="toggleSelectAll()" style="margin-right: 5px;">
                        Select All
                    </label>
                </div>
            </div>
            
            <?php if ($users->num_rows > 0): ?>
                <div class="table-container">
                    <table id="usersTable">
                        <thead>
                            <tr>
                                <th class="checkbox-cell">
                                    <input type="checkbox" id="selectAllHeader" onchange="toggleSelectAll()">
                                </th>
                                <th>ID</th>
                                <th>User ID</th>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Email</th>
                                <th>College/Department</th>
                                <th>Course</th>
                                <th>Student Info</th>
                                <th>Contact</th>
                                <th>Status</th>
                                <th>Activity</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($u = $users->fetch_assoc()): ?>
                                <tr>
                                    <td class="checkbox-cell">
                                        <input type="checkbox" class="user-checkbox" value="<?php echo $u['id']; ?>">
                                    </td>
                                    <td><?php echo $u['id']; ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($u['user_id']); ?></strong>
                                        <?php if ($u['student_number']): ?>
                                            <br><small style="color: #666;"><?php echo htmlspecialchars($u['student_number']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($u['first_name'] . ' ' . $u['last_name']); ?></strong>
                                    </td>
                                    <td>
                                        <span class="role-indicator role-<?php echo $u['role']; ?>">
                                            <?php echo str_replace('_', ' ', strtoupper($u['role'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <small><?php echo htmlspecialchars($u['email']); ?></small>
                                        <?php if ($u['school_email']): ?>
                                            <br><small style="color: #3498db;"><?php echo htmlspecialchars($u['school_email']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['college_code']): ?>
                                            <strong><?php echo htmlspecialchars($u['college_code']); ?></strong><br>
                                        <?php endif; ?>
                                        <?php if ($u['department_name']): ?>
                                            <small style="color: #666;"><?php echo htmlspecialchars($u['department_name']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['course_code']): ?>
                                            <strong><?php echo htmlspecialchars($u['course_code']); ?></strong>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['role'] === 'student'): ?>
                                            <?php if ($u['year_level'] && $u['semester']): ?>
                                                <small>Y<?php echo $u['year_level']; ?>-S<?php echo $u['semester']; ?></small><br>
                                            <?php endif; ?>
                                            <?php if ($u['course_section']): ?>
                                                <small style="color: #3498db;"><?php echo htmlspecialchars($u['course_section']); ?></small><br>
                                            <?php endif; ?>
                                            <?php if ($u['academic_status']): ?>
                                                <span class="badge badge-<?php echo $u['academic_status'] === 'regular' ? 'success' : 'warning'; ?>">
                                                    <?php echo strtoupper($u['academic_status']); ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['contact_number']): ?>
                                            <small><?php echo htmlspecialchars($u['contact_number']); ?></small>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['is_active']): ?>
                                            <span class="badge badge-success">✓ ACTIVE</span>
                                        <?php else: ?>
                                            <span class="badge badge-danger">✗ INACTIVE</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($u['role'] === 'student' && $u['enrollment_count'] > 0): ?>
                                            <small>📚 <?php echo $u['enrollment_count']; ?> enrollments</small>
                                        <?php elseif (in_array($u['role'], ['teacher', 'professor']) && $u['teaching_count'] > 0): ?>
                                            <small>🏫 <?php echo $u['teaching_count']; ?> classes</small>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-dropdown">
                                            <button class="btn btn-sm btn-secondary">⚙️ Actions ▼</button>
                                            <div class="dropdown-content">
                                                <a href="#" onclick="openEditModal(<?php echo htmlspecialchars(json_encode($u)); ?>); return false;">
                                                    ✏️ Edit User
                                                </a>
                                                <a href="#" onclick="resetPassword(<?php echo $u['id']; ?>); return false;">
                                                    🔑 Reset Password
                                                </a>
                                                <a href="#" onclick="toggleStatus(<?php echo $u['id']; ?>); return false;">
                                                    <?php echo $u['is_active'] ? '⛔ Deactivate' : '✅ Activate'; ?>
                                                </a>
                                                <a href="#" onclick="viewDetails(<?php echo $u['id']; ?>); return false;">
                                                    👁️ View Details
                                                </a>
                                                <?php if ($u['id'] != $user['id']): ?>
                                                    <a href="#" onclick="deleteUser(<?php echo $u['id']; ?>); return false;" style="color: #e74c3c;">
                                                        🗑️ Delete User
                                                    </a>
                                                <?php endif; ?>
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
                    <div class="empty-state-icon">👥</div>
                    <p>No users found matching your criteria</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create/Edit User Modal -->
    <div id="userModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="modalTitle">Create New User</h2>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="userForm">
                    <input type="hidden" id="userId" name="id">
                    <input type="hidden" id="formAction" name="action" value="create">
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>User ID <span style="color: red;">*</span></label>
                            <input type="text" id="formUserId" name="user_id" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Email <span style="color: red;">*</span></label>
                            <input type="email" id="formEmail" name="email" required>
                        </div>
                        
                        <div class="form-group">
                            <label>First Name <span style="color: red;">*</span></label>
                            <input type="text" id="formFirstName" name="first_name" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Last Name <span style="color: red;">*</span></label>
                            <input type="text" id="formLastName" name="last_name" required>
                        </div>
                        
                        <div class="form-group">
                            <label>Role <span style="color: red;">*</span></label>
                            <select id="formRole" name="role" required onchange="toggleRoleFields()">
                                <option value="">Select Role</option>
                                <option value="student">Student</option>
                                <option value="teacher">Teacher</option>
                                <option value="professor">Professor</option>
                                <option value="chairperson">Chairperson</option>
                                <option value="dean">Dean</option>
                                <option value="registrar">Registrar</option>
                                <option value="admission_officer">Admission Officer</option>
                                <option value="admin">Admin</option>
                            </select>
                        </div>
                        
                        <div class="form-group" id="passwordGroup">
                            <label>Password <span style="color: red;">*</span></label>
                            <input type="password" id="formPassword" name="password">
                            <small style="color: #666;">Min 8 characters</small>
                        </div>
                    </div>
                    
                    <h3 style="margin: 20px 0 15px 0; font-size: 16px; color: #2c3e50; border-bottom: 2px solid #f0f0f0; padding-bottom: 10px;">
                        Academic Information
                    </h3>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Student Number</label>
                            <input type="text" id="formStudentNumber" name="student_number">
                        </div>
                        
                        <div class="form-group">
                            <label>School Email</label>
                            <input type="email" id="formSchoolEmail" name="school_email">
                        </div>
                        
                        <div class="form-group">
                            <label>College</label>
                            <select id="formCollege" name="college_id" onchange="loadDepartmentsAndCourses()">
                                <option value="">Select College</option>
                                <?php $allColleges->data_seek(0); while ($col = $allColleges->fetch_assoc()): ?>
                                    <option value="<?php echo $col['id']; ?>">
                                        <?php echo htmlspecialchars($col['college_code'] . ' - ' . $col['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Department</label>
                            <select id="formDepartment" name="department_id">
                                <option value="">Select Department</option>
                                <?php $allDepartments->data_seek(0); while ($dept = $allDepartments->fetch_assoc()): ?>
                                    <option value="<?php echo $dept['id']; ?>" data-college="<?php echo $dept['college_id']; ?>">
                                        <?php echo htmlspecialchars($dept['department_code'] . ' - ' . $dept['department_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Course</label>
                            <select id="formCourse" name="course_id">
                                <option value="">Select Course</option>
                                <?php $allCourses->data_seek(0); while ($course = $allCourses->fetch_assoc()): ?>
                                    <option value="<?php echo $course['id']; ?>" data-college="<?php echo $course['college_id']; ?>">
                                        <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Course Section</label>
                            <input type="text" id="formCourseSection" name="course_section" placeholder="e.g., BSCPE-1">
                        </div>
                        
                        <div class="form-group">
                            <label>Year Level</label>
                            <select id="formYearLevel" name="year_level">
                                <option value="">Select Year</option>
                                <option value="1">1st Year</option>
                                <option value="2">2nd Year</option>
                                <option value="3">3rd Year</option>
                                <option value="4">4th Year</option>
                                <option value="5">5th Year</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Semester</label>
                            <select id="formSemester" name="semester">
                                <option value="">Select Semester</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Academic Status</label>
                            <select id="formAcademicStatus" name="academic_status">
                                <option value="regular">Regular</option>
                                <option value="irregular">Irregular</option>
                                <option value="probation">Probation</option>
                                <option value="suspended">Suspended</option>
                                <option value="loa">LOA</option>
                                <option value="graduated">Graduated</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Admission Year</label>
                            <input type="number" id="formAdmissionYear" name="admission_year" min="2000" max="2100">
                        </div>
                    </div>
                    
                    <h3 style="margin: 20px 0 15px 0; font-size: 16px; color: #2c3e50; border-bottom: 2px solid #f0f0f0; padding-bottom: 10px;">
                        Personal Information
                    </h3>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="text" id="formContactNumber" name="contact_number">
                        </div>
                        
                        <div class="form-group">
                            <label>Date of Birth</label>
                            <input type="date" id="formDateOfBirth" name="date_of_birth">
                        </div>
                        
                        <div class="form-group form-group-full">
                            <label>Address</label>
                            <textarea id="formAddress" name="address"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal()">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="submitUserForm()">Save User</button>
            </div>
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
            
            container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        
        function toggleSelectAll() {
            const selectAllCheckboxes = document.querySelectorAll('#selectAll, #selectAllHeader');
            const checkboxes = document.querySelectorAll('.user-checkbox');
            const isChecked = selectAllCheckboxes[0].checked;
            
            selectAllCheckboxes.forEach(cb => cb.checked = isChecked);
            checkboxes.forEach(cb => cb.checked = isChecked);
        }
        
        function getSelectedUsers() {
            const checkboxes = document.querySelectorAll('.user-checkbox:checked');
            return Array.from(checkboxes).map(cb => cb.value);
        }
        
        function openCreateModal() {
            document.getElementById('modalTitle').textContent = 'Create New User';
            document.getElementById('formAction').value = 'create';
            document.getElementById('userForm').reset();
            document.getElementById('userId').value = '';
            document.getElementById('formUserId').readOnly = false;
            document.getElementById('passwordGroup').style.display = 'block';
            document.getElementById('formPassword').required = true;
            document.getElementById('userModal').style.display = 'block';
        }
        
        function openEditModal(userData) {
            document.getElementById('modalTitle').textContent = 'Edit User';
            document.getElementById('formAction').value = 'update';
            document.getElementById('userId').value = userData.id;
            document.getElementById('formUserId').value = userData.user_id;
            document.getElementById('formUserId').readOnly = true;
            document.getElementById('formEmail').value = userData.email || '';
            document.getElementById('formFirstName').value = userData.first_name || '';
            document.getElementById('formLastName').value = userData.last_name || '';
            document.getElementById('formRole').value = userData.role || '';
            document.getElementById('formStudentNumber').value = userData.student_number || '';
            document.getElementById('formSchoolEmail').value = userData.school_email || '';
            document.getElementById('formCollege').value = userData.college_id || '';
            document.getElementById('formDepartment').value = userData.department_id || '';
            document.getElementById('formCourse').value = userData.course_id || '';
            document.getElementById('formCourseSection').value = userData.course_section || '';
            document.getElementById('formYearLevel').value = userData.year_level || '';
            document.getElementById('formSemester').value = userData.semester || '';
            document.getElementById('formAcademicStatus').value = userData.academic_status || 'regular';
            document.getElementById('formAdmissionYear').value = userData.admission_year || '';
            document.getElementById('formContactNumber').value = userData.contact_number || '';
            document.getElementById('formDateOfBirth').value = userData.date_of_birth || '';
            document.getElementById('formAddress').value = userData.address || '';
            document.getElementById('passwordGroup').style.display = 'none';
            document.getElementById('formPassword').required = false;
            document.getElementById('userModal').style.display = 'block';
            
            loadDepartmentsAndCourses();
        }
        
        function closeModal() {
            document.getElementById('userModal').style.display = 'none';
        }
        
        function loadDepartmentsAndCourses() {
            const collegeId = document.getElementById('formCollege').value;
            const departmentSelect = document.getElementById('formDepartment');
            const courseSelect = document.getElementById('formCourse');
            
            // Filter departments
            Array.from(departmentSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                } else {
                    option.style.display = option.dataset.college == collegeId || !collegeId ? 'block' : 'none';
                }
            });
            
            // Filter courses
            Array.from(courseSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                } else {
                    option.style.display = option.dataset.college == collegeId || !collegeId ? 'block' : 'none';
                }
            });
        }
        
        function toggleRoleFields() {
            // Could add role-specific field visibility logic here
        }
        
        async function submitUserForm() {
            const formData = new FormData(document.getElementById('userForm'));
            formData.append('ajax', '1');
            
            // Validate required fields
            if (!formData.get('user_id') || !formData.get('email') || !formData.get('first_name') || !formData.get('last_name') || !formData.get('role')) {
                showMessage('Please fill in all required fields', 'error');
                return;
            }
            
            // Validate password for new users
            if (formData.get('action') === 'create' && !formData.get('password')) {
                showMessage('Password is required for new users', 'error');
                return;
            }
            
            try {
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    closeModal();
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error saving user: ' + error.message, 'error');
            }
        }
        
        async function resetPassword(id) {
            const newPassword = prompt('Enter new password (min 8 characters):');
            if (!newPassword) return;
            
            if (newPassword.length < 8) {
                showMessage('Password must be at least 8 characters', 'error');
                return;
            }
            
            if (!confirm('Reset password for this user?')) return;
            
            try {
                const formData = new FormData();
                formData.append('ajax', '1');
                formData.append('action', 'reset_password');
                formData.append('id', id);
                formData.append('new_password', newPassword);
                
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error resetting password: ' + error.message, 'error');
            }
        }
        
        async function toggleStatus(id) {
            if (!confirm('Toggle user active status?')) return;
            
            try {
                const formData = new FormData();
                formData.append('ajax', '1');
                formData.append('action', 'toggle_status');
                formData.append('id', id);
                
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error toggling status: ' + error.message, 'error');
            }
        }
        
        async function deleteUser(id) {
            if (!confirm('⚠️ WARNING: This will permanently delete this user account.\n\nThis action cannot be undone. Continue?')) return;
            
            try {
                const formData = new FormData();
                formData.append('ajax', '1');
                formData.append('action', 'delete');
                formData.append('id', id);
                
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error deleting user: ' + error.message, 'error');
            }
        }
        
        async function bulkActivate() {
            const selected = getSelectedUsers();
            
            if (selected.length === 0) {
                showMessage('Please select at least one user', 'error');
                return;
            }
            
            if (!confirm(`Activate ${selected.length} selected user(s)?`)) return;
            
            try {
                const formData = new FormData();
                formData.append('ajax', '1');
                formData.append('action', 'bulk_activate');
                formData.append('user_ids', JSON.stringify(selected));
                
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error activating users: ' + error.message, 'error');
            }
        }
        
        async function bulkDeactivate() {
            const selected = getSelectedUsers();
            
            if (selected.length === 0) {
                showMessage('Please select at least one user', 'error');
                return;
            }
            
            if (!confirm(`Deactivate ${selected.length} selected user(s)?`)) return;
            
            try {
                const formData = new FormData();
                formData.append('ajax', '1');
                formData.append('action', 'bulk_deactivate');
                formData.append('user_ids', JSON.stringify(selected));
                
                const response = await fetch('', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('Error deactivating users: ' + error.message, 'error');
            }
        }
        
        function viewDetails(id) {
            const row = event.target.closest('tr');
            if (!row) return;
            
            const cells = row.querySelectorAll('td');
            let details = 'User Details:\n\n';
            details += `ID: ${cells[1].textContent.trim()}\n`;
            details += `User ID: ${cells[2].querySelector('strong').textContent.trim()}\n`;
            details += `Name: ${cells[3].textContent.trim()}\n`;
            details += `Role: ${cells[4].textContent.trim()}\n`;
            details += `Email: ${cells[5].textContent.trim()}\n`;
            details += `College/Department: ${cells[6].textContent.trim()}\n`;
            details += `Course: ${cells[7].textContent.trim()}\n`;
            details += `Student Info: ${cells[8].textContent.trim()}\n`;
            details += `Contact: ${cells[9].textContent.trim()}\n`;
            details += `Status: ${cells[10].textContent.trim()}\n`;
            details += `Activity: ${cells[11].textContent.trim()}\n`;
            
            alert(details);
        }
        
        function exportUsers() {
            const table = document.getElementById('usersTable');
            let csv = [];
            
            // Get headers
            const headers = Array.from(table.querySelectorAll('thead th'))
                .slice(1, -1) // Skip checkbox and actions columns
                .map(th => th.textContent.trim());
            csv.push(headers.join(','));
            
            // Get data rows
            const rows = table.querySelectorAll('tbody tr');
            rows.forEach(row => {
                const cells = Array.from(row.querySelectorAll('td'))
                    .slice(1, -1) // Skip checkbox and actions columns
                    .map(td => {
                        let text = td.textContent.trim();
                        text = text.replace(/\n/g, ' ').replace(/\s+/g, ' ');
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
            a.download = `users_${new Date().toISOString().split('T')[0]}.csv`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            window.URL.revokeObjectURL(url);
            
            showMessage('Users exported successfully', 'success');
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('userModal');
            if (event.target == modal) {
                closeModal();
            }
        }
        
        // Auto-sync select all checkboxes
        document.addEventListener('DOMContentLoaded', function() {
            const checkboxes = document.querySelectorAll('.user-checkbox');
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
            // Ctrl/Cmd + N = New User
            if ((e.ctrlKey || e.metaKey) && e.key === 'n') {
                e.preventDefault();
                openCreateModal();
            }
            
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
                exportUsers();
            }
            
            // Escape = Close Modal
            if (e.key === 'Escape') {
                closeModal();
            }
        });
        
        // Form validation
        document.getElementById('formEmail').addEventListener('blur', function() {
            const email = this.value;
            const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (email && !emailPattern.test(email)) {
                this.style.borderColor = '#e74c3c';
                showMessage('Please enter a valid email address', 'error');
            } else {
                this.style.borderColor = '#ddd';
            }
        });
        
        document.getElementById('formPassword').addEventListener('input', function() {
            const password = this.value;
            if (password.length > 0 && password.length < 8) {
                this.style.borderColor = '#e74c3c';
            } else {
                this.style.borderColor = '#ddd';
            }
        });
        
        // Auto-fill school email based on student info
        document.getElementById('formStudentNumber').addEventListener('blur', function() {
            const studentNumber = this.value;
            const firstName = document.getElementById('formFirstName').value;
            const lastName = document.getElementById('formLastName').value;
            const schoolEmailField = document.getElementById('formSchoolEmail');
            
            if (studentNumber && firstName && lastName && !schoolEmailField.value) {
                const cleanFirstName = firstName.toLowerCase().replace(/\s+/g, '');
                const cleanLastName = lastName.toLowerCase().replace(/\s+/g, '');
                const cleanStudentNumber = studentNumber.replace(/[^0-9]/g, '');
                const suggestedEmail = `${cleanFirstName}${cleanLastName.charAt(0)}${cleanStudentNumber}@university.edu`;
                
                if (confirm(`Suggested school email: ${suggestedEmail}\n\nUse this email?`)) {
                    schoolEmailField.value = suggestedEmail;
                }
            }
        });
        
        // Load departments and courses on page load
        document.addEventListener('DOMContentLoaded', function() {
            loadDepartmentsAndCourses();
        });
    </script>
</body>
</html>