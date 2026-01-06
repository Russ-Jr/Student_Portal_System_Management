<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin', 'dean']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle college creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_college'])) {
    $collegeCode = sanitize($_POST['college_code']);
    $collegeName = sanitize($_POST['college_name']);
    $description = sanitize($_POST['description']);
    $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : null;
    
    if (empty($collegeCode) || empty($collegeName)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $checkQuery = "SELECT id FROM colleges WHERE college_code = '" . $db->escape($collegeCode) . "'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'College code already exists.';
            $messageType = 'error';
        } else {
            $insertQuery = "INSERT INTO colleges (college_code, college_name, description, dean_id) 
                           VALUES (
                               '" . $db->escape($collegeCode) . "',
                               '" . $db->escape($collegeName) . "',
                               " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
                               " . ($deanId ? $deanId : "NULL") . "
                           )";
            
            if ($db->query($insertQuery)) {
                $message = 'College created successfully!';
                $messageType = 'success';
                logAction('Created College', 'colleges', $db->getLastInsertId());
            } else {
                $message = 'Error creating college: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle college update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_college'])) {
    $collegeId = intval($_POST['college_id']);
    $collegeCode = sanitize($_POST['college_code']);
    $collegeName = sanitize($_POST['college_name']);
    $description = sanitize($_POST['description']);
    $deanId = !empty($_POST['dean_id']) ? intval($_POST['dean_id']) : null;
    
    $updateQuery = "UPDATE colleges SET 
        college_code = '" . $db->escape($collegeCode) . "',
        college_name = '" . $db->escape($collegeName) . "',
        description = " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
        dean_id = " . ($deanId ? $deanId : "NULL") . "
        WHERE id = '$collegeId'";
    
    if ($db->query($updateQuery)) {
        $message = 'College updated successfully!';
        $messageType = 'success';
        logAction('Updated College', 'colleges', $collegeId);
    } else {
        $message = 'Error updating college: ' . $db->getConnection()->error;
        $messageType = 'error';
    }
}

// Handle toggle status
if (isset($_GET['toggle_college'])) {
    $toggleId = intval($_GET['toggle_college']);
    $toggleQuery = "UPDATE colleges SET is_active = NOT is_active WHERE id = '$toggleId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled College Status', 'colleges', $toggleId);
    }
    header('Location: manage_colleges.php');
    exit();
}

// Handle deletion
if (isset($_GET['delete_college'])) {
    $deleteId = intval($_GET['delete_college']);
    $deleteQuery = "DELETE FROM colleges WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted College', 'colleges', $deleteId);
    }
    header('Location: manage_colleges.php');
    exit();
}

// Get all colleges with stats
$collegesQuery = "SELECT c.*,
    CONCAT(dean.first_name, ' ', dean.last_name) as dean_name,
    dean.user_id as dean_code,
    (SELECT COUNT(*) FROM courses WHERE college_id = c.id AND is_active = 1) as course_count,
    (SELECT COUNT(*) FROM users WHERE college_id = c.id AND role = 'student' AND is_active = 1) as student_count
FROM colleges c
LEFT JOIN users dean ON c.dean_id = dean.id
ORDER BY c.college_name";
$collegesResult = $db->query($collegesQuery);

// Get deans for dropdown
$deansQuery = "SELECT id, user_id, first_name, last_name FROM users WHERE role = 'dean' AND is_active = 1 ORDER BY last_name, first_name";
$deansResult = $db->query($deansQuery);
$deans = [];
while ($row = $deansResult->fetch_assoc()) {
    $deans[] = $row;
}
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
        .college-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(400px, 1fr)); gap: 20px; }
        .college-card { border: 2px solid #e0e0e0; border-radius: 10px; padding: 20px; transition: all 0.3s; }
        .college-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.1); border-color: #667eea; }
        .college-card.inactive { opacity: 0.6; background-color: #f8f9fa; }
        .college-header { display: flex; justify-content: space-between; align-items: start; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .college-code { font-size: 24px; font-weight: 700; color: #667eea; }
        .college-name { font-size: 18px; color: #333; font-weight: 600; margin-bottom: 10px; }
        .college-info { font-size: 14px; color: #666; margin-bottom: 8px; }
        .college-info strong { color: #333; display: inline-block; min-width: 100px; }
        .college-actions { display: flex; gap: 5px; margin-top: 15px; flex-wrap: wrap; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-info { background-color: #cce5ff; color: #004085; }
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 700px; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }
        .close-btn:hover { color: #000; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #667eea; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .required { color: #e74c3c; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Colleges</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">College Management</h1>
                <p style="color: #666;">Manage organizational hierarchy and leadership</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>

            <div class="section">
                <button class="btn btn-primary" onclick="openCreateCollegeModal()">Add New College</button>
            </div>
            
            <div class="section">
                <h3 style="margin-bottom: 15px;">All Colleges (<?php echo $collegesResult->num_rows; ?>)</h3>
                
                <?php if ($collegesResult->num_rows > 0): ?>
                    <div class="college-grid">
                        <?php while ($college = $collegesResult->fetch_assoc()): ?>
                            <div class="college-card <?php echo $college['is_active'] ? '' : 'inactive'; ?>">
                                <div class="college-header">
                                    <div class="college-code"><?php echo $college['college_code']; ?></div>
                                    <span class="badge badge-<?php echo $college['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $college['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </div>
                                <div class="college-name"><?php echo $college['college_name']; ?></div>
                                <?php if ($college['dean_name']): ?>
                                    <div class="college-info">
                                        <strong>Dean:</strong> <?php echo $college['dean_name']; ?> (<?php echo $college['dean_code']; ?>)
                                    </div>
                                <?php endif; ?>
                                <div class="college-info">
                                    <strong>Courses:</strong> <span class="badge badge-info"><?php echo $college['course_count']; ?></span>
                                </div>
                                <div class="college-info">
                                    <strong>Students:</strong> <span class="badge badge-info"><?php echo $college['student_count']; ?></span>
                                </div>
                                <?php if ($college['description']): ?>
                                    <div class="college-info" style="margin-top: 10px; padding-top: 10px; border-top: 1px dashed #e0e0e0;">
                                        <em><?php echo nl2br(htmlspecialchars($college['description'])); ?></em>
                                    </div>
                                <?php endif; ?>
                                <div class="college-actions">
                                    <button class="btn btn-success btn-sm" onclick='openEditCollegeModal(<?php echo json_encode($college); ?>)'>Edit</button>
                                    <a href="?toggle_college=<?php echo $college['id']; ?>" class="btn btn-warning btn-sm" onclick="return confirm('Change status?')">
                                        <?php echo $college['is_active'] ? 'Deactivate' : 'Activate'; ?>
                                    </a>
                                    <a href="?delete_college=<?php echo $college['id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete this college? This affects related data!')">
                                        Delete
                                    </a>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <p style="text-align: center; color: #999; padding: 40px;">No colleges found. Create your first college!</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Create College Modal -->
    <div id="createCollegeModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Create New College</h2>
                <span class="close-btn" onclick="closeCreateCollegeModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-group">
                    <label>College Code <span class="required">*</span></label>
                    <input type="text" name="college_code" required placeholder="e.g., CCS, COE">
                </div>
                <div class="form-group">
                    <label>College Name <span class="required">*</span></label>
                    <input type="text" name="college_name" required placeholder="e.g., College of Computer Studies">
                </div>
                <div class="form-group">
                    <label>Dean</label>
                    <select name="dean_id">
                        <option value="">Select Dean (Optional)</option>
                        <?php foreach ($deans as $dean): ?>
                            <option value="<?php echo $dean['id']; ?>"><?php echo $dean['last_name']; ?>, <?php echo $dean['first_name']; ?> (<?php echo $dean['user_id']; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" placeholder="College description..."></textarea>
                </div>
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_college" class="btn btn-success">Create College</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateCollegeModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit College Modal -->
    <div id="editCollegeModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit College</h2>
                <span class="close-btn" onclick="closeEditCollegeModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="college_id" id="edit_college_id">
                <div class="form-group">
                    <label>College Code <span class="required">*</span></label>
                    <input type="text" name="college_code" id="edit_college_code" required>
                </div>
                <div class="form-group">
                    <label>College Name <span class="required">*</span></label>
                    <input type="text" name="college_name" id="edit_college_name" required>
                </div>
                <div class="form-group">
                    <label>Dean</label>
                    <select name="dean_id" id="edit_dean_id">
                        <option value="">Select Dean (Optional)</option>
                        <?php foreach ($deans as $dean): ?>
                            <option value="<?php echo $dean['id']; ?>"><?php echo $dean['last_name']; ?>, <?php echo $dean['first_name']; ?> (<?php echo $dean['user_id']; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" id="edit_description"></textarea>
                </div>
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_college" class="btn btn-success">Update College</button>
                    <button type="button" class="btn btn-warning" onclick="closeEditCollegeModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <script>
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
