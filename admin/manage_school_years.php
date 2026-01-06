<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle school year creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_year'])) {
    $yearName = sanitize($_POST['year_name']);
    $semester = sanitize($_POST['semester']);
    $startDate = sanitize($_POST['start_date']);
    $endDate = sanitize($_POST['end_date']);
    $isActive = isset($_POST['is_active']) ? 1 : 0;
    
    if (empty($yearName) || empty($semester) || empty($startDate) || empty($endDate)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $insertQuery = "INSERT INTO school_years (year_name, semester, start_date, end_date, is_active)
            VALUES ('" . $db->escape($yearName) . "', '" . $db->escape($semester) . "', 
                    '" . $db->escape($startDate) . "', '" . $db->escape($endDate) . "', '$isActive')";
        
        if ($db->query($insertQuery)) {
            $message = 'School year created successfully!';
            $messageType = 'success';
            logAction('Created School Year', 'school_years', $db->getLastInsertId());
        } else {
            $message = 'Error creating school year.';
            $messageType = 'error';
        }
    }
}

// Handle school year update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_year'])) {
    $yearId = intval($_POST['year_id']);
    $yearName = sanitize($_POST['year_name']);
    $semester = sanitize($_POST['semester']);
    $startDate = sanitize($_POST['start_date']);
    $endDate = sanitize($_POST['end_date']);
    $isActive = isset($_POST['is_active']) ? 1 : 0;
    
    $updateQuery = "UPDATE school_years SET 
        year_name = '" . $db->escape($yearName) . "',
        semester = '" . $db->escape($semester) . "',
        start_date = '" . $db->escape($startDate) . "',
        end_date = '" . $db->escape($endDate) . "',
        is_active = '$isActive'
        WHERE id = '$yearId'";
    
    if ($db->query($updateQuery)) {
        $message = 'School year updated successfully!';
        $messageType = 'success';
        logAction('Updated School Year', 'school_years', $yearId);
    } else {
        $message = 'Error updating school year.';
        $messageType = 'error';
    }
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM school_years WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        $message = 'School year deleted successfully!';
        $messageType = 'success';
        logAction('Deleted School Year', 'school_years', $deleteId);
    }
    header('Location: manage_school_years.php');
    exit();
}

// Get all school years
$yearsQuery = "SELECT * FROM school_years ORDER BY start_date DESC";
$yearsResult = $db->query($yearsQuery);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage School Years - <?php echo SITE_NAME; ?></title>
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
        
        .btn-primary { background-color: #0D6EFD; color: white; }  
        .btn-primary:hover { background-color: #0051cbff; }
        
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
        
        .year-grid {
            display: grid;
            gap: 20px;
        }
        
        .year-card {
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            padding: 20px;
            transition: all 0.3s;
        }
        
        .year-card:hover {
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            border-color: #e74c3c;
        }
        
        .year-card.inactive {
            opacity: 0.6;
            background-color: #f8f9fa;
        }
        
        .year-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 15px;
            padding-bottom: 15px;
            border-bottom: 2px solid #f0f0f0;
        }
        
        .year-title {
            font-size: 20px;
            font-weight: 600;
            color: #e74c3c;
        }
        
        .year-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 15px;
        }
        
        .info-item strong {
            color: #666;
            display: block;
            font-size: 12px;
            margin-bottom: 5px;
        }
        
        .year-actions {
            display: flex;
            gap: 5px;
        }
        
        .badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
        }
        
        .badge-active {
            background-color: #d4edda;
            color: #155724;
        }
        
        .badge-inactive {
            background-color: #f8d7da;
            color: #721c24;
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
        }
        
        .modal-content {
            background-color: white;
            margin: 5% auto;
            padding: 30px;
            border-radius: 10px;
            width: 90%;
            max-width: 600px;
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
        
        .form-group {
            margin-bottom: 15px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }
        
        .form-group input,
        .form-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        
        .form-group input:focus,
        .form-group select:focus {
            outline: none;
            border-color: #e74c3c;
        }
        
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .checkbox-group input[type="checkbox"] {
            width: auto;
        }
        
        .required {
            color: #e74c3c;
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>📅 Manage School Years</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">School Year Management</h1>
                <p style="color: #666;">Create and manage academic periods</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                ➕ Add New School Year
            </button>
        </div>
        
        <div class="section">
            <h3 style="margin-bottom: 15px;">All School Years (<?php echo $yearsResult->num_rows; ?>)</h3>
            
            <?php if ($yearsResult->num_rows > 0): ?>
                <div class="year-grid">
                    <?php while ($year = $yearsResult->fetch_assoc()): ?>
                        <div class="year-card <?php echo $year['is_active'] ? '' : 'inactive'; ?>">
                            <div class="year-header">
                                <div>
                                    <div class="year-title"><?php echo $year['year_name']; ?></div>
                                    <div style="color: #666; font-size: 16px; margin-top: 5px;"><?php echo $year['semester']; ?></div>
                                </div>
                                <span class="badge badge-<?php echo $year['is_active'] ? 'active' : 'inactive'; ?>">
                                    <?php echo $year['is_active'] ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>
                            
                            <div class="year-info">
                                <div class="info-item">
                                    <strong>START DATE</strong>
                                    <?php echo formatDate($year['start_date'], 'F d, Y'); ?>
                                </div>
                                <div class="info-item">
                                    <strong>END DATE</strong>
                                    <?php echo formatDate($year['end_date'], 'F d, Y'); ?>
                                </div>
                                <div class="info-item">
                                    <strong>DURATION</strong>
                                    <?php 
                                    $start = new DateTime($year['start_date']);
                                    $end = new DateTime($year['end_date']);
                                    $diff = $start->diff($end);
                                    echo $diff->days . ' days';
                                    ?>
                                </div>
                            </div>
                            
                            <div class="year-actions">
                                <button class="btn btn-success btn-sm" 
                                        onclick='openEditModal(<?php echo json_encode($year); ?>)'>
                                    Edit
                                </button>
                                <a href="?delete=<?php echo $year['id']; ?>" 
                                   class="btn btn-danger btn-sm"
                                   onclick="return confirm('Are you sure you want to delete this school year? This will affect related data!')">
                                    Delete
                                </a>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 40px;">No school years found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create School Year Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Create New School Year</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-group">
                    <label>Year Name <span class="required">*</span></label>
                    <input type="text" name="year_name" required placeholder="e.g., 2024-2025">
                </div>
                
                <div class="form-group">
                    <label>Semester <span class="required">*</span></label>
                    <select name="semester" required>
                        <option value="">Select Semester</option>
                        <option value="First Semester">First Semester</option>
                        <option value="Second Semester">Second Semester</option>
                        <option value="Summer">Summer</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Start Date <span class="required">*</span></label>
                    <input type="date" name="start_date" required>
                </div>
                
                <div class="form-group">
                    <label>End Date <span class="required">*</span></label>
                    <input type="date" name="end_date" required>
                </div>
                
                <div class="form-group">
                    <div class="checkbox-group">
                        <input type="checkbox" name="is_active" id="create_is_active" checked>
                        <label for="create_is_active" style="margin: 0;">Set as Active</label>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_year" class="btn btn-success">Create School Year</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit School Year Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit School Year</h2>
                <span class="close-btn" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="year_id" id="edit_year_id">
                
                <div class="form-group">
                    <label>Year Name <span class="required">*</span></label>
                    <input type="text" name="year_name" id="edit_year_name" required>
                </div>
                
                <div class="form-group">
                    <label>Semester <span class="required">*</span></label>
                    <select name="semester" id="edit_semester" required>
                        <option value="">Select Semester</option>
                        <option value="First Semester">First Semester</option>
                        <option value="Second Semester">Second Semester</option>
                        <option value="Summer">Summer</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Start Date <span class="required">*</span></label>
                    <input type="date" name="start_date" id="edit_start_date" required>
                </div>
                
                <div class="form-group">
                    <label>End Date <span class="required">*</span></label>
                    <input type="date" name="end_date" id="edit_end_date" required>
                </div>
                
                <div class="form-group">
                    <div class="checkbox-group">
                        <input type="checkbox" name="is_active" id="edit_is_active">
                        <label for="edit_is_active" style="margin: 0;">Set as Active</label>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_year" class="btn btn-success">Update School Year</button>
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
        }
        
        function openEditModal(year) {
            document.getElementById('edit_year_id').value = year.id;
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