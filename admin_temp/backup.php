<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Define backup directory
define('BACKUP_DIR', __DIR__ . '/../backups/');

// Create backup directory if it doesn't exist
if (!file_exists(BACKUP_DIR)) {
    mkdir(BACKUP_DIR, 0755, true);
}

$message = '';
$messageType = '';

// Handle backup creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_backup'])) {
    try {
        $backupName = 'backup_' . date('Y-m-d_His') . '.sql';
        $backupFile = BACKUP_DIR . $backupName;
        
        // Get all tables
        $tables = [];
        $result = $conn->query("SHOW TABLES");
        while ($row = $result->fetch_array()) {
            $tables[] = $row[0];
        }
        
        $sqlContent = "-- Database Backup\n";
        $sqlContent .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
        $sqlContent .= "-- Database: " . DB_NAME . "\n\n";
        $sqlContent .= "SET FOREIGN_KEY_CHECKS=0;\n";
        $sqlContent .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
        $sqlContent .= "START TRANSACTION;\n";
        $sqlContent .= "SET time_zone = \"+00:00\";\n\n";
        
        // Loop through tables
        foreach ($tables as $table) {
            // Get CREATE TABLE statement
            $createResult = $conn->query("SHOW CREATE TABLE `$table`");
            $createRow = $createResult->fetch_array();
            
            $sqlContent .= "\n\n-- --------------------------------------------------------\n\n";
            $sqlContent .= "-- Table structure for table `$table`\n\n";
            $sqlContent .= "DROP TABLE IF EXISTS `$table`;\n";
            $sqlContent .= $createRow[1] . ";\n\n";
            
            // Get table data
            $dataResult = $conn->query("SELECT * FROM `$table`");
            $numRows = $dataResult->num_rows;
            
            if ($numRows > 0) {
                $sqlContent .= "-- Dumping data for table `$table`\n\n";
                
                while ($row = $dataResult->fetch_assoc()) {
                    $sqlContent .= "INSERT INTO `$table` VALUES (";
                    
                    $values = [];
                    foreach ($row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } else {
                            $values[] = "'" . $conn->real_escape_string($value) . "'";
                        }
                    }
                    
                    $sqlContent .= implode(', ', $values);
                    $sqlContent .= ");\n";
                }
                $sqlContent .= "\n";
            }
        }
        
        $sqlContent .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $sqlContent .= "COMMIT;\n";
        
        // Write to file
        if (file_put_contents($backupFile, $sqlContent)) {
            // Log the action
            logAction('Generated Database Backup', 'database_backup', null, null, json_encode([
                'filename' => $backupName,
                'size' => filesize($backupFile),
                'tables' => count($tables)
            ]));
            
            $message = "Backup created successfully: $backupName";
            $messageType = 'success';
        } else {
            $message = "Failed to create backup file.";
            $messageType = 'error';
        }
        
    } catch (Exception $e) {
        $message = "Backup failed: " . $e->getMessage();
        $messageType = 'error';
    }
}

// Handle backup download
if (isset($_GET['download']) && !empty($_GET['download'])) {
    $filename = basename($_GET['download']);
    $filepath = BACKUP_DIR . $filename;
    
    if (file_exists($filepath)) {
        // Log the download
        logAction('Downloaded Database Backup', 'database_backup', null, null, json_encode(['filename' => $filename]));
        
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit();
    } else {
        $message = "Backup file not found.";
        $messageType = 'error';
    }
}

// Handle backup deletion
if (isset($_GET['delete']) && !empty($_GET['delete'])) {
    $filename = basename($_GET['delete']);
    $filepath = BACKUP_DIR . $filename;
    
    if (file_exists($filepath)) {
        if (unlink($filepath)) {
            // Log the deletion
            logAction('Deleted Database Backup', 'database_backup', null, null, json_encode(['filename' => $filename]));
            
            $message = "Backup deleted successfully: $filename";
            $messageType = 'success';
        } else {
            $message = "Failed to delete backup.";
            $messageType = 'error';
        }
    } else {
        $message = "Backup file not found.";
        $messageType = 'error';
    }
}

// Handle backup restoration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_backup'])) {
    $filename = basename($_POST['backup_file']);
    $filepath = BACKUP_DIR . $filename;
    
    if (file_exists($filepath)) {
        try {
            // Read the SQL file
            $sql = file_get_contents($filepath);
            
            // Disable foreign key checks
            $conn->query("SET FOREIGN_KEY_CHECKS=0");
            
            // Split into individual queries
            $queries = array_filter(array_map('trim', explode(';', $sql)));
            
            $successCount = 0;
            $errorCount = 0;
            
            foreach ($queries as $query) {
                if (!empty($query) && substr($query, 0, 2) !== '--') {
                    if ($conn->query($query)) {
                        $successCount++;
                    } else {
                        $errorCount++;
                    }
                }
            }
            
            // Re-enable foreign key checks
            $conn->query("SET FOREIGN_KEY_CHECKS=1");
            
            // Log the restoration
            logAction('Restored Database Backup', 'database_backup', null, null, json_encode([
                'filename' => $filename,
                'queries_executed' => $successCount,
                'errors' => $errorCount
            ]));
            
            if ($errorCount === 0) {
                $message = "Database restored successfully from: $filename ($successCount queries executed)";
                $messageType = 'success';
            } else {
                $message = "Database partially restored: $successCount successful, $errorCount errors";
                $messageType = 'warning';
            }
            
        } catch (Exception $e) {
            $message = "Restoration failed: " . $e->getMessage();
            $messageType = 'error';
        }
    } else {
        $message = "Backup file not found.";
        $messageType = 'error';
    }
}

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['upload_backup'])) {
    $uploadedFile = $_FILES['upload_backup'];
    
    if ($uploadedFile['error'] === UPLOAD_ERR_OK) {
        $filename = 'uploaded_' . date('Y-m-d_His') . '_' . basename($uploadedFile['name']);
        $filepath = BACKUP_DIR . $filename;
        
        // Check file extension
        $fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($fileExt === 'sql') {
            if (move_uploaded_file($uploadedFile['tmp_name'], $filepath)) {
                // Log the upload
                logAction('Uploaded Database Backup', 'database_backup', null, null, json_encode([
                    'filename' => $filename,
                    'size' => filesize($filepath)
                ]));
                
                $message = "Backup file uploaded successfully: $filename";
                $messageType = 'success';
            } else {
                $message = "Failed to upload backup file.";
                $messageType = 'error';
            }
        } else {
            $message = "Invalid file type. Only .sql files are allowed.";
            $messageType = 'error';
        }
    } else {
        $message = "Upload error: " . $uploadedFile['error'];
        $messageType = 'error';
    }
}

// Get list of existing backups
$backups = [];
if (is_dir(BACKUP_DIR)) {
    $files = scandir(BACKUP_DIR, SCANDIR_SORT_DESCENDING);
    foreach ($files as $file) {
        if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'sql') {
            $filepath = BACKUP_DIR . $file;
            $backups[] = [
                'filename' => $file,
                'size' => filesize($filepath),
                'created' => filemtime($filepath)
            ];
        }
    }
}

// Get database statistics
$dbStats = [];

// Total tables
$result = $conn->query("SHOW TABLES");
$dbStats['tables'] = $result->num_rows;

// Total records
$totalRecords = 0;
$result->data_seek(0);
while ($row = $result->fetch_array()) {
    $table = $row[0];
    $countResult = $conn->query("SELECT COUNT(*) as count FROM `$table`");
    $countRow = $countResult->fetch_assoc();
    $totalRecords += $countRow['count'];
}
$dbStats['records'] = $totalRecords;

// Database size
$result = $conn->query("
    SELECT 
        SUM(data_length + index_length) as size 
    FROM information_schema.TABLES 
    WHERE table_schema = '" . DB_NAME . "'
");
$row = $result->fetch_assoc();
$dbStats['size'] = $row['size'];

// Format size function
function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Backup & Restore - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1400px; margin: 30px auto; padding: 0 20px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; display: flex; align-items: center; gap: 10px; }
        .page-subtitle { color: #7f8c8d; font-size: 14px; }
        
        .alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #d4edda; color: #155724; border-left: 4px solid #28a745; }
        .alert-error { background: #f8d7da; color: #721c24; border-left: 4px solid #dc3545; }
        .alert-warning { background: #fff3cd; color: #856404; border-left: 4px solid #ffc107; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-label { font-size: 12px; color: #7f8c8d; text-transform: uppercase; font-weight: 600; margin-bottom: 8px; }
        .stat-value { font-size: 28px; font-weight: bold; color: #2c3e50; }
        .stat-card.tables { border-left-color: #3498db; }
        .stat-card.records { border-left-color: #27ae60; }
        .stat-card.size { border-left-color: #f39c12; }
        .stat-card.backups { border-left-color: #9b59b6; }
        
        .action-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .action-card { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .action-title { font-size: 18px; font-weight: 600; color: #2c3e50; margin-bottom: 15px; display: flex; align-items: center; gap: 10px; }
        .action-desc { color: #7f8c8d; font-size: 14px; margin-bottom: 20px; }
        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-title { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
        
        .backup-table { width: 100%; border-collapse: collapse; }
        .backup-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; font-size: 12px; font-weight: 600; text-transform: uppercase; }
        .backup-table td { padding: 12px; border-bottom: 1px solid #ecf0f1; font-size: 14px; }
        .backup-table tr:hover { background-color: #f8f9fa; }
        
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
        
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 14px; font-weight: 600; color: #2c3e50; margin-bottom: 8px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #3498db; }
        
        .file-upload { border: 2px dashed #ddd; padding: 30px; text-align: center; border-radius: 8px; cursor: pointer; transition: all 0.3s; }
        .file-upload:hover { border-color: #3498db; background: #f8f9fa; }
        .file-upload input[type="file"] { display: none; }
        .file-upload-label { cursor: pointer; color: #3498db; font-weight: 600; }
        
        .warning-box { background: #fff3cd; border-left: 4px solid #ffc107; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
        .warning-box h3 { color: #856404; margin-bottom: 10px; font-size: 16px; }
        .warning-box ul { margin-left: 20px; color: #856404; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        .empty-state-text { font-size: 18px; }
        
        .action-buttons { display: flex; gap: 10px; }
        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: white; margin: 10% auto; padding: 30px; border-radius: 10px; width: 90%; max-width: 500px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); }
        .modal-header { font-size: 20px; font-weight: 600; color: #2c3e50; margin-bottom: 20px; }
        .modal-footer { display: flex; gap: 10px; justify-content: flex-end; margin-top: 20px; }
        
        @media (max-width: 768px) {
            .stats-grid { grid-template-columns: 1fr; }
            .action-grid { grid-template-columns: 1fr; }
            .action-buttons { flex-direction: column; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>💾 Database Backup & Restore</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">
                🔒 Database Management
            </div>
            <div class="page-subtitle">
                Create, manage, and restore database backups to protect your system data
            </div>
        </div>
        
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php 
                if ($messageType === 'success') echo '✅';
                elseif ($messageType === 'error') echo '❌';
                else echo '⚠️';
                ?>
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>
        
        <div class="stats-grid">
            <div class="stat-card tables">
                <div class="stat-label">Database Tables</div>
                <div class="stat-value"><?php echo number_format($dbStats['tables']); ?></div>
            </div>
            
            <div class="stat-card records">
                <div class="stat-label">Total Records</div>
                <div class="stat-value"><?php echo number_format($dbStats['records']); ?></div>
            </div>
            
            <div class="stat-card size">
                <div class="stat-label">Database Size</div>
                <div class="stat-value"><?php echo formatBytes($dbStats['size']); ?></div>
            </div>
            
            <div class="stat-card backups">
                <div class="stat-label">Available Backups</div>
                <div class="stat-value"><?php echo count($backups); ?></div>
            </div>
        </div>
        
        <div class="action-grid">
            <div class="action-card">
                <div class="action-title">
                    ➕ Create New Backup
                </div>
                <div class="action-desc">
                    Generate a complete backup of the entire database including all tables and data
                </div>
                <form method="POST" onsubmit="return confirm('Create a new database backup? This may take a few moments.');">
                    <button type="submit" name="create_backup" class="btn btn-success">
                        💾 Create Backup Now
                    </button>
                </form>
            </div>
            
            <div class="action-card">
                <div class="action-title">
                    📤 Upload Backup File
                </div>
                <div class="action-desc">
                    Upload an existing backup file (.sql) from your computer
                </div>
                <form method="POST" enctype="multipart/form-data">
                    <div class="file-upload" onclick="document.getElementById('upload_backup').click()">
                        <div style="font-size: 48px; margin-bottom: 10px;">📁</div>
                        <label class="file-upload-label">Click to select backup file (.sql)</label>
                        <input type="file" id="upload_backup" name="upload_backup" accept=".sql" onchange="this.form.submit()">
                    </div>
                </form>
            </div>
        </div>
        
        <div class="section">
            <div class="section-title">
                📦 Available Backups
            </div>
            
            <?php if (empty($backups)): ?>
                <div class="empty-state">
                    <div class="empty-state-icon">💾</div>
                    <div class="empty-state-text">No backups available</div>
                </div>
            <?php else: ?>
                <table class="backup-table">
                    <thead>
                        <tr>
                            <th>Filename</th>
                            <th>Created Date</th>
                            <th>File Size</th>
                            <th style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($backups as $backup): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($backup['filename']); ?></strong>
                                </td>
                                <td>
                                    <?php echo date('F d, Y h:i A', $backup['created']); ?>
                                </td>
                                <td>
                                    <?php echo formatBytes($backup['size']); ?>
                                </td>
                                <td style="text-align: right;">
                                    <div class="action-buttons">
                                        <a href="?download=<?php echo urlencode($backup['filename']); ?>" 
                                           class="btn btn-primary btn-sm">
                                            📥 Download
                                        </a>
                                        <button onclick="openRestoreModal('<?php echo htmlspecialchars($backup['filename']); ?>')" 
                                                class="btn btn-warning btn-sm">
                                            🔄 Restore
                                        </button>
                                        <a href="?delete=<?php echo urlencode($backup['filename']); ?>" 
                                           onclick="return confirm('Are you sure you want to delete this backup? This action cannot be undone.');"
                                           class="btn btn-danger btn-sm">
                                            🗑️ Delete
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Restore Confirmation Modal -->
    <div id="restoreModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">⚠️ Confirm Database Restoration</div>
            
            <div class="warning-box">
                <h3>⚠️ Critical Warning</h3>
                <ul>
                    <li>This will REPLACE all current database data</li>
                    <li>All recent changes since this backup will be LOST</li>
                    <li>This action CANNOT be undone</li>
                    <li>Please ensure you have a recent backup before proceeding</li>
                </ul>
            </div>
            
            <p style="margin: 20px 0;">
                Are you absolutely sure you want to restore the database from:<br>
                <strong id="restoreFilename" style="color: #e74c3c;"></strong>
            </p>
            
            <form method="POST" id="restoreForm">
                <input type="hidden" name="backup_file" id="backupFileInput">
                <div class="modal-footer">
                    <button type="button" onclick="closeRestoreModal()" class="btn btn-secondary">
                        Cancel
                    </button>
                    <button type="submit" name="restore_backup" class="btn btn-danger">
                        ⚠️ Yes, Restore Database
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        function openRestoreModal(filename) {
            document.getElementById('restoreFilename').textContent = filename;
            document.getElementById('backupFileInput').value = filename;
            document.getElementById('restoreModal').style.display = 'block';
        }
        
        function closeRestoreModal() {
            document.getElementById('restoreModal').style.display = 'none';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('restoreModal');
            if (event.target == modal) {
                closeRestoreModal();
            }
        }
        
        // Auto-dismiss alerts after 5 seconds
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