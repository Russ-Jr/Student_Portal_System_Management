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
    
    if ($_POST['action'] === 'add_faculty') {
        $userId = sanitize($_POST['user_id']);
        $email = sanitize($_POST['email']);
        $password = $_POST['password'];
        $firstName = sanitize($_POST['first_name']);
        $lastName = sanitize($_POST['last_name']);
        $role = sanitize($_POST['role']);
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
        $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
        $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : null;
        $contactNumber = sanitize($_POST['contact_number']);
        $address = sanitize($_POST['address']);
        $dateOfBirth = sanitize($_POST['date_of_birth']);
        
        // Validate required fields
        if (empty($userId) || empty($email) || empty($password) || empty($firstName) || empty($lastName) || empty($role)) {
            echo json_encode(['success' => false, 'message' => 'Please fill all required fields']);
            exit();
        }
        
        // Validate email
        if (!isValidEmail($email)) {
            echo json_encode(['success' => false, 'message' => 'Invalid email format']);
            exit();
        }
        
        // Check if user_id or email already exists
        $checkQuery = "SELECT id FROM users WHERE user_id = ? OR email = ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("ss", $userId, $email);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'User ID or Email already exists']);
            exit();
        }
        
        // Hash password
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        
        // Insert faculty member
        $insertQuery = "INSERT INTO users (user_id, email, password, first_name, last_name, role, college_id, department_id, course_id, contact_number, address, date_of_birth, is_active) 
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)";
        $stmt = $conn->prepare($insertQuery);
        $stmt->bind_param("ssssssiiisss", $userId, $email, $hashedPassword, $firstName, $lastName, $role, $collegeId, $departmentId, $courseId, $contactNumber, $address, $dateOfBirth);
        
        if ($stmt->execute()) {
            $newFacultyId = $conn->insert_id;
            logAction('Created Faculty Member', 'users', $newFacultyId, null, json_encode(['user_id' => $userId, 'role' => $role]));
            echo json_encode(['success' => true, 'message' => 'Faculty member added successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error adding faculty member: ' . $conn->error]);
        }
        exit();
    }
    
    if ($_POST['action'] === 'update_faculty') {
        $facultyId = intval($_POST['faculty_id']);
        $email = sanitize($_POST['email']);
        $firstName = sanitize($_POST['first_name']);
        $lastName = sanitize($_POST['last_name']);
        $role = sanitize($_POST['role']);
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
        $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
        $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : null;
        $contactNumber = sanitize($_POST['contact_number']);
        $address = sanitize($_POST['address']);
        $dateOfBirth = sanitize($_POST['date_of_birth']);
        
        // Check if email is taken by another user
        $checkQuery = "SELECT id FROM users WHERE email = ? AND id != ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("si", $email, $facultyId);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Email already in use by another user']);
            exit();
        }
        
        $updateQuery = "UPDATE users SET email = ?, first_name = ?, last_name = ?, role = ?, college_id = ?, department_id = ?, course_id = ?, contact_number = ?, address = ?, date_of_birth = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("ssssisisssi", $email, $firstName, $lastName, $role, $collegeId, $departmentId, $courseId, $contactNumber, $address, $dateOfBirth, $facultyId);
        
        if ($stmt->execute()) {
            logAction('Updated Faculty Member', 'users', $facultyId, null, json_encode(['role' => $role]));
            echo json_encode(['success' => true, 'message' => 'Faculty member updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating faculty member: ' . $conn->error]);
        }
        exit();
    }
    
    if ($_POST['action'] === 'reset_password') {
        $facultyId = intval($_POST['faculty_id']);
        $newPassword = $_POST['new_password'];
        
        if (strlen($newPassword) < PASSWORD_MIN_LENGTH) {
            echo json_encode(['success' => false, 'message' => 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters']);
            exit();
        }
        
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $updateQuery = "UPDATE users SET password = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("si", $hashedPassword, $facultyId);
        
        if ($stmt->execute()) {
            logAction('Reset Faculty Password', 'users', $facultyId);
            echo json_encode(['success' => true, 'message' => 'Password reset successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error resetting password']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'toggle_status') {
        $facultyId = intval($_POST['faculty_id']);
        $isActive = intval($_POST['is_active']);
        
        $updateQuery = "UPDATE users SET is_active = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("ii", $isActive, $facultyId);
        
        if ($stmt->execute()) {
            $action = $isActive ? 'Activated' : 'Deactivated';
            logAction($action . ' Faculty Member', 'users', $facultyId);
            echo json_encode(['success' => true, 'message' => 'Faculty status updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating status']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'delete_faculty') {
        $facultyId = intval($_POST['faculty_id']);
        
        // Check if faculty has any assigned classes
        $checkQuery = "SELECT COUNT(*) as count FROM class_sections WHERE teacher_id = ?";
        $stmt = $conn->prepare($checkQuery);
        $stmt->bind_param("i", $facultyId);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        
        if ($result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete faculty member with assigned classes. Please reassign classes first.']);
            exit();
        }
        
        $deleteQuery = "DELETE FROM users WHERE id = ?";
        $stmt = $conn->prepare($deleteQuery);
        $stmt->bind_param("i", $facultyId);
        
        if ($stmt->execute()) {
            logAction('Deleted Faculty Member', 'users', $facultyId);
            echo json_encode(['success' => true, 'message' => 'Faculty member deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error deleting faculty member']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'get_faculty') {
        $facultyId = intval($_POST['faculty_id']);
        
        $query = "SELECT u.*, c.college_name, d.department_name, co.course_name 
                 FROM users u 
                 LEFT JOIN colleges c ON u.college_id = c.id 
                 LEFT JOIN departments d ON u.department_id = d.id 
                 LEFT JOIN courses co ON u.course_id = co.id 
                 WHERE u.id = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $facultyId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => true, 'data' => $result->fetch_assoc()]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Faculty member not found']);
        }
        exit();
    }
}

// Get filters
$roleFilter = isset($_GET['role']) ? sanitize($_GET['role']) : '';
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$departmentFilter = isset($_GET['department']) ? intval($_GET['department']) : 0;
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : 'all';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query
$query = "SELECT u.*, c.college_name, d.department_name, co.course_name,
          (SELECT COUNT(*) FROM class_sections WHERE teacher_id = u.id AND is_active = 1) as class_count
          FROM users u 
          LEFT JOIN colleges c ON u.college_id = c.id 
          LEFT JOIN departments d ON u.department_id = d.id 
          LEFT JOIN courses co ON u.course_id = co.id 
          WHERE u.role IN ('teacher', 'professor', 'chairperson', 'dean')";

if ($roleFilter) {
    $query .= " AND u.role = '" . $conn->real_escape_string($roleFilter) . "'";
}

if ($collegeFilter) {
    $query .= " AND u.college_id = $collegeFilter";
}

if ($departmentFilter) {
    $query .= " AND u.department_id = $departmentFilter";
}

if ($statusFilter === 'active') {
    $query .= " AND u.is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $query .= " AND u.is_active = 0";
}

if ($searchQuery) {
    $search = $conn->real_escape_string($searchQuery);
    $query .= " AND (u.first_name LIKE '%$search%' OR u.last_name LIKE '%$search%' OR u.user_id LIKE '%$search%' OR u.email LIKE '%$search%')";
}

$query .= " ORDER BY u.created_at DESC";
$facultyResult = $conn->query($query);

// Get colleges for dropdown
$collegesQuery = "SELECT * FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $conn->query($collegesQuery);

// Get departments for dropdown
$departmentsQuery = "SELECT * FROM departments WHERE is_active = 1 ORDER BY department_name";
$departmentsResult = $conn->query($departmentsQuery);

// Get courses for dropdown
$coursesQuery = "SELECT * FROM courses WHERE is_active = 1 ORDER BY course_name";
$coursesResult = $conn->query($coursesQuery);

// Get faculty statistics
$statsQuery = "SELECT 
    COUNT(CASE WHEN role = 'teacher' THEN 1 END) as total_teachers,
    COUNT(CASE WHEN role = 'professor' THEN 1 END) as total_professors,
    COUNT(CASE WHEN role = 'chairperson' THEN 1 END) as total_chairpersons,
    COUNT(CASE WHEN role = 'dean' THEN 1 END) as total_deans,
    COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_count,
    COUNT(CASE WHEN is_active = 0 THEN 1 END) as inactive_count
    FROM users 
    WHERE role IN ('teacher', 'professor', 'chairperson', 'dean')";
$stats = $conn->query($statsQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Faculty - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-card.teachers { border-left-color: #3498db; }
        .stat-card.professors { border-left-color: #27ae60; }
        .stat-card.chairpersons { border-left-color: #f39c12; }
        .stat-card.deans { border-left-color: #e74c3c; }
        .stat-card.active { border-left-color: #2ecc71; }
        .stat-card.inactive { border-left-color: #95a5a6; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 8px; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .action-bar { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
        
        .filter-group { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .filter-group select, .filter-group input { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .filter-group select { min-width: 150px; }
        .search-box { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; width: 250px; font-size: 14px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #d68910; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #eee; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-teacher { background-color: #cce5ff; color: #004085; }
        .badge-professor { background-color: #d4edda; color: #155724; }
        .badge-chairperson { background-color: #fff3cd; color: #856404; }
        .badge-dean { background-color: #f8d7da; color: #721c24; }
        
        .action-btns { display: flex; gap: 5px; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 50px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 600px; box-shadow: 0 4px 20px rgba(0,0,0,0.2); }
        .modal-header { padding: 20px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h2 { font-size: 20px; color: #2c3e50; }
        .close { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close:hover { color: #000; }
        .modal-body { padding: 20px; max-height: calc(100vh - 250px); overflow-y: auto; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #2c3e50; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-group small { display: block; margin-top: 5px; color: #666; font-size: 12px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .required { color: red; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: none; }
        .alert-success { background-color: #d4edda; color: #155724; border-left: 4px solid #28a745; }
        .alert-error { background-color: #f8d7da; color: #721c24; border-left: 4px solid #dc3545; }
        .alert-info { background-color: #d1ecf1; color: #0c5460; border-left: 4px solid #17a2b8; }
        
        @media (max-width: 768px) {
            .action-bar { flex-direction: column; align-items: stretch; }
            .filter-group { flex-direction: column; }
            .filter-group select, .search-box { width: 100%; }
            .form-row { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Faculty Members</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">👨‍🏫 Faculty Management</div>
            <div class="page-subtitle">Manage all faculty members including teachers, professors, chairpersons, and deans</div>
        </div>
        
        <div id="alertMessage" class="alert"></div>
        
        <div class="stats-grid">
            <div class="stat-card teachers">
                <div class="stat-label">Teachers</div>
                <div class="stat-value"><?php echo $stats['total_teachers']; ?></div>
            </div>
            <div class="stat-card professors">
                <div class="stat-label">Professors</div>
                <div class="stat-value"><?php echo $stats['total_professors']; ?></div>
            </div>
            <div class="stat-card chairpersons">
                <div class="stat-label">Chairpersons</div>
                <div class="stat-value"><?php echo $stats['total_chairpersons']; ?></div>
            </div>
            <div class="stat-card deans">
                <div class="stat-label">Deans</div>
                <div class="stat-value"><?php echo $stats['total_deans']; ?></div>
            </div>
            <div class="stat-card active">
                <div class="stat-label">Active</div>
                <div class="stat-value"><?php echo $stats['active_count']; ?></div>
            </div>
            <div class="stat-card inactive">
                <div class="stat-label">Inactive</div>
                <div class="stat-value"><?php echo $stats['inactive_count']; ?></div>
            </div>
        </div>
        
        <div class="action-bar">
            <div class="filter-group">
                <select id="roleFilter" onchange="applyFilters()">
                    <option value="">All Roles</option>
                    <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                    <option value="professor" <?php echo $roleFilter === 'professor' ? 'selected' : ''; ?>>Professor</option>
                    <option value="chairperson" <?php echo $roleFilter === 'chairperson' ? 'selected' : ''; ?>>Chairperson</option>
                    <option value="dean" <?php echo $roleFilter === 'dean' ? 'selected' : ''; ?>>Dean</option>
                </select>
                
                <select id="collegeFilter" onchange="applyFilters()">
                    <option value="">All Colleges</option>
                    <?php while ($college = $collegesResult->fetch_assoc()): ?>
                        <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($college['college_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select id="statusFilter" onchange="applyFilters()">
                    <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Status</option>
                    <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                    <option value="inactive" <?php echo $statusFilter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                </select>
                
                <input type="text" id="searchBox" class="search-box" placeholder="Search by name, ID, or email..." value="<?php echo htmlspecialchars($searchQuery); ?>" onkeyup="handleSearch(event)">
            </div>
            
            <button class="btn btn-primary" onclick="openAddModal()">+ Add Faculty Member</button>
        </div>
        
        <div class="table-container">
            <?php if ($facultyResult->num_rows > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>User ID</th>
                            <th>Name</th>
                            <th>Role</th>
                            <th>College</th>
                            <th>Department</th>
                            <th>Contact</th>
                            <th>Classes</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($faculty = $facultyResult->fetch_assoc()): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($faculty['user_id']); ?></strong></td>
                                <td>
                                    <?php echo htmlspecialchars($faculty['first_name'] . ' ' . $faculty['last_name']); ?>
                                    <br><small style="color: #666;"><?php echo htmlspecialchars($faculty['email']); ?></small>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo $faculty['role']; ?>">
                                        <?php echo ucfirst($faculty['role']); ?>
                                    </span>
                                </td>
                                <td><?php echo htmlspecialchars($faculty['college_name'] ?? 'Not Assigned'); ?></td>
                                <td><?php echo htmlspecialchars($faculty['department_name'] ?? 'Not Assigned'); ?></td>
                                <td>
                                    <?php if ($faculty['contact_number']): ?>
                                        <small><?php echo htmlspecialchars($faculty['contact_number']); ?></small>
                                    <?php else: ?>
                                        <small style="color: #999;">No contact</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span style="font-weight: 600; color: #3498db;">
                                        <?php echo $faculty['class_count']; ?> classes
                                    </span>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo $faculty['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $faculty['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="action-btns">
                                        <button class="btn btn-primary btn-sm" onclick="openEditModal(<?php echo $faculty['id']; ?>)" title="Edit">✏️</button>
                                        <button class="btn btn-warning btn-sm" onclick="openPasswordModal(<?php echo $faculty['id']; ?>, '<?php echo htmlspecialchars($faculty['first_name'] . ' ' . $faculty['last_name']); ?>')" title="Reset Password">🔑</button>
                                        <button class="btn btn-<?php echo $faculty['is_active'] ? 'danger' : 'success'; ?> btn-sm" 
                                                onclick="toggleStatus(<?php echo $faculty['id']; ?>, <?php echo $faculty['is_active'] ? 0 : 1; ?>)" 
                                                title="<?php echo $faculty['is_active'] ? 'Deactivate' : 'Activate'; ?>">
                                            <?php echo $faculty['is_active'] ? '🚫' : '✅'; ?>
                                        </button>
                                        <button class="btn btn-danger btn-sm" onclick="deleteFaculty(<?php echo $faculty['id']; ?>, '<?php echo htmlspecialchars($faculty['first_name'] . ' ' . $faculty['last_name']); ?>')" title="Delete">🗑️</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">👨‍🏫</div>
                    <p>No faculty members found</p>
                    <button class="btn btn-primary" onclick="openAddModal()" style="margin-top: 15px;">Add First Faculty Member</button>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add Faculty Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>➕ Add New Faculty Member</h2>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="addFacultyForm" onsubmit="addFaculty(event)">
                    <div class="form-row">
                        <div class="form-group">
                            <label>User ID <span class="required">*</span></label>
                            <input type="text" name="user_id" required>
                            <small>Unique identifier for login</small>
                        </div>
                        <div class="form-group">
                            <label>Email <span class="required">*</span></label>
                            <input type="email" name="email" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Password <span class="required">*</span></label>
                        <input type="password" name="password" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>">
                        <small>Minimum <?php echo PASSWORD_MIN_LENGTH; ?> characters</small>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>First Name <span class="required">*</span></label>
                            <input type="text" name="first_name" required>
                        </div>
                        <div class="form-group">
                            <label>Last Name <span class="required">*</span></label>
                            <input type="text" name="last_name" required>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Role <span class="required">*</span></label>
                            <select name="role" required>
                                <option value="">Select Role</option>
                                <option value="teacher">Teacher</option>
                                <option value="professor">Professor</option>
                                <option value="chairperson">Chairperson</option>
                                <option value="dean">Dean</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>College</label>
                            <select name="college_id" id="addCollegeId" onchange="loadDepartments('add')">
                                <option value="">Select College</option>
                                <?php 
                                $collegesResult->data_seek(0);
                                while ($college = $collegesResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Department</label>
                            <select name="department_id" id="addDepartmentId">
                                <option value="">Select Department</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Course (for Chairperson)</label>
                            <select name="course_id">
                                <option value="">Select Course</option>
                                <?php 
                                $coursesResult->data_seek(0);
                                while ($course = $coursesResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $course['id']; ?>">
                                        <?php echo htmlspecialchars($course['course_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="text" name="contact_number">
                        </div>
                        <div class="form-group">
                            <label>Date of Birth</label>
                            <input type="date" name="date_of_birth">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Address</label>
                        <textarea name="address" rows="2"></textarea>
                    </div>
                    
                    <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-danger" onclick="closeAddModal()">Cancel</button>
                        <button type="submit" class="btn btn-success">Add Faculty Member</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Edit Faculty Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>✏️ Edit Faculty Member</h2>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="editFacultyForm" onsubmit="updateFaculty(event)">
                    <input type="hidden" name="faculty_id" id="editFacultyId">
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>User ID</label>
                            <input type="text" id="editUserId" disabled style="background: #f0f0f0;">
                            <small>Cannot be changed</small>
                        </div>
                        <div class="form-group">
                            <label>Email <span class="required">*</span></label>
                            <input type="email" name="email" id="editEmail" required>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>First Name <span class="required">*</span></label>
                            <input type="text" name="first_name" id="editFirstName" required>
                        </div>
                        <div class="form-group">
                            <label>Last Name <span class="required">*</span></label>
                            <input type="text" name="last_name" id="editLastName" required>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Role <span class="required">*</span></label>
                            <select name="role" id="editRole" required>
                                <option value="teacher">Teacher</option>
                                <option value="professor">Professor</option>
                                <option value="chairperson">Chairperson</option>
                                <option value="dean">Dean</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>College</label>
                            <select name="college_id" id="editCollegeId" onchange="loadDepartments('edit')">
                                <option value="">Select College</option>
                                <?php 
                                $collegesResult->data_seek(0);
                                while ($college = $collegesResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Department</label>
                            <select name="department_id" id="editDepartmentId">
                                <option value="">Select Department</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Course (for Chairperson)</label>
                            <select name="course_id" id="editCourseId">
                                <option value="">Select Course</option>
                                <?php 
                                $coursesResult->data_seek(0);
                                while ($course = $coursesResult->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $course['id']; ?>">
                                        <?php echo htmlspecialchars($course['course_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="text" name="contact_number" id="editContactNumber">
                        </div>
                        <div class="form-group">
                            <label>Date of Birth</label>
                            <input type="date" name="date_of_birth" id="editDateOfBirth">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label>Address</label>
                        <textarea name="address" id="editAddress" rows="2"></textarea>
                    </div>
                    
                    <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-danger" onclick="closeEditModal()">Cancel</button>
                        <button type="submit" class="btn btn-success">Update Faculty Member</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Password Reset Modal -->
    <div id="passwordModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>🔑 Reset Password</h2>
                <span class="close" onclick="closePasswordModal()">&times;</span>
            </div>
            <div class="modal-body">
                <form id="passwordForm" onsubmit="resetPassword(event)">
                    <input type="hidden" name="faculty_id" id="passwordFacultyId">
                    
                    <div class="form-group">
                        <label>Faculty Member</label>
                        <input type="text" id="passwordFacultyName" disabled style="background: #f0f0f0;">
                    </div>
                    
                    <div class="form-group">
                        <label>New Password <span class="required">*</span></label>
                        <input type="password" name="new_password" id="newPassword" required minlength="<?php echo PASSWORD_MIN_LENGTH; ?>">
                        <small>Minimum <?php echo PASSWORD_MIN_LENGTH; ?> characters</small>
                    </div>
                    
                    <div class="form-group">
                        <label>Confirm Password <span class="required">*</span></label>
                        <input type="password" id="confirmPassword" required>
                    </div>
                    
                    <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-danger" onclick="closePasswordModal()">Cancel</button>
                        <button type="submit" class="btn btn-warning">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script>
        function showAlert(message, type) {
            const alert = document.getElementById('alertMessage');
            alert.className = 'alert alert-' + type;
            alert.textContent = message;
            alert.style.display = 'block';
            
            setTimeout(() => {
                alert.style.display = 'none';
            }, 5000);
            
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        
        function applyFilters() {
            const role = document.getElementById('roleFilter').value;
            const college = document.getElementById('collegeFilter').value;
            const status = document.getElementById('statusFilter').value;
            const search = document.getElementById('searchBox').value;
            
            let url = 'manage_faculty.php?';
            if (role) url += 'role=' + role + '&';
            if (college) url += 'college=' + college + '&';
            if (status) url += 'status=' + status + '&';
            if (search) url += 'search=' + encodeURIComponent(search);
            
            window.location.href = url;
        }
        
        function handleSearch(event) {
            if (event.key === 'Enter') {
                applyFilters();
            }
        }
        
        function loadDepartments(mode) {
            const collegeSelect = document.getElementById(mode + 'CollegeId');
            const departmentSelect = document.getElementById(mode + 'DepartmentId');
            const collegeId = collegeSelect.value;
            
            departmentSelect.innerHTML = '<option value="">Select Department</option>';
            
            if (!collegeId) return;
            
            fetch('../api/get_departments.php?college_id=' + collegeId)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        data.departments.forEach(dept => {
                            const option = document.createElement('option');
                            option.value = dept.id;
                            option.textContent = dept.department_name;
                            departmentSelect.appendChild(option);
                        });
                    }
                })
                .catch(error => console.error('Error:', error));
        }
        
        // Add Faculty Modal
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
            document.getElementById('addFacultyForm').reset();
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function addFaculty(event) {
            event.preventDefault();
            
            const formData = new FormData(event.target);
            formData.append('ajax', '1');
            formData.append('action', 'add_faculty');
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    closeAddModal();
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Edit Faculty Modal
        function openEditModal(facultyId) {
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'get_faculty');
            formData.append('faculty_id', facultyId);
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const faculty = data.data;
                    
                    document.getElementById('editFacultyId').value = faculty.id;
                    document.getElementById('editUserId').value = faculty.user_id;
                    document.getElementById('editEmail').value = faculty.email;
                    document.getElementById('editFirstName').value = faculty.first_name;
                    document.getElementById('editLastName').value = faculty.last_name;
                    document.getElementById('editRole').value = faculty.role;
                    document.getElementById('editCollegeId').value = faculty.college_id || '';
                    document.getElementById('editCourseId').value = faculty.course_id || '';
                    document.getElementById('editContactNumber').value = faculty.contact_number || '';
                    document.getElementById('editDateOfBirth').value = faculty.date_of_birth || '';
                    document.getElementById('editAddress').value = faculty.address || '';
                    
                    if (faculty.college_id) {
                        loadDepartments('edit');
                        setTimeout(() => {
                            document.getElementById('editDepartmentId').value = faculty.department_id || '';
                        }, 500);
                    }
                    
                    document.getElementById('editModal').style.display = 'block';
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function updateFaculty(event) {
            event.preventDefault();
            
            const formData = new FormData(event.target);
            formData.append('ajax', '1');
            formData.append('action', 'update_faculty');
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    closeEditModal();
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Password Reset Modal
        function openPasswordModal(facultyId, facultyName) {
            document.getElementById('passwordFacultyId').value = facultyId;
            document.getElementById('passwordFacultyName').value = facultyName;
            document.getElementById('passwordForm').reset();
            document.getElementById('passwordFacultyId').value = facultyId;
            document.getElementById('passwordModal').style.display = 'block';
        }
        
        function closePasswordModal() {
            document.getElementById('passwordModal').style.display = 'none';
        }
        
        function resetPassword(event) {
            event.preventDefault();
            
            const newPassword = document.getElementById('newPassword').value;
            const confirmPassword = document.getElementById('confirmPassword').value;
            
            if (newPassword !== confirmPassword) {
                showAlert('Passwords do not match', 'error');
                return;
            }
            
            const formData = new FormData(event.target);
            formData.append('ajax', '1');
            formData.append('action', 'reset_password');
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    closePasswordModal();
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Toggle Status
        function toggleStatus(facultyId, newStatus) {
            const action = newStatus ? 'activate' : 'deactivate';
            
            if (!confirm(`Are you sure you want to ${action} this faculty member?`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'toggle_status');
            formData.append('faculty_id', facultyId);
            formData.append('is_active', newStatus);
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Delete Faculty
        function deleteFaculty(facultyId, facultyName) {
            if (!confirm(`Are you sure you want to delete ${facultyName}?\n\nThis action cannot be undone. The faculty member must not have any assigned classes.`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('action', 'delete_faculty');
            formData.append('faculty_id', facultyId);
            
            fetch('manage_faculty.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showAlert(data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert(data.message, 'error');
                }
            })
            .catch(error => {
                showAlert('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            const passwordModal = document.getElementById('passwordModal');
            
            if (event.target == addModal) closeAddModal();
            if (event.target == editModal) closeEditModal();
            if (event.target == passwordModal) closePasswordModal();
        }
    </script>
</body>
</html>