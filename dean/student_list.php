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

// Get all courses in dean's college for filtering
$coursesQuery = "SELECT id, course_code, course_name FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name";
$stmt = $conn->prepare($coursesQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$coursesResult = $stmt->get_result();

// Pagination settings
$itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Filter parameters
$searchTerm = $_GET['search'] ?? '';
$courseFilter = $_GET['course'] ?? '';
$yearFilter = $_GET['year'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$sectionFilter = $_GET['section'] ?? '';

// Build query with filters
$query = "SELECT 
    u.id,
    u.student_number,
    u.user_id,
    CONCAT(u.first_name, ' ', u.last_name) as full_name,
    u.email,
    u.school_email,
    u.contact_number,
    u.year_level,
    u.semester,
    u.academic_status,
    u.course_section,
    u.admission_year,
    c.course_code,
    c.course_name,
    sas.gpa,
    sas.total_units_earned,
    sas.is_enrolled,
    sas.enrollment_date
FROM users u
LEFT JOIN courses c ON u.course_id = c.id
LEFT JOIN student_academic_status sas ON u.id = sas.student_id
WHERE u.role = 'student' 
AND u.is_active = 1 
AND u.college_id = ?";

$params = [$deanCollegeId];
$types = "i";

// Add search filter
if (!empty($searchTerm)) {
    $query .= " AND (u.student_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $searchParam = "%$searchTerm%";
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
    $types .= "ssss";
}

// Add course filter
if (!empty($courseFilter)) {
    $query .= " AND u.course_id = ?";
    $params[] = $courseFilter;
    $types .= "i";
}

// Add year level filter
if (!empty($yearFilter)) {
    $query .= " AND u.year_level = ?";
    $params[] = $yearFilter;
    $types .= "i";
}

// Add status filter
if (!empty($statusFilter)) {
    $query .= " AND u.academic_status = ?";
    $params[] = $statusFilter;
    $types .= "s";
}

// Add section filter
if (!empty($sectionFilter)) {
    $query .= " AND u.course_section LIKE ?";
    $params[] = "%$sectionFilter%";
    $types .= "s";
}

// Get total count for pagination
$countQuery = str_replace("SELECT 
    u.id,
    u.student_number,
    u.user_id,
    CONCAT(u.first_name, ' ', u.last_name) as full_name,
    u.email,
    u.school_email,
    u.contact_number,
    u.year_level,
    u.semester,
    u.academic_status,
    u.course_section,
    u.admission_year,
    c.course_code,
    c.course_name,
    sas.gpa,
    sas.total_units_earned,
    sas.is_enrolled,
    sas.enrollment_date", "SELECT COUNT(*) as total", $query);
$stmt = $conn->prepare($countQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$totalResult = $stmt->get_result();
$totalRows = $totalResult->fetch_assoc()['total'];
$totalPages = ceil($totalRows / $itemsPerPage);

// Add pagination to main query
$query .= " ORDER BY u.student_number ASC LIMIT ? OFFSET ?";
$params[] = $itemsPerPage;
$params[] = $offset;
$types .= "ii";

$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$studentsResult = $stmt->get_result();

// Get statistics
$statsQuery = "SELECT 
    COUNT(*) as total_students,
    SUM(CASE WHEN u.year_level = 1 THEN 1 ELSE 0 END) as first_year,
    SUM(CASE WHEN u.year_level = 2 THEN 1 ELSE 0 END) as second_year,
    SUM(CASE WHEN u.year_level = 3 THEN 1 ELSE 0 END) as third_year,
    SUM(CASE WHEN u.year_level = 4 THEN 1 ELSE 0 END) as fourth_year,
    SUM(CASE WHEN u.year_level >= 5 THEN 1 ELSE 0 END) as fifth_year,
    SUM(CASE WHEN sas.is_enrolled = 1 THEN 1 ELSE 0 END) as enrolled,
    SUM(CASE WHEN sas.is_enrolled = 0 OR sas.is_enrolled IS NULL THEN 1 ELSE 0 END) as not_enrolled
FROM users u
LEFT JOIN student_academic_status sas ON u.id = sas.student_id
WHERE u.role = 'student' AND u.is_active = 1 AND u.college_id = ?";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("i", $deanCollegeId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

// Handle AJAX request for student details
if (isset($_GET['ajax']) && $_GET['ajax'] === 'view' && isset($_GET['student_id'])) {
    $studentId = intval($_GET['student_id']);
    $detailQuery = "SELECT 
        u.*,
        c.course_code,
        c.course_name,
        c.program_duration,
        col.college_name,
        sas.*
    FROM users u
    LEFT JOIN courses c ON u.course_id = c.id
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.id = ? AND u.college_id = ?";
    
    $stmt = $conn->prepare($detailQuery);
    $stmt->bind_param("ii", $studentId, $deanCollegeId);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();
    
    header('Content-Type: application/json');
    echo json_encode($student);
    exit;
}

// Build URL for pagination with filters
function buildPaginationUrl($page) {
    $params = $_GET;
    $params['page'] = $page;
    return '?' . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student List - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; min-height: 100vh; }
        
        .navbar { 
            background: linear-gradient(135deg, #16a085 0%, #138d75 100%); 
            color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); position: sticky; top: 0; z-index: 100;
        }
        .navbar h1 { font-size: 20px; color: white; margin: 0; }
        .navbar-left { display:flex; align-items:center; gap:10px; }
        .navbar-left img { height: 40px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        
        .btn-back { 
            background: rgba(255,255,255,0.2); 
            color: white; padding: 8px 15px; border-radius: 5px;
            text-decoration: none; transition: background 0.3s; 
            font-weight: 600; display: flex; align-items: center; gap: 8px;
        }
        .btn-back:hover { background: rgba(255,255,255,0.3); }
        
        .container { max-width: 1600px; margin: 30px auto; padding: 0 30px; }
        
        .page-header { 
            background: white;
            padding: 30px; border-radius: 10px; margin-bottom: 30px; 
            box-shadow: 0 4px 15px rgba(0,0,0,0.1); 
            border-left: 6px solid #16a085;
        }
        .page-header h2 { 
            font-size: 28px; color: #16a085; margin-bottom: 5px; 
            font-weight: 700;
        }
        .page-header p { font-size: 16px; color: #666; }
        
        .stats-grid { 
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); 
            gap: 20px; 
            margin-bottom: 30px; 
        }
        .stat-box { 
            background: white;
            padding: 25px; border-radius: 10px; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
            text-align: center; 
            border-left: 4px solid #16a085;
            transition: transform 0.3s;
        }
        .stat-box:hover { transform: translateY(-3px); }
        
        .stat-box h3 { 
            font-size: 14px; 
            color: #666; 
            margin-bottom: 10px; 
            text-transform: uppercase;
            font-weight: 600;
        }
        .stat-box .value { 
            font-size: 30px; 
            font-weight: bold; 
            color: #16a085; 
        }
        .stat-box .value.enrolled-value { color: #27ae60; }
        .stat-box .value.not-enrolled-value { color: #e74c3c; }

        .filter-section { 
            background: white; 
            padding: 25px; 
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
            margin-bottom: 30px; 
        }
        .filter-grid { 
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); 
            gap: 15px; 
            margin-bottom: 15px; 
        }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 14px; font-weight: 600; color: #555; }
        .form-control { 
            padding: 10px; 
            border: 1px solid #e0e0e0; 
            border-radius: 5px;
            font-size: 14px; 
            transition: border-color 0.3s ease; 
        }
        .form-control:focus { outline: none; border-color: #16a085; }
        
        .filter-actions { display: flex; gap: 10px; margin-top: 20px; }
        
        .btn { 
            padding: 10px 20px; 
            border-radius: 5px;
            border: none; 
            font-size: 14px; 
            font-weight: 600; 
            cursor: pointer; 
            transition: all 0.3s ease; 
            display: inline-flex; 
            align-items: center; 
            gap: 8px;
            text-decoration: none;
        }
        .btn-primary { 
            background-color: #16a085; 
            color: white; 
        }
        .btn-primary:hover { background-color: #138d75; transform: translateY(-1px); box-shadow: 0 2px 5px rgba(0,0,0,0.2); }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-secondary:hover { background: #5a6268; transform: translateY(-1px); box-shadow: 0 2px 5px rgba(0,0,0,0.2); }
        
        .table-section { 
            background: white; 
            padding: 25px; 
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1); 
        }
        .table-header { 
            display: flex; justify-content: space-between;
            align-items: center; margin-bottom: 20px; 
            padding-bottom: 15px; border-bottom: 2px solid #f0f0f0;
        }
        .table-header h3 { font-size: 20px; color: #333; font-weight: 600; }
        
        .table-container { overflow-x: auto; border-radius: 5px; }
        .table { width: 100%; border-collapse: collapse; min-width: 1000px; }
        
        .table thead { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); }
        .table th { 
            padding: 12px; text-align: left; font-weight: 600; color: white;
            font-size: 14px; white-space: nowrap; 
        }
        .table td { 
            padding: 12px;
            border-bottom: 1px solid #f0f0f0; font-size: 14px; 
        }
        .table tbody tr:hover { background-color: #f8f9ff; }
        
        .badge { 
            padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600;
            display: inline-flex; align-items: center; gap: 5px; text-transform: capitalize;
        }
        .badge-regular { background: #d4edda; color: #155724; }
        .badge-irregular { background: #fff3cd; color: #856404; }
        .badge-probation { background: #f8d7da; color: #721c24; }
        .badge-enrolled { background: #d1ecf1; color: #0c5460; }
        .badge-not-enrolled { background: #e2e3e5; color: #383d41; }
        .badge-declined { background: #f8d7da; color: #721c24; }
        
        .btn-action { 
            padding: 6px 12px; border-radius: 5px; border: none; font-size: 13px;
            font-weight: 600; cursor: pointer; transition: all 0.3s ease; text-decoration: none; 
            display: inline-flex; align-items: center; gap: 5px;
        }
        .btn-view { background-color: #3498db; color: white; }
        .btn-view:hover { background-color: #2980b9; transform: translateY(-1px); }
        
        .pagination { 
            display: flex; justify-content: center; align-items: center; gap: 10px; 
            margin-top: 20px; padding-top: 15px; border-top: 1px solid #e0e0e0; 
        }
        .pagination a, .pagination span { 
            padding: 8px 12px; border: 1px solid #e0e0e0; border-radius: 5px; 
            text-decoration: none; color: #333; transition: all 0.3s; 
        }
        .pagination a:hover { background-color: #16a085; color: white; border-color: #16a085; }
        .pagination .active { background-color: #16a085; color: white; border-color: #16a085; font-weight: 600; }
        .pagination .disabled { opacity: 0.5; cursor: not-allowed; pointer-events: none; }
        
        .empty-state { text-align: center; padding: 40px 20px; color: #999; }
        .empty-state .symbol { font-size: 40px; margin-bottom: 10px; opacity: 0.3; display: block; }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; 
            background: rgba(0, 0, 0, 0.6); backdrop-filter: blur(4px); }
        .modal-content { background: white; margin: 30px auto; padding: 0; border-radius: 10px;
            max-width: 1000px; max-height: 90vh; overflow-y: auto; box-shadow: 0 10px 30px rgba(0,0,0,0.3); }
        .modal-header { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 25px;
            border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h3 { font-size: 24px; margin: 0; font-weight: 600; }
        .close { color: white; font-size: 32px; font-weight: bold; cursor: pointer; background: none;
            border: none; padding: 0; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; 
            border-radius: 50%; transition: all 0.3s ease; }
        .close:hover { background: rgba(255,255,255,0.2); transform: rotate(90deg); }
        .modal-body { padding: 30px; }
        .info-section { margin-bottom: 30px; }
        .info-section-title { 
            font-size: 18px; color: #16a085; margin-bottom: 15px; 
            font-weight: 700; padding-bottom: 10px; border-bottom: 2px solid #e0e0e0; 
        }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; }
        .info-card { 
            padding: 20px; background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%); 
            border-radius: 8px; border-left: 4px solid #16a085; 
        }
        .info-label { font-size: 12px; color: #666; margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 600; }
        .info-value { font-size: 16px; color: #333; font-weight: 600; }
        
        @media (max-width: 768px) {
            .container { margin: 20px auto; padding: 0 15px; }
            .filter-grid, .stats-grid { grid-template-columns: 1fr; }
            .modal-content { margin: 15px; max-width: 100%; }
            .table th, .table td { padding: 10px; font-size: 13px; }
            .page-header h2 { font-size: 24px; }
            .info-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo">
            <h1>Student List</h1>
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="btn-back">
                ← Back to Dashboard
            </a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h2>College: <?php echo htmlspecialchars($collegeInfo['college_name']); ?></h2>
            <p>Complete list of active students enrolled in your college (Code: <?php echo htmlspecialchars($collegeInfo['college_code']); ?>)</p>
        </div>
        
        <div class="stats-grid">
            <div class="stat-box" style="border-left-color: #3498db;">
                <h3>Total Students</h3>
                <div class="value" style="color: #3498db;"><?php echo number_format($stats['total_students']); ?></div>
            </div>
            <div class="stat-box">
                <h3>1st Year</h3>
                <div class="value"><?php echo number_format($stats['first_year']); ?></div>
            </div>
            <div class="stat-box">
                <h3>2nd Year</h3>
                <div class="value"><?php echo number_format($stats['second_year']); ?></div>
            </div>
            <div class="stat-box">
                <h3>3rd Year</h3>
                <div class="value"><?php echo number_format($stats['third_year']); ?></div>
            </div>
            <div class="stat-box">
                <h3>4th Year</h3>
                <div class="value"><?php echo number_format($stats['fourth_year']); ?></div>
            </div>
            <div class="stat-box">
                <h3>5th Year+</h3>
                <div class="value"><?php echo number_format($stats['fifth_year']); ?></div>
            </div>
            <div class="stat-box" style="border-left-color: #27ae60;">
                <h3>Enrolled</h3>
                <div class="value enrolled-value"><?php echo number_format($stats['enrolled']); ?></div>
            </div>
            <div class="stat-box" style="border-left-color: #e74c3c;">
                <h3>Not Enrolled</h3>
                <div class="value not-enrolled-value"><?php echo number_format($stats['not_enrolled']); ?></div>
            </div>
        </div>
        
        <div class="filter-section">
            <form method="GET" action="">
                <div class="filter-grid">
                    <div class="form-group">
                        <label>Search</label>
                        <input type="text" name="search" class="form-control" 
                               placeholder="Student number, name, email..." 
                               value="<?php echo htmlspecialchars($searchTerm); ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Course</label>
                        <select name="course" class="form-control">
                            <option value="">All Courses</option>
                            <?php 
                                $coursesResult->data_seek(0);
                                while ($course = $coursesResult->fetch_assoc()): 
                            ?>
                                <option value="<?php echo $course['id']; ?>" 
                                    <?php echo ($courseFilter == $course['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code']) . " - " . htmlspecialchars($course['course_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Year Level</label>
                        <select name="year" class="form-control">
                            <option value="">All Years</option>
                            <option value="1" <?php echo ($yearFilter == '1') ? 'selected' : ''; ?>>1st Year</option>
                            <option value="2" <?php echo ($yearFilter == '2') ? 'selected' : ''; ?>>2nd Year</option>
                            <option value="3" <?php echo ($yearFilter == '3') ? 'selected' : ''; ?>>3rd Year</option>
                            <option value="4" <?php echo ($yearFilter == '4') ? 'selected' : ''; ?>>4th Year</option>
                            <option value="5" <?php echo ($yearFilter == '5') ? 'selected' : ''; ?>>5th Year</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Academic Status</label>
                        <select name="status" class="form-control">
                            <option value="">All Status</option>
                            <option value="regular" <?php echo ($statusFilter == 'regular') ? 'selected' : ''; ?>>Regular</option>
                            <option value="irregular" <?php echo ($statusFilter == 'irregular') ? 'selected' : ''; ?>>Irregular</option>
                            <option value="probation" <?php echo ($statusFilter == 'probation') ? 'selected' : ''; ?>>Probation</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label>Section</label>
                        <input type="text" name="section" class="form-control" 
                               placeholder="e.g., BSCPE-1" 
                               value="<?php echo htmlspecialchars($sectionFilter); ?>">
                    </div>
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">
                        🔍 Filter
                    </button>
                    <a href="student_list.php" class="btn btn-secondary">
                        Clear Filters
                    </a>
                </div>
            </form>
        </div>
        
        <div class="table-section">
            <div class="table-header">
                <h3>Student Records (<?php echo number_format($totalRows); ?> students - Page <?php echo $currentPage; ?> of <?php echo $totalPages; ?>)</h3>
            </div>
            
            <?php if ($studentsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student Number</th>
                                <th>Full Name</th>
                                <th>Course</th>
                                <th>Year & Section</th>
                                <th>Email</th>
                                <th>Contact</th>
                                <th>GPA</th>
                                <th>Status</th>
                                <th>Enrolled</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($student = $studentsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($student['student_number'] ?? ""); ?></strong></td>
                                    <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <td><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></td>
                                    <td>
                                        <?php 
                                            echo $student['year_level'] ? "Year " . $student['year_level'] : 'N/A';
                                            if ($student['course_section']) {
                                                echo " - " . htmlspecialchars($student['course_section']);
                                            }
                                        ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($student['email']); ?></td>
                                    <td><?php echo htmlspecialchars($student['contact_number'] ?? 'N/A'); ?></td>
                                    <td>
                                        <?php 
                                            if ($student['gpa']) {
                                                echo number_format($student['gpa'], 2);
                                            } else {
                                                echo '<span style="color: #999;">N/A</span>';
                                            }
                                        ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $student['academic_status']; ?>">
                                            <?php echo ucfirst($student['academic_status']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($student['is_enrolled']): ?>
                                            <span class="badge badge-enrolled">
                                                ✓ Yes
                                            </span>
                                        <?php else: ?>
                                            <span class="badge badge-not-enrolled">
                                                ✕ No
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <button onclick="viewStudent(<?php echo $student['id']; ?>)" class="btn-action btn-view">
                                            👁️ View
                                        </button>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                
                <?php if ($totalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($currentPage > 1): ?>
                            <a href="<?php echo buildPaginationUrl($currentPage - 1); ?>">« Previous</a>
                        <?php else: ?>
                            <span class="disabled">« Previous</span>
                        <?php endif; ?>
                        
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <?php if ($i == $currentPage): ?>
                                <span class="active"><?php echo $i; ?></span>
                            <?php else: ?>
                                <a href="<?php echo buildPaginationUrl($i); ?>"><?php echo $i; ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>
                        
                        <?php if ($currentPage < $totalPages): ?>
                            <a href="<?php echo buildPaginationUrl($currentPage + 1); ?>">Next »</a>
                        <?php else: ?>
                            <span class="disabled">Next »</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="empty-state">
                    <span class="symbol">👤</span>
                    <p>No students found matching your criteria</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <div id="studentModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3>📋 Student Details</h3>
                <button class="close" onclick="closeModal()">&times;</button>
            </div>
            <div class="modal-body" id="modalBody">
                <div style="text-align: center; padding: 40px;">
                    <span style="font-size: 48px; color: #16a085;">⏳</span>
                    <p style="margin-top: 15px; color: #666; font-size: 16px;">Loading student details...</p>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        function viewStudent(studentId) {
            const modal = document.getElementById('studentModal');
            const modalBody = document.getElementById('modalBody');
            
            modal.style.display = 'block';
            modalBody.innerHTML = `
                <div style="text-align: center; padding: 40px;">
                    <span style="font-size: 48px; color: #16a085;">⏳</span>
                    <p style="margin-top: 15px; color: #666; font-size: 16px;">Loading student details...</p>
                </div>
            `;
            
            fetch(`student_list.php?ajax=view&student_id=${studentId}`)
                .then(response => response.json())
                .then(data => {
                    if (data) {
                        modalBody.innerHTML = `
                            <div class="info-section">
                                <div class="info-section-title">👤 Personal Information</div>
                                <div class="info-grid">
                                    <div class="info-card">
                                        <div class="info-label">Student Number</div>
                                        <div class="info-value">${data.student_number || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Full Name</div>
                                        <div class="info-value">${data.first_name} ${data.last_name}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Email</div>
                                        <div class="info-value">${data.email}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">School Email</div>
                                        <div class="info-value">${data.school_email || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Contact Number</div>
                                        <div class="info-value">${data.contact_number || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Date of Birth</div>
                                        <div class="info-value">${data.date_of_birth ? formatDate(data.date_of_birth) : 'N/A'}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="info-section">
                                <div class="info-section-title">🎓 Academic Information</div>
                                <div class="info-grid">
                                    <div class="info-card">
                                        <div class="info-label">College</div>
                                        <div class="info-value">${data.college_name || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Course</div>
                                        <div class="info-value">${data.course_code || 'N/A'} - ${data.course_name || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Year Level</div>
                                        <div class="info-value">${data.year_level ? 'Year ' + data.year_level : 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Semester</div>
                                        <div class="info-value">${data.semester ? data.semester + (data.semester == 1 ? 'st' : 'nd') + ' Semester' : 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Section</div>
                                        <div class="info-value">${data.course_section || 'Not Assigned'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Academic Status</div>
                                        <div class="info-value">
                                            <span class="badge badge-${data.academic_status}">${data.academic_status ? data.academic_status.charAt(0).toUpperCase() + data.academic_status.slice(1) : 'N/A'}</span>
                                        </div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Admission Year</div>
                                        <div class="info-value">${data.admission_year || 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Program Duration</div>
                                        <div class="info-value">${data.program_duration ? data.program_duration + ' Years' : 'N/A'}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="info-section">
                                <div class="info-section-title">📊 Academic Performance</div>
                                <div class="info-grid">
                                    <div class="info-card">
                                        <div class="info-label">Current GPA</div>
                                        <div class="info-value" style="color: #16a085; font-size: 24px;">${data.gpa ? parseFloat(data.gpa).toFixed(2) : 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Total Units Earned</div>
                                        <div class="info-value" style="color: #16a085; font-size: 24px;">${data.total_units_earned || 0} units</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Enrollment Status</div>
                                        <div class="info-value">
                                            ${data.is_enrolled == 1 ?
                                                '<span class="badge badge-enrolled">✓ Enrolled</span>' : 
                                                '<span class="badge badge-not-enrolled">✕ Not Enrolled</span>'}
                                        </div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Enrollment Date</div>
                                        <div class="info-value">${data.enrollment_date ? formatDate(data.enrollment_date) : 'N/A'}</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="info-section">
                                <div class="info-section-title">🔐 Account Information</div>
                                <div class="info-grid">
                                    <div class="info-card">
                                        <div class="info-label">User ID</div>
                                        <div class="info-value">${data.user_id}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Account Status</div>
                                        <div class="info-value">
                                            ${data.is_active == 1 ?
                                                '<span class="badge badge-regular">Active</span>' : 
                                                '<span class="badge badge-declined">Inactive</span>'}
                                        </div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Created At</div>
                                        <div class="info-value">${data.created_at ? formatDateTime(data.created_at) : 'N/A'}</div>
                                    </div>
                                    <div class="info-card">
                                        <div class="info-label">Last Updated</div>
                                        <div class="info-value">${data.updated_at ? formatDateTime(data.updated_at) : 'N/A'}</div>
                                    </div>
                                </div>
                            </div>
                        `;
                    } else {
                        modalBody.innerHTML = `
                            <div class="empty-state">
                                <span class="symbol">⚠️</span>
                                <p>Failed to load student details</p>
                            </div>
                        `;
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    modalBody.innerHTML = `
                        <div class="empty-state">
                            <span class="symbol">⚠️</span>
                            <p>Error loading student details</p>
                        </div>
                    `;
                });
        }
        
        function closeModal() {
            document.getElementById('studentModal').style.display = 'none';
        }
        
        window.onclick = function(event) {
            const modal = document.getElementById('studentModal');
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
        
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeModal();
            }
        });
    </script>
</body>
</html>