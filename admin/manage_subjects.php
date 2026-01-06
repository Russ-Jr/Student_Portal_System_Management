<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle subject creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_subject'])) {
    $subjectCode = sanitize($_POST['subject_code']);
    $subjectName = sanitize($_POST['subject_name']);
    $description = sanitize($_POST['description']);
    $units = intval($_POST['units']);
    $subjectType = sanitize($_POST['subject_type']);
    $lectureHours = !empty($_POST['lecture_hours']) ? intval($_POST['lecture_hours']) : 3;
    $labHours = !empty($_POST['lab_hours']) ? intval($_POST['lab_hours']) : 0;
    
    if (empty($subjectCode) || empty($subjectName)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $checkQuery = "SELECT id FROM subjects WHERE subject_code = '" . $db->escape($subjectCode) . "'";
        $checkResult = $db->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = 'Subject code already exists.';
            $messageType = 'error';
        } else {
            $insertQuery = "INSERT INTO subjects (
                subject_code, subject_name, description, units, 
                subject_type, lecture_hours, lab_hours
            ) VALUES (
                '" . $db->escape($subjectCode) . "',
                '" . $db->escape($subjectName) . "',
                " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
                '$units',
                '" . $db->escape($subjectType) . "',
                '$lectureHours',
                '$labHours'
            )";
            
            if ($db->query($insertQuery)) {
                $subjectId = $db->getLastInsertId();
                
                // Handle prerequisites
                if (!empty($_POST['prerequisites'])) {
                    foreach ($_POST['prerequisites'] as $prereqId) {
                        $prereqId = intval($prereqId);
                        $prereqQuery = "INSERT INTO subject_prerequisites (subject_id, prerequisite_subject_id) 
                                       VALUES ('$subjectId', '$prereqId')";
                        $db->query($prereqQuery);
                    }
                }
                
                $message = 'Subject created successfully!';
                $messageType = 'success';
                logAction('Created Subject', 'subjects', $subjectId, null, ['subject_code' => $subjectCode]);
            } else {
                $message = 'Error creating subject: ' . $db->getConnection()->error;
                $messageType = 'error';
            }
        }
    }
}

// Handle subject update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_subject'])) {
    $subjectId = intval($_POST['subject_id']);
    $subjectCode = sanitize($_POST['subject_code']);
    $subjectName = sanitize($_POST['subject_name']);
    $description = sanitize($_POST['description']);
    $units = intval($_POST['units']);
    $subjectType = sanitize($_POST['subject_type']);
    $lectureHours = !empty($_POST['lecture_hours']) ? intval($_POST['lecture_hours']) : 3;
    $labHours = !empty($_POST['lab_hours']) ? intval($_POST['lab_hours']) : 0;
    
    if (empty($subjectCode) || empty($subjectName)) {
        $message = 'Please fill in all required fields.';
        $messageType = 'error';
    } else {
        $updateQuery = "UPDATE subjects SET 
            subject_code = '" . $db->escape($subjectCode) . "',
            subject_name = '" . $db->escape($subjectName) . "',
            description = " . (!empty($description) ? "'" . $db->escape($description) . "'" : "NULL") . ",
            units = '$units',
            subject_type = '" . $db->escape($subjectType) . "',
            lecture_hours = '$lectureHours',
            lab_hours = '$labHours'
            WHERE id = '$subjectId'";
        
        if ($db->query($updateQuery)) {
            // Update prerequisites - delete old ones and insert new ones
            $deletePrereqQuery = "DELETE FROM subject_prerequisites WHERE subject_id = '$subjectId'";
            $db->query($deletePrereqQuery);
            
            if (!empty($_POST['prerequisites'])) {
                foreach ($_POST['prerequisites'] as $prereqId) {
                    $prereqId = intval($prereqId);
                    if ($prereqId != $subjectId) { // Prevent self-reference
                        $prereqQuery = "INSERT INTO subject_prerequisites (subject_id, prerequisite_subject_id) 
                                       VALUES ('$subjectId', '$prereqId')";
                        $db->query($prereqQuery);
                    }
                }
            }
            
            $message = 'Subject updated successfully!';
            $messageType = 'success';
            logAction('Updated Subject', 'subjects', $subjectId);
        } else {
            $message = 'Error updating subject: ' . $db->getConnection()->error;
            $messageType = 'error';
        }
    }
}

// Handle toggle status
if (isset($_GET['toggle_status'])) {
    $toggleId = intval($_GET['toggle_status']);
    $toggleQuery = "UPDATE subjects SET is_active = NOT is_active WHERE id = '$toggleId'";
    if ($db->query($toggleQuery)) {
        logAction('Toggled Subject Status', 'subjects', $toggleId);
    }
    header('Location: manage_subjects.php');
    exit();
}

// Handle deletion
if (isset($_GET['delete'])) {
    $deleteId = intval($_GET['delete']);
    $deleteQuery = "DELETE FROM subjects WHERE id = '$deleteId'";
    if ($db->query($deleteQuery)) {
        logAction('Deleted Subject', 'subjects', $deleteId);
    }
    header('Location: manage_subjects.php');
    exit();
}

// Get filter parameters
$typeFilter = isset($_GET['type']) ? sanitize($_GET['type']) : '';
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

$whereClause = "WHERE 1=1";
$validTypes = ['major', 'minor', 'elective', 'general_education', 'nstp', 'pe'];
if ($typeFilter && in_array($typeFilter, $validTypes)) {
    $whereClause .= " AND s.subject_type = '" . $db->escape($typeFilter) . "'";
}
if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (s.subject_code LIKE '%$searchEscaped%' OR s.subject_name LIKE '%$searchEscaped%')";
}

$subjectsQuery = "SELECT s.*,
    GROUP_CONCAT(DISTINCT sp.prerequisite_subject_id) as prerequisite_ids
FROM subjects s
LEFT JOIN subject_prerequisites sp ON s.id = sp.subject_id
$whereClause
GROUP BY s.id
ORDER BY s.subject_type, s.subject_code";

$subjectsResult = $db->query($subjectsQuery);

// Get all subjects for prerequisite dropdown
$allSubjectsQuery = "SELECT id, subject_code, subject_name FROM subjects WHERE is_active = 1 ORDER BY subject_code";
$allSubjectsResult = $db->query($allSubjectsQuery);
$allSubjects = [];
while ($row = $allSubjectsResult->fetch_assoc()) {
    $allSubjects[] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Subjects - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }        
        .navbar { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }        
        .navbar h1 { font-size: 20px; }        
        .navbar-left { display:flex;  align-items:center;  gap:10px; }
        .navbar-right a { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }        
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }        
        .container {  margin: 30px; }        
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
        .filter-section { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; align-items: end; }        
        .filter-group { flex: 1; min-width: 200px; }        
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: 14px; }        
        .filter-group input,
        .filter-group select { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .table-container { overflow-x: auto; }        
        .table { width: 100%; border-collapse: collapse; min-width: 1000px; }        
        .table thead { background-color: #f8f9fa; }        
        .table th { padding: 12px; text-align: left; font-weight: 600; color: #555; font-size: 14px; border-bottom: 2px solid #dee2e6; }        
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }        
        .table tbody tr:hover { background-color: #f8f9ff; }        
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }        
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-major { background-color: #667eea; color: white; }
        .badge-minor { background-color: #95a5a6; color: white; }
        .badge-elective { background-color: #3498db; color: white; }
        .badge-general_education { background-color: #e67e22; color: white; }
        .badge-nstp { background-color: #27ae60; color: white; }
        .badge-pe { background-color: #f39c12; color: white; }
        .action-buttons { display: flex; gap: 5px; flex-wrap: wrap; }        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }        
        .modal-content { background-color: white; margin: 30px auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 750px; }        
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }        
        .close-btn { font-size: 28px; font-weight: bold; color: #aaa; cursor: pointer; }        
        .close-btn:hover { color: #000; }        
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }        
        .form-group { margin-bottom: 15px; }        
        .form-group.full-width { grid-column: 1 / -1; }        
        .form-group label { display: block; margin-bottom: 5px; color: #333; font-weight: 500; font-size: 14px; }        
        .form-group input,
        .form-group select,
        .form-group textarea { width: 100%; padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus { outline: none; border-color: #667eea; }        
        .form-group textarea { resize: vertical; min-height: 80px; }        
        .required { color: #e74c3c; }        
        .prerequisite-list { border: 2px solid #e0e0e0; border-radius: 5px; padding: 10px; max-height: 200px; overflow-y: auto; }        
        .prerequisite-item { display: flex; align-items: center; gap: 10px; padding: 5px; }        
        .prerequisite-item input[type="checkbox"] { width: auto; }        
        .info-badge { background-color: #e7f3ff; border-left: 4px solid #2196F3; padding: 12px; margin: 15px 0; border-radius: 5px; font-size: 13px; color: #0c5460; }    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Manage Subjects (Enhanced)</h1>
        </div> 
        <div class="navbar-right">
            <a href="dashboard.php">Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Subject Management</h1>
                <p style="color: #666;">Create and manage subjects with types, hours, and prerequisites</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <button class="btn btn-primary" onclick="openCreateModal()">
                Add New Subject
            </button>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Filter by Type:</label>
                        <select name="type" onchange="this.form.submit()">
                            <option value="">All Types</option>
                            <option value="major" <?php echo $typeFilter === 'major' ? 'selected' : ''; ?>>Major</option>
                            <option value="minor" <?php echo $typeFilter === 'minor' ? 'selected' : ''; ?>>Minor</option>
                            <option value="elective" <?php echo $typeFilter === 'elective' ? 'selected' : ''; ?>>Elective</option>
                            <option value="general_education" <?php echo $typeFilter === 'general_education' ? 'selected' : ''; ?>>General Education</option>
                            <option value="nstp" <?php echo $typeFilter === 'nstp' ? 'selected' : ''; ?>>NSTP</option>
                            <option value="pe" <?php echo $typeFilter === 'pe' ? 'selected' : ''; ?>>PE</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="Subject code or name" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Search</button>
                        <a href="manage_subjects.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- Subjects Table -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">All Subjects (<?php echo $subjectsResult->num_rows; ?>)</h3>
            
            <?php if ($subjectsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Subject Name</th>
                                <th>Type</th>
                                <th>Units</th>
                                <th>Hours (L/Lab)</th>
                                <th>Prerequisites</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($subject = $subjectsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo $subject['subject_code']; ?></strong></td>
                                    <td><?php echo $subject['subject_name']; ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $subject['subject_type']; ?>">
                                            <?php echo strtoupper(str_replace('_', ' ', $subject['subject_type'])); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $subject['units']; ?></td>
                                    <td><?php echo $subject['lecture_hours']; ?> / <?php echo $subject['lab_hours']; ?></td>
                                    <td>
                                        <?php 
                                        if ($subject['prerequisite_ids']) {
                                            $prereqIds = explode(',', $subject['prerequisite_ids']);
                                            $prereqCodes = [];
                                            foreach ($prereqIds as $pid) {
                                                $pQuery = "SELECT subject_code FROM subjects WHERE id = " . intval($pid);
                                                $pResult = $db->query($pQuery);
                                                if ($pResult && $pRow = $pResult->fetch_assoc()) {
                                                    $prereqCodes[] = $pRow['subject_code'];
                                                }
                                            }
                                            echo implode(', ', $prereqCodes);
                                        } else {
                                            echo '-';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $subject['is_active'] ? 'active' : 'inactive'; ?>">
                                            <?php echo $subject['is_active'] ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-success btn-sm" 
                                                    onclick='openEditModal(<?php echo json_encode($subject); ?>)'>
                                                Edit
                                            </button>
                                            <a href="?toggle_status=<?php echo $subject['id']; ?>" 
                                               class="btn btn-warning btn-sm"
                                               onclick="return confirm('Change subject status?')">
                                                <?php echo $subject['is_active'] ? 'Deactivate' : 'Activate'; ?>
                                            </a>
                                            <a href="?delete=<?php echo $subject['id']; ?>" 
                                               class="btn btn-danger btn-sm"
                                               onclick="return confirm('Delete this subject?')">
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
                <p style="text-align: center; color: #999; padding: 40px;">No subjects found.</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Create Subject Modal -->
    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Create New Subject</h2>
                <span class="close-btn" onclick="closeCreateModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Subject Code <span class="required">*</span></label>
                        <input type="text" name="subject_code" required placeholder="e.g., CS101">
                    </div>
                    <div class="form-group">
                        <label>Subject Type <span class="required">*</span></label>
                        <select name="subject_type" required>
                            <option value="">Select Type</option>
                            <option value="major">Major</option>
                            <option value="minor">Minor</option>
                            <option value="elective">Elective</option>
                            <option value="general_education">General Education</option>
                            <option value="nstp">NSTP</option>
                            <option value="pe">PE</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Subject Name <span class="required">*</span></label>
                    <input type="text" name="subject_name" required placeholder="e.g., Introduction to Programming">
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Units <span class="required">*</span></label>
                        <input type="number" name="units" required min="1" max="10" value="3">
                    </div>
                    <div class="form-group">
                        <label>Lecture Hours <span class="required">*</span></label>
                        <input type="number" name="lecture_hours" required min="0" max="10" value="3">
                    </div>
                </div>
                
                <div class="form-group">
                    <label>Laboratory Hours</label>
                    <input type="number" name="lab_hours" min="0" max="10" value="0">
                </div>
                
                <div class="form-group full-width">
                    <label>Description</label>
                    <textarea name="description" placeholder="Subject description..."></textarea>
                </div>
                
                <div class="form-group full-width">
                    <label>Prerequisites (Select if any)</label>
                    <div class="prerequisite-list">
                        <?php foreach ($allSubjects as $subj): ?>
                            <div class="prerequisite-item">
                                <input type="checkbox" name="prerequisites[]" 
                                       value="<?php echo $subj['id']; ?>" 
                                       id="create_prereq_<?php echo $subj['id']; ?>">
                                <label for="create_prereq_<?php echo $subj['id']; ?>" style="margin: 0;">
                                    <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <div class="info-badge">
                    <strong>Note:</strong> Lecture hours + Lab hours should align with the total units. Prerequisites are optional.
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="create_subject" class="btn btn-success">Create Subject</button>
                    <button type="button" class="btn btn-warning" onclick="closeCreateModal()">Cancel</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Subject Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit Subject</h2>
                <span class="close-btn" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="subject_id" id="edit_subject_id">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Subject Code <span class="required">*</span></label>
                        <input type="text" name="subject_code" id="edit_subject_code" required>
                    </div>
                    <div class="form-group">
                        <label>Subject Type <span class="required">*</span></label>
                        <select name="subject_type" id="edit_subject_type" required>
                            <option value="">Select Type</option>
                            <option value="major">Major</option>
                            <option value="minor">Minor</option>
                            <option value="elective">Elective</option>
                            <option value="general_education">General Education</option>
                            <option value="nstp">NSTP</option>
                            <option value="pe">PE</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group full-width">
                    <label>Subject Name <span class="required">*</span></label>
                    <input type="text" name="subject_name" id="edit_subject_name" required>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Units <span class="required">*</span></label>
                        <input type="number" name="units" id="edit_units" required min="1" max="10">
                    </div>
                    <div class="form-group">
                        <label>Lecture Hours <span class="required">*</span></label>
                        <input type="number" name="lecture_hours" id="edit_lecture_hours" required min="0" max="10">
                    </div>
                </div>
                
                <div class="form-group">
                    <label>Laboratory Hours</label>
                    <input type="number" name="lab_hours" id="edit_lab_hours" min="0" max="10">
                </div>

                <div class="form-group full-width">
                    <label>Description</label>
                    <textarea name="description" id="edit_description"></textarea>
                </div>
                
                <div class="form-group full-width">
                    <label>Prerequisites (Select if any)</label>
                    <div class="prerequisite-list" id="edit_prerequisite_list">
                        <?php foreach ($allSubjects as $subj): ?>
                            <div class="prerequisite-item">
                                <input type="checkbox" name="prerequisites[]" 
                                       value="<?php echo $subj['id']; ?>" 
                                       id="edit_prereq_<?php echo $subj['id']; ?>">
                                <label for="edit_prereq_<?php echo $subj['id']; ?>" style="margin: 0;">
                                    <?php echo $subj['subject_code']; ?> - <?php echo $subj['subject_name']; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" name="update_subject" class="btn btn-success">Update Subject</button>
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
            // Uncheck all prerequisites
            document.querySelectorAll('#createModal input[type="checkbox"]').forEach(cb => cb.checked = false);
        }
        
        function openEditModal(subject) {
            document.getElementById('edit_subject_id').value = subject.id;
            document.getElementById('edit_subject_code').value = subject.subject_code;
            document.getElementById('edit_subject_name').value = subject.subject_name;
            document.getElementById('edit_units').value = subject.units;
            document.getElementById('edit_subject_type').value = subject.subject_type;
            document.getElementById('edit_lecture_hours').value = subject.lecture_hours || 3;
            document.getElementById('edit_lab_hours').value = subject.lab_hours || 0;
            document.getElementById('edit_description').value = subject.description || '';
            
            // Uncheck all prerequisites first
            document.querySelectorAll('#editModal input[type="checkbox"]').forEach(cb => cb.checked = false);
            
            // Check prerequisites that are set
            if (subject.prerequisite_ids) {
                const prereqIds = subject.prerequisite_ids.split(',');
                prereqIds.forEach(id => {
                    const checkbox = document.getElementById('edit_prereq_' + id);
                    if (checkbox) {
                        checkbox.checked = true;
                    }
                });
            }
            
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