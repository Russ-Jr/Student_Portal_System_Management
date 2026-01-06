<?php
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();

// Pagination settings
$recordsPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 50;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $recordsPerPage;

// Filter parameters
$filterUser = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;
$filterAction = isset($_GET['action']) ? trim($_GET['action']) : '';
$filterTable = isset($_GET['table_name']) ? trim($_GET['table_name']) : '';
$filterRole = isset($_GET['role']) ? trim($_GET['role']) : '';
$filterDateFrom = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$filterDateTo = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';

// Export functionality
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    // Build WHERE clause for export
    $whereConditions = [];
    $params = [];
    $types = '';
    
    if ($filterUser) {
        $whereConditions[] = "al.user_id = ?";
        $params[] = $filterUser;
        $types .= 'i';
    }
    if ($filterAction) {
        $whereConditions[] = "al.action LIKE ?";
        $params[] = "%$filterAction%";
        $types .= 's';
    }
    if ($filterTable) {
        $whereConditions[] = "al.table_name = ?";
        $params[] = $filterTable;
        $types .= 's';
    }
    if ($filterRole) {
        $whereConditions[] = "u.role = ?";
        $params[] = $filterRole;
        $types .= 's';
    }
    if ($filterDateFrom) {
        $whereConditions[] = "DATE(al.created_at) >= ?";
        $params[] = $filterDateFrom;
        $types .= 's';
    }
    if ($filterDateTo) {
        $whereConditions[] = "DATE(al.created_at) <= ?";
        $params[] = $filterDateTo;
        $types .= 's';
    }
    if ($searchTerm) {
        $whereConditions[] = "(al.action LIKE ? OR al.table_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR al.ip_address LIKE ?)";
        $params[] = "%$searchTerm%";
        $params[] = "%$searchTerm%";
        $params[] = "%$searchTerm%";
        $params[] = "%$searchTerm%";
        $types .= 'ssss';
    }
    
    $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";
    
    $exportQuery = "
        SELECT 
            al.id,
            al.user_id,
            CONCAT(u.first_name, ' ', u.last_name) as user_name,
            u.role,
            al.action,
            al.table_name,
            al.record_id,
            al.ip_address,
            al.created_at
        FROM audit_logs al
        LEFT JOIN users u ON al.user_id = u.id
        $whereClause
        ORDER BY al.created_at DESC
    ";
    
    $stmt = $conn->prepare($exportQuery);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    
    // Generate CSV
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="audit_logs_' . date('Y-m-d_His') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Log ID', 'User ID', 'User Name', 'Role', 'Action', 'Table', 'Record ID', 'IP Address', 'Timestamp']);
    
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['id'],
            $row['user_id'] ?? 'N/A',
            $row['user_name'] ?? 'System',
            $row['role'] ?? 'N/A',
            $row['action'],
            $row['table_name'] ?? 'N/A',
            $row['record_id'] ?? 'N/A',
            $row['ip_address'],
            $row['created_at']
        ]);
    }
    
    fclose($output);
    exit();
}

// Get total count with filters
$countWhereConditions = [];
$countParams = [];
$countTypes = '';

if ($filterUser) {
    $countWhereConditions[] = "al.user_id = ?";
    $countParams[] = $filterUser;
    $countTypes .= 'i';
}
if ($filterAction) {
    $countWhereConditions[] = "al.action LIKE ?";
    $countParams[] = "%$filterAction%";
    $countTypes .= 's';
}
if ($filterTable) {
    $countWhereConditions[] = "al.table_name = ?";
    $countParams[] = $filterTable;
    $countTypes .= 's';
}
if ($filterRole) {
    $countWhereConditions[] = "u.role = ?";
    $countParams[] = $filterRole;
    $countTypes .= 's';
}
if ($filterDateFrom) {
    $countWhereConditions[] = "DATE(al.created_at) >= ?";
    $countParams[] = $filterDateFrom;
    $countTypes .= 's';
}
if ($filterDateTo) {
    $countWhereConditions[] = "DATE(al.created_at) <= ?";
    $countParams[] = $filterDateTo;
    $countTypes .= 's';
}
if ($searchTerm) {
    $countWhereConditions[] = "(al.action LIKE ? OR al.table_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR al.ip_address LIKE ?)";
    $countParams[] = "%$searchTerm%";
    $countParams[] = "%$searchTerm%";
    $countParams[] = "%$searchTerm%";
    $countParams[] = "%$searchTerm%";
    $countTypes .= 'ssss';
}

$countWhereClause = !empty($countWhereConditions) ? "WHERE " . implode(" AND ", $countWhereConditions) : "";

$countQuery = "
    SELECT COUNT(*) as total 
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    $countWhereClause
";

$countStmt = $conn->prepare($countQuery);
if (!empty($countParams)) {
    $countStmt->bind_param($countTypes, ...$countParams);
}
$countStmt->execute();
$totalRecords = $countStmt->get_result()->fetch_assoc()['total'];
$totalPages = ceil($totalRecords / $recordsPerPage);

// Build main query with filters
$whereConditions = [];
$params = [];
$types = '';

if ($filterUser) {
    $whereConditions[] = "al.user_id = ?";
    $params[] = $filterUser;
    $types .= 'i';
}
if ($filterAction) {
    $whereConditions[] = "al.action LIKE ?";
    $params[] = "%$filterAction%";
    $types .= 's';
}
if ($filterTable) {
    $whereConditions[] = "al.table_name = ?";
    $params[] = $filterTable;
    $types .= 's';
}
if ($filterRole) {
    $whereConditions[] = "u.role = ?";
    $params[] = $filterRole;
    $types .= 's';
}
if ($filterDateFrom) {
    $whereConditions[] = "DATE(al.created_at) >= ?";
    $params[] = $filterDateFrom;
    $types .= 's';
}
if ($filterDateTo) {
    $whereConditions[] = "DATE(al.created_at) <= ?";
    $params[] = $filterDateTo;
    $types .= 's';
}
if ($searchTerm) {
    $whereConditions[] = "(al.action LIKE ? OR al.table_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR al.ip_address LIKE ?)";
    $params[] = "%$searchTerm%";
    $params[] = "%$searchTerm%";
    $params[] = "%$searchTerm%";
    $params[] = "%$searchTerm%";
    $types .= 'ssss';
}

$whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";

$params[] = $recordsPerPage;
$params[] = $offset;
$types .= 'ii';

$query = "
    SELECT 
        al.*,
        CONCAT(u.first_name, ' ', u.last_name) as user_name,
        u.role as user_role,
        u.user_id as username
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    $whereClause
    ORDER BY al.created_at DESC
    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$logsResult = $stmt->get_result();

// Get distinct actions for filter dropdown
$actionsQuery = "SELECT DISTINCT action FROM audit_logs WHERE action IS NOT NULL ORDER BY action";
$actionsResult = $conn->query($actionsQuery);

// Get distinct tables for filter dropdown
$tablesQuery = "SELECT DISTINCT table_name FROM audit_logs WHERE table_name IS NOT NULL ORDER BY table_name";
$tablesResult = $conn->query($tablesQuery);

// Get users for filter dropdown
$usersQuery = "
    SELECT DISTINCT u.id, CONCAT(u.first_name, ' ', u.last_name) as name, u.role
    FROM users u
    INNER JOIN audit_logs al ON u.id = al.user_id
    ORDER BY name
";
$usersResult = $conn->query($usersQuery);

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_logs,
        COUNT(DISTINCT user_id) as unique_users,
        COUNT(DISTINCT table_name) as affected_tables,
        COUNT(DISTINCT DATE(created_at)) as active_days
    FROM audit_logs
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
";
$stats = $conn->query($statsQuery)->fetch_assoc();

// Get top actions today
$topActionsQuery = "
    SELECT action, COUNT(*) as count
    FROM audit_logs
    WHERE DATE(created_at) = CURDATE()
    GROUP BY action
    ORDER BY count DESC
    LIMIT 5
";
$topActionsResult = $conn->query($topActionsQuery);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Audit Logs - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .back-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 16px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .back-btn:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1600px; margin: 30px auto; padding: 0 20px; }
        
        .page-header { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-title { font-size: 28px; color: #2c3e50; margin-bottom: 10px; display: flex; align-items: center; gap: 10px; }
        .page-subtitle { color: #7f8c8d; font-size: 14px; }
        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 20px; }
        .stat-card { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); border-left: 4px solid #3498db; }
        .stat-label { font-size: 12px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 8px; }
        .stat-value { font-size: 32px; font-weight: bold; color: #2c3e50; }
        
        .filter-section { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .filter-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; }
        .filter-title { font-size: 18px; font-weight: 600; color: #2c3e50; }
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 12px; font-weight: 600; color: #555; margin-bottom: 5px; text-transform: uppercase; }
        .form-group input, .form-group select { padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
        .form-group input:focus, .form-group select:focus { outline: none; border-color: #3498db; }
        .filter-actions { display: flex; gap: 10px; margin-top: 15px; }
        
        .table-section { background: white; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow: hidden; }
        .table-header { padding: 20px; border-bottom: 2px solid #ecf0f1; display: flex; justify-content: space-between; align-items: center; }
        .table-title { font-size: 20px; font-weight: 600; color: #2c3e50; }
        .table-actions { display: flex; gap: 10px; }
        
        .logs-table { width: 100%; border-collapse: collapse; }
        .logs-table th { background: #f8f9fa; padding: 15px; text-align: left; font-size: 12px; font-weight: 600; color: #555; text-transform: uppercase; border-bottom: 2px solid #dee2e6; }
        .logs-table td { padding: 15px; border-bottom: 1px solid #ecf0f1; font-size: 14px; color: #2c3e50; }
        .logs-table tr:hover { background-color: #f8f9fa; }
        
        .action-badge { display: inline-block; padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
        .action-badge.login { background: #d4edda; color: #155724; }
        .action-badge.logout { background: #f8d7da; color: #721c24; }
        .action-badge.create { background: #d1ecf1; color: #0c5460; }
        .action-badge.update { background: #fff3cd; color: #856404; }
        .action-badge.delete { background: #f5c6cb; color: #721c24; }
        .action-badge.default { background: #e2e3e5; color: #383d41; }
        
        .role-badge { display: inline-block; padding: 4px 10px; border-radius: 15px; font-size: 11px; font-weight: 600; }
        .role-badge.admin { background: #6c757d; color: white; }
        .role-badge.registrar { background: #17a2b8; color: white; }
        .role-badge.dean { background: #28a745; color: white; }
        .role-badge.chairperson { background: #ffc107; color: #333; }
        .role-badge.teacher { background: #007bff; color: white; }
        .role-badge.student { background: #9b59b6; color: white; }
        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; transition: all 0.3s; }
        .btn-primary { background-color: #3498db; color: white; }
        .btn-primary:hover { background-color: #2980b9; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-secondary { background-color: #95a5a6; color: white; }
        .btn-secondary:hover { background-color: #7f8c8d; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .pagination { display: flex; justify-content: center; align-items: center; gap: 5px; padding: 20px; background: white; border-top: 1px solid #ecf0f1; }
        .pagination a, .pagination span { padding: 8px 12px; border: 1px solid #ddd; border-radius: 5px; text-decoration: none; color: #2c3e50; transition: all 0.3s; }
        .pagination a:hover { background: #3498db; color: white; border-color: #3498db; }
        .pagination .active { background: #3498db; color: white; border-color: #3498db; font-weight: 600; }
        .pagination .disabled { opacity: 0.5; cursor: not-allowed; }
        
        .details-btn { background: #ecf0f1; color: #2c3e50; padding: 4px 10px; border-radius: 4px; font-size: 11px; font-weight: 600; border: none; cursor: pointer; transition: background 0.3s; }
        .details-btn:hover { background: #bdc3c7; }
        
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; justify-content: center; align-items: center; }
        .modal.active { display: flex; }
        .modal-content { background: white; padding: 30px; border-radius: 10px; max-width: 800px; width: 90%; max-height: 80vh; overflow-y: auto; }
        .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .modal-title { font-size: 20px; font-weight: 600; color: #2c3e50; }
        .modal-close { background: none; border: none; font-size: 24px; cursor: pointer; color: #95a5a6; }
        .modal-close:hover { color: #2c3e50; }
        .detail-grid { display: grid; grid-template-columns: 150px 1fr; gap: 15px; }
        .detail-label { font-weight: 600; color: #7f8c8d; }
        .detail-value { color: #2c3e50; word-break: break-word; }
        .json-display { background: #f8f9fa; padding: 15px; border-radius: 5px; border-left: 3px solid #3498db; font-family: monospace; font-size: 12px; white-space: pre-wrap; word-wrap: break-word; max-height: 300px; overflow-y: auto; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #95a5a6; }
        .empty-state-icon { font-size: 64px; margin-bottom: 20px; }
        
        .top-actions { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .top-actions-title { font-size: 16px; font-weight: 600; color: #2c3e50; margin-bottom: 15px; }
        .action-item { display: flex; justify-content: space-between; align-items: center; padding: 10px; background: #f8f9fa; border-radius: 5px; margin-bottom: 8px; }
        .action-name { font-weight: 600; color: #2c3e50; }
        .action-count { background: #3498db; color: white; padding: 4px 10px; border-radius: 15px; font-size: 12px; font-weight: 600; }
        
        @media (max-width: 768px) {
            .filter-grid { grid-template-columns: 1fr; }
            .stats-grid { grid-template-columns: 1fr; }
            .logs-table { font-size: 12px; }
            .logs-table th, .logs-table td { padding: 10px 5px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>System Audit Logs</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <div class="page-title">
                📜 System Audit Logs
            </div>
            <div class="page-subtitle">
                Complete activity history and system audit trail • 
                <strong>Active School Year:</strong> <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'No Active School Year'; ?>
            </div>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Logs (30 Days)</div>
                <div class="stat-value"><?php echo number_format($stats['total_logs']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Active Users</div>
                <div class="stat-value"><?php echo number_format($stats['unique_users']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Affected Tables</div>
                <div class="stat-value"><?php echo number_format($stats['affected_tables']); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Active Days</div>
                <div class="stat-value"><?php echo number_format($stats['active_days']); ?></div>
            </div>
        </div>
        
        <?php if ($topActionsResult->num_rows > 0): ?>
        <div class="top-actions">
            <div class="top-actions-title">🔥 Top Activities Today</div>
            <?php while ($action = $topActionsResult->fetch_assoc()): ?>
                <div class="action-item">
                    <span class="action-name"><?php echo htmlspecialchars($action['action']); ?></span>
                    <span class="action-count"><?php echo $action['count']; ?></span>
                </div>
            <?php endwhile; ?>
        </div>
        <?php endif; ?>
        
        <div class="filter-section">
            <div class="filter-header">
                <div class="filter-title">🔍 Filter & Search</div>
            </div>
            <form method="GET" action="">
                <div class="filter-grid">
                    <div class="form-group">
                        <label>Search</label>
                        <input type="text" name="search" placeholder="Search action, table, user, IP..." value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>User</label>
                        <select name="user_id">
                            <option value="">All Users</option>
                            <?php 
                            $usersResult->data_seek(0);
                            while ($userOption = $usersResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $userOption['id']; ?>" <?php echo $filterUser == $userOption['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($userOption['name'] . ' (' . ucfirst($userOption['role']) . ')'); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Action Type</label>
                        <select name="action">
                            <option value="">All Actions</option>
                            <?php 
                            $actionsResult->data_seek(0);
                            while ($actionOption = $actionsResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo htmlspecialchars($actionOption['action']); ?>" <?php echo $filterAction == $actionOption['action'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($actionOption['action']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Table Name</label>
                        <select name="table_name">
                            <option value="">All Tables</option>
                            <?php 
                            $tablesResult->data_seek(0);
                            while ($tableOption = $tablesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo htmlspecialchars($tableOption['table_name']); ?>" <?php echo $filterTable == $tableOption['table_name'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($tableOption['table_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>User Role</label>
                        <select name="role">
                            <option value="">All Roles</option>
                            <option value="admin" <?php echo $filterRole == 'admin' ? 'selected' : ''; ?>>Admin</option>
                            <option value="registrar" <?php echo $filterRole == 'registrar' ? 'selected' : ''; ?>>Registrar</option>
                            <option value="dean" <?php echo $filterRole == 'dean' ? 'selected' : ''; ?>>Dean</option>
                            <option value="chairperson" <?php echo $filterRole == 'chairperson' ? 'selected' : ''; ?>>Chairperson</option>
                            <option value="teacher" <?php echo $filterRole == 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                            <option value="student" <?php echo $filterRole == 'student' ? 'selected' : ''; ?>>Student</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Date From</label>
                        <input type="date" name="date_from" value="<?php echo htmlspecialchars($filterDateFrom); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Date To</label>
                        <input type="date" name="date_to" value="<?php echo htmlspecialchars($filterDateTo); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Records Per Page</label>
                        <select name="per_page">
                            <option value="25" <?php echo $recordsPerPage == 25 ? 'selected' : ''; ?>>25</option>
                            <option value="50" <?php echo $recordsPerPage == 50 ? 'selected' : ''; ?>>50</option>
                            <option value="100" <?php echo $recordsPerPage == 100 ? 'selected' : ''; ?>>100</option>
                            <option value="200" <?php echo $recordsPerPage == 200 ? 'selected' : ''; ?>>200</option>
                        </select>
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Apply Filters</button>
                    <a href="audit_logs.php" class="btn btn-secondary">Reset</a>
                    <button type="submit" name="export" value="csv" class="btn btn-success">Export to CSV</button>
                </div>
            </form>
        </div>
        
        <div class="table-section">
            <div class="table-header">
                <div class="table-title">Activity Logs</div>
                <div class="table-actions">
                    <span style="color: #666; font-size: 14px;">Showing <?php echo $logsResult->num_rows; ?> records</span>
                </div>
            </div>
            
            <div style="overflow-x: auto;">
                <table class="logs-table">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th>Action</th>
                            <th>Table / Record</th>
                            <th>IP Address</th>
                            <th>Timestamp</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($logsResult->num_rows > 0): ?>
                            <?php while ($log = $logsResult->fetch_assoc()): ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 600;"><?php echo htmlspecialchars($log['user_name'] ?? 'System'); ?></div>
                                        <div style="font-size: 11px; color: #7f8c8d;"><?php echo htmlspecialchars($log['username'] ?? 'N/A'); ?></div>
                                    </td>
                                    <td>
                                        <span class="role-badge <?php echo htmlspecialchars($log['user_role'] ?? 'default'); ?>">
                                            <?php echo htmlspecialchars(ucfirst($log['user_role'] ?? 'System')); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php
                                        $actionClass = 'default';
                                        if (stripos($log['action'], 'login') !== false) $actionClass = 'login';
                                        elseif (stripos($log['action'], 'logout') !== false) $actionClass = 'logout';
                                        elseif (stripos($log['action'], 'create') !== false || stripos($log['action'], 'add') !== false) $actionClass = 'create';
                                        elseif (stripos($log['action'], 'update') !== false || stripos($log['action'], 'edit') !== false) $actionClass = 'update';
                                        elseif (stripos($log['action'], 'delete') !== false || stripos($log['action'], 'remove') !== false) $actionClass = 'delete';
                                        ?>
                                        <span class="action-badge <?php echo $actionClass; ?>">
                                            <?php echo htmlspecialchars($log['action']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div><?php echo htmlspecialchars($log['table_name'] ?? '-'); ?></div>
                                        <?php if ($log['record_id']): ?>
                                            <div style="font-size: 11px; color: #7f8c8d;">ID: <?php echo htmlspecialchars($log['record_id']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($log['ip_address']); ?></td>
                                    <td><?php echo date('M d, Y g:i:s A', strtotime($log['created_at'])); ?></td>
                                    <td>
                                        <?php if ($log['old_values'] || $log['new_values']): ?>
                                            <button type="button" class="details-btn" onclick='showDetails(<?php echo json_encode($log); ?>)'>View</button>
                                        <?php else: ?>
                                            <span style="color: #ccc;">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="empty-state">
                                    <div class="empty-state-icon">📭</div>
                                    <p>No audit logs found matching your criteria.</p>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                    <a href="?page=1&<?php echo http_build_query(array_merge($_GET, ['page' => 1])); ?>">First</a>
                    <a href="?page=<?php echo $page - 1; ?>&<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">Prev</a>
                <?php endif; ?>
                
                <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                
                <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?>&<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">Next</a>
                    <a href="?page=<?php echo $totalPages; ?>&<?php echo http_build_query(array_merge($_GET, ['page' => $totalPages])); ?>">Last</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Details Modal -->
    <div id="detailsModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title">Log Details</h3>
                <button type="button" class="modal-close" onclick="closeModal()">&times;</button>
            </div>
            <div id="modalBody">
                <!-- Content will be injected here -->
            </div>
        </div>
    </div>
    
    <script>
        function showDetails(log) {
            const modal = document.getElementById('detailsModal');
            const modalBody = document.getElementById('modalBody');
            
            let oldValues = log.old_values ? tryParseJSON(log.old_values) : null;
            let newValues = log.new_values ? tryParseJSON(log.new_values) : null;
            
            let content = `
                <div class="detail-grid">
                    <div class="detail-label">Action</div>
                    <div class="detail-value">${escapeHtml(log.action)}</div>
                    
                    <div class="detail-label">User</div>
                    <div class="detail-value">${escapeHtml(log.user_name || 'System')} (${escapeHtml(log.user_role || 'N/A')})</div>
                    
                    <div class="detail-label">Table</div>
                    <div class="detail-value">${escapeHtml(log.table_name || 'N/A')}</div>
                    
                    <div class="detail-label">Record ID</div>
                    <div class="detail-value">${escapeHtml(log.record_id || 'N/A')}</div>
                    
                    <div class="detail-label">Date/Time</div>
                    <div class="detail-value">${new Date(log.created_at).toLocaleString()}</div>
                    
                    <div class="detail-label">IP Address</div>
                    <div class="detail-value">${escapeHtml(log.ip_address)}</div>
                </div>
                <hr style="margin: 20px 0; border: 0; border-top: 1px solid #eee;">
            `;
            
            if (oldValues) {
                content += `
                    <div style="margin-bottom: 15px;">
                        <h4 style="margin-bottom: 10px; color: #e74c3c;">Old Values</h4>
                        <div class="json-display">${escapeHtml(JSON.stringify(oldValues, null, 2))}</div>
                    </div>
                `;
            }
            
            if (newValues) {
                content += `
                    <div style="margin-bottom: 15px;">
                        <h4 style="margin-bottom: 10px; color: #27ae60;">New Values</h4>
                        <div class="json-display">${escapeHtml(JSON.stringify(newValues, null, 2))}</div>
                    </div>
                `;
            }
            
            modalBody.innerHTML = content;
            modal.classList.add('active');
        }
        
        function closeModal() {
            document.getElementById('detailsModal').classList.remove('active');
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('detailsModal');
            if (event.target == modal) {
                closeModal();
            }
        }
        
        function tryParseJSON(jsonString) {
            try {
                if (!jsonString) return null;
                // If it's explicitly "NULL" string or actual null
                if (jsonString === 'NULL' || jsonString === null) return null;
                
                // If it's already an object
                if (typeof jsonString === 'object') return jsonString;
                
                return JSON.parse(jsonString);
            } catch (e) {
                return jsonString;
            }
        }
        
        function escapeHtml(text) {
            if (text == null) return '';
            return String(text)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }
    </script>
</body>
</html>