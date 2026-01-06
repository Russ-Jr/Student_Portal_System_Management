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
        $yearName = $conn->real_escape_string($_POST['year_name']);
        $semester = $conn->real_escape_string($_POST['semester']);
        $startDate = $conn->real_escape_string($_POST['start_date']);
        $endDate = $conn->real_escape_string($_POST['end_date']);
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // If setting as active, deactivate all other school years
        if ($isActive) {
            $conn->query("UPDATE school_years SET is_active = 0");
        }
        
        $insertQuery = "INSERT INTO school_years (year_name, semester, start_date, end_date, is_active) 
                        VALUES ('$yearName', '$semester', '$startDate', '$endDate', $isActive)";
        
        if ($conn->query($insertQuery)) {
            logAction('Created School Year', 'school_years', $conn->insert_id, null, json_encode([
                'year_name' => $yearName,
                'semester' => $semester
            ]));
            $message = "School year added successfully!";
            $messageType = "success";
        } else {
            $message = "Error adding school year: " . $conn->error;
            $messageType = "danger";
        }
    }
    
    elseif ($action === 'edit') {
        $id = intval($_POST['id']);
        $yearName = $conn->real_escape_string($_POST['year_name']);
        $semester = $conn->real_escape_string($_POST['semester']);
        $startDate = $conn->real_escape_string($_POST['start_date']);
        $endDate = $conn->real_escape_string($_POST['end_date']);
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // If setting as active, deactivate all other school years
        if ($isActive) {
            $conn->query("UPDATE school_years SET is_active = 0 WHERE id != $id");
        }
        
        $updateQuery = "UPDATE school_years 
                        SET year_name = '$yearName', 
                            semester = '$semester', 
                            start_date = '$startDate', 
                            end_date = '$endDate', 
                            is_active = $isActive 
                        WHERE id = $id";
        
        if ($conn->query($updateQuery)) {
            logAction('Updated School Year', 'school_years', $id, null, json_encode([
                'year_name' => $yearName,
                'semester' => $semester
            ]));
            $message = "School year updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating school year: " . $conn->error;
            $messageType = "danger";
        }
    }
    
    elseif ($action === 'delete') {
        $id = intval($_POST['id']);
        
        // Check if school year has associated data
        $checkQuery = "SELECT 
            (SELECT COUNT(*) FROM class_sections WHERE school_year_id = $id) as class_count,
            (SELECT COUNT(*) FROM course_sections WHERE school_year_id = $id) as section_count
        ";
        $checkResult = $conn->query($checkQuery);
        $check = $checkResult->fetch_assoc();
        
        if ($check['class_count'] > 0 || $check['section_count'] > 0) {
            $message = "Cannot delete school year with associated classes or sections. Please remove all dependencies first.";
            $messageType = "danger";
        } else {
            $deleteQuery = "DELETE FROM school_years WHERE id = $id";
            if ($conn->query($deleteQuery)) {
                logAction('Deleted School Year', 'school_years', $id);
                $message = "School year deleted successfully!";
                $messageType = "success";
            } else {
                $message = "Error deleting school year: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'set_active') {
        $id = intval($_POST['id']);
        
        // Deactivate all school years first
        $conn->query("UPDATE school_years SET is_active = 0");
        
        // Activate selected school year
        $updateQuery = "UPDATE school_years SET is_active = 1 WHERE id = $id";
        
        if ($conn->query($updateQuery)) {
            logAction('Set Active School Year', 'school_years', $id);
            $message = "Active school year updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating active school year: " . $conn->error;
            $messageType = "danger";
        }
    }
}

// Get all school years with statistics
$schoolYearsQuery = "
    SELECT 
        sy.*,
        COUNT(DISTINCT cs.id) as class_count,
        COUNT(DISTINCT css.id) as section_count,
        COUNT(DISTINCT e.id) as enrollment_count
    FROM school_years sy
    LEFT JOIN class_sections cs ON sy.id = cs.school_year_id AND cs.is_active = 1
    LEFT JOIN course_sections css ON sy.id = css.school_year_id AND css.is_active = 1
    LEFT JOIN enrollments e ON cs.id = e.class_section_id AND e.is_approved = 1
    GROUP BY sy.id
    ORDER BY sy.start_date DESC, sy.id DESC
";
$schoolYearsResult = $conn->query($schoolYearsQuery);

// Get active school year for highlight
$activeSchoolYear = getActiveSchoolYear();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage School Years - <?php echo SITE_NAME; ?></title>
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
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background-color: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background-color: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        .alert-info { background-color: #d1ecf1; border-left: 4px solid #17a2b8; color: #0c5460; }
        
        .card { background: white; border-radius: 10px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .card-header { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        
        .form-group { margin-bottom: 20px; }
        .form-label { display: block; font-weight: 600; margin-bottom: 8px; color: #2c3e50; }
        .form-control { width: 100%; padding: 10px 15px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; transition: border-color 0.3s; }
        .form-control:focus { outline: none; border-color: #3498db; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-check { display: flex; align-items: center; gap: 8px; }
        .form-check input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #e0e0e0; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 5px 12px; border-radius: 15px; font-size: 12px; font-weight: 600; display: inline-block; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-secondary { background-color: #e9ecef; color: #495057; }
        .badge-primary { background-color: #cfe2ff; color: #084298; }
        .badge-info { background-color: #cff4fc; color: #055160; }
        
        .action-buttons { display: flex; gap: 8px; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: white; margin: 50px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 600px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); animation: slideDown 0.3s; }
        @keyframes slideDown { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-header { padding: 20px 25px; background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; }
        .modal-title { font-size: 20px; font-weight: 600; }
        .close { color: white; font-size: 28px; font-weight: bold; cursor: pointer; transition: color 0.3s; }
        .close:hover { color: #ddd; }
        .modal-body { padding: 25px; }
        .modal-footer { padding: 20px 25px; background-color: #f8f9fa; border-radius: 0 0 10px 10px; display: flex; justify-content: flex-end; gap: 10px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; margin-top: 10px; }
        .stat-item { background: #f8f9fa; padding: 12px; border-radius: 8px; text-align: center; }
        .stat-value { font-size: 24px; font-weight: bold; color: #2c3e50; }
        .stat-label { font-size: 12px; color: #666; margin-top: 5px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .active-indicator { display: inline-flex; align-items: center; gap: 5px; padding: 6px 12px; background: #d4edda; color: #155724; border-radius: 15px; font-size: 12px; font-weight: 600; }
        .active-indicator::before { content: '●'; color: #28a745; font-size: 16px; }
        
        @media (max-width: 768px) {
            .form-row { grid-template-columns: 1fr; }
            .page-header { flex-direction: column; gap: 15px; align-items: flex-start; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Manage School Years</h1>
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
                <div class="page-title">📅 School Years Management</div>
                <p style="color: #666; margin-top: 5px;">Manage academic calendar and school year configurations</p>
            </div>
            <button class="btn btn-primary" onclick="openAddModal()">
                + Add New School Year
            </button>
        </div>
        
        <?php if ($activeSchoolYear): ?>
            <div class="alert alert-info">
                <strong>ℹ️ Current Active School Year:</strong> 
                <?php echo htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']); ?>
                (<?php echo date('M d, Y', strtotime($activeSchoolYear['start_date'])); ?> - 
                <?php echo date('M d, Y', strtotime($activeSchoolYear['end_date'])); ?>)
            </div>
        <?php else: ?>
            <div class="alert alert-danger">
                <strong>⚠️ Warning:</strong> No active school year is set. Please set an active school year for the system to function properly.
            </div>
        <?php endif; ?>
        
        <div class="card">
            <div class="card-header">School Years List</div>
            
            <?php if ($schoolYearsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>School Year</th>
                                <th>Semester</th>
                                <th>Period</th>
                                <th>Status</th>
                                <th>Statistics</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($year = $schoolYearsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><?php echo $year['id']; ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($year['year_name']); ?></strong>
                                        <?php if ($year['is_active']): ?>
                                            <div class="active-indicator">Active</div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($year['semester']); ?></td>
                                    <td>
                                        <div style="font-size: 13px;">
                                            <?php echo date('M d, Y', strtotime($year['start_date'])); ?>
                                            <br>to<br>
                                            <?php echo date('M d, Y', strtotime($year['end_date'])); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($year['is_active']): ?>
                                            <span class="badge badge-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge badge-secondary">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;">
                                            <div>📚 <?php echo $year['section_count']; ?> Sections</div>
                                            <div>🏫 <?php echo $year['class_count']; ?> Classes</div>
                                            <div>👥 <?php echo $year['enrollment_count']; ?> Enrollments</div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <?php if (!$year['is_active']): ?>
                                                <form method="POST" style="display: inline;" onsubmit="return confirm('Set this as the active school year? This will deactivate all other school years.');">
                                                    <input type="hidden" name="action" value="set_active">
                                                    <input type="hidden" name="id" value="<?php echo $year['id']; ?>">
                                                    <button type="submit" class="btn btn-success btn-sm" title="Set as Active">
                                                        ✓ Activate
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            
                                            <button class="btn btn-warning btn-sm" onclick='openEditModal(<?php echo json_encode($year); ?>)'>
                                                ✏️ Edit
                                            </button>
                                            
                                            <form method="POST" style="display: inline;" onsubmit="return confirm('Are you sure you want to delete this school year? This action cannot be undone.');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $year['id']; ?>">
                                                <button type="submit" class="btn btn-danger btn-sm" 
                                                    <?php echo ($year['class_count'] > 0 || $year['section_count'] > 0) ? 'disabled title="Cannot delete: has associated data"' : ''; ?>>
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
                    <div class="empty-state-icon">📅</div>
                    <h3>No School Years Found</h3>
                    <p>Click "Add New School Year" to create your first school year</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add School Year Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Add New School Year</span>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label">Year Name *</label>
                        <input type="text" name="year_name" class="form-control" placeholder="e.g., 2025-2026" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Semester *</label>
                        <select name="semester" class="form-control" required>
                            <option value="">Select Semester</option>
                            <option value="First Semester">First Semester</option>
                            <option value="Second Semester">Second Semester</option>
                            <option value="Summer">Summer</option>
                        </select>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Start Date *</label>
                            <input type="date" name="start_date" class="form-control" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">End Date *</label>
                            <input type="date" name="end_date" class="form-control" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" value="1">
                            <span>Set as Active School Year</span>
                        </label>
                        <small style="color: #666;">Note: Setting this as active will deactivate all other school years</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Add School Year</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit School Year Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Edit School Year</span>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label">Year Name *</label>
                        <input type="text" name="year_name" id="edit_year_name" class="form-control" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Semester *</label>
                        <select name="semester" id="edit_semester" class="form-control" required>
                            <option value="First Semester">First Semester</option>
                            <option value="Second Semester">Second Semester</option>
                            <option value="Summer">Summer</option>
                        </select>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Start Date *</label>
                            <input type="date" name="start_date" id="edit_start_date" class="form-control" required>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">End Date *</label>
                            <input type="date" name="end_date" id="edit_end_date" class="form-control" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" id="edit_is_active" value="1">
                            <span>Set as Active School Year</span>
                        </label>
                        <small style="color: #666;">Note: Setting this as active will deactivate all other school years</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update School Year</button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function openEditModal(year) {
            document.getElementById('edit_id').value = year.id;
            document.getElementById('edit_year_name').value = year.year_name;
            document.getElementById('edit_semester').value = year.semester;
            document.getElementById('edit_start_date').value = year.start_date;
            document.getElementById('edit_end_date').value = year.end_date;
            document.getElementById('edit_is_active').checked = year.is_active == 1;
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            if (event.target == addModal) {
                closeAddModal();
            }
            if (event.target == editModal) {
                closeEditModal();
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
    </script>
</body>
</html>