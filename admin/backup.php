<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Handle export requests
if (isset($_GET['export'])) {
    $exportType = sanitize($_GET['export']);
    $format = isset($_GET['format']) ? sanitize($_GET['format']) : 'csv';
    
    // Set headers for download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $exportType . '_' . date('Y-m-d_His') . '.csv');
    
    $output = fopen('php://output', 'w');
    
    switch ($exportType) {
        case 'users':
            $query = "SELECT user_id, email, first_name, last_name, role, contact_number, is_active, created_at FROM users ORDER BY role, last_name";
            break;
        case 'students':
            $query = "SELECT user_id, email, first_name, last_name, contact_number, date_of_birth, address, is_active FROM users WHERE role = 'student' ORDER BY last_name";
            break;
        case 'teachers':
            $query = "SELECT user_id, email, first_name, last_name, contact_number, is_active FROM users WHERE role = 'teacher' ORDER BY last_name";
            break;
        case 'courses':
            $query = "SELECT course_code, course_name, department, description, is_active FROM courses ORDER BY course_code";
            break;
        case 'subjects':
            $query = "SELECT subject_code, subject_name, units, description, is_active FROM subjects ORDER BY subject_code";
            break;
        case 'enrollments':
            $query = "SELECT 
                u.user_id as student_id,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                s.subject_code,
                s.subject_name,
                cs.section_name,
                e.enrollment_date,
                e.status,
                sy.year_name,
                sy.semester
                FROM enrollments e
                INNER JOIN users u ON e.student_id = u.id
                INNER JOIN class_sections cs ON e.class_section_id = cs.id
                INNER JOIN subjects s ON cs.subject_id = s.id
                INNER JOIN school_years sy ON cs.school_year_id = sy.id
                ORDER BY u.last_name, s.subject_code";
            break;
        case 'grades':
            $query = "SELECT 
                u.user_id as student_id,
                CONCAT(u.first_name, ' ', u.last_name) as student_name,
                s.subject_code,
                s.subject_name,
                cs.section_name,
                g.midterm_grade,
                g.final_grade,
                g.overall_grade,
                g.letter_grade,
                g.is_finalized,
                sy.year_name,
                sy.semester
                FROM grades g
                INNER JOIN enrollments e ON g.enrollment_id = e.id
                INNER JOIN users u ON e.student_id = u.id
                INNER JOIN class_sections cs ON e.class_section_id = cs.id
                INNER JOIN subjects s ON cs.subject_id = s.id
                INNER JOIN school_years sy ON cs.school_year_id = sy.id
                ORDER BY u.last_name, s.subject_code";
            break;
        default:
            exit('Invalid export type');
    }
    
    $result = $db->query($query);
    
    if ($result && $result->num_rows > 0) {
        // Output column headings
        $firstRow = $result->fetch_assoc();
        fputcsv($output, array_keys($firstRow));
        
        // Output first row
        fputcsv($output, $firstRow);
        
        // Output remaining rows
        while ($row = $result->fetch_assoc()) {
            fputcsv($output, $row);
        }
    }
    
    fclose($output);
    logAction('Exported Data', 'system', null, null, ['export_type' => $exportType]);
    exit();
}

// Get database statistics
$statsQuery = "SELECT 
    (SELECT COUNT(*) FROM users) as total_users,
    (SELECT COUNT(*) FROM users WHERE role = 'student') as total_students,
    (SELECT COUNT(*) FROM users WHERE role = 'teacher') as total_teachers,
    (SELECT COUNT(*) FROM courses) as total_courses,
    (SELECT COUNT(*) FROM subjects) as total_subjects,
    (SELECT COUNT(*) FROM class_sections) as total_classes,
    (SELECT COUNT(*) FROM enrollments) as total_enrollments,
    (SELECT COUNT(*) FROM grades) as total_grades,
    (SELECT COUNT(*) FROM audit_logs) as total_audit_logs";

$statsResult = $db->query($statsQuery);
$stats = $statsResult->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup & Export - <?php echo SITE_NAME; ?></title>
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
            background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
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
            max-width: 1200px;
            margin: 30px auto;
            padding: 0 30px;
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
        
        .alert-info {
            background-color: #d1ecf1;
            color: #0c5460;
            border: 1px solid #bee5eb;
        }
        
        .alert-warning {
            background-color: #fff3cd;
            color: #856404;
            border: 1px solid #ffeaa7;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
        }
        
        .stat-box {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            text-align: center;
            border-left: 4px solid #e74c3c;
        }
        
        .stat-label {
            font-size: 12px;
            color: #666;
            margin-bottom: 8px;
            text-transform: uppercase;
            font-weight: 600;
        }
        
        .stat-value {
            font-size: 32px;
            font-weight: bold;
            color: #e74c3c;
        }
        
        .export-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
        }
        
        .export-card {
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            padding: 20px;
            transition: all 0.3s;
        }
        
        .export-card:hover {
            border-color: #27ae60;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
        }
        
        .export-icon {
            font-size: 48px;
            margin-bottom: 15px;
        }
        
        .export-name {
            font-size: 18px;
            font-weight: 600;
            color: #333;
            margin-bottom: 8px;
        }
        
        .export-desc {
            font-size: 14px;
            color: #666;
            margin-bottom: 15px;
        }
        
        .export-count {
            font-size: 24px;
            font-weight: bold;
            color: #27ae60;
            margin-bottom: 15px;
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
            width: 100%;
            text-align: center;
        }
        
        .btn-success {
            background-color: #27ae60;
            color: white;
        }
        
        .btn-success:hover {
            background-color: #229954;
        }
        
        .info-box {
            background: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 5px;
        }
        
        .info-box h4 {
            margin-bottom: 10px;
            color: #0c5460;
        }
        
        .info-box ul {
            margin-left: 20px;
        }
        
        .info-box li {
            margin-bottom: 5px;
            color: #0c5460;
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <h1>💾 Backup & Export</h1>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Database Backup & Export</h1>
                <p style="color: #666;">Export system data for backup or external analysis</p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="alert alert-info">
                <strong>ℹ️ Export Information:</strong><br>
                All exports are in CSV format and can be opened in Excel, Google Sheets, or any spreadsheet application.
                Exports include all current data from the database at the time of download.
            </div>
            
            <div class="info-box">
                <h4>📋 Recommended Backup Schedule:</h4>
                <ul>
                    <li>Export all data at the end of each semester</li>
                    <li>Export grades after finalization</li>
                    <li>Keep backups in a secure location</li>
                    <li>Verify backup files can be opened successfully</li>
                </ul>
            </div>
        </div>
        
        <!-- Database Statistics -->
        <div class="section">
            <h3 style="margin-bottom: 20px;">📊 Database Statistics</h3>
            <div class="stats-grid">
                <div class="stat-box">
                    <div class="stat-label">Total Users</div>
                    <div class="stat-value"><?php echo number_format($stats['total_users']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Students</div>
                    <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Teachers</div>
                    <div class="stat-value"><?php echo number_format($stats['total_teachers']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Courses</div>
                    <div class="stat-value"><?php echo number_format($stats['total_courses']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Subjects</div>
                    <div class="stat-value"><?php echo number_format($stats['total_subjects']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Classes</div>
                    <div class="stat-value"><?php echo number_format($stats['total_classes']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Enrollments</div>
                    <div class="stat-value"><?php echo number_format($stats['total_enrollments']); ?></div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Grade Records</div>
                    <div class="stat-value"><?php echo number_format($stats['total_grades']); ?></div>
                </div>
            </div>
        </div>
        
        <!-- Export Options -->
        <div class="section">
            <h3 style="margin-bottom: 20px;">📥 Export Data</h3>
            
            <div class="export-grid">
                <div class="export-card">
                    <div class="export-icon">👥</div>
                    <div class="export-name">All Users</div>
                    <div class="export-desc">Export all user accounts (students, teachers, admins)</div>
                    <div class="export-count"><?php echo number_format($stats['total_users']); ?> records</div>
                    <a href="?export=users&format=csv" class="btn btn-success" onclick="return confirm('Export all user data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">🎓</div>
                    <div class="export-name">Students Only</div>
                    <div class="export-desc">Export student information and contact details</div>
                    <div class="export-count"><?php echo number_format($stats['total_students']); ?> records</div>
                    <a href="?export=students&format=csv" class="btn btn-success" onclick="return confirm('Export student data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">👨‍🏫</div>
                    <div class="export-name">Teachers Only</div>
                    <div class="export-desc">Export teacher information and contact details</div>
                    <div class="export-count"><?php echo number_format($stats['total_teachers']); ?> records</div>
                    <a href="?export=teachers&format=csv" class="btn btn-success" onclick="return confirm('Export teacher data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">📚</div>
                    <div class="export-name">Courses</div>
                    <div class="export-desc">Export all course/program information</div>
                    <div class="export-count"><?php echo number_format($stats['total_courses']); ?> records</div>
                    <a href="?export=courses&format=csv" class="btn btn-success" onclick="return confirm('Export course data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">📖</div>
                    <div class="export-name">Subjects</div>
                    <div class="export-desc">Export all subject/course information</div>
                    <div class="export-count"><?php echo number_format($stats['total_subjects']); ?> records</div>
                    <a href="?export=subjects&format=csv" class="btn btn-success" onclick="return confirm('Export subject data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">📝</div>
                    <div class="export-name">Enrollments</div>
                    <div class="export-desc">Export student enrollment records</div>
                    <div class="export-count"><?php echo number_format($stats['total_enrollments']); ?> records</div>
                    <a href="?export=enrollments&format=csv" class="btn btn-success" onclick="return confirm('Export enrollment data?')">
                        📥 Export CSV
                    </a>
                </div>
                
                <div class="export-card">
                    <div class="export-icon">📊</div>
                    <div class="export-name">All Grades</div>
                    <div class="export-desc">Export complete grade records with student info</div>
                    <div class="export-count"><?php echo number_format($stats['total_grades']); ?> records</div>
                    <a href="?export=grades&format=csv" class="btn btn-success" onclick="return confirm('Export all grade data?')">
                        📥 Export CSV
                    </a>
                </div>
            </div>
        </div>
        
        <!-- Backup Instructions -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">⚙️ Manual Database Backup (via cPanel)</h3>
            <div class="alert alert-warning">
                <strong>⚠️ Important:</strong> For complete database backup including structure and all data, use cPanel's phpMyAdmin:
                <ol style="margin-left: 20px; margin-top: 10px;">
                    <li>Log in to your cPanel account</li>
                    <li>Open phpMyAdmin</li>
                    <li>Select your database: <strong><?php echo DB_NAME; ?></strong></li>
                    <li>Click on "Export" tab</li>
                    <li>Select "Quick" export method</li>
                    <li>Choose "SQL" format</li>
                    <li>Click "Go" to download the backup file</li>
                </ol>
                <p style="margin-top: 10px;">
                    <strong>💡 Tip:</strong> Name your backup file with the date (e.g., backup_2025-01-15.sql) for easy identification.
                </p>
            </div>
        </div>
        
        <!-- Last Export Info -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">📅 Export Log</h3>
            <?php
            $logQuery = "SELECT * FROM audit_logs 
                        WHERE action LIKE '%Export%' 
                        ORDER BY created_at DESC 
                        LIMIT 10";
            $logResult = $db->query($logQuery);
            ?>
            
            <?php if ($logResult && $logResult->num_rows > 0): ?>
                <table style="width: 100%; border-collapse: collapse;">
                    <thead style="background: #f8f9fa;">
                        <tr>
                            <th style="padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6;">Date & Time</th>
                            <th style="padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6;">User</th>
                            <th style="padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6;">Action</th>
                            <th style="padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6;">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($log = $logResult->fetch_assoc()): ?>
                            <?php
                            $logUser = "SELECT CONCAT(first_name, ' ', last_name) as name FROM users WHERE id = " . intval($log['user_id']);
                            $logUserResult = $db->query($logUser);
                            $userName = $logUserResult ? $logUserResult->fetch_assoc()['name'] : 'Unknown';
                            ?>
                            <tr style="border-bottom: 1px solid #f0f0f0;">
                                <td style="padding: 10px;"><?php echo formatDate($log['created_at'], 'M d, Y g:i A'); ?></td>
                                <td style="padding: 10px;"><?php echo $userName; ?></td>
                                <td style="padding: 10px;"><?php echo $log['action']; ?></td>
                                <td style="padding: 10px;">
                                    <?php 
                                    if ($log['new_values']) {
                                        $details = json_decode($log['new_values'], true);
                                        echo isset($details['export_type']) ? ucfirst($details['export_type']) : 'N/A';
                                    }
                                    ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="color: #999; text-align: center; padding: 20px;">No export history found</p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>