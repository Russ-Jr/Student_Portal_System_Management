<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Handle form submissions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'add') {
        $collegeCode = strtoupper($conn->real_escape_string($_POST['college_code']));
        $collegeName = $conn->real_escape_string($_POST['college_name']);
        $description = $conn->real_escape_string($_POST['description']);
        $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : 'NULL';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate college code
        $checkQuery = "SELECT id FROM colleges WHERE college_code = '$collegeCode'";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "College code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $insertQuery = "INSERT INTO colleges (college_code, college_name, description, dean_id, is_active) 
                            VALUES ('$collegeCode', '$collegeName', '$description', $deanId, $isActive)";
            
            if ($conn->query($insertQuery)) {
                logAction('Created College', 'colleges', $conn->insert_id, null, json_encode([
                    'college_code' => $collegeCode,
                    'college_name' => $collegeName
                ]));
                $message = "College added successfully!";
                $messageType = "success";
            } else {
                $message = "Error adding college: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'edit') {
        $id = intval($_POST['id']);
        $collegeCode = strtoupper($conn->real_escape_string($_POST['college_code']));
        $collegeName = $conn->real_escape_string($_POST['college_name']);
        $description = $conn->real_escape_string($_POST['description']);
        $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : 'NULL';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate college code (excluding current record)
        $checkQuery = "SELECT id FROM colleges WHERE college_code = '$collegeCode' AND id != $id";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "College code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $updateQuery = "UPDATE colleges 
                            SET college_code = '$collegeCode', 
                                college_name = '$collegeName', 
                                description = '$description', 
                                dean_id = $deanId, 
                                is_active = $isActive 
                            WHERE id = $id";
            
            if ($conn->query($updateQuery)) {
                logAction('Updated College', 'colleges', $id, null, json_encode([
                    'college_code' => $collegeCode,
                    'college_name' => $collegeName
                ]));
                $message = "College updated successfully!";
                $messageType = "success";
            } else {
                $message = "Error updating college: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'delete') {
        $id = intval($_POST['id']);
        
        // Check for dependencies
        $checkQuery = "SELECT 
            (SELECT COUNT(*) FROM courses WHERE college_id = $id) as course_count,
            (SELECT COUNT(*) FROM departments WHERE college_id = $id) as dept_count,
            (SELECT COUNT(*) FROM users WHERE college_id = $id AND is_active = 1) as user_count
        ";
        $checkResult = $conn->query($checkQuery);
        $check = $checkResult->fetch_assoc();
        
        if ($check['course_count'] > 0 || $check['dept_count'] > 0 || $check['user_count'] > 0) {
            $message = "Cannot delete college with associated courses, departments, or users. Please remove all dependencies first.";
            $messageType = "danger";
        } else {
            $deleteQuery = "DELETE FROM colleges WHERE id = $id";
            if ($conn->query($deleteQuery)) {
                logAction('Deleted College', 'colleges', $id);
                $message = "College deleted successfully!";
                $messageType = "success";
            } else {
                $message = "Error deleting college: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'toggle_status') {
        $id = intval($_POST['id']);
        $currentStatus = intval($_POST['current_status']);
        $newStatus = $currentStatus ? 0 : 1;
        
        $updateQuery = "UPDATE colleges SET is_active = $newStatus WHERE id = $id";
        
        if ($conn->query($updateQuery)) {
            logAction('Toggled College Status', 'colleges', $id, null, json_encode([
                'new_status' => $newStatus ? 'active' : 'inactive'
            ]));
            $message = "College status updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating college status: " . $conn->error;
            $messageType = "danger";
        }
    }
}

// Get all colleges with statistics and dean information
$collegesQuery = "
    SELECT 
        c.*,
        COUNT(DISTINCT co.id) as course_count,
        COUNT(DISTINCT d.id) as dept_count,
        COUNT(DISTINCT u.id) as student_count,
        CONCAT(dean.first_name, ' ', dean.last_name) as dean_name,
        dean.email as dean_email
    FROM colleges c
    LEFT JOIN courses co ON c.id = co.college_id AND co.is_active = 1
    LEFT JOIN departments d ON c.id = d.college_id AND d.is_active = 1
    LEFT JOIN users u ON c.id = u.college_id AND u.role = 'student' AND u.is_active = 1
    LEFT JOIN users dean ON c.dean_id = dean.id
    GROUP BY c.id
    ORDER BY c.is_active DESC, c.college_name ASC
";
$collegesResult = $conn->query($collegesQuery);

// Get all potential deans (users with dean role)
$deansQuery = "
    SELECT id, CONCAT(first_name, ' ', last_name) as name, email, college_id
    FROM users
    WHERE role = 'dean' AND is_active = 1
    ORDER BY first_name, last_name
";
$deansResult = $conn->query($deansQuery);
$deans = [];
while ($dean = $deansResult->fetch_assoc()) {
    $deans[] = $dean;
}

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_colleges,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_colleges,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_colleges,
        SUM(CASE WHEN dean_id IS NOT NULL THEN 1 ELSE 0 END) as colleges_with_dean
    FROM colleges
";
$stats = $conn->query($statsQuery)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Colleges - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); display: flex; justify-content: space-between; align-items: center; }
        .page-title { font-size: 28px; color: #2c3e50; }
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-danger { background-color: #e74c3c; color: white; }
        .btn-danger:hover { background-color: #c0392b; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-info { background-color: #17a2b8; color: white; }
        .btn-info:hover { background-color: #138496; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background-color: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background-color: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-label { font-size: 14px; color: #666; margin-bottom: 8px; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .card { background: white; border-radius: 10px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .card-header { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        
        .form-group { margin-bottom: 20px; }
        .form-label { display: block; font-weight: 600; margin-bottom: 8px; color: #2c3e50; }
        .form-control { width: 100%; padding: 10px 15px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; transition: border-color 0.3s; }
        .form-control:focus { outline: none; border-color: #3498db; }
        .form-check { display: flex; align-items: center; gap: 8px; }
        .form-check input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #e0e0e0; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 5px 12px; border-radius: 15px; font-size: 12px; font-weight: 600; display: inline-block; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-danger { background-color: #f8d7da; color: #721c24; }
        .badge-info { background-color: #cff4fc; color: #055160; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        
        .action-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: white; margin: 50px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 700px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); animation: slideDown 0.3s; }
        @keyframes slideDown { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-header { padding: 20px 25px; background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; }
        .modal-title { font-size: 20px; font-weight: 600; }
        .close { color: white; font-size: 28px; font-weight: bold; cursor: pointer; transition: color 0.3s; }
        .close:hover { color: #ddd; }
        .modal-body { padding: 25px; max-height: 70vh; overflow-y: auto; }
        .modal-footer { padding: 20px 25px; background-color: #f8f9fa; border-radius: 0 0 10px 10px; display: flex; justify-content: flex-end; gap: 10px; }
        
        .college-card { background: #f8f9fa; border-left: 4px solid #3498db; padding: 15px; border-radius: 8px; margin-bottom: 15px; }
        .college-code { font-size: 18px; font-weight: bold; color: #2c3e50; margin-bottom: 5px; }
        .college-info { font-size: 13px; color: #666; margin-bottom: 10px; }
        .college-stats { display: flex; gap: 15px; font-size: 12px; color: #666; margin-top: 10px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .search-box { margin-bottom: 20px; }
        .search-box input { width: 100%; padding: 12px 15px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        .search-box input:focus { outline: none; border-color: #3498db; }
        
        @media (max-width: 768px) {
            .page-header { flex-direction: column; gap: 15px; align-items: flex-start; }
            .stats-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Manage Colleges</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <strong><?php echo $messageType === 'success' ? '✓' : '✗'; ?></strong>
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>
        
        <div class="page-header">
            <div>
                <div class="page-title">🏛️ College Management</div>
                <p style="color: #666; margin-top: 5px;">Manage college structure and dean assignments</p>
            </div>
            <button class="btn btn-primary" onclick="openAddModal()">
                + Add New College
            </button>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card" style="border-left-color: #3498db;">
                <div class="stat-label">Total Colleges</div>
                <div class="stat-value" style="color: #3498db;"><?php echo $stats['total_colleges']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #27ae60;">
                <div class="stat-label">Active Colleges</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo $stats['active_colleges']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #e74c3c;">
                <div class="stat-label">Inactive Colleges</div>
                <div class="stat-value" style="color: #e74c3c;"><?php echo $stats['inactive_colleges']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #f39c12;">
                <div class="stat-label">With Assigned Dean</div>
                <div class="stat-value" style="color: #f39c12;"><?php echo $stats['colleges_with_dean']; ?></div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">Colleges List</div>
            
            <div class="search-box">
                <input type="text" id="searchInput" placeholder="🔍 Search by college name or code..." onkeyup="searchTable()">
            </div>
            
            <?php if ($collegesResult->num_rows > 0): ?>
                <div class="table-container">
                    <table id="collegesTable">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>College Name</th>
                                <th>Dean</th>
                                <th>Statistics</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($college = $collegesResult->fetch_assoc()): ?>
                                <tr>
                                    <td>
                                        <strong style="color: #3498db; font-size: 16px;">
                                            <?php echo htmlspecialchars($college['college_code']); ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; margin-bottom: 5px;">
                                            <?php echo htmlspecialchars($college['college_name']); ?>
                                        </div>
                                        <?php if ($college['description']): ?>
                                            <div style="font-size: 12px; color: #666;">
                                                <?php echo htmlspecialchars(substr($college['description'], 0, 80)); ?>
                                                <?php echo strlen($college['description']) > 80 ? '...' : ''; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($college['dean_name']): ?>
                                            <div style="font-weight: 600; color: #2c3e50;">
                                                <?php echo htmlspecialchars($college['dean_name']); ?>
                                            </div>
                                            <div style="font-size: 12px; color: #666;">
                                                <?php echo htmlspecialchars($college['dean_email']); ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge badge-warning">No Dean Assigned</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;">
                                            <div>🎓 <?php echo $college['course_count']; ?> Courses</div>
                                            <div>🏢 <?php echo $college['dept_count']; ?> Departments</div>
                                            <div>👥 <?php echo $college['student_count']; ?> Students</div>
                                        </div>
                                    </td>
                                    <td>
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="id" value="<?php echo $college['id']; ?>">
                                            <input type="hidden" name="current_status" value="<?php echo $college['is_active']; ?>">
                                            <button type="submit" class="badge <?php echo $college['is_active'] ? 'badge-success' : 'badge-danger'; ?>" 
                                                    style="border: none; cursor: pointer;"
                                                    onclick="return confirm('Toggle college status?');">
                                                <?php echo $college['is_active'] ? '✓ Active' : '✗ Inactive'; ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-info btn-sm" onclick='viewDetails(<?php echo json_encode($college); ?>)' title="View Details">
                                                👁️ View
                                            </button>
                                            <button class="btn btn-warning btn-sm" onclick='openEditModal(<?php echo json_encode($college); ?>)' title="Edit">
                                                ✏️ Edit
                                            </button>
                                            <form method="POST" style="display: inline;" onsubmit="return confirm('Are you sure? This will delete all associated data.');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $college['id']; ?>">
                                                <button type="submit" class="btn btn-danger btn-sm" 
                                                    <?php echo ($college['course_count'] > 0 || $college['dept_count'] > 0 || $college['student_count'] > 0) ? 
                                                    'disabled title="Cannot delete: has associated data"' : ''; ?>>
                                                    🗑️ Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🏛️</div>
                    <h3>No Colleges Found</h3>
                    <p>Click "Add New College" to create your first college</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add College Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Add New College</span>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label">College Code * <small>(e.g., CCS, COE, CBA)</small></label>
                        <input type="text" name="college_code" class="form-control" placeholder="Enter college code" 
                               required maxlength="20" style="text-transform: uppercase;">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">College Name *</label>
                        <input type="text" name="college_name" class="form-control" 
                               placeholder="e.g., College of Computer Studies" required maxlength="100">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3" 
                                  placeholder="Brief description of the college"></textarea>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Assign Dean (Optional)</label>
                        <select name="dean_id" class="form-control">
                            <option value="">-- No Dean Assigned --</option>
                            <?php foreach ($deans as $dean): ?>
                                <option value="<?php echo $dean['id']; ?>"
                                    <?php echo $dean['college_id'] ? 'disabled style="color: #999;"' : ''; ?>>
                                    <?php echo htmlspecialchars($dean['name']); ?>
                                    <?php echo $dean['college_id'] ? ' (Already Assigned)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small style="color: #666;">Only unassigned deans are available</small>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" value="1" checked>
                            <span>Active College</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Add College</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit College Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Edit College</span>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label">College Code *</label>
                        <input type="text" name="college_code" id="edit_college_code" class="form-control" 
                               required maxlength="20" style="text-transform: uppercase;">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">College Name *</label>
                        <input type="text" name="college_name" id="edit_college_name" class="form-control" required maxlength="100">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" id="edit_description" class="form-control" rows="3"></textarea>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Assign Dean</label>
                        <select name="dean_id" id="edit_dean_id" class="form-control">
                            <option value="">-- No Dean Assigned --</option>
                            <?php foreach ($deans as $dean): ?>
                                <option value="<?php echo $dean['id']; ?>">
                                    <?php echo htmlspecialchars($dean['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" id="edit_is_active" value="1">
                            <span>Active College</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update College</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- View Details Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">College Details</span>
                <span class="close" onclick="closeViewModal()">&times;</span>
            </div>
            <div class="modal-body">
                <div class="college-card">
                    <div class="college-code" id="view_college_code"></div>
                    <h3 id="view_college_name" style="color: #2c3e50; margin-bottom: 10px;"></h3>
                    <p id="view_description" style="color: #666; margin-bottom: 15px;"></p>
                    
                    <div style="background: white; padding: 15px; border-radius: 8px; margin-bottom: 15px;">
                        <h4 style="color: #2c3e50; margin-bottom: 10px;">Dean Information</h4>
                        <div id="view_dean_info"></div>
                    </div>
                    
                    <div style="background: white; padding: 15px; border-radius: 8px;">
                        <h4 style="color: #2c3e50; margin-bottom: 10px;">Statistics</h4>
                        <div class="college-stats" id="view_stats" style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px;"></div>
                    </div>
                    
                    <div style="margin-top: 15px; padding-top: 15px; border-top: 1px solid #e0e0e0;">
                        <strong>Status:</strong> <span id="view_status"></span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeViewModal()">Close</button>
            </div>
        </div>
    </div>
    
    <script>
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function openEditModal(college) {
            document.getElementById('edit_id').value = college.id;
            document.getElementById('edit_college_code').value = college.college_code;
            document.getElementById('edit_college_name').value = college.college_name;
            document.getElementById('edit_description').value = college.description || '';
            document.getElementById('edit_dean_id').value = college.dean_id || '';
            document.getElementById('edit_is_active').checked = college.is_active == 1;
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function viewDetails(college) {
            document.getElementById('view_college_code').textContent = college.college_code;
            document.getElementById('view_college_name').textContent = college.college_name;
            document.getElementById('view_description').textContent = college.description || 'No description provided';
            
            // Dean information
            const deanInfo = document.getElementById('view_dean_info');
            if (college.dean_name) {
                deanInfo.innerHTML = `
                    <div style="font-weight: 600; color: #2c3e50; margin-bottom: 5px;">
                        👤 ${college.dean_name}
                    </div>
                    <div style="font-size: 14px; color: #666;">
                        📧 ${college.dean_email || 'No email'}
                    </div>
                `;
            } else {
                deanInfo.innerHTML = '<span class="badge badge-warning">No Dean Assigned</span>';
            }
            
            // Statistics
            const stats = document.getElementById('view_stats');
            stats.innerHTML = `
                <div style="text-align: center; background: #f8f9fa; padding: 15px; border-radius: 8px;">
                    <div style="font-size: 28px; font-weight: bold; color: #3498db;">🎓</div>
                    <div style="font-size: 24px; font-weight: bold; color: #2c3e50; margin: 5px 0;">${college.course_count}</div>
                    <div style="font-size: 12px; color: #666;">Courses</div>
                </div>
                <div style="text-align: center; background: #f8f9fa; padding: 15px; border-radius: 8px;">
                    <div style="font-size: 28px; font-weight: bold; color: #f39c12;">🏢</div>
                    <div style="font-size: 24px; font-weight: bold; color: #2c3e50; margin: 5px 0;">${college.dept_count}</div>
                    <div style="font-size: 12px; color: #666;">Departments</div>
                </div>
                <div style="text-align: center; background: #f8f9fa; padding: 15px; border-radius: 8px;">
                    <div style="font-size: 28px; font-weight: bold; color: #27ae60;">👥</div>
                    <div style="font-size: 24px; font-weight: bold; color: #2c3e50; margin: 5px 0;">${college.student_count}</div>
                    <div style="font-size: 12px; color: #666;">Students</div>
                </div>
            `;
            
            // Status
            const status = document.getElementById('view_status');
            if (college.is_active == 1) {
                status.innerHTML = '<span class="badge badge-success">✓ Active</span>';
            } else {
                status.innerHTML = '<span class="badge badge-danger">✗ Inactive</span>';
            }
            
            document.getElementById('viewModal').style.display = 'block';
        }
        
        function closeViewModal() {
            document.getElementById('viewModal').style.display = 'none';
        }
        
        // Search functionality
        function searchTable() {
            const input = document.getElementById('searchInput');
            const filter = input.value.toLowerCase();
            const table = document.getElementById('collegesTable');
            const rows = table.getElementsByTagName('tr');
            
            for (let i = 1; i < rows.length; i++) {
                const row = rows[i];
                const cells = row.getElementsByTagName('td');
                let found = false;
                
                for (let j = 0; j < 2; j++) { // Search in first 2 columns (code and name)
                    if (cells[j]) {
                        const cellText = cells[j].textContent || cells[j].innerText;
                        if (cellText.toLowerCase().indexOf(filter) > -1) {
                            found = true;
                            break;
                        }
                    }
                }
                
                row.style.display = found ? '' : 'none';
            }
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            const viewModal = document.getElementById('viewModal');
            
            if (event.target == addModal) {
                closeAddModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
            if (event.target == viewModal) {
                closeViewModal();
            }
        }
        
        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                alert.style.transition = 'opacity 0.5s';
                alert.style.opacity = '0';
                setTimeout(() => alert.remove(), 500);
            });
        }, 5000);
        
        // Auto uppercase college code input
        document.addEventListener('DOMContentLoaded', function() {
            const codeInputs = document.querySelectorAll('input[name="college_code"]');
            codeInputs.forEach(input => {
                input.addEventListener('input', function() {
                    this.value = this.value.toUpperCase();
                });
            });
        });
    </script>
</body>
</html>