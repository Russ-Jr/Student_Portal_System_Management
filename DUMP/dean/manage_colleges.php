<?php
require_once '../config.php';
startSecureSession();
// Roles: Admin for full CRUD, Dean for read-only
requireRole(['admin', 'dean']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// ========== ROLE-BASED ACCESS CONTROL ==========
$isAdmin = ($user['role'] === 'admin');
$isDean = ($user['role'] === 'dean');
$isReadOnly = $isDean; // Dean can only view their college
$deanCollegeId = $user['college_id'] ?? 0;

// Enforce college assignment for Dean role
if ($isDean && $deanCollegeId <= 0) {
    die("Error: Your Dean account is not assigned to a college. Please contact the administrator.");
}

// =========================================================
// ADMIN CRUD OPERATIONS (ONLY ADMIN CAN CREATE/UPDATE/DELETE)
// =========================================================

if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST') {

    // Handle College Creation (Admin Only)
    if (isset($_POST['create_college'])) {
        $collegeCode = sanitize($_POST['college_code']);
        $collegeName = sanitize($_POST['college_name']);
        $description = sanitize($_POST['description']);
        $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : null;

        if (empty($collegeCode) || empty($collegeName)) {
            $message = 'Please fill in all required fields.';
            $messageType = 'error';
        } else {
            // Check for existing college code
            $checkQuery = "SELECT id FROM colleges WHERE college_code = ?";
            $stmt = $conn->prepare($checkQuery);
            $stmt->bind_param("s", $collegeCode);
            $stmt->execute();
            $checkResult = $stmt->get_result();
            
            if ($checkResult->num_rows > 0) {
                $message = 'College code already exists.';
                $messageType = 'error';
            } else {
                $insertQuery = "INSERT INTO colleges (college_code, college_name, description, dean_id) VALUES (?, ?, ?, ?)";
                $stmt = $conn->prepare($insertQuery);
                $stmt->bind_param("sssi", $collegeCode, $collegeName, $description, $deanId);
                
                if ($stmt->execute()) {
                    $message = "College added successfully.";
                    $messageType = 'success';
                    // Audit log
                    logAudit($conn, $user['id'], 'CREATE', 'colleges', $stmt->insert_id, null, json_encode(['code' => $collegeCode, 'name' => $collegeName]));
                } else {
                    $message = "Failed to add college: " . $stmt->error;
                    $messageType = 'error';
                }
            }
            $stmt->close();
        }
    }

    // Handle College Update (Admin Only)
    if (isset($_POST['update_college'])) {
        $collegeId = intval($_POST['college_id']);
        $collegeCode = sanitize($_POST['college_code']);
        $collegeName = sanitize($_POST['college_name']);
        $description = sanitize($_POST['description']);
        $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : null;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Fetch old data for audit
        $oldQuery = $conn->prepare("SELECT * FROM colleges WHERE id = ?");
        $oldQuery->bind_param("i", $collegeId);
        $oldQuery->execute();
        $oldData = $oldQuery->get_result()->fetch_assoc();
        $oldQuery->close();
        
        $updateQuery = "UPDATE colleges SET college_code = ?, college_name = ?, description = ?, dean_id = ?, is_active = ? WHERE id = ?";
        $stmt = $conn->prepare($updateQuery);
        $stmt->bind_param("sssiii", $collegeCode, $collegeName, $description, $deanId, $isActive, $collegeId);
        
        if ($stmt->execute()) {
            $message = "College updated successfully.";
            $messageType = 'success';
            // Audit log
            $newData = ['code' => $collegeCode, 'name' => $collegeName, 'dean_id' => $deanId, 'is_active' => $isActive];
            logAudit($conn, $user['id'], 'UPDATE', 'colleges', $collegeId, json_encode($oldData), json_encode($newData));
        } else {
            $message = "Failed to update college: " . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}

// Handle College Deactivation (Admin Only - using soft delete)
if ($isAdmin && isset($_GET['delete'])) {
    $collegeId = intval($_GET['delete']);

    // Fetch old data for audit
    $oldQuery = $conn->prepare("SELECT * FROM colleges WHERE id = ?");
    $oldQuery->bind_param("i", $collegeId);
    $oldQuery->execute();
    $oldData = $oldQuery->get_result()->fetch_assoc();
    $oldQuery->close();
    
    // Soft delete: setting is_active = 0
    $stmt = $conn->prepare("UPDATE colleges SET is_active = 0 WHERE id = ?");
    $stmt->bind_param("i", $collegeId);

    if ($stmt->execute()) {
        $message = "College deactivated successfully (ID: $collegeId).";
        $messageType = 'success';
        logAudit($conn, $user['id'], 'DEACTIVATE', 'colleges', $collegeId, json_encode($oldData), json_encode(['is_active' => 0]));
    } else {
        $message = "Failed to deactivate college: " . $stmt->error;
        $messageType = 'error';
    }
    $stmt->close();
    // Redirect to prevent re-submission on refresh
    header("Location: manage_colleges.php?message=" . urlencode($message) . "&type=" . $messageType);
    exit();
}


// =========================================================
// DATA FETCHING
// =========================================================

// Fetch Deans/Admins/Chairpersons for the Dean dropdown
$deansQuery = "SELECT id, first_name, last_name, role FROM users WHERE role IN ('dean', 'admin', 'chairperson') ORDER BY last_name";
$deansResult = $db->query($deansQuery);
$deans = $deansResult->fetch_all(MYSQLI_ASSOC);

// Fetch Colleges
$collegeWhere = $isDean ? "WHERE c.id = $deanCollegeId" : "";
$collegesQuery = "SELECT c.*, CONCAT(u.first_name, ' ', u.last_name) as dean_name, u.email as dean_email
                  FROM colleges c
                  LEFT JOIN users u ON c.dean_id = u.id
                  $collegeWhere
                  ORDER BY c.college_name";
$collegesResult = $db->query($collegesQuery);


// Get message from URL for redirect after delete
if (isset($_GET['message']) && isset($_GET['type'])) {
    $message = sanitize($_GET['message']);
    $messageType = sanitize($_GET['type']);
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Colleges - <?php echo SITE_NAME; ?></title>
    <link rel="stylesheet" href="../css/style.css">
    <style>
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f4f6f9;}
        .navbar {
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white; padding: 15px 30px; display: flex;
            justify-content: space-between; align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display:flex; align-items:center; gap:10px; }
        .navbar-right a {
            background: rgba(255,255,255,0.2); color: white; padding: 8px 20px;
            border-radius: 5px; text-decoration: none; transition: background 0.3s;
        }
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }
        .container { max-width: 1400px; margin: 30px auto; padding: 0 30px; }
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { margin-bottom: 20px; }
        .section-header h2 { font-size: 20px; color: #333; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .table { width: 100%; border-collapse: collapse; }
        .table th, .table td { padding: 12px; border: 1px solid #ddd; text-align: left; }
        .table th { background: #667eea; color: white; }
        .table tr:nth-child(even) { background: #f9f9f9; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; align-items: end; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 500; }
        .form-group input, .form-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; }
        .btn { padding: 10px 20px; border: none; border-radius: 5px; cursor: pointer; color: white; font-weight: 600; }
        .btn-add { background: #27ae60; }
        .btn-update { background: #2980b9; }
        /* Simple table styling and modal base from existing files */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        .table th, .table td { padding: 12px 15px; border: 1px solid #ddd; text-align: left; }
        .table th { background-color: #f4f4f4; }
        .table tr:hover { background-color: #f9f9f9; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: #fefefe; margin: 5% auto; padding: 30px; border: 1px solid #888; width: 80%; max-width: 600px; border-radius: 8px; }
        .close { color: #aaa; float: right; font-size: 28px; font-weight: bold; }
        .close:hover, .close:focus { color: #000; text-decoration: none; cursor: pointer; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: bold; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; margin-bottom: 15px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        .form-group input[type="checkbox"] { width: auto; margin-right: 10px; }
        .btn-update { background-color: #007bff; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; }
        .btn-danger { background-color: #dc3545; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; }
        .btn-primary { background-color: #28a745; color: white; border: none; padding: 10px 20px; border-radius: 4px; cursor: pointer; }
        .btn-warning { background-color: #ffc107; color: #333; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; }
        .btn-info { background-color: #17a2b8; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; }
        .badge-active { background-color: #28a745; color: white; padding: 4px 8px; border-radius: 4px; }
        .badge-inactive { background-color: #6c757d; color: white; padding: 4px 8px; border-radius: 4px; }
        .read-only-text { color: #6c757d; font-style: italic; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>🏛️ Manage College Department</h1>
        </div> 
        <div class="navbar-right"><a href="dashboard.php">← Back to Dashboard</a></div>
    </nav>

    <div class="container">
        <h1>Manage Colleges</h1>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <?php if ($isAdmin): ?>
            <button class="btn btn-primary" onclick="openCreateCollegeModal()">+ Add New College</button>
        <?php else: ?>
            <p><strong>Note:</strong> As a Dean, you have a read-only view of your assigned college.</p>
        <?php endif; ?>

        <div class="section">
            <h2>College List</h2>
            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Dean</th>
                            <th>Description</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($collegesResult && $collegesResult->num_rows > 0): ?>
                            <?php while ($college = $collegesResult->fetch_assoc()): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($college['college_code']); ?></td>
                                <td><?php echo htmlspecialchars($college['college_name']); ?></td>
                                <td><?php echo htmlspecialchars($college['dean_name'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars(substr($college['description'] ?? 'No description', 0, 50)) . (strlen($college['description'] ?? '') > 50 ? '...' : ''); ?></td>
                                <td>
                                    <span class="badge badge-<?php echo $college['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $college['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($isAdmin): ?>
                                        <button class="btn btn-update" onclick="openEditCollegeModal(<?php echo htmlspecialchars(json_encode($college)); ?>)">Edit</button>
                                        <a href="?delete=<?php echo $college['id']; ?>" class="btn btn-danger" onclick="return confirm('Are you sure you want to DEACTIVATE this college? All courses and users associated will remain but the college will be marked inactive.')">Deactivate</a>
                                    <?php elseif ($isDean && $college['id'] == $deanCollegeId): ?>
                                        <button class="btn btn-info" onclick="openEditCollegeModal(<?php echo htmlspecialchars(json_encode($college)); ?>)">View Details</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="6" style="text-align:center; padding: 20px;">
                                <?php echo $isAdmin ? 'No colleges found.' : 'Your college assignment was not found.'; ?>
                            </td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        </div>

    <div id="createCollegeModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeCreateCollegeModal()">&times;</span>
            <h2>Create New College</h2>
            <?php if ($isAdmin): ?>
                <form method="POST" action="manage_colleges.php">
                    <div class="form-group">
                        <label for="college_code">College Code (e.g., COE, CBA):</label>
                        <input type="text" id="college_code" name="college_code" maxlength="20" required>
                    </div>
                    <div class="form-group">
                        <label for="college_name">College Name:</label>
                        <input type="text" id="college_name" name="college_name" required>
                    </div>
                    <div class="form-group">
                        <label for="description">Description (Optional):</label>
                        <textarea id="description" name="description"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="dean_id">Assign Dean (Optional):</label>
                        <select id="dean_id" name="dean_id">
                            <option value="">-- Select Dean/Admin --</option>
                            <?php foreach ($deans as $dean): ?>
                                <option value="<?php echo $dean['id']; ?>">
                                    <?php echo htmlspecialchars($dean['last_name'] . ', ' . $dean['first_name'] . ' (' . ucfirst($dean['role']) . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="modal-actions">
                        <button type="submit" name="create_college" class="btn btn-primary">Create College</button>
                        <button type="button" class="btn btn-warning" onclick="closeCreateCollegeModal()">Cancel</button>
                    </div>
                </form>
            <?php else: ?>
                <p>You do not have permission to create colleges.</p>
            <?php endif; ?>
        </div>
    </div>

    <div id="editCollegeModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="closeEditCollegeModal()">&times;</span>
            <h2><?php echo $isAdmin ? 'Edit College Details' : 'View College Details'; ?></h2>
            <form method="POST" action="manage_colleges.php">
                <input type="hidden" id="edit_college_id" name="college_id">

                <div class="form-group">
                    <label for="edit_college_code">College Code:</label>
                    <input type="text" id="edit_college_code" name="college_code" maxlength="20" required <?php echo $isReadOnly ? 'disabled' : ''; ?>>
                </div>
                <div class="form-group">
                    <label for="edit_college_name">College Name:</label>
                    <input type="text" id="edit_college_name" name="college_name" required <?php echo $isReadOnly ? 'disabled' : ''; ?>>
                </div>
                <div class="form-group">
                    <label for="edit_description">Description (Optional):</label>
                    <textarea id="edit_description" name="description" <?php echo $isReadOnly ? 'disabled' : ''; ?>></textarea>
                </div>
                <div class="form-group">
                    <label for="edit_dean_id">Assign Dean (Optional):</label>
                    <select id="edit_dean_id" name="dean_id" <?php echo $isReadOnly ? 'disabled' : ''; ?>>
                        <option value="">-- Select Dean/Admin --</option>
                        <?php foreach ($deans as $dean): ?>
                            <option value="<?php echo $dean['id']; ?>">
                                <?php echo htmlspecialchars($dean['last_name'] . ', ' . $dean['first_name'] . ' (' . ucfirst($dean['role']) . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="edit_is_active">Status:</label>
                    <?php if ($isReadOnly): ?>
                        <span id="edit_is_active_read_only" class="read-only-text"></span>
                    <?php else: ?>
                        <input type="checkbox" id="edit_is_active" name="is_active">
                        <label for="edit_is_active" style="display:inline;">Active</label>
                    <?php endif; ?>
                </div>

                <div class="modal-actions">
                    <?php if ($isAdmin): ?>
                        <button type="submit" name="update_college" class="btn btn-update">Update College</button>
                        <button type="button" class="btn btn-warning" onclick="closeEditCollegeModal()">Cancel</button>
                    <?php else: ?>
                        <p class="read-only-text">This view is read-only for your Dean account.</p>
                        <button type="button" class="btn btn-warning" onclick="closeEditCollegeModal()">Close</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <script>
        // JS functions for modals
        function openCreateCollegeModal() {
            document.getElementById('createCollegeModal').style.display = 'block';
        }
        function closeCreateCollegeModal() {
            document.getElementById('createCollegeModal').style.display = 'none';
        }
        function openEditCollegeModal(college) {
            document.getElementById('edit_college_id').value = college.id;
            document.getElementById('edit_college_code').value = college.college_code;
            document.getElementById('edit_college_name').value = college.college_name;
            document.getElementById('edit_description').value = college.description;
            document.getElementById('edit_dean_id').value = college.dean_id || '';
            
            // Handle is_active for both Admin and Dean view
            const activeCheckbox = document.getElementById('edit_is_active');
            const activeReadOnlyText = document.getElementById('edit_is_active_read_only');
            
            if (activeCheckbox) { // Admin editable checkbox
                activeCheckbox.checked = college.is_active == 1;
            } else if (activeReadOnlyText) { // Dean read-only text
                activeReadOnlyText.textContent = college.is_active == 1 ? 'Active' : 'Inactive';
            }
            
            document.getElementById('editCollegeModal').style.display = 'block';
        }
        function closeEditCollegeModal() {
            document.getElementById('editCollegeModal').style.display = 'none';
        }
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = 'none';
            }
        }
    </script>
</body>
</html>