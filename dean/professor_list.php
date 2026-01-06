<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Dean's College ID
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0) {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}

// Get Dean's College Info
$collegeInfoQuery = "SELECT college_name, college_code FROM colleges WHERE id = ?";
$stmt = $conn->prepare($collegeInfoQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Filter parameters
$searchTerm = $_GET['search'] ?? '';
$roleFilter = $_GET['role'] ?? '';
$statusFilter = $_GET['status'] ?? '';

// Build query with filters
$query = "SELECT 
    u.id,
    u.user_id,
    CONCAT(u.first_name, ' ', u.last_name) as full_name,
    u.first_name,
    u.last_name,
    u.email,
    u.contact_number,
    u.role,
    u.is_active,
    u.created_at,
    COUNT(DISTINCT cs.id) as total_classes,
    SUM(cs.capacity_enrolled) as total_students,
    GROUP_CONCAT(DISTINCT d.department_name SEPARATOR ', ') as departments
FROM users u
LEFT JOIN class_sections cs ON u.id = cs.teacher_id AND cs.is_active = 1 AND cs.school_year_id = ?
LEFT JOIN departments d ON u.department_id = d.id
WHERE u.role IN ('teacher', 'professor', 'chairperson') 
AND u.college_id = ?";

$params = [$schoolYearId, $deanCollegeId];
$types = "ii";

// Add search filter
if (!empty($searchTerm)) {
    $query .= " AND (u.user_id LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $searchParam = "%$searchTerm%";
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $types .= "ssss";
}

// Add role filter
if (!empty($roleFilter)) {
    $query .= " AND u.role = ?";
    $params[] = $roleFilter;
    $types .= "s";
}

// Add status filter
if ($statusFilter !== '') {
    $query .= " AND u.is_active = ?";
    $params[] = intval($statusFilter);
    $types .= "i";
}

$query .= " GROUP BY u.id ORDER BY u.role, u.last_name, u.first_name";

$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$facultyResult = $stmt->get_result();

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total_faculty,
    SUM(CASE WHEN u.role = 'teacher' THEN 1 ELSE 0 END) as teachers,
    SUM(CASE WHEN u.role = 'professor' THEN 1 ELSE 0 END) as professors,
    SUM(CASE WHEN u.role = 'chairperson' THEN 1 ELSE 0 END) as chairpersons,
    SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) as active,
    SUM(CASE WHEN u.is_active = 0 THEN 1 ELSE 0 END) as inactive
FROM users u
WHERE u.role IN ('teacher', 'professor', 'chairperson') 
AND u.college_id = ?";

$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Handle AJAX request for faculty details
if (isset($_GET['ajax']) && $_GET['ajax'] === 'view' && isset($_GET['faculty_id'])) {
    $facultyId = intval($_GET['faculty_id']);
    
    // Get faculty details
    $detailQuery = "SELECT 
        u.*,
        col.college_name,
        d.department_name
    FROM users u
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE u.id = ? AND u.college_id = ?";
    
    $stmt = $conn->prepare($detailQuery);
    $stmt->bind_param("ii", $facultyId, $deanCollegeId);
    $stmt->execute();
    $faculty = $stmt->get_result()->fetch_assoc();
    
    // Get classes taught
    $classesQuery = "SELECT 
        cs.section_name,
        s.subject_code,
        s.subject_name,
        s.units,
        cs.year_level,
        cs.semester,
        cs.class_type,
        cs.room,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.capacity_enrolled,
        cs.max_students,
        sy.year_name,
        sy.semester as school_semester,
        sect.section_code as course_section
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    LEFT JOIN course_sections sect ON cs.course_section_id = sect.id
    WHERE cs.teacher_id = ? AND cs.is_active = 1
    ORDER BY sy.start_date DESC, cs.year_level, cs.semester";
    
    $stmt = $conn->prepare($classesQuery);
    $stmt->bind_param("i", $facultyId);
    $stmt->execute();
    $classesResult = $stmt->get_result();
    
    $classes = [];
    while ($class = $classesResult->fetch_assoc()) {
        $classes[] = $class;
    }
    
    $faculty['classes'] = $classes;
    
    header('Content-Type: application/json');
    echo json_encode($faculty);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faculty List - Dean Portal</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        
        .navbar { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); 
            color: white; 
            padding: 15px 30px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
        }
        
        .navbar h1 { font-size: 20px; }
        .navbar-left { display: flex; align-items: center; gap: 10px; }
        .navbar-right a { 
            background: rgba(255,255,255,0.2); 
            color: white; 
            padding: 8px 20px; 
            border-radius: 5px; 
            text-decoration: none; 
            transition: background 0.3s; 
        }
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }
        
        .container { margin: 30px; }
        
        .section { 
            background: white; 
            padding: 25px; 
            border-radius: 10px; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
            margin-bottom: 20px; 
        }
        
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }
        
        .college-badge { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); 
            color: white; 
            padding: 10px 20px; 
            border-radius: 8px; 
            display: inline-block; 
            font-weight: 600; 
            margin-bottom: 15px; 
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .stat-box {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
            border-radius: 10px;
            text-align: center;
            color: white;
            box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
        }
        
        .stat-box h3 {
            font-size: 14px;
            margin-bottom: 10px;
            opacity: 0.9;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .stat-box .value {
            font-size: 32px;
            font-weight: 700;
        }
        
        .filter-section { 
            display: flex; 
            gap: 15px; 
            margin-bottom: 20px; 
            flex-wrap: wrap; 
            align-items: end; 
        }
        
        .filter-group { flex: 1; min-width: 200px; }
        .filter-group label { 
            display: block; 
            margin-bottom: 5px; 
            font-weight: 500; 
            font-size: 14px; 
        }
        
        .filter-group input, .filter-group select { 
            width: 100%; 
            padding: 10px; 
            border: 2px solid #e0e0e0; 
            border-radius: 5px; 
            font-size: 14px; 
        }
        
        .filter-group input:focus, .filter-group select:focus {
            outline: none;
            border-color: #667eea;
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
        
        .btn-primary { background-color: #667eea; color: white; }  
        .btn-primary:hover { background-color: #5568d3; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        
        .faculty-list { display: flex; flex-direction: column; gap: 12px; }
        .faculty-row { 
            border: 1px solid #e0e0e0; 
            border-radius: 8px; 
            padding: 15px 20px; 
            transition: all 0.3s; 
            background: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .faculty-row:hover { 
            box-shadow: 0 2px 8px rgba(0,0,0,0.08); 
            border-color: #667eea; 
        }
        .faculty-row.inactive { 
            opacity: 0.6; 
            background-color: #fafafa; 
        }
        .faculty-main { flex: 1; display: flex; align-items: center; gap: 20px; }
        .faculty-name-block { min-width: 180px; }
        .faculty-name { 
            font-size: 16px; 
            font-weight: 700; 
            color: #333; 
            margin-bottom: 4px;
        }
        .faculty-id { font-size: 12px; color: #666; }
        .faculty-info-block { flex: 1; }
        .faculty-meta { font-size: 13px; color: #666; display: flex; gap: 15px; flex-wrap: wrap; margin-bottom: 6px; }
        .faculty-meta span { display: inline-flex; align-items: center; gap: 5px; }
        .faculty-stats-inline { display: flex; gap: 20px; font-size: 13px; color: #667eea; font-weight: 600; }
        .faculty-actions-block { display: flex; align-items: center; gap: 8px; }
        
        .badge { 
            padding: 4px 10px; 
            border-radius: 15px; 
            font-size: 11px; 
            font-weight: 600; 
            display: inline-block;
            white-space: nowrap;
        }
        
        .badge-active { background-color: #d4edda; color: #155724; }
        .badge-inactive { background-color: #f8d7da; color: #721c24; }
        .badge-teacher { background-color: #cce5ff; color: #004085; }
        .badge-professor { background-color: #e7e3ff; color: #5a3a7c; }
        .badge-chairperson { background-color: #ffe7e7; color: #9f4a4a; }
        
        .modal { 
            display: none; 
            position: fixed; 
            z-index: 1000; 
            left: 0; 
            top: 0; 
            width: 100%; 
            height: 100%; 
            background-color: rgba(0,0,0,0.5); 
            overflow-y: auto; 
        }
        
        .modal-content { 
            background-color: white; 
            margin: 30px auto; 
            padding: 0; 
            border-radius: 10px; 
            width: 90%; 
            max-width: 1000px; 
            max-height: 85vh; 
            overflow-y: auto; 
        }
        
        .modal-header { 
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 25px 30px;
            border-radius: 10px 10px 0 0;
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
        }
        
        .modal-header h3 {
            font-size: 24px;
            margin: 0;
            font-weight: 600;
        }
        
        .close-btn { 
            font-size: 32px; 
            font-weight: bold; 
            color: white; 
            cursor: pointer; 
            background: none;
            border: none;
            padding: 0;
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            transition: all 0.3s ease;
        }
        
        .close-btn:hover { background: rgba(255,255,255,0.2); transform: rotate(90deg); }
        
        .modal-body { padding: 30px; }
        
        .detail-section {
            margin-bottom: 30px;
        }
        
        .section-title {
            font-size: 18px;
            color: #667eea;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 2px solid #f0f0f0;
            font-weight: 700;
        }
        
        .detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 20px;
        }
        
        .detail-item {
            padding: 20px;
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-radius: 8px;
            border-left: 4px solid #667eea;
        }
        
        .detail-label {
            font-size: 12px;
            color: #666;
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        
        .detail-value {
            font-size: 16px;
            color: #333;
            font-weight: 600;
        }
        
        .class-list {
            display: grid;
            gap: 15px;
        }
        
        .class-item {
            padding: 20px;
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-radius: 8px;
            border-left: 4px solid #667eea;
        }
        
        .class-item-title {
            font-size: 16px;
            font-weight: 600;
            color: #667eea;
            margin-bottom: 10px;
        }
        
        .class-item-info {
            font-size: 13px;
            color: #666;
            margin-bottom: 6px;
        }
        
        .empty-state {
            text-align: center;
            padding: 40px;
            color: #999;
        }
        
        .empty-state-symbol {
            font-size: 48px;
            margin-bottom: 15px;
            opacity: 0.3;
        }
        
        @media (max-width: 768px) {
            .faculty-list { grid-template-columns: 1fr; }
            .filter-section { flex-direction: column; }
            .stats-grid { grid-template-columns: 1fr; }
            .faculty-row { flex-direction: column; align-items: stretch; }
            .faculty-main { flex-direction: column; align-items: stretch; }
            .faculty-actions-block { margin-top: 10px; justify-content: space-between; }
            .detail-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>👨‍🏫 Faculty & Staff Management</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <div class="college-badge">
                    <?php echo htmlspecialchars($collegeInfo['college_code']); ?> - <?php echo htmlspecialchars($collegeInfo['college_name']); ?>
                </div>
                <h1 class="page-title">Faculty & Staff Directory</h1>
                <p style="color: #666;">Manage teachers, professors, and chairpersons in your college</p>
            </div>
            
            <div class="stats-grid">
                <div class="stat-box">
                    <h3>Total Faculty</h3>
                    <div class="value"><?php echo number_format($stats['total_faculty']); ?></div>
                </div>
                <div class="stat-box">
                    <h3>Teachers</h3>
                    <div class="value"><?php echo number_format($stats['teachers']); ?></div>
                </div>
                <div class="stat-box">
                    <h3>Professors</h3>
                    <div class="value"><?php echo number_format($stats['professors']); ?></div>
                </div>
                <div class="stat-box">
                    <h3>Chairpersons</h3>
                    <div class="value"><?php echo number_format($stats['chairpersons']); ?></div>
                </div>
                <div class="stat-box">
                    <h3>Active</h3>
                    <div class="value"><?php echo number_format($stats['active']); ?></div>
                </div>
                <div class="stat-box">
                    <h3>Inactive</h3>
                    <div class="value"><?php echo number_format($stats['inactive']); ?></div>
                </div>
            </div>
        </div>
        
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>🔍 Search:</label>
                        <input type="text" name="search" placeholder="Name, User ID, or Email" 
                               value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                    <div class="filter-group">
                        <label>👤 Role:</label>
                        <select name="role">
                            <option value="">All Roles</option>
                            <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                            <option value="professor" <?php echo $roleFilter === 'professor' ? 'selected' : ''; ?>>Professor</option>
                            <option value="chairperson" <?php echo $roleFilter === 'chairperson' ? 'selected' : ''; ?>>Chairperson</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>📊 Status:</label>
                        <select name="status">
                            <option value="">All Status</option>
                            <option value="1" <?php echo $statusFilter === '1' ? 'selected' : ''; ?>>Active</option>
                            <option value="0" <?php echo $statusFilter === '0' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">Filter</button>
                        <a href="professor_list.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <div class="section">
            <h3 style="margin-bottom: 15px;">
                📋 Faculty Members (<?php echo $facultyResult->num_rows; ?>)
            </h3>
            
            <?php if ($facultyResult->num_rows > 0): ?>
                <div class="faculty-list">
                    <?php while ($faculty = $facultyResult->fetch_assoc()): ?>
                        <div class="faculty-row <?php echo $faculty['is_active'] ? '' : 'inactive'; ?>">
                            <div class="faculty-main">
                                <div class="faculty-name-block">
                                    <div class="faculty-name"><?php echo htmlspecialchars($faculty['full_name']); ?></div>
                                    <div class="faculty-id">ID: <?php echo htmlspecialchars($faculty['user_id']); ?></div>
                                </div>
                                <div class="faculty-info-block">
                                    <div class="faculty-meta">
                                        <span>📧 <?php echo htmlspecialchars($faculty['email']); ?></span>
                                        <?php if ($faculty['contact_number']): ?>
                                            <span>📞 <?php echo htmlspecialchars($faculty['contact_number']); ?></span>
                                        <?php endif; ?>
                                        <?php if ($faculty['departments']): ?>
                                            <span>🏢 <?php echo htmlspecialchars($faculty['departments']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="faculty-stats-inline">
                                        <span>📚 <?php echo $faculty['total_classes'] ?? 0; ?> Classes</span>
                                        <span>👥 <?php echo $faculty['total_students'] ?? 0; ?> Students</span>
                                    </div>
                                </div>
                            </div>
                            <div class="faculty-actions-block">
                                <div>
                                    <span class="badge badge-<?php echo $faculty['role']; ?>">
                                        <?php echo ucfirst($faculty['role']); ?>
                                    </span>
                                    <span class="badge badge-<?php echo $faculty['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $faculty['is_active'] ? '✓ Active' : '✕ Inactive'; ?>
                                    </span>
                                </div>
                                <button class="btn btn-primary btn-sm" 
                                        onclick="viewFaculty(<?php echo $faculty['id']; ?>)"
                                        style="margin-top: 8px;">
                                    👁️ View Details
                                </button>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-symbol">👨‍🏫</div>
                    <p>No faculty members found matching your criteria</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <div id="facultyModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>👨‍🏫 Faculty Details</h3>
                <button class="close-btn" onclick="closeModal()">&times;</button>
            </div>
            <div class="modal-body" id="modalBody">
                <div style="text-align: center; padding: 40px;">
                    <span style="font-size: 48px; color: #667eea;">⏳</span>
                    <p style="margin-top: 15px; color: #666; font-size: 16px;">Loading faculty details...</p>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        function viewFaculty(facultyId) {
            const modal = document.getElementById('facultyModal');
            const modalBody = document.getElementById('modalBody');
            
            modal.style.display = 'block';
            modalBody.innerHTML = `
                <div style="text-align: center; padding: 40px;">
                    <span style="font-size: 48px; color: #667eea;">⏳</span>
                    <p style="margin-top: 15px; color: #666; font-size: 16px;">Loading faculty details...</p>
                </div>
            `;
            
            fetch(`professor_list.php?ajax=view&faculty_id=${facultyId}`)
                .then(response => response.json())
                .then(data => {
                    if (data) {
                        let html = `
                            <div class="detail-section">
                                <h3 class="section-title">👤 Personal Information</h3>
                                <div class="detail-grid">
                                    <div class="detail-item">
                                        <div class="detail-label">Full Name</div>
                                        <div class="detail-value">${data.first_name} ${data.last_name}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">User ID</div>
                                        <div class="detail-value">${data.user_id}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Email</div>
                                        <div class="detail-value">${data.email}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Contact Number</div>
                                        <div class="detail-value">${data.contact_number || 'N/A'}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Role</div>
                                        <div class="detail-value">
                                            <span class="badge badge-${data.role}">${data.role.charAt(0).toUpperCase() + data.role.slice(1)}</span>
                                        </div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Status</div>
                                        <div class="detail-value">
                                            <span class="badge badge-${data.is_active == 1 ? 'active' : 'inactive'}">
                                                ${data.is_active == 1 ? '✓ Active' : '✕ Inactive'}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="detail-section">
                                <h3 class="section-title">🏛️ Academic Information</h3>
                                <div class="detail-grid">
                                    <div class="detail-item">
                                        <div class="detail-label">College</div>
                                        <div class="detail-value">${data.college_name || 'N/A'}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Department</div>
                                        <div class="detail-value">${data.department_name || 'N/A'}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Date of Birth</div>
                                        <div class="detail-value">${data.date_of_birth ? formatDate(data.date_of_birth) : 'N/A'}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Address</div>
                                        <div class="detail-value">${data.address || 'N/A'}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="detail-section">
                                <h3 class="section-title">📚 Teaching Load</h3>
                        `;
                        
                        if (data.classes && data.classes.length > 0) {
                            html += '<div class="class-list">';
                            data.classes.forEach(cls => {
                                html += `
                                    <div class="class-item">
                                        <div class="class-item-title">
                                            ${cls.subject_code} - ${cls.section_name}
                                        </div>
                                        <div class="class-item-info">
                                            <strong>Subject:</strong> ${cls.subject_name} (${cls.units} units)
                                        </div>
                                        <div class="class-item-info">
                                            <strong>Type:</strong> 
                                            <span class="badge badge-${cls.class_type}">
                                                ${cls.class_type.replace('_', ' ').toUpperCase()}
                                            </span>
                                        </div>
                                        <div class="class-item-info">
                                            <strong>Year/Semester:</strong> Year ${cls.year_level}, Semester ${cls.semester}
                                        </div>
                                        ${cls.course_section ? `
                                        <div class="class-item-info">
                                            <strong>Section:</strong> ${cls.course_section}
                                        </div>
                                        ` : ''}
                                        <div class="class-item-info">
                                            <strong>School Year:</strong> ${cls.year_name} - ${cls.school_semester}
                                        </div>
                                        ${cls.room ? `
                                        <div class="class-item-info">
                                            <strong>Room:</strong> ${cls.room}
                                        </div>
                                        ` : ''}
                                        ${cls.schedule_day ? `
                                        <div class="class-item-info">
                                            <strong>Schedule:</strong> ${cls.schedule_day}, 
                                            ${formatTime(cls.schedule_time_start)} - ${formatTime(cls.schedule_time_end)}
                                        </div>
                                        ` : ''}
                                        <div class="class-item-info">
                                            <strong>Enrolled:</strong> ${cls.capacity_enrolled} / ${cls.max_students} students
                                        </div>
                                    </div>
                                `;
                            });
                            html += '</div>';
                        } else {
                            html += `
                                <div class="empty-state">
                                    <div class="empty-state-symbol">📚</div>
                                    <p>No active classes assigned</p>
                                </div>
                            `;
                        }
                        
                        html += `
                            </div>
                            
                            <div class="detail-section">
                                <h3 class="section-title">ℹ️ Account Information</h3>
                                <div class="detail-grid">
                                    <div class="detail-item">
                                        <div class="detail-label">Created At</div>
                                        <div class="detail-value">${formatDateTime(data.created_at)}</div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Last Updated</div>
                                        <div class="detail-value">${formatDateTime(data.updated_at)}</div>
                                    </div>
                                </div>
                            </div>
                        `;
                        
                        modalBody.innerHTML = html;
                    } else {
                        modalBody.innerHTML = `
                            <div class="empty-state">
                                <div class="empty-state-symbol">⚠️</div>
                                <p>Failed to load faculty details</p>
                            </div>
                        `;
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    modalBody.innerHTML = `
                        <div class="empty-state">
                            <div class="empty-state-symbol">⚠️</div>
                            <p>Error loading faculty details</p>
                        </div>
                    `;
                });
        }
        
        function closeModal() {
            document.getElementById('facultyModal').style.display = 'none';
        }
        
        window.onclick = function(event) {
            const modal = document.getElementById('facultyModal');
            if (event.target == modal) {
                closeModal();
            }
        }
        
        function formatDate(dateString) {
            const options = { year: 'numeric', month: 'long', day: 'numeric' };
            return new Date(dateString).toLocaleDateString('en-US', options);
        }
        
        function formatDateTime(dateString) {
            const options = { 
                year: 'numeric', 
                month: 'short', 
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            };
            return new Date(dateString).toLocaleDateString('en-US', options);
        }
        
        function formatTime(timeString) {
            if (!timeString) return '';
            const [hours, minutes] = timeString.split(':');
            const hour = parseInt(hours);
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const displayHour = hour % 12 || 12;
            return `${displayHour}:${minutes} ${ampm}`;
        }
        
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeModal();
            }
        });
    </script>
</body>
</html>