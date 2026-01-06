<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get dean's assigned college
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0 && $user['role'] === 'dean') {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}

$message = '';
$messageType = '';

// Handle user creation - DEAN CAN ONLY CREATE CHAIRPERSON AND TEACHER/PROFESSOR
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
    $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : null;
    
    // Validation - Dean can only create these roles
    $allowedRoles = ['teacher', 'professor', 'chairperson'];
    
    if (empty($userId) || empty($email) || empty($password) || empty($firstName) || empty($lastName) || empty($role)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } elseif (!in_array($role, $allowedRoles)) {
        $message = 'You can only create Teacher, Professor, or Chairperson accounts.';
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
            
            // Build INSERT query - ALWAYS assign to dean's college
            $insertQuery = "INSERT INTO users (
                user_id, email, password, first_name, last_name, role, 
                contact_number, address, date_of_birth, college_id, course_id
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
                '$deanCollegeId',
                " . ($courseId ? $courseId : "NULL") . "
            )";
            
            if ($db->query($insertQuery)) {
                $message = ucfirst($role) . ' created successfully!';
                $messageType = 'success';
                logAction('Created User', 'users', $db->getLastInsertId(), null, [
                    'user_id' => $userId, 
                    'role' => $role,
                    'college_id' => $deanCollegeId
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
    $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : null;
    
    // Verify user belongs to dean's college before updating
    $updateQuery = "UPDATE users SET 
        first_name = '" . $db->escape($firstName) . "',
        last_name = '" . $db->escape($lastName) . "',
        email = '" . $db->escape($email) . "',
        contact_number = " . (!empty($contactNumber) ? "'" . $db->escape($contactNumber) . "'" : "NULL") . ",
        address = " . (!empty($address) ? "'" . $db->escape($address) . "'" : "NULL") . ",
        date_of_birth = " . (!empty($dateOfBirth) ? "'" . $db->escape($dateOfBirth) . "'" : "NULL") . ",
        course_id = " . ($courseId ? $courseId : "NULL") . "
        WHERE id = '$updateId' AND college_id = '$deanCollegeId'";
    
    if ($db->query($updateQuery)) {
        $message = 'User updated successfully!';
        $messageType = 'success';
        logAction('Updated User', 'users', $updateId);
    } else {
        $message = 'Error updating user: ' . $db->getConnection()->error;
        $messageType = 'error';
    }
}

// Handle user activation/deactivation - only for dean's college users
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE users SET is_active = NOT is_active 
                   WHERE id = '$toggleId' AND college_id = '$deanCollegeId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled User Status', 'users', $toggleId);
    }
    header('Location: manage_users.php');
    exit();
}

// Handle user deletion - only for dean's college users
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    if ($deleteId != $_SESSION['user_id']) {
        $deleteQuery = "DELETE FROM users WHERE id = '$deleteId' AND college_id = '$deanCollegeId'";
        if ($db->query($deleteQuery)) {
            logAction('Deleted User', 'users', $deleteId);
        }
    }
    header('Location: manage_users.php');
    exit();
}

// Get filter parameters
$roleFilter = isset($_GET['role']) ? sanitize($_GET['role']) : '';
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// Build query - DEAN SEES ONLY THEIR COLLEGE USERS
$whereClause = "WHERE u.college_id = '$deanCollegeId'";
$allowedRoles = ['teacher', 'professor', 'chairperson'];

if ($roleFilter && in_array($roleFilter, $allowedRoles)) {
    $whereClause .= " AND u.role = '" . $db->escape($roleFilter) . "'";
}
if ($courseFilter > 0) {
    $whereClause .= " AND u.course_id = '$courseFilter'";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.user_id LIKE '%$searchEscaped%' OR u.email LIKE '%$searchEscaped%' OR 
                     u.first_name LIKE '%$searchEscaped%' OR u.last_name LIKE '%$searchEscaped%')";
}

$usersQuery = "SELECT u.*, 
    c.college_name, c.college_code,
    co.course_name, co.course_code
FROM users u
LEFT JOIN colleges c ON u.college_id = c.id
LEFT JOIN courses co ON u.course_id = co.id
$whereClause 
ORDER BY u.role, u.last_name, u.first_name";

$usersResult = $db->query($usersQuery);

// Get college info for display
$collegeQuery = "SELECT id, college_code, college_name FROM colleges WHERE id = '$deanCollegeId'";
$collegeResult = $db->query($collegeQuery);
$collegeInfo = $collegeResult->fetch_assoc();

// Get courses in dean's college for assignment
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = '$deanCollegeId' AND is_active = 1 ORDER BY course_name";
$coursesResult = $db->query($coursesQuery);
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - Dean Portal</title>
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
        .college-badge { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 10px 20px; border-radius: 8px; display: inline-block; font-weight: 600; margin-bottom: 15px; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; }
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .info-badge { background-color: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #856404; }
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
        .filter-section { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; align-items: end; }
        .filter-group { flex: 1; min-width: 200px; }
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: 14px; }
        .filter-group input, .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1000px; }
        .table thead { background-color: #f8f9fa; }
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-teacher { background-color: #d4edda; color: #155724; }
        .badge-professor { background-color: #d4edda; color: #155724; }
        .badge-chairperson { background-color: #fff3cd; color: #856404; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .action-buttons { display: flex; gap: 5px; flex-wrap: wrap; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 800px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close-btn:hover { color: #000; }
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
        .form-group { margin-bottom: 15px; }
        .form-group.full-width { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #667eea; }
        .form-group textarea { resize: vertical; min-height: 60px; }
        .required { color: #e74c3c; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Users - Dean Portal</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <div class="college-badge">
                    <?php echo $collegeInfo['college_code']; ?> - <?php echo $collegeInfo['college_name']; ?>
                </div>
                <h1 class="page-title">Faculty Management</h1>
                <p style="color: #666;">Manage teachers, professors, and chairpersons within your college</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="info-badge">
                <strong>Note:</strong> As a Dean, you can only create and manage <strong>Teachers, Professors, and Chairpersons</strong> within your college. All faculty will be automatically assigned to <?php echo $collegeInfo['college_name']; ?>.
            </div>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                Add New Faculty Member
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
                            <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teachers</option>
                            <option value="professor" <?php echo $roleFilter === 'professor' ? 'selected' : ''; ?>>Professors</option>
                            <option value="chairperson" <?php echo $roleFilter === 'chairperson' ? 'selected' : ''; ?>>Chairpersons</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Filter by Course:</label>
                        <select name="course" onchange="this.form.submit()">
                            <option value="0">All Courses</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="ID, name, email" 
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
            <h3 style="margin-bottom: 15px;">Faculty Members (<?php echo $usersResult->num_rows; ?>)</h3>
            
            <?php if ($usersResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>User ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Course Assignment</th>
                                <th>Contact</th>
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
                                    <td><?php echo $userRow['course_code'] ?? 'Not Assigned'; ?></td>
                                    <td><?php echo $userRow['contact_number'] ?? '-'; ?></td>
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
                <p style="text-align: center; color: #999; padding: 40px;">No faculty members found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create User Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Add New Faculty Member</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-grid">
                    <div class="form-group">
                        <label>User ID <span class="required">*</span></label>
                        <input type="text" name="user_id" required placeholder="e.g., TEACHER001">
                    </div>
                    <div class="form-group">
                        <label>Email <span class="required">*</span></label>
                        <input type="email" name="email" required placeholder="faculty@example.com">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>First Name <span class="required">*</span></label>
                        <input type="text" name="first_name" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name <span class="required">*</span></label>
                        <input type="text" name="last_name" required>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Role <span class="required">*</span></label>
                        <select name="role" required>
                            <option value="">Select Role</option>
                            <option value="teacher">Teacher</option>
                            <option value="professor">Professor</option>
                            <option value="chairperson">Chairperson</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Password <span class="required">*</span></label>
                        <input type="password" name="password" required 
                               placeholder="Min 8 chars, uppercase, lowercase, number">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Contact Number</label>
                        <input type="text" name="contact_number" placeholder="+63 XXX XXX XXXX">
                    </div>
                    <div class="form-group">
                        <label>Date of Birth</label>
                        <input type="date" name="date_of_birth">
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Course Assignment (Optional)</label>
                    <select name="course_id">
                        <option value="">Select Course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?php echo $course['id']; ?>">
                                <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group full-width">
                    <label>Address</label>
                    <textarea name="address" placeholder="Complete address"></textarea>
                </div>
                
                <div class="info-badge">
                    This faculty member will be automatically assigned to <strong><?php echo $collegeInfo['college_name']; ?></strong>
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
                <h2>Edit Faculty Member</h2>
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
                        <input type="text" id="edit_role_display" disabled style="background: #f0f0f0;">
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
                    <label>Course Assignment</label>
                    <select name="course_id" id="edit_course_id">
                        <option value="">Select Course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?php echo $course['id']; ?>">
                                <?php echo $course['course_code']; ?> - <?php echo $course['course_name']; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group full-width">
                    <label>Address</label>
                    <textarea name="address" id="edit_address"></textarea>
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
            document.getElementById('edit_course_id').value = userData.course_id || '';
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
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