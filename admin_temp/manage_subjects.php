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
        $subjectCode = strtoupper($conn->real_escape_string($_POST['subject_code']));
        $subjectName = $conn->real_escape_string($_POST['subject_name']);
        $description = $conn->real_escape_string($_POST['description'] ?? '');
        $units = intval($_POST['units']);
        $subjectType = $conn->real_escape_string($_POST['subject_type']);
        $lectureHours = intval($_POST['lecture_hours']);
        $labHours = intval($_POST['lab_hours']);
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : 'NULL';
        $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : 'NULL';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate subject code
        $checkQuery = "SELECT id FROM subjects WHERE subject_code = '$subjectCode'";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "Subject code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $insertQuery = "INSERT INTO subjects (subject_code, subject_name, description, units, subject_type, 
                            lecture_hours, lab_hours, college_id, course_id, is_active) 
                            VALUES ('$subjectCode', '$subjectName', '$description', $units, '$subjectType', 
                            $lectureHours, $labHours, $collegeId, $courseId, $isActive)";
            
            if ($conn->query($insertQuery)) {
                logAction('Created Subject', 'subjects', $conn->insert_id, null, json_encode([
                    'subject_code' => $subjectCode,
                    'subject_name' => $subjectName
                ]));
                $message = "Subject added successfully!";
                $messageType = "success";
            } else {
                $message = "Error adding subject: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'edit') {
        $id = intval($_POST['id']);
        $subjectCode = strtoupper($conn->real_escape_string($_POST['subject_code']));
        $subjectName = $conn->real_escape_string($_POST['subject_name']);
        $description = $conn->real_escape_string($_POST['description'] ?? '');
        $units = intval($_POST['units']);
        $subjectType = $conn->real_escape_string($_POST['subject_type']);
        $lectureHours = intval($_POST['lecture_hours']);
        $labHours = intval($_POST['lab_hours']);
        $collegeId = !empty($_POST['college_id']) ? intval($_POST['college_id']) : 'NULL';
        $courseId = !empty($_POST['course_id']) ? intval($_POST['course_id']) : 'NULL';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        // Check for duplicate subject code (excluding current record)
        $checkQuery = "SELECT id FROM subjects WHERE subject_code = '$subjectCode' AND id != $id";
        $checkResult = $conn->query($checkQuery);
        
        if ($checkResult->num_rows > 0) {
            $message = "Subject code already exists. Please use a different code.";
            $messageType = "danger";
        } else {
            $updateQuery = "UPDATE subjects 
                            SET subject_code = '$subjectCode', 
                                subject_name = '$subjectName', 
                                description = '$description', 
                                units = $units, 
                                subject_type = '$subjectType', 
                                lecture_hours = $lectureHours, 
                                lab_hours = $labHours, 
                                college_id = $collegeId, 
                                course_id = $courseId, 
                                is_active = $isActive 
                            WHERE id = $id";
            
            if ($conn->query($updateQuery)) {
                logAction('Updated Subject', 'subjects', $id, null, json_encode([
                    'subject_code' => $subjectCode,
                    'subject_name' => $subjectName
                ]));
                $message = "Subject updated successfully!";
                $messageType = "success";
            } else {
                $message = "Error updating subject: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'delete') {
        $id = intval($_POST['id']);
        
        // Check for dependencies
        $checkQuery = "SELECT 
            (SELECT COUNT(*) FROM curriculum WHERE subject_id = $id) as curriculum_count,
            (SELECT COUNT(*) FROM class_sections WHERE subject_id = $id) as class_count,
            (SELECT COUNT(*) FROM subject_prerequisites WHERE subject_id = $id OR prerequisite_subject_id = $id) as prereq_count
        ";
        $checkResult = $conn->query($checkQuery);
        $check = $checkResult->fetch_assoc();
        
        if ($check['curriculum_count'] > 0 || $check['class_count'] > 0 || $check['prereq_count'] > 0) {
            $message = "Cannot delete subject with associated curriculum, classes, or prerequisite relationships. Please remove all dependencies first.";
            $messageType = "danger";
        } else {
            $deleteQuery = "DELETE FROM subjects WHERE id = $id";
            if ($conn->query($deleteQuery)) {
                logAction('Deleted Subject', 'subjects', $id);
                $message = "Subject deleted successfully!";
                $messageType = "success";
            } else {
                $message = "Error deleting subject: " . $conn->error;
                $messageType = "danger";
            }
        }
    }
    
    elseif ($action === 'toggle_status') {
        $id = intval($_POST['id']);
        $currentStatus = intval($_POST['current_status']);
        $newStatus = $currentStatus ? 0 : 1;
        
        $updateQuery = "UPDATE subjects SET is_active = $newStatus WHERE id = $id";
        
        if ($conn->query($updateQuery)) {
            logAction('Toggled Subject Status', 'subjects', $id, null, json_encode([
                'new_status' => $newStatus ? 'active' : 'inactive'
            ]));
            $message = "Subject status updated successfully!";
            $messageType = "success";
        } else {
            $message = "Error updating subject status: " . $conn->error;
            $messageType = "danger";
        }
    }
}

// Get all subjects with statistics
$subjectsQuery = "
    SELECT 
        s.*,
        col.college_name,
        col.college_code,
        c.course_name,
        c.course_code,
        COUNT(DISTINCT cur.id) as curriculum_count,
        COUNT(DISTINCT cs.id) as class_count
    FROM subjects s
    LEFT JOIN colleges col ON s.college_id = col.id
    LEFT JOIN courses c ON s.course_id = c.id
    LEFT JOIN curriculum cur ON s.id = cur.subject_id AND cur.is_active = 1
    LEFT JOIN class_sections cs ON s.id = cs.subject_id AND cs.is_active = 1
    GROUP BY s.id
    ORDER BY s.is_active DESC, s.subject_code
";
$subjectsResult = $conn->query($subjectsQuery);

// Get all colleges for dropdown
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $conn->query($collegesQuery);
$colleges = [];
while ($college = $collegesResult->fetch_assoc()) {
    $colleges[] = $college;
}

// Get all courses for dropdown
$coursesQuery = "SELECT id, course_code, course_name, college_id FROM courses WHERE is_active = 1 ORDER BY course_name";
$coursesResult = $conn->query($coursesQuery);
$courses = [];
while ($course = $coursesResult->fetch_assoc()) {
    $courses[] = $course;
}

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_subjects,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_subjects,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_subjects,
        SUM(CASE WHEN subject_type = 'major' THEN 1 ELSE 0 END) as major_subjects,
        SUM(CASE WHEN subject_type = 'general_education' THEN 1 ELSE 0 END) as ge_subjects,
        SUM(units) as total_units
    FROM subjects
";
$stats = $conn->query($statsQuery)->fetch_assoc();

// Subject type counts
$typeQuery = "SELECT subject_type, COUNT(*) as count FROM subjects GROUP BY subject_type";
$typeResult = $conn->query($typeQuery);
$typeCounts = [];
while ($row = $typeResult->fetch_assoc()) {
    $typeCounts[$row['subject_type']] = $row['count'];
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
        .btn-info { background-color: #17a2b8; color: white; }
        .btn-info:hover { background-color: #138496; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background-color: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-danger { background-color: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; transition: transform 0.3s; }
        .stat-card:hover { transform: translateY(-5px); }
        .stat-label { font-size: 14px; color: #666; margin-bottom: 8px; text-transform: uppercase; font-weight: 600; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .card { background: white; border-radius: 10px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .card-header { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        
        .form-group { margin-bottom: 20px; }
        .form-label { display: block; font-weight: 600; margin-bottom: 8px; color: #2c3e50; }
        .form-control { width: 100%; padding: 10px 15px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; transition: border-color 0.3s; }
        .form-control:focus { outline: none; border-color: #3498db; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; }
        .form-check { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
        .form-check input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #e0e0e0; }
        th { background-color: #f8f9fa; font-weight: 600; color: #2c3e50; position: sticky; top: 0; z-index: 10; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 5px 12px; border-radius: 15px; font-size: 12px; font-weight: 600; display: inline-block; }
        .badge-success { background-color: #d4edda; color: #155724; }
        .badge-danger { background-color: #f8d7da; color: #721c24; }
        .badge-info { background-color: #cff4fc; color: #055160; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        .badge-primary { background-color: #cfe2ff; color: #084298; }
        .badge-secondary { background-color: #e9ecef; color: #495057; }
        .badge-purple { background-color: #e7d4f5; color: #6f42c1; }
        .badge-teal { background-color: #d1f2eb; color: #0d6e6e; }
        
        .action-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5); }
        .modal-content { background-color: white; margin: 30px auto; padding: 0; border-radius: 10px; width: 90%; max-width: 900px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); animation: slideDown 0.3s; }
        @keyframes slideDown { from { transform: translateY(-50px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-header { padding: 20px 25px; background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; }
        .modal-title { font-size: 20px; font-weight: 600; }
        .close { color: white; font-size: 28px; font-weight: bold; cursor: pointer; transition: color 0.3s; }
        .close:hover { color: #ddd; }
        .modal-body { padding: 25px; max-height: 70vh; overflow-y: auto; }
        .modal-footer { padding: 20px 25px; background-color: #f8f9fa; border-radius: 0 0 10px 10px; display: flex; justify-content: flex-end; gap: 10px; }
        
        .search-filter { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; }
        .search-box input { width: 100%; padding: 12px 15px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        .search-box input:focus { outline: none; border-color: #3498db; }
        
        .filter-box { min-width: 180px; }
        .filter-box select { width: 100%; padding: 12px 15px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 60px; margin-bottom: 15px; }
        
        .detail-row { display: grid; grid-template-columns: 200px 1fr; gap: 15px; padding: 15px; border-bottom: 1px solid #f0f0f0; }
        .detail-label { font-weight: 600; color: #666; }
        .detail-value { color: #2c3e50; }
        
        .type-legend { display: flex; gap: 15px; flex-wrap: wrap; margin-top: 20px; padding: 15px; background: #f8f9fa; border-radius: 8px; }
        .type-legend-item { display: flex; align-items: center; gap: 8px; }
        
        @media (max-width: 768px) {
            .page-header { flex-direction: column; gap: 15px; align-items: flex-start; }
            .stats-grid { grid-template-columns: 1fr; }
            .form-row, .form-row-3 { grid-template-columns: 1fr; }
            .search-filter { flex-direction: column; }
            .detail-row { grid-template-columns: 1fr; gap: 5px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1><?php echo SITE_NAME; ?> - Manage Subjects</h1>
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
                <div class="page-title">📚 Subject Catalog Management</div>
                <p style="color: #666; margin-top: 5px;">Manage all subjects in the academic catalog</p>
            </div>
            <button class="btn btn-primary" onclick="openAddModal()">
                + Add New Subject
            </button>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card" style="border-left-color: #3498db;">
                <div class="stat-label">Total Subjects</div>
                <div class="stat-value" style="color: #3498db;"><?php echo $stats['total_subjects']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #27ae60;">
                <div class="stat-label">Active</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo $stats['active_subjects']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #9b59b6;">
                <div class="stat-label">Major Subjects</div>
                <div class="stat-value" style="color: #9b59b6;"><?php echo $stats['major_subjects']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #f39c12;">
                <div class="stat-label">GE Subjects</div>
                <div class="stat-value" style="color: #f39c12;"><?php echo $stats['ge_subjects']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #e74c3c;">
                <div class="stat-label">Total Units</div>
                <div class="stat-value" style="color: #e74c3c;"><?php echo $stats['total_units']; ?></div>
            </div>
            <div class="stat-card" style="border-left-color: #95a5a6;">
                <div class="stat-label">Inactive</div>
                <div class="stat-value" style="color: #95a5a6;"><?php echo $stats['inactive_subjects']; ?></div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">
                Subject Catalog
                <div class="type-legend">
                    <div class="type-legend-item">
                        <span class="badge badge-primary">Major</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['major'] ?? 0; ?></span>
                    </div>
                    <div class="type-legend-item">
                        <span class="badge badge-warning">Minor</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['minor'] ?? 0; ?></span>
                    </div>
                    <div class="type-legend-item">
                        <span class="badge badge-info">GE</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['general_education'] ?? 0; ?></span>
                    </div>
                    <div class="type-legend-item">
                        <span class="badge badge-purple">Elective</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['elective'] ?? 0; ?></span>
                    </div>
                    <div class="type-legend-item">
                        <span class="badge badge-teal">NSTP</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['nstp'] ?? 0; ?></span>
                    </div>
                    <div class="type-legend-item">
                        <span class="badge badge-secondary">PE</span>
                        <span style="font-size: 12px; color: #666;">= <?php echo $typeCounts['pe'] ?? 0; ?></span>
                    </div>
                </div>
            </div>
            
            <div class="search-filter">
                <div class="search-box">
                    <input type="text" id="searchInput" placeholder="🔍 Search by subject code or name..." onkeyup="filterTable()">
                </div>
                <div class="filter-box">
                    <select id="typeFilter" onchange="filterTable()">
                        <option value="">All Types</option>
                        <option value="major">Major</option>
                        <option value="minor">Minor</option>
                        <option value="general_education">General Education</option>
                        <option value="elective">Elective</option>
                        <option value="nstp">NSTP</option>
                        <option value="pe">PE</option>
                    </select>
                </div>
                <div class="filter-box">
                    <select id="collegeFilter" onchange="filterTable()">
                        <option value="">All Colleges</option>
                        <?php foreach ($colleges as $college): ?>
                            <option value="<?php echo htmlspecialchars($college['college_code']); ?>">
                                <?php echo htmlspecialchars($college['college_code']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-box">
                    <select id="statusFilter" onchange="filterTable()">
                        <option value="">All Status</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
            
            <?php if ($subjectsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table id="subjectsTable">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Subject Name</th>
                                <th>Type</th>
                                <th>Units</th>
                                <th>Hours</th>
                                <th>College/Course</th>
                                <th>Usage</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $subjectsResult->data_seek(0);
                            while ($subject = $subjectsResult->fetch_assoc()): 
                            ?>
                                <tr data-type="<?php echo htmlspecialchars($subject['subject_type']); ?>" 
                                    data-college="<?php echo htmlspecialchars($subject['college_code'] ?? ''); ?>"
                                    data-status="<?php echo $subject['is_active'] ? 'active' : 'inactive'; ?>">
                                    <td>
                                        <strong style="color: #3498db; font-size: 15px;">
                                            <?php echo htmlspecialchars($subject['subject_code']); ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; margin-bottom: 5px;">
                                            <?php echo htmlspecialchars($subject['subject_name']); ?>
                                        </div>
                                        <?php if ($subject['description']): ?>
                                            <div style="font-size: 11px; color: #666; max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                                <?php echo htmlspecialchars($subject['description']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $typeBadges = [
                                            'major' => ['class' => 'badge-primary', 'label' => 'Major'],
                                            'minor' => ['class' => 'badge-warning', 'label' => 'Minor'],
                                            'general_education' => ['class' => 'badge-info', 'label' => 'GE'],
                                            'elective' => ['class' => 'badge-purple', 'label' => 'Elective'],
                                            'nstp' => ['class' => 'badge-teal', 'label' => 'NSTP'],
                                            'pe' => ['class' => 'badge-secondary', 'label' => 'PE']
                                        ];
                                        $badge = $typeBadges[$subject['subject_type']] ?? ['class' => 'badge-secondary', 'label' => ucfirst($subject['subject_type'])];
                                        ?>
                                        <span class="badge <?php echo $badge['class']; ?>">
                                            <?php echo $badge['label']; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="font-size: 18px; color: #2c3e50;"><?php echo $subject['units']; ?></strong>
                                        <div style="font-size: 11px; color: #666;">units</div>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;">
                                            <?php if ($subject['lecture_hours'] > 0): ?>
                                                <div>📖 <?php echo $subject['lecture_hours']; ?>h lecture</div>
                                            <?php endif; ?>
                                            <?php if ($subject['lab_hours'] > 0): ?>
                                                <div>🔬 <?php echo $subject['lab_hours']; ?>h lab</div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($subject['college_name']): ?>
                                            <div style="font-size: 12px;">
                                                <div><strong><?php echo htmlspecialchars($subject['college_code']); ?></strong></div>
                                                <?php if ($subject['course_name']): ?>
                                                    <div style="color: #666;"><?php echo htmlspecialchars($subject['course_code']); ?></div>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge badge-secondary">General</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;">
                                            <div>📋 <?php echo $subject['curriculum_count']; ?> curricula</div>
                                            <div>🏫 <?php echo $subject['class_count']; ?> classes</div>
                                        </div>
                                    </td>
                                    <td>
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="id" value="<?php echo $subject['id']; ?>">
                                            <input type="hidden" name="current_status" value="<?php echo $subject['is_active']; ?>">
                                            <button type="submit" class="badge <?php echo $subject['is_active'] ? 'badge-success' : 'badge-danger'; ?>" 
                                                    style="border: none; cursor: pointer;"
                                                    onclick="return confirm('Toggle subject status?');">
                                                <?php echo $subject['is_active'] ? '✓ Active' : '✗ Inactive'; ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-info btn-sm" onclick='viewDetails(<?php echo json_encode($subject); ?>)'>
                                                👁️ View
                                            </button>
                                            <button class="btn btn-warning btn-sm" onclick='openEditModal(<?php echo json_encode($subject); ?>)'>
                                                ✏️ Edit
                                            </button>
                                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this subject? This action cannot be undone.');">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $subject['id']; ?>">
                                                <button type="submit" class="btn btn-danger btn-sm" 
                                                    <?php echo ($subject['curriculum_count'] > 0 || $subject['class_count'] > 0) ? 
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
                    <div class="empty-state-icon">📚</div>
                    <h3>No Subjects Found</h3>
                    <p>Click "Add New Subject" to create your first subject</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add Subject Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Add New Subject</span>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="add">
                <div class="modal-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Subject Code * <small>(e.g., CS101, MATH101)</small></label>
                            <input type="text" name="subject_code" class="form-control" placeholder="Enter subject code" required style="text-transform: uppercase;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Units *</label>
                            <input type="number" name="units" class="form-control" min="0" max="10" value="3" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Subject Name *</label>
                        <input type="text" name="subject_name" class="form-control" placeholder="e.g., Introduction to Computer Science" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3" placeholder="Brief description of the subject"></textarea>
                    </div>
                    
                    <div class="form-row-3">
                        <div class="form-group">
                            <label class="form-label">Subject Type *</label>
                            <select name="subject_type" class="form-control" required>
                                <option value="major">Major</option>
                                <option value="minor">Minor</option>
                                <option value="general_education">General Education</option>
                                <option value="elective">Elective</option>
                                <option value="nstp">NSTP</option>
                                <option value="pe">PE</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Lecture Hours *</label>
                            <input type="number" name="lecture_hours" class="form-control" min="0" max="20" value="3" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Lab Hours</label>
                            <input type="number" name="lab_hours" class="form-control" min="0" max="20" value="0">
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">College <small>(optional)</small></label>
                            <select name="college_id" id="add_college_id" class="form-control" onchange="updateCourseOptions('add')">
                                <option value="">-- General Subject --</option>
                                <?php foreach ($colleges as $college): ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Course <small>(optional)</small></label>
                            <select name="course_id" id="add_course_id" class="form-control">
                                <option value="">-- No specific course --</option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?php echo $course['id']; ?>" data-college="<?php echo $course['college_id']; ?>">
                                        <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" checked>
                            <span>Active (Available for curriculum design)</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-primary">Add Subject</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Subject Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Edit Subject</span>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                <div class="modal-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Subject Code * <small>(e.g., CS101, MATH101)</small></label>
                            <input type="text" name="subject_code" id="edit_subject_code" class="form-control" required style="text-transform: uppercase;">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Units *</label>
                            <input type="number" name="units" id="edit_units" class="form-control" min="0" max="10" required>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Subject Name *</label>
                        <input type="text" name="subject_name" id="edit_subject_name" class="form-control" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" id="edit_description" class="form-control" rows="3"></textarea>
                    </div>
                    
                    <div class="form-row-3">
                        <div class="form-group">
                            <label class="form-label">Subject Type *</label>
                            <select name="subject_type" id="edit_subject_type" class="form-control" required>
                                <option value="major">Major</option>
                                <option value="minor">Minor</option>
                                <option value="general_education">General Education</option>
                                <option value="elective">Elective</option>
                                <option value="nstp">NSTP</option>
                                <option value="pe">PE</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Lecture Hours *</label>
                            <input type="number" name="lecture_hours" id="edit_lecture_hours" class="form-control" min="0" max="20" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Lab Hours</label>
                            <input type="number" name="lab_hours" id="edit_lab_hours" class="form-control" min="0" max="20">
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">College <small>(optional)</small></label>
                            <select name="college_id" id="edit_college_id" class="form-control" onchange="updateCourseOptions('edit')">
                                <option value="">-- General Subject --</option>
                                <?php foreach ($colleges as $college): ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Course <small>(optional)</small></label>
                            <select name="course_id" id="edit_course_id" class="form-control">
                                <option value="">-- No specific course --</option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?php echo $course['id']; ?>" data-college="<?php echo $course['college_id']; ?>">
                                        <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-check">
                            <input type="checkbox" name="is_active" id="edit_is_active">
                            <span>Active (Available for curriculum design)</span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-success">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- View Details Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">Subject Details</span>
                <span class="close" onclick="closeViewModal()">&times;</span>
            </div>
            <div class="modal-body" id="viewModalBody">
                <!-- Content will be populated by JavaScript -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeViewModal()">Close</button>
            </div>
        </div>
    </div>
    
    <script>
        // Store courses data for filtering
        const coursesData = <?php echo json_encode($courses); ?>;
        
        // Modal Functions
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function openEditModal(subject) {
            document.getElementById('edit_id').value = subject.id;
            document.getElementById('edit_subject_code').value = subject.subject_code;
            document.getElementById('edit_subject_name').value = subject.subject_name;
            document.getElementById('edit_description').value = subject.description || '';
            document.getElementById('edit_units').value = subject.units;
            document.getElementById('edit_subject_type').value = subject.subject_type;
            document.getElementById('edit_lecture_hours').value = subject.lecture_hours;
            document.getElementById('edit_lab_hours').value = subject.lab_hours;
            document.getElementById('edit_college_id').value = subject.college_id || '';
            document.getElementById('edit_course_id').value = subject.course_id || '';
            document.getElementById('edit_is_active').checked = subject.is_active == 1;
            
            // Update course options based on selected college
            updateCourseOptions('edit');
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function viewDetails(subject) {
            const modalBody = document.getElementById('viewModalBody');
            
            const statusBadge = subject.is_active == 1 
                ? '<span class="badge badge-success">✓ Active</span>' 
                : '<span class="badge badge-danger">✗ Inactive</span>';
            
            const typeBadges = {
                'major': '<span class="badge badge-primary">Major</span>',
                'minor': '<span class="badge badge-warning">Minor</span>',
                'general_education': '<span class="badge badge-info">General Education</span>',
                'elective': '<span class="badge badge-purple">Elective</span>',
                'nstp': '<span class="badge badge-teal">NSTP</span>',
                'pe': '<span class="badge badge-secondary">PE</span>'
            };
            const typeBadge = typeBadges[subject.subject_type] || subject.subject_type;
            
            const collegeName = subject.college_name 
                ? `${subject.college_code} - ${subject.college_name}`
                : '<span class="badge badge-secondary">General Subject</span>';
            
            const courseName = subject.course_name 
                ? `${subject.course_code} - ${subject.course_name}`
                : '<em style="color: #999;">Not specific to any course</em>';
            
            modalBody.innerHTML = `
                <div class="detail-row">
                    <div class="detail-label">Subject Code:</div>
                    <div class="detail-value"><strong style="font-size: 18px; color: #3498db;">${subject.subject_code}</strong></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Subject Name:</div>
                    <div class="detail-value"><strong>${subject.subject_name}</strong></div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Description:</div>
                    <div class="detail-value">${subject.description || '<em style="color: #999;">No description provided</em>'}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Subject Type:</div>
                    <div class="detail-value">${typeBadge}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Units:</div>
                    <div class="detail-value"><strong style="font-size: 20px; color: #2c3e50;">${subject.units}</strong> units</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Contact Hours:</div>
                    <div class="detail-value">
                        ${subject.lecture_hours > 0 ? `<div>📖 <strong>${subject.lecture_hours}</strong> hours lecture</div>` : ''}
                        ${subject.lab_hours > 0 ? `<div>🔬 <strong>${subject.lab_hours}</strong> hours laboratory</div>` : ''}
                        <div style="margin-top: 8px; font-size: 12px; color: #666;">
                            Total: <strong>${parseInt(subject.lecture_hours) + parseInt(subject.lab_hours)}</strong> hours per week
                        </div>
                    </div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">College:</div>
                    <div class="detail-value">${collegeName}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Course:</div>
                    <div class="detail-value">${courseName}</div>
                </div>
                <div class="detail-row">
                    <div class="detail-label">Status:</div>
                    <div class="detail-value">${statusBadge}</div>
                </div>
                <div class="detail-row" style="border-bottom: none; background: #f8f9fa; margin-top: 20px;">
                    <div class="detail-label">Usage Statistics:</div>
                    <div class="detail-value">
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-top: 10px;">
                            <div style="text-align: center; padding: 15px; background: white; border-radius: 8px;">
                                <div style="font-size: 24px; font-weight: bold; color: #3498db;">${subject.curriculum_count}</div>
                                <div style="font-size: 12px; color: #666;">Curricula</div>
                            </div>
                            <div style="text-align: center; padding: 15px; background: white; border-radius: 8px;">
                                <div style="font-size: 24px; font-weight: bold; color: #27ae60;">${subject.class_count}</div>
                                <div style="font-size: 12px; color: #666;">Active Classes</div>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            document.getElementById('viewModal').style.display = 'block';
        }
        
        function closeViewModal() {
            document.getElementById('viewModal').style.display = 'none';
        }
        
        // Update course dropdown based on selected college
        function updateCourseOptions(mode) {
            const collegeSelect = document.getElementById(mode + '_college_id');
            const courseSelect = document.getElementById(mode + '_course_id');
            const selectedCollege = collegeSelect.value;
            
            // Show all courses if no college selected, otherwise filter
            const options = courseSelect.querySelectorAll('option');
            options.forEach(option => {
                if (option.value === '') {
                    option.style.display = 'block';
                } else {
                    const optionCollege = option.getAttribute('data-college');
                    if (!selectedCollege || optionCollege === selectedCollege) {
                        option.style.display = 'block';
                    } else {
                        option.style.display = 'none';
                    }
                }
            });
            
            // Reset course selection if the current selection is now hidden
            const currentOption = courseSelect.options[courseSelect.selectedIndex];
            if (currentOption && currentOption.style.display === 'none') {
                courseSelect.value = '';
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
        
        // Filter Table Function
        function filterTable() {
            const searchInput = document.getElementById('searchInput').value.toLowerCase();
            const typeFilter = document.getElementById('typeFilter').value.toLowerCase();
            const collegeFilter = document.getElementById('collegeFilter').value.toLowerCase();
            const statusFilter = document.getElementById('statusFilter').value.toLowerCase();
            
            const table = document.getElementById('subjectsTable');
            const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            
            let visibleCount = 0;
            
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                const code = row.cells[0].textContent.toLowerCase();
                const name = row.cells[1].textContent.toLowerCase();
                const type = row.getAttribute('data-type').toLowerCase();
                const college = row.getAttribute('data-college').toLowerCase();
                const status = row.getAttribute('data-status').toLowerCase();
                
                const matchesSearch = code.includes(searchInput) || name.includes(searchInput);
                const matchesType = typeFilter === '' || type === typeFilter;
                const matchesCollege = collegeFilter === '' || college === collegeFilter;
                const matchesStatus = statusFilter === '' || status === statusFilter;
                
                if (matchesSearch && matchesType && matchesCollege && matchesStatus) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            }
            
            // Show/hide empty state message
            const tableContainer = document.querySelector('.table-container');
            let emptyMessage = document.getElementById('filterEmptyMessage');
            
            if (visibleCount === 0 && rows.length > 0) {
                if (!emptyMessage) {
                    emptyMessage = document.createElement('div');
                    emptyMessage.id = 'filterEmptyMessage';
                    emptyMessage.className = 'empty-state';
                    emptyMessage.innerHTML = `
                        <div class="empty-state-icon">🔍</div>
                        <h3>No Matching Subjects</h3>
                        <p>Try adjusting your search or filters</p>
                    `;
                    tableContainer.parentNode.insertBefore(emptyMessage, tableContainer.nextSibling);
                }
                tableContainer.style.display = 'none';
                emptyMessage.style.display = 'block';
            } else {
                if (emptyMessage) {
                    emptyMessage.style.display = 'none';
                }
                tableContainer.style.display = 'block';
            }
        }
        
        // Auto-dismiss alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(function(alert) {
                alert.style.transition = 'opacity 0.5s';
                alert.style.opacity = '0';
                setTimeout(function() {
                    alert.remove();
                }, 500);
            });
        }, 5000);
        
        // Keyboard shortcuts
        document.addEventListener('keydown', function(event) {
            // Ctrl/Cmd + K to focus search
            if ((event.ctrlKey || event.metaKey) && event.key === 'k') {
                event.preventDefault();
                document.getElementById('searchInput').focus();
            }
            
            // Escape to close modals
            if (event.key === 'Escape') {
                closeAddModal();
                closeEditModal();
                closeViewModal();
            }
        });
        
        // Subject code auto-uppercase
        document.querySelectorAll('input[name="subject_code"]').forEach(function(input) {
            input.addEventListener('input', function() {
                this.value = this.value.toUpperCase();
            });
        });
        
        // Initialize course options on page load
        updateCourseOptions('add');
    </script>
</body>
</html>