<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle user creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    $userId = sanitize($_POST['user_id']);
    $email = sanitize($_POST['email']);
    $password = $_POST['password'];
    $firstName = sanitize($_POST['first_name']);
    $lastName = sanitize($_POST['last_name']);
    $role = sanitize($_POST['role']);
    $contactNumber = sanitize($_POST['contact_number']);
    $address = sanitize($_POST['address']);
    $dateOfBirth = sanitize($_POST['date_of_birth']);
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
    
    // Student-specific fields
    $studentNumber = ($role === 'student' && !empty($_POST['student_number'])) ? sanitize($_POST['student_number']) : null;
    $schoolEmail = ($role === 'student' && !empty($_POST['school_email'])) ? sanitize($_POST['school_email']) : null;
    $yearLevel = ($role === 'student' && !empty($_POST['year_level'])) ? intval($_POST['year_level']) : null;
    $semester = ($role === 'student' && !empty($_POST['semester'])) ? intval($_POST['semester']) : null;
    $academicStatus = ($role === 'student' && !empty($_POST['academic_status'])) ? sanitize($_POST['academic_status']) : 'regular';
    $admissionYear = ($role === 'student' && !empty($_POST['admission_year'])) ? intval($_POST['admission_year']) : null;
    
    // Validation
    $validRoles = ['student', 'teacher', 'professor', 'chairperson', 'dean', 'admin', 'registrar', 'admission_officer'];
    
    if (empty($userId) || empty($email) || empty($password) || empty($firstName) || empty($lastName) || empty($role)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } elseif (!in_array($role, $validRoles)) {
        $message = 'Invalid role selected.';
        $messageType = 'error';
    } elseif (!isValidEmail($email)) {
        $message = 'Please enter a valid email address.';
        $messageType = 'error';
    } elseif (!isValidPassword($password)) {
        $message = 'Password must be at least 8 characters with uppercase, lowercase, and numbers.';
        $messageType = 'error';
    } else {
        // Check if user ID or email already exists
        $checkQuery = "SELECT id FROM users WHERE user_id = '" . $db->escape($userId) . "' OR email = '" . $db->escape($email) . "'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'User ID or Email already exists.';
            $messageType = 'error';
        } else {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            
            // Build INSERT query with all fields
            $insertQuery = "INSERT INTO users (
                user_id, email, password, first_name, last_name, role, 
                contact_number, address, date_of_birth, college_id, department_id,
                student_number, school_email, year_level, semester, academic_status, admission_year
            ) VALUES (
                '" . $db->escape($userId) . "',
                '" . $db->escape($email) . "',
                '$hashedPassword',
                '" . $db->escape($firstName) . "',
                '" . $db->escape($lastName) . "',
                '" . $db->escape($role) . "',
                " . (!empty($contactNumber) ? "'" . $db->escape($contactNumber) . "'" : "NULL") . ",
                " . (!empty($address) ? "'" . $db->escape($address) . "'" : "NULL") . ",
                " . (!empty($dateOfBirth) ? "'" . $db->escape($dateOfBirth) . "'" : "NULL") . ",
                " . ($collegeId ? $collegeId : "NULL") . ",
                " . ($departmentId ? $departmentId : "NULL") . ",
                " . ($studentNumber ? "'" . $db->escape($studentNumber) . "'" : "NULL") . ",
                " . ($schoolEmail ? "'" . $db->escape($schoolEmail) . "'" : "NULL") . ",
                " . ($yearLevel ? $yearLevel : "NULL") . ",
                " . ($semester ? $semester : "NULL") . ",
                " . ($academicStatus ? "'" . $db->escape($academicStatus) . "'" : "'regular'") . ",
                " . ($admissionYear ? $admissionYear : "NULL") . "
            )";
            
            if ($db->query($insertQuery)) {
                $message = 'User created successfully!';
                $messageType = 'success';
                logAction('Created User', 'users', $db->getLastInsertId(), null, [
                    'user_id' => $userId, 
                    'role' => $role,
                    'college_id' => $collegeId,
                    'department_id' => $departmentId
                ]);
            } else {
                $message = 'Error creating user: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle user update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    $updateId = intval($_POST['user_id_hidden']);
    $firstName = sanitize($_POST['first_name']);
    $lastName = sanitize($_POST['last_name']);
    $email = sanitize($_POST['email']);
    $contactNumber = sanitize($_POST['contact_number']);
    $address = sanitize($_POST['address']);
    $dateOfBirth = sanitize($_POST['date_of_birth']);
    $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
    $departmentId = !empty($_POST['department_id']) ? intval($_POST['department_id']) : null;
    $role = sanitize($_POST['role']);
    
    // Student-specific fields
    $studentNumber = !empty($_POST['student_number']) ? sanitize($_POST['student_number']) : null;
    $schoolEmail = !empty($_POST['school_email']) ? sanitize($_POST['school_email']) : null;
    $yearLevel = !empty($_POST['year_level']) ? intval($_POST['year_level']) : null;
    $semester = !empty($_POST['semester']) ? intval($_POST['semester']) : null;
    $academicStatus = !empty($_POST['academic_status']) ? sanitize($_POST['academic_status']) : 'regular';
    
    $updateQuery = "UPDATE users SET 
        first_name = '" . $db->escape($firstName) . "',
        last_name = '" . $db->escape($lastName) . "',
        email = '" . $db->escape($email) . "',
        contact_number = " . (!empty($contactNumber) ? "'" . $db->escape($contactNumber) . "'" : "NULL") . ",
        address = " . (!empty($address) ? "'" . $db->escape($address) . "'" : "NULL") . ",
        date_of_birth = " . (!empty($dateOfBirth) ? "'" . $db->escape($dateOfBirth) . "'" : "NULL") . ",
        college_id = " . ($collegeId ? $collegeId : "NULL") . ",
        department_id = " . ($departmentId ? $departmentId : "NULL") . ",
        student_number = " . ($studentNumber ? "'" . $db->escape($studentNumber) . "'" : "NULL") . ",
        school_email = " . ($schoolEmail ? "'" . $db->escape($schoolEmail) . "'" : "NULL") . ",
        year_level = " . ($yearLevel ? $yearLevel : "NULL") . ",
        semester = " . ($semester ? $semester : "NULL") . ",
        academic_status = '" . $db->escape($academicStatus) . "'
        WHERE id = '$updateId'";
    
    if ($db->query($updateQuery)) {
        $message = 'User updated successfully!';
        $messageType = 'success';
        logAction('Updated User', 'users', $updateId);
    } else {
        $message = 'Error updating user: ' . $db->getConnection()->error;
        $messageType = 'error';
    }
}

// Handle user activation/deactivation
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE users SET is_active = NOT is_active WHERE id = '$toggleId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled User Status', 'users', $toggleId);
    }
    header('Location: manage_users.php');
    exit();
}

// Handle user deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    if ($deleteId != $_SESSION['user_id']) {
        $deleteQuery = "DELETE FROM users WHERE id = '$deleteId'";
        if ($db->query($deleteQuery)) {
            logAction('Deleted User', 'users', $deleteId);
        }
    }
    header('Location: manage_users.php');
    exit();
}

// Get filter parameters
$roleFilter = isset($_GET['role']) ? sanitize($_GET['role']) : '';
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query
$whereClause = "WHERE 1=1";
$validRoles = ['student', 'teacher', 'professor', 'chairperson', 'dean', 'admin', 'registrar', 'admission_officer'];
if ($roleFilter && in_array($roleFilter, $validRoles)) {
    $whereClause .= " AND u.role = '" . $db->escape($roleFilter) . "'";
}
if ($collegeFilter > 0) {
    $whereClause .= " AND u.college_id = '$collegeFilter'";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.user_id LIKE '%$searchEscaped%' OR u.email LIKE '%$searchEscaped%' OR 
                     u.first_name LIKE '%$searchEscaped%' OR u.last_name LIKE '%$searchEscaped%' OR
                     u.student_number LIKE '%$searchEscaped%')";
}

$usersQuery = "SELECT u.*, 
    c.college_name, c.college_code,
    d.department_name, d.department_code
FROM users u
LEFT JOIN colleges c ON u.college_id = c.id
LEFT JOIN departments d ON u.department_id = d.id
$whereClause 
ORDER BY u.role, u.last_name, u.first_name";

$usersResult = $db->query($usersQuery);

// Get colleges for dropdowns
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}

// Get departments for dropdowns
$departmentsQuery = "SELECT d.id, d.department_code, d.department_name, d.college_id, c.college_name 
    FROM departments d 
    INNER JOIN colleges c ON d.college_id = c.id 
    WHERE d.is_active = 1 
    ORDER BY c.college_name, d.department_name";
$departmentsResult = $db->query($departmentsQuery);
$departments = [];
while ($row = $departmentsResult->fetch_assoc()) {
    $departments[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - <?php echo SITE_NAME; ?></title>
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
        
        .alert {
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        
        .alert-success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        
        .alert-error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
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
        
        .btn-primary { background-color: #667eea; color: white; }  
        .btn-primary:hover { background-color: #5568d3; }
        
        .btn-success {
            background-color: #27ae60;
            color: white;
        }
        
        .btn-success:hover {
            background-color: #229954;
        }
        
        .btn-warning {
            background-color: #f39c12;
            color: white;
        }
        
        .btn-warning:hover {
            background-color: #e67e22;
        }
        
        .btn-danger {
            background-color: #e74c3c;
            color: white;
        }
        
        .btn-danger:hover {
            background-color: #c0392b;
        }
        
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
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
        
        .filter-group input,
        .filter-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        
        .table-container {
            overflow-x: auto;
        }
        
        .table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1200px;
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
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
        }
        
        .badge-student { background-color: #d1ecf1; color: #0c5460; }
        .badge-teacher { background-color: #d4edda; color: #155724; }
        .badge-professor { background-color: #d4edda; color: #155724; }
        .badge-chairperson { background-color: #fff3cd; color: #856404; }
        .badge-dean { background-color: #f8d7da; color: #721c24; }
        .badge-admin { background-color: #e2e3e5; color: #383d41; }
        .badge-registrar { background-color: #d6d8db; color: #1b1e21; }
        .badge-admission_officer { background-color: #cce5ff; color: #004085; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        
        .action-buttons {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }
        
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
            overflow-y: auto;
        }
        
        .modal-content {
            background-color: white;
            margin: 30px auto;
            padding: 30px;
            border-radius: 10px;
            width: 90%;
            max-width: 800px;
        }
        
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }
        
        .close-btn {
            font-size: 28px;
            font-weight: bold;
            color: #aaa;
            cursor: pointer;
        }
        
        .close-btn:hover {
            color: #000;
        }
        
        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }
        
        .form-group {
            margin-bottom: 15px;
        }
        
        .form-group.full-width {
            grid-column: 1 / -1;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }
        
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .form-group textarea {
            resize: vertical;
            min-height: 60px;
        }
        
        .required {
            color: #e74c3c;
        }
        
        .student-fields, .faculty-fields {
            display: none;
            grid-column: 1 / -1;
            padding: 15px;
            background-color: #f8f9fa;
            border-radius: 5px;
            margin-top: 10px;
        }
        
        .section-title {
            font-size: 16px;
            font-weight: 600;
            color: #667eea;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 2px solid #e0e0e0;
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Users (Enhanced)</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">User Management</h1>
                <p style="color: #666;">Create and manage all system users with enhanced role support</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                Create New User
            </button>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Filter by Role:</label>
                        <select name="role" onchange="this.form.submit()">
                            <option value="">All Roles</option>
                            <option value="student" <?php echo $roleFilter === 'student' ? 'selected' : ''; ?>>Students</option>
                            <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teachers</option>
                            <option value="professor" <?php echo $roleFilter === 'professor' ? 'selected' : ''; ?>>Professors</option>
                            <option value="chairperson" <?php echo $roleFilter === 'chairperson' ? 'selected' : ''; ?>>Chairpersons</option>
                            <option value="dean" <?php echo $roleFilter === 'dean' ? 'selected' : ''; ?>>Deans</option>
                            <option value="registrar" <?php echo $roleFilter === 'registrar' ? 'selected' : ''; ?>>Registrars</option>
                            <option value="admission_officer" <?php echo $roleFilter === 'admission_officer' ? 'selected' : ''; ?>>Admission Officers</option>
                            <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admins</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Filter by College:</label>
                        <select name="college" onchange="this.form.submit()">
                            <option value="0">All Colleges</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                                    <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="ID, name, email, student #" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Search</button>
                        <a href="manage_users.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- Users Table -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">All Users (<?php echo $usersResult->num_rows; ?>)</h3>
            
            <?php if ($usersResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>User ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>College</th>
                                <th>Department</th>
                                <th>Student Info</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($userRow = $usersResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo $userRow['user_id']; ?></strong></td>
                                    <td><?php echo $userRow['first_name'] . ' ' . $userRow['last_name']; ?></td>
                                    <td><?php echo $userRow['email']; ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $userRow['role']; ?>">
                                            <?php echo strtoupper(str_replace('_', ' ', $userRow['role'])); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $userRow['college_code'] ?? '-'; ?></td>
                                    <td><?php echo $userRow['department_code'] ?? '-'; ?></td>
                                    <td>
                                        <?php if ($userRow['role'] === 'student'): ?>
                                            <small>
                                                <?php if ($userRow['student_number']): ?>
                                                    SN: <?php echo $userRow['student_number']; ?><br>
                                                <?php endif; ?>
                                                <?php if ($userRow['year_level']): ?>
                                                    Year <?php echo $userRow['year_level']; ?> - Sem <?php echo $userRow['semester']; ?>
                                                <?php endif; ?>
                                            </small>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $userRow['is_active'] ? 'active' : 'inactive'; ?>">
                                            <?php echo $userRow['is_active'] ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-primary btn-sm" 
                                                    onclick='openEditModal(<?php echo json_encode($userRow); ?>)'>
                                                Edit
                                            </button>
                                            <a href="?toggle_status=<?php echo $userRow['id']; ?>" 
                                               class="btn btn-warning btn-sm"
                                               onclick="return confirm('Change user status?')">
                                                <?php echo $userRow['is_active'] ? 'Deactivate' : 'Activate'; ?>
                                            </a>
                                            <?php if ($userRow['id'] != $_SESSION['user_id']): ?>
                                                <a href="?delete=<?php echo $userRow['id']; ?>" 
                                                   class="btn btn-danger btn-sm"
                                                   onclick="return confirm('Delete this user? This cannot be undone!')">
                                                    Delete
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 40px;">No users found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create User Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Create New User</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-grid">
                    <div class="form-group">
                        <label>User ID <span class="required">*</span></label>
                        <input type="text" name="user_id" id="create_user_id" required placeholder="e.g., STU2024001">
                    </div>
                    <div class="form-group">
                        <label>Email <span class="required">*</span></label>
                        <input type="email" name="email" id="create_email" required placeholder="user@example.com">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>First Name <span class="required">*</span></label>
                        <input type="text" name="first_name" id="create_first_name" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name <span class="required">*</span></label>
                        <input type="text" name="last_name" id="create_last_name" required>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Role <span class="required">*</span></label>
                        <select name="role" id="create_role" required onchange="toggleRoleFields('create')">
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
                    <div class="form-group">
                        <label>Password <span class="required">*</span></label>
                        <input type="password" name="password" id="create_password" required 
                               placeholder="Min 8 chars, uppercase, lowercase, number">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Contact Number</label>
                        <input type="text" name="contact_number" id="create_contact" placeholder="+63 XXX XXX XXXX">
                    </div>
                    <div class="form-group">
                        <label>Date of Birth</label>
                        <input type="date" name="date_of_birth" id="create_dob">
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Address</label>
                    <textarea name="address" id="create_address" placeholder="Complete address"></textarea>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>College</label>
                        <select name="college_id" id="create_college" onchange="filterDepartments('create')">
                            <option value="">Select College (Optional)</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>">
                                    <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id" id="create_department">
                            <option value="">Select Department (Optional)</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>" data-college="<?php echo $dept['college_id']; ?>">
                                    <?php echo $dept['department_code']; ?> - <?php echo $dept['department_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <!-- Student-Specific Fields -->
                <div id="create_student_fields" class="student-fields">
                    <div class="section-title">Student Information</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Student Number</label>
                            <input type="text" name="student_number" id="create_student_number" placeholder="e.g., 2024-00001">
                        </div>
                        <div class="form-group">
                            <label>School Email</label>
                            <input type="email" name="school_email" id="create_school_email" placeholder="student@school.edu">
                        </div>
                        <div class="form-group">
                            <label>Year Level</label>
                            <select name="year_level" id="create_year_level">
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
                            <select name="semester" id="create_semester">
                                <option value="">Select Semester</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Academic Status</label>
                            <select name="academic_status" id="create_academic_status">
                                <option value="regular">Regular</option>
                                <option value="irregular">Irregular</option>
                                <option value="probation">Probation</option>
                                <option value="loa">Leave of Absence</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Admission Year</label>
                            <input type="number" name="admission_year" id="create_admission_year" 
                                   min="2000" max="<?php echo date('Y'); ?>" placeholder="<?php echo date('Y'); ?>">
                        </div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_user" class="btn btn-success">Create User</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit User Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit User</h2>
                <span class="close-btn" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="user_id_hidden" id="edit_user_id_hidden">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>User ID</label>
                        <input type="text" id="edit_user_id_display" disabled style="background: #f0f0f0;">
                    </div>
                    <div class="form-group">
                        <label>Role</label>
                        <input type="text" name="role" id="edit_role_display" disabled style="background: #f0f0f0;">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>First Name <span class="required">*</span></label>
                        <input type="text" name="first_name" id="edit_first_name" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name <span class="required">*</span></label>
                        <input type="text" name="last_name" id="edit_last_name" required>
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Email <span class="required">*</span></label>
                    <input type="email" name="email" id="edit_email" required>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Contact Number</label>
                        <input type="text" name="contact_number" id="edit_contact">
                    </div>
                    <div class="form-group">
                        <label>Date of Birth</label>
                        <input type="date" name="date_of_birth" id="edit_dob">
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Address</label>
                    <textarea name="address" id="edit_address"></textarea>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>College</label>
                        <select name="college_id" id="edit_college" onchange="filterDepartments('edit')">
                            <option value="">Select College (Optional)</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>">
                                    <?php echo $college['college_code']; ?> - <?php echo $college['college_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id" id="edit_department">
                            <option value="">Select Department (Optional)</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>" data-college="<?php echo $dept['college_id']; ?>">
                                    <?php echo $dept['department_code']; ?> - <?php echo $dept['department_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <!-- Student-Specific Fields for Edit -->
                <div id="edit_student_fields" class="student-fields">
                    <div class="section-title">Student Information</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Student Number</label>
                            <input type="text" name="student_number" id="edit_student_number">
                        </div>
                        <div class="form-group">
                            <label>School Email</label>
                            <input type="email" name="school_email" id="edit_school_email">
                        </div>
                        <div class="form-group">
                            <label>Year Level</label>
                            <select name="year_level" id="edit_year_level">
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
                            <select name="semester" id="edit_semester">
                                <option value="">Select Semester</option>
                                <option value="1">1st Semester</option>
                                <option value="2">2nd Semester</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Academic Status</label>
                            <select name="academic_status" id="edit_academic_status">
                                <option value="regular">Regular</option>
                                <option value="irregular">Irregular</option>
                                <option value="probation">Probation</option>
                                <option value="loa">Leave of Absence</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_user" class="btn btn-success">Update User</button>
                    <button type="button" class="btn btn-warning" onclick="closeEditModal()">Cancel</button>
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
            document.getElementById('create_student_fields').style.display = 'none';
        }
        
        function openEditModal(userData) {
            document.getElementById('edit_user_id_hidden').value = userData.id;
            document.getElementById('edit_user_id_display').value = userData.user_id;
            document.getElementById('edit_role_display').value = userData.role.toUpperCase().replace('_', ' ');
            document.getElementById('edit_first_name').value = userData.first_name;
            document.getElementById('edit_last_name').value = userData.last_name;
            document.getElementById('edit_email').value = userData.email;
            document.getElementById('edit_contact').value = userData.contact_number || '';
            document.getElementById('edit_dob').value = userData.date_of_birth || '';
            document.getElementById('edit_address').value = userData.address || '';
            document.getElementById('edit_college').value = userData.college_id || '';
            
            // Filter departments based on selected college
            filterDepartments('edit');
            document.getElementById('edit_department').value = userData.department_id || '';
            
            // Show student fields if role is student
            if (userData.role === 'student') {
                document.getElementById('edit_student_fields').style.display = 'block';
                document.getElementById('edit_student_number').value = userData.student_number || '';
                document.getElementById('edit_school_email').value = userData.school_email || '';
                document.getElementById('edit_year_level').value = userData.year_level || '';
                document.getElementById('edit_semester').value = userData.semester || '';
                document.getElementById('edit_academic_status').value = userData.academic_status || 'regular';
            } else {
                document.getElementById('edit_student_fields').style.display = 'none';
            }
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function toggleRoleFields(mode) {
            const role = document.getElementById(mode + '_role').value;
            const studentFields = document.getElementById(mode + '_student_fields');
            
            if (role === 'student') {
                studentFields.style.display = 'block';
            } else {
                studentFields.style.display = 'none';
            }
        }
        
        function filterDepartments(mode) {
            const collegeSelect = document.getElementById(mode + '_college');
            const departmentSelect = document.getElementById(mode + '_department');
            const selectedCollege = collegeSelect.value;
            
            // Show all options first
            Array.from(departmentSelect.options).forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                    return;
                }
                
                const deptCollege = option.getAttribute('data-college');
                if (!selectedCollege || deptCollege === selectedCollege) {
                    option.style.display = 'block';
                } else {
                    option.style.display = 'none';
                }
            });
            
            // Reset selection if current selection is now hidden
            if (departmentSelect.selectedIndex > 0) {
                const selectedOption = departmentSelect.options[departmentSelect.selectedIndex];
                if (selectedOption.style.display === 'none') {
                    departmentSelect.value = '';
                }
            }
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const createModal = document.getElementById('createModal');
            const editModal = document.getElementById('editModal');
            if (event.target == createModal) {
                closeCreateModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
        }
    </script>
</body>
</html>