<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$error = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'add_config') {
        $school_year_id = intval($_POST['school_year_id']);
        $college_id = !empty($_POST['college_id']) ? intval($_POST['college_id']) : null;
        $passing_score = floatval($_POST['passing_score']);
        $total_score = floatval($_POST['total_score']);
        $is_enabled = isset($_POST['is_enabled']) ? 1 : 0;
        
        // Validate
        if ($school_year_id <= 0 || $passing_score <= 0 || $total_score <= 0) {
            $error = "Please provide valid school year, passing score, and total score.";
        } elseif ($passing_score > $total_score) {
            $error = "Passing score cannot be greater than total score.";
        } else {
            // Check for existing configuration
            $check_query = "SELECT id FROM exam_configuration 
                           WHERE school_year_id = ? AND " . 
                           ($college_id ? "college_id = ?" : "college_id IS NULL");
            $check_stmt = $conn->prepare($check_query);
            
            if ($college_id) {
                $check_stmt->bind_param("ii", $school_year_id, $college_id);
            } else {
                $check_stmt->bind_param("i", $school_year_id);
            }
            
            $check_stmt->execute();
            $check_result = $check_stmt->get_result();
            
            if ($check_result->num_rows > 0) {
                $error = "An exam configuration already exists for this school year" . 
                         ($college_id ? " and college" : " (global)") . ".";
            } else {
                // Insert new configuration
                $insert_query = "INSERT INTO exam_configuration 
                               (school_year_id, college_id, passing_score, total_score, is_enabled, configured_by) 
                               VALUES (?, ?, ?, ?, ?, ?)";
                $insert_stmt = $conn->prepare($insert_query);
                $insert_stmt->bind_param("iiddii", $school_year_id, $college_id, $passing_score, $total_score, $is_enabled, $user['id']);
                
                if ($insert_stmt->execute()) {
                    $message = "Exam configuration added successfully!";
                    logAction('Created Exam Configuration', 'exam_configuration', $insert_stmt->insert_id, null, 
                             json_encode(['school_year_id' => $school_year_id, 'college_id' => $college_id, 
                                        'passing_score' => $passing_score, 'total_score' => $total_score]));
                } else {
                    $error = "Error adding exam configuration: " . $conn->error;
                }
            }
        }
    }
    
    elseif ($action === 'update_config') {
        $config_id = intval($_POST['config_id']);
        $passing_score = floatval($_POST['passing_score']);
        $total_score = floatval($_POST['total_score']);
        $is_enabled = isset($_POST['is_enabled']) ? 1 : 0;
        
        if ($config_id <= 0 || $passing_score <= 0 || $total_score <= 0) {
            $error = "Please provide valid configuration ID, passing score, and total score.";
        } elseif ($passing_score > $total_score) {
            $error = "Passing score cannot be greater than total score.";
        } else {
            // Get old values for audit log
            $old_query = "SELECT * FROM exam_configuration WHERE id = ?";
            $old_stmt = $conn->prepare($old_query);
            $old_stmt->bind_param("i", $config_id);
            $old_stmt->execute();
            $old_data = $old_stmt->get_result()->fetch_assoc();
            
            // Update configuration
            $update_query = "UPDATE exam_configuration 
                           SET passing_score = ?, total_score = ?, is_enabled = ?, 
                               configured_by = ?, updated_at = CURRENT_TIMESTAMP 
                           WHERE id = ?";
            $update_stmt = $conn->prepare($update_query);
            $update_stmt->bind_param("ddiii", $passing_score, $total_score, $is_enabled, $user['id'], $config_id);
            
            if ($update_stmt->execute()) {
                $message = "Exam configuration updated successfully!";
                logAction('Updated Exam Configuration', 'exam_configuration', $config_id, 
                         json_encode($old_data), 
                         json_encode(['passing_score' => $passing_score, 'total_score' => $total_score, 'is_enabled' => $is_enabled]));
            } else {
                $error = "Error updating exam configuration: " . $conn->error;
            }
        }
    }
    
    elseif ($action === 'delete_config') {
        $config_id = intval($_POST['config_id']);
        
        if ($config_id <= 0) {
            $error = "Invalid configuration ID.";
        } else {
            // Get data for audit log
            $get_query = "SELECT * FROM exam_configuration WHERE id = ?";
            $get_stmt = $conn->prepare($get_query);
            $get_stmt->bind_param("i", $config_id);
            $get_stmt->execute();
            $config_data = $get_stmt->get_result()->fetch_assoc();
            
            // Delete configuration
            $delete_query = "DELETE FROM exam_configuration WHERE id = ?";
            $delete_stmt = $conn->prepare($delete_query);
            $delete_stmt->bind_param("i", $config_id);
            
            if ($delete_stmt->execute()) {
                $message = "Exam configuration deleted successfully!";
                logAction('Deleted Exam Configuration', 'exam_configuration', $config_id, 
                         json_encode($config_data), null);
            } else {
                $error = "Error deleting exam configuration: " . $conn->error;
            }
        }
    }
    
    elseif ($action === 'update_system_settings') {
        $auto_section_enabled = isset($_POST['auto_section_enabled']) ? '1' : '0';
        $max_students_per_section = intval($_POST['max_students_per_section']);
        $email_notifications_enabled = isset($_POST['email_notifications_enabled']) ? '1' : '0';
        $exam_passing_threshold = floatval($_POST['exam_passing_threshold']);
        
        $settings_updated = true;
        
        // Update auto_section_enabled
        $update1 = "UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'auto_section_enabled'";
        $stmt1 = $conn->prepare($update1);
        $stmt1->bind_param("si", $auto_section_enabled, $user['id']);
        $settings_updated = $settings_updated && $stmt1->execute();
        
        // Update max_students_per_section
        $max_students_str = strval($max_students_per_section);
        $update2 = "UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'max_students_per_section'";
        $stmt2 = $conn->prepare($update2);
        $stmt2->bind_param("si", $max_students_str, $user['id']);
        $settings_updated = $settings_updated && $stmt2->execute();
        
        // Update email_notifications_enabled
        $update3 = "UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'email_notifications_enabled'";
        $stmt3 = $conn->prepare($update3);
        $stmt3->bind_param("si", $email_notifications_enabled, $user['id']);
        $settings_updated = $settings_updated && $stmt3->execute();
        
        // Update exam_passing_threshold
        $exam_threshold_str = strval($exam_passing_threshold);
        $update4 = "UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'exam_passing_threshold'";
        $stmt4 = $conn->prepare($update4);
        $stmt4->bind_param("si", $exam_threshold_str, $user['id']);
        $settings_updated = $settings_updated && $stmt4->execute();
        
        if ($settings_updated) {
            $message = "System settings updated successfully!";
            logAction('Updated System Settings', 'system_settings', null, null, 
                     json_encode(['auto_section_enabled' => $auto_section_enabled, 
                                'max_students_per_section' => $max_students_per_section,
                                'email_notifications_enabled' => $email_notifications_enabled,
                                'exam_passing_threshold' => $exam_passing_threshold]));
        } else {
            $error = "Error updating system settings.";
        }
    }
}

// Get all exam configurations
$configs_query = "
    SELECT 
        ec.*,
        sy.year_name,
        sy.semester,
        c.college_code,
        c.college_name,
        CONCAT(u.first_name, ' ', u.last_name) as configured_by_name
    FROM exam_configuration ec
    INNER JOIN school_years sy ON ec.school_year_id = sy.id
    LEFT JOIN colleges c ON ec.college_id = c.id
    LEFT JOIN users u ON ec.configured_by = u.id
    ORDER BY sy.start_date DESC, c.college_name ASC
";
$configs_result = $conn->query($configs_query);

// Get school years for dropdown
$school_years_query = "SELECT id, year_name, semester, is_active FROM school_years ORDER BY start_date DESC";
$school_years_result = $conn->query($school_years_query);

// Get colleges for dropdown
$colleges_query = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$colleges_result = $conn->query($colleges_query);

// Get system settings
$system_settings_query = "SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('auto_section_enabled', 'max_students_per_section', 'email_notifications_enabled', 'exam_passing_threshold')";
$system_settings_result = $conn->query($system_settings_query);
$system_settings = [];
while ($setting = $system_settings_result->fetch_assoc()) {
    $system_settings[$setting['setting_key']] = $setting['setting_value'];
}

// Get statistics
$stats_query = "
    SELECT 
        COUNT(*) as total_configs,
        SUM(CASE WHEN is_enabled = 1 THEN 1 ELSE 0 END) as enabled_configs,
        SUM(CASE WHEN college_id IS NULL THEN 1 ELSE 0 END) as global_configs,
        SUM(CASE WHEN college_id IS NOT NULL THEN 1 ELSE 0 END) as college_specific_configs
    FROM exam_configuration
";
$stats = $conn->query($stats_query)->fetch_assoc();

// Get exam statistics from applications
$exam_stats_query = "
    SELECT 
        COUNT(*) as total_exams,
        SUM(CASE WHEN exam_status = 'not_scheduled' THEN 1 ELSE 0 END) as not_scheduled,
        SUM(CASE WHEN exam_status = 'scheduled' THEN 1 ELSE 0 END) as scheduled,
        SUM(CASE WHEN exam_status = 'passed' THEN 1 ELSE 0 END) as passed,
        SUM(CASE WHEN exam_status = 'failed' THEN 1 ELSE 0 END) as failed,
        AVG(CASE WHEN exam_score IS NOT NULL THEN exam_score ELSE NULL END) as avg_score
    FROM student_applications
    WHERE exam_scheduled = 1
";
$exam_stats = $conn->query($exam_stats_query)->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Configuration - Admin Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; display: flex; align-items: center; gap: 10px; }
        .page-subtitle { color: #666; font-size: 14px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #d4edda; border-left: 4px solid #28a745; color: #155724; }
        .alert-error { background: #f8d7da; border-left: 4px solid #dc3545; color: #721c24; }
        .alert-info { background: #d1ecf1; border-left: 4px solid #17a2b8; color: #0c5460; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; transition: transform 0.3s; }
        .stat-card:hover { transform: translateY(-5px); }
        .stat-card.enabled { border-left-color: #27ae60; }
        .stat-card.global { border-left-color: #f39c12; }
        .stat-card.college { border-left-color: #9b59b6; }
        .stat-card.passed { border-left-color: #27ae60; }
        .stat-card.failed { border-left-color: #e74c3c; }
        .stat-label { font-size: 12px; color: #666; text-transform: uppercase; margin-bottom: 10px; font-weight: 600; }
        .stat-value { font-size: 36px; font-weight: bold; color: #2c3e50; }
        .stat-subtext { font-size: 11px; color: #999; margin-top: 5px; }
        
        .content-section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .section-title { font-size: 20px; color: #2c3e50; font-weight: 600; }
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; }
        .form-group { display: flex; flex-direction: column; gap: 8px; }
        .form-label { font-size: 14px; color: #555; font-weight: 600; }
        .form-label.required::after { content: ' *'; color: #e74c3c; }
        .form-input { padding: 10px 15px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; transition: border-color 0.3s; }
        .form-input:focus { outline: none; border-color: #007bff; }
        .form-checkbox { display: flex; align-items: center; gap: 8px; }
        .form-checkbox input { width: 18px; height: 18px; cursor: pointer; }
        .form-help { font-size: 12px; color: #999; margin-top: 4px; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background: #007bff; color: white; }
        .btn-primary:hover { background: #0056b3; }
        .btn-success { background: #28a745; color: white; }
        .btn-success:hover { background: #218838; }
        .btn-danger { background: #dc3545; color: white; }
        .btn-danger:hover { background: #c82333; }
        .btn-warning { background: #ffc107; color: #212529; }
        .btn-warning:hover { background: #e0a800; }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-secondary:hover { background: #5a6268; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        thead { background: #f8f9fa; }
        th { padding: 12px; text-align: left; font-weight: 600; color: #2c3e50; font-size: 13px; border-bottom: 2px solid #dee2e6; white-space: nowrap; }
        td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .badge.enabled { background: #d1e7dd; color: #0a3622; }
        .badge.disabled { background: #f8d7da; color: #721c24; }
        .badge.active { background: #cfe2ff; color: #084298; }
        .badge.global { background: #fff3cd; color: #856404; }
        .badge.college-specific { background: #e7d6f5; color: #5a1f7d; }
        
        .action-buttons { display: flex; gap: 5px; }
        
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; overflow-y: auto; }
        .modal-content { background: white; max-width: 800px; margin: 50px auto; border-radius: 10px; box-shadow: 0 4px 20px rgba(0,0,0,0.2); }
        .modal-header { padding: 20px 25px; border-bottom: 2px solid #f0f0f0; display: flex; justify-content: space-between; align-items: center; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border-radius: 10px 10px 0 0; }
        .modal-header h2 { margin: 0; font-size: 22px; }
        .modal-close { background: rgba(255,255,255,0.2); border: none; color: white; font-size: 28px; cursor: pointer; width: 40px; height: 40px; border-radius: 50%; transition: background 0.3s; }
        .modal-close:hover { background: rgba(255,255,255,0.3); }
        .modal-body { padding: 25px; max-height: 70vh; overflow-y: auto; }
        .modal-footer { padding: 20px 25px; border-top: 2px solid #f0f0f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8f9fa; border-radius: 0 0 10px 10px; }
        
        .info-box { background: #e7f3ff; border-left: 4px solid #2196f3; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .info-box-title { font-weight: 600; color: #1976d2; margin-bottom: 5px; }
        .info-box-text { font-size: 14px; color: #424242; }
        
        .no-data { text-align: center; padding: 60px 20px; color: #999; }
        .no-data-icon { font-size: 64px; margin-bottom: 15px; opacity: 0.5; }
        
        @media (max-width: 768px) {
            .container { margin: 15px; }
            .form-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: 1fr; }
            .modal-content { margin: 20px; max-width: calc(100% - 40px); }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>Entrance Exam Configuration - Admin Portal</h1>
        </div>
        <div class="navbar-right">
            <div class="user-info">
                <span>👤 <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong></span>
            </div>
            <a href="dashboard.php" class="logout-btn">← Dashboard</a>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">
                📝 Entrance Examination Configuration
            </div>
            <div class="page-subtitle">
                Configure entrance exam settings, passing scores, and system-wide exam parameters
            </div>
        </div>
        
        <?php if ($message): ?>
            <div class="alert alert-success">
                <span style="font-size: 20px;">✅</span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="alert alert-error">
                <span style="font-size: 20px;">❌</span>
                <span><?php echo htmlspecialchars($error); ?></span>
            </div>
        <?php endif; ?>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Configurations</div>
                <div class="stat-value"><?php echo number_format($stats['total_configs']); ?></div>
                <div class="stat-subtext">All exam configurations</div>
            </div>
            <div class="stat-card enabled">
                <div class="stat-label">Enabled Configurations</div>
                <div class="stat-value"><?php echo number_format($stats['enabled_configs']); ?></div>
                <div class="stat-subtext">Currently active</div>
            </div>
            <div class="stat-card global">
                <div class="stat-label">Global Configs</div>
                <div class="stat-value"><?php echo number_format($stats['global_configs']); ?></div>
                <div class="stat-subtext">Apply to all colleges</div>
            </div>
            <div class="stat-card college">
                <div class="stat-label">College-Specific</div>
                <div class="stat-value"><?php echo number_format($stats['college_specific_configs']); ?></div>
                <div class="stat-subtext">Custom per college</div>
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Exams</div>
                <div class="stat-value"><?php echo number_format($exam_stats['total_exams']); ?></div>
                <div class="stat-subtext">Scheduled examinations</div>
            </div>
            <div class="stat-card passed">
                <div class="stat-label">Passed Exams</div>
                <div class="stat-value"><?php echo number_format($exam_stats['passed']); ?></div>
                <div class="stat-subtext">Successful examinees</div>
            </div>
            <div class="stat-card failed">
                <div class="stat-label">Failed Exams</div>
                <div class="stat-value"><?php echo number_format($exam_stats['failed']); ?></div>
                <div class="stat-subtext">Unsuccessful attempts</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Average Score</div>
                <div class="stat-value"><?php echo $exam_stats['avg_score'] ? number_format($exam_stats['avg_score'], 1) : '—'; ?></div>
                <div class="stat-subtext">Overall exam performance</div>
            </div>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">⚙️ System-Wide Exam Settings</div>
            </div>
            
            <div class="info-box">
                <div class="info-box-title">ℹ️ About System Settings</div>
                <div class="info-box-text">
                    These settings affect the entire student management system. Changes here will apply globally to all exam-related processes.
                </div>
            </div>
            
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_system_settings">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">
                            <div class="form-checkbox">
                                <input type="checkbox" name="auto_section_enabled" <?php echo ($system_settings['auto_section_enabled'] ?? '1') == '1' ? 'checked' : ''; ?>>
                                <span>Enable Automatic Section Assignment</span>
                            </div>
                        </label>
                        <div class="form-help">Automatically assign students to sections after enrollment</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label required">Maximum Students Per Section</label>
                        <input type="number" name="max_students_per_section" class="form-input" 
                               value="<?php echo htmlspecialchars($system_settings['max_students_per_section'] ?? '45'); ?>" 
                               min="1" max="100" required>
                        <div class="form-help">Default capacity for course sections</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">
                            <div class="form-checkbox">
                                <input type="checkbox" name="email_notifications_enabled" <?php echo ($system_settings['email_notifications_enabled'] ?? '1') == '1' ? 'checked' : ''; ?>>
                                <span>Enable Email Notifications</span>
                            </div>
                        </label>
                        <div class="form-help">Send automated emails for exam schedules and results</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label required">Default Exam Passing Threshold (%)</label>
                        <input type="number" name="exam_passing_threshold" class="form-input" 
                               value="<?php echo htmlspecialchars($system_settings['exam_passing_threshold'] ?? '80'); ?>" 
                               min="0" max="100" step="0.01" required>
                        <div class="form-help">Default passing percentage for entrance exams</div>
                    </div>
                </div>
                
                <div style="margin-top: 20px; text-align: right;">
                    <button type="submit" class="btn btn-primary">💾 Save System Settings</button>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">📋 Exam Configurations</div>
                <button onclick="openAddModal()" class="btn btn-success">➕ Add New Configuration</button>
            </div>
            
            <div class="info-box">
                <div class="info-box-title">ℹ️ About Exam Configurations</div>
                <div class="info-box-text">
                    Create specific exam configurations for different school years and colleges. Global configurations apply to all colleges, while college-specific configurations override global settings for that particular college.
                </div>
            </div>
            
            <?php if ($configs_result->num_rows > 0): ?>
                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>School Year</th>
                                <th>Semester</th>
                                <th>College</th>
                                <th>Scope</th>
                                <th>Passing Score</th>
                                <th>Total Score</th>
                                <th>Pass Rate (%)</th>
                                <th>Status</th>
                                <th>Configured By</th>
                                <th>Last Updated</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($config = $configs_result->fetch_assoc()): ?>
                                <?php 
                                $pass_percentage = ($config['passing_score'] / $config['total_score']) * 100;
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($config['year_name']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($config['semester']); ?></td>
                                    <td>
                                        <?php if ($config['college_id']): ?>
                                            <strong><?php echo htmlspecialchars($config['college_code']); ?></strong>
                                            <div style="font-size: 11px; color: #666;">
                                                <?php echo htmlspecialchars($config['college_name']); ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="color: #999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($config['college_id']): ?>
                                            <span class="badge college-specific">College Specific</span>
                                        <?php else: ?>
                                            <span class="badge global">Global</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><strong style="color: #27ae60; font-size: 16px;"><?php echo number_format($config['passing_score'], 2); ?></strong></td>
                                    <td><strong style="font-size: 16px;"><?php echo number_format($config['total_score'], 2); ?></strong></td>
                                    <td>
                                        <strong style="color: <?php echo $pass_percentage >= 70 ? '#27ae60' : '#e74c3c'; ?>;">
                                            <?php echo number_format($pass_percentage, 1); ?>%
                                        </strong>
                                    </td>
                                    <td>
                                        <?php if ($config['is_enabled']): ?>
                                            <span class="badge enabled">Enabled</span>
                                        <?php else: ?>
                                            <span class="badge disabled">Disabled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size: 13px;"><?php echo htmlspecialchars($config['configured_by_name']); ?></td>
                                    <td style="font-size: 12px; color: #666;">
                                        <?php echo date('M d, Y', strtotime($config['updated_at'])); ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button onclick="openEditModal(<?php echo htmlspecialchars(json_encode($config)); ?>)" 
                                                    class="btn btn-warning btn-sm">✏️ Edit</button>
                                            <button onclick="deleteConfig(<?php echo $config['id']; ?>, '<?php echo htmlspecialchars($config['year_name'] . ' - ' . ($config['college_code'] ?? 'Global')); ?>')" 
                                                    class="btn btn-danger btn-sm">🗑️ Delete</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="no-data">
                    <div class="no-data-icon">📝</div>
                    <p><strong>No exam configurations found</strong></p>
                    <p style="font-size: 14px; color: #999; margin-top: 5px;">
                        Click "Add New Configuration" to create your first exam configuration
                    </p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Add Configuration Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>➕ Add Exam Configuration</h2>
                <button class="modal-close" onclick="closeAddModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="action" value="add_config">
                <div class="modal-body">
                    <div class="info-box">
                        <div class="info-box-title">ℹ️ Configuration Scope</div>
                        <div class="info-box-text">
                            Leave "College" empty to create a global configuration that applies to all colleges. 
                            Select a specific college to create a college-specific configuration that overrides the global settings.
                        </div>
                    </div>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label required">School Year</label>
                            <select name="school_year_id" class="form-input" required>
                                <option value="">Select School Year</option>
                                <?php 
                                $school_years_result->data_seek(0);
                                while ($sy = $school_years_result->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $sy['id']; ?>" <?php echo $sy['is_active'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($sy['year_name'] . ' - ' . $sy['semester']); ?>
                                        <?php echo $sy['is_active'] ? ' (Active)' : ''; ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <div class="form-help">Select the academic year for this configuration</div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">College (Optional)</label>
                            <select name="college_id" class="form-input">
                                <option value="">Global (All Colleges)</option>
                                <?php 
                                $colleges_result->data_seek(0);
                                while ($college = $colleges_result->fetch_assoc()): 
                                ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code'] . ' - ' . $college['college_name']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                            <div class="form-help">Leave empty for global configuration</div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label required">Passing Score</label>
                            <input type="number" name="passing_score" class="form-input" 
                                   step="0.01" min="0" placeholder="e.g., 80" required>
                            <div class="form-help">Minimum score to pass the exam</div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label required">Total Score</label>
                            <input type="number" name="total_score" class="form-input" 
                                   step="0.01" min="0" value="100" placeholder="e.g., 100" required>
                            <div class="form-help">Maximum possible score</div>
                        </div>
                    </div>
                    
                    <div class="form-group" style="margin-top: 15px;">
                        <label class="form-label">
                            <div class="form-checkbox">
                                <input type="checkbox" name="is_enabled" checked>
                                <span>Enable this configuration</span>
                            </div>
                        </label>
                        <div class="form-help">Only enabled configurations will be used for exam grading</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" onclick="closeAddModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-success">💾 Save Configuration</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Configuration Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>✏️ Edit Exam Configuration</h2>
                <button class="modal-close" onclick="closeEditModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_config">
                <input type="hidden" name="config_id" id="edit_config_id">
                <div class="modal-body">
                    <div class="alert alert-info">
                        <span style="font-size: 20px;">ℹ️</span>
                        <span>
                            <strong>School Year and College cannot be changed.</strong><br>
                            To modify these, please create a new configuration and delete this one.
                        </span>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">School Year</label>
                        <input type="text" id="edit_school_year" class="form-input" readonly style="background: #f8f9fa;">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">College</label>
                        <input type="text" id="edit_college" class="form-input" readonly style="background: #f8f9fa;">
                    </div>
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label required">Passing Score</label>
                            <input type="number" name="passing_score" id="edit_passing_score" class="form-input" 
                                   step="0.01" min="0" required>
                            <div class="form-help">Minimum score to pass the exam</div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label required">Total Score</label>
                            <input type="number" name="total_score" id="edit_total_score" class="form-input" 
                                   step="0.01" min="0" required>
                            <div class="form-help">Maximum possible score</div>
                        </div>
                    </div>
                    
                    <div class="form-group" style="margin-top: 15px;">
                        <label class="form-label">
                            <div class="form-checkbox">
                                <input type="checkbox" name="is_enabled" id="edit_is_enabled">
                                <span>Enable this configuration</span>
                            </div>
                        </label>
                        <div class="form-help">Only enabled configurations will be used for exam grading</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" onclick="closeEditModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">💾 Update Configuration</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Delete Confirmation Modal -->
    <div id="deleteModal" class="modal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header" style="background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);">
                <h2>🗑️ Confirm Deletion</h2>
                <button class="modal-close" onclick="closeDeleteModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="action" value="delete_config">
                <input type="hidden" name="config_id" id="delete_config_id">
                <div class="modal-body">
                    <div class="alert alert-error">
                        <span style="font-size: 24px;">⚠️</span>
                        <div>
                            <strong>Warning: This action cannot be undone!</strong><br>
                            Are you sure you want to delete this exam configuration?
                        </div>
                    </div>
                    
                    <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-top: 15px;">
                        <strong>Configuration:</strong>
                        <div id="delete_config_name" style="margin-top: 8px; font-size: 16px; color: #2c3e50;"></div>
                    </div>
                    
                    <div style="margin-top: 15px; font-size: 14px; color: #666;">
                        <strong>Note:</strong> This will not affect existing exam scores or student applications. 
                        However, new exams will use different configurations.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" onclick="closeDeleteModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-danger">🗑️ Delete Configuration</button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        // Add Modal Functions
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        // Edit Modal Functions
        function openEditModal(config) {
            document.getElementById('edit_config_id').value = config.id;
            document.getElementById('edit_school_year').value = config.year_name + ' - ' + config.semester;
            document.getElementById('edit_college').value = config.college_name ? 
                (config.college_code + ' - ' + config.college_name) : 'Global (All Colleges)';
            document.getElementById('edit_passing_score').value = config.passing_score;
            document.getElementById('edit_total_score').value = config.total_score;
            document.getElementById('edit_is_enabled').checked = config.is_enabled == 1;
            
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        // Delete Modal Functions
        function deleteConfig(configId, configName) {
            document.getElementById('delete_config_id').value = configId;
            document.getElementById('delete_config_name').textContent = configName;
            document.getElementById('deleteModal').style.display = 'block';
        }
        
        function closeDeleteModal() {
            document.getElementById('deleteModal').style.display = 'none';
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addModal');
            const editModal = document.getElementById('editModal');
            const deleteModal = document.getElementById('deleteModal');
            
            if (event.target == addModal) {
                closeAddModal();
            }
            if (event.target == editModal) {
                closeEditModal();
            }
            if (event.target == deleteModal) {
                closeDeleteModal();
            }
        }
        
        // Close modals on ESC key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeAddModal();
                closeEditModal();
                closeDeleteModal();
            }
        });
        
        // Form validation
        document.querySelectorAll('form').forEach(form => {
            form.addEventListener('submit', function(e) {
                const passingScore = parseFloat(form.querySelector('input[name="passing_score"]')?.value);
                const totalScore = parseFloat(form.querySelector('input[name="total_score"]')?.value);
                
                if (passingScore && totalScore && passingScore > totalScore) {
                    e.preventDefault();
                    alert('⚠️ Passing score cannot be greater than total score!');
                    return false;
                }
            });
        });
        
        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert-success, .alert-error');
            alerts.forEach(alert => {
                alert.style.transition = 'opacity 0.5s';
                alert.style.opacity = '0';
                setTimeout(() => alert.remove(), 500);
            });
        }, 5000);
        
        // Add hover effects for stat cards
        document.querySelectorAll('.stat-card').forEach(card => {
            card.addEventListener('mouseenter', function() {
                this.style.boxShadow = '0 8px 20px rgba(0,0,0,0.15)';
            });
            card.addEventListener('mouseleave', function() {
                this.style.boxShadow = '0 2px 10px rgba(0,0,0,0.1)';
            });
        });
    </script>
</body>
</html>