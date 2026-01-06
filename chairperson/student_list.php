<?php
require_once '../config.php';
startSecureSession();
requireRole(['chairperson']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Chairperson's College ID and Course ID
$chairCollegeId = $user['college_id'] ?? 0;
$chairCourseId = $user['course_id'] ?? 0;

if ($chairCollegeId <= 0 || $chairCourseId <= 0) {
    die("Error: Chairperson account is not properly assigned to a college and course. Please contact the system administrator.");
}

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Get Chairperson's Course Info
$courseQuery = "
    SELECT 
        c.college_name, 
        c.college_code,
        co.course_code,
        co.course_name,
        co.program_duration
    FROM colleges c
    INNER JOIN courses co ON c.id = co.college_id
    WHERE c.id = ? AND co.id = ?
";
$stmt = $conn->prepare($courseQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$courseInfo = $stmt->get_result()->fetch_assoc();

// Pagination
$itemsPerPage = 15;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($page - 1) * $itemsPerPage;

// Get filter parameters
$filterYearLevel = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$filterSemester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$filterSection = isset($_GET['section']) ? trim($_GET['section']) : '';
$filterStatus = isset($_GET['status']) ? trim($_GET['status']) : '';
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';

// Count total for pagination
$countQuery = "
    SELECT COUNT(*) as total
    FROM users u
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
";

$countParams = [$chairCollegeId, $chairCourseId];
$countTypes = "ii";

if ($filterYearLevel > 0) {
    $countQuery .= " AND u.year_level = ?";
    $countParams[] = $filterYearLevel;
    $countTypes .= "i";
}

if ($filterSemester > 0) {
    $countQuery .= " AND u.semester = ?";
    $countParams[] = $filterSemester;
    $countTypes .= "i";
}

if (!empty($filterSection)) {
    $countQuery .= " AND u.course_section = ?";
    $countParams[] = $filterSection;
    $countTypes .= "s";
}

if (!empty($filterStatus)) {
    if ($filterStatus === 'enrolled') {
        $countQuery .= " AND EXISTS (SELECT 1 FROM student_academic_status sas WHERE sas.student_id = u.id AND sas.is_enrolled = 1 AND sas.school_year_id = ?)";
        $countParams[] = $schoolYearId;
        $countTypes .= "i";
    } elseif ($filterStatus === 'not_enrolled') {
        $countQuery .= " AND NOT EXISTS (SELECT 1 FROM student_academic_status sas WHERE sas.student_id = u.id AND sas.is_enrolled = 1 AND sas.school_year_id = ?)";
        $countParams[] = $schoolYearId;
        $countTypes .= "i";
    } else {
        $countQuery .= " AND u.academic_status = ?";
        $countParams[] = $filterStatus;
        $countTypes .= "s";
    }
}

if (!empty($searchTerm)) {
    $countQuery .= " AND (
        u.student_number LIKE ? OR
        u.user_id LIKE ? OR
        u.first_name LIKE ? OR
        u.last_name LIKE ? OR
        CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR
        u.email LIKE ?
    )";
    $searchWildcard = "%$searchTerm%";
    $countParams = array_merge($countParams, array_fill(0, 6, $searchWildcard));
    $countTypes .= "ssssss";
}

$stmt = $conn->prepare($countQuery);
$stmt->bind_param($countTypes, ...$countParams);
$stmt->execute();
$totalStudents = $stmt->get_result()->fetch_assoc()['total'];
$totalPages = ceil($totalStudents / $itemsPerPage);

// Build query for students
$studentsQuery = "
    SELECT 
        u.id,
        u.student_number,
        u.user_id,
        CONCAT(u.first_name, ' ', u.last_name) as full_name,
        u.first_name,
        u.last_name,
        u.email,
        u.school_email,
        u.contact_number,
        u.year_level,
        u.semester,
        u.course_section,
        u.academic_status,
        u.admission_year,
        u.date_of_birth,
        u.address,
        sas.gpa,
        sas.total_units_earned,
        sas.total_units_enrolled,
        sas.is_enrolled,
        sas.enrollment_date,
        sa.photo_path,
        COUNT(DISTINCT e.id) as total_enrollments
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    LEFT JOIN enrollments e ON u.id = e.student_id AND e.status = 'enrolled'
    LEFT JOIN student_applications sa ON u.student_number = sa.student_number
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
";

$params = [$schoolYearId, $chairCollegeId, $chairCourseId];
$types = "iii";

if ($filterYearLevel > 0) {
    $studentsQuery .= " AND u.year_level = ?";
    $params[] = $filterYearLevel;
    $types .= "i";
}

if ($filterSemester > 0) {
    $studentsQuery .= " AND u.semester = ?";
    $params[] = $filterSemester;
    $types .= "i";
}

if (!empty($filterSection)) {
    $studentsQuery .= " AND u.course_section = ?";
    $params[] = $filterSection;
    $types .= "s";
}

if (!empty($filterStatus)) {
    if ($filterStatus === 'enrolled') {
        $studentsQuery .= " AND sas.is_enrolled = 1";
    } elseif ($filterStatus === 'not_enrolled') {
        $studentsQuery .= " AND (sas.is_enrolled = 0 OR sas.is_enrolled IS NULL)";
    } else {
        $studentsQuery .= " AND u.academic_status = ?";
        $params[] = $filterStatus;
        $types .= "s";
    }
}

if (!empty($searchTerm)) {
    $studentsQuery .= " AND (
        u.student_number LIKE ? OR
        u.user_id LIKE ? OR
        u.first_name LIKE ? OR
        u.last_name LIKE ? OR
        CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR
        u.email LIKE ?
    )";
    $params = array_merge($params, array_fill(0, 6, $searchWildcard));
    $types .= "ssssss";
}

$studentsQuery .= " GROUP BY u.id ORDER BY u.year_level, u.course_section, u.last_name, u.first_name LIMIT ? OFFSET ?";
$params[] = $itemsPerPage;
$params[] = $offset;
$types .= "ii";

$stmt = $conn->prepare($studentsQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$studentsResult = $stmt->get_result();

// Get unique course sections for filter
$sectionsQuery = "
    SELECT DISTINCT course_section 
    FROM users 
    WHERE role = 'student' 
    AND is_active = 1 
    AND college_id = ? 
    AND course_id = ?
    AND course_section IS NOT NULL
    ORDER BY course_section
";
$stmt = $conn->prepare($sectionsQuery);
$stmt->bind_param("ii", $chairCollegeId, $chairCourseId);
$stmt->execute();
$sectionsResult = $stmt->get_result();

// Get statistics
$statsQuery = "
    SELECT 
        COUNT(*) as total_students,
        SUM(CASE WHEN sas.is_enrolled = 1 THEN 1 ELSE 0 END) as enrolled_count,
        SUM(CASE WHEN u.year_level = 1 THEN 1 ELSE 0 END) as year1_count,
        SUM(CASE WHEN u.year_level = 2 THEN 1 ELSE 0 END) as year2_count,
        SUM(CASE WHEN u.year_level = 3 THEN 1 ELSE 0 END) as year3_count,
        SUM(CASE WHEN u.year_level = 4 THEN 1 ELSE 0 END) as year4_count,
        SUM(CASE WHEN u.year_level = 5 THEN 1 ELSE 0 END) as year5_count
    FROM users u
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
    WHERE u.role = 'student'
    AND u.is_active = 1
    AND u.college_id = ?
    AND u.course_id = ?
";
$stmt = $conn->prepare($statsQuery);
$stmt->bind_param("iii", $schoolYearId, $chairCollegeId, $chairCourseId);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student List - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #8e44ad;
            --primary-dark: #6c3483;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --success: #27ae60;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
        }

        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .navbar-right { display: flex; gap: 15px; align-items: center; }
        .nav-link { 
            color: var(--text-light); 
            text-decoration: none; 
            font-size: 14px; 
            font-weight: 500;
            transition: color 0.2s;
        }
        .nav-link:hover { color: var(--primary); }
        .nav-link.danger { color: #e74c3c; }

        .main-wrapper {
            margin-top: 60px;
            padding: 40px;
            max-width: 1600px;
            margin-left: auto;
            margin-right: auto;
        }

        .page-header {
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .page-meta {
            font-size: 13px;
            color: var(--text-light);
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }
        .stat-card {
            background: var(--white);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
        }
        .stat-value {
            font-size: 28px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 5px;
        }
        .stat-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }

        .action-bar {
            display: flex;
            gap: 10px;
        }

        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .filter-bar select,
        .filter-bar input[type="text"] {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 140px;
        }

        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.2s;
        }
        .btn-primary {
            background: var(--primary);
            color: white;
        }
        .btn-primary:hover {
            background: var(--primary-dark);
        }
        .btn-secondary {
            background: #95a5a6;
            color: white;
        }
        .btn-secondary:hover {
            background: #7f8c8d;
        }
        .btn-success {
            background: var(--success);
            color: white;
        }
        .btn-success:hover {
            background: #229954;
        }
        .btn-info {
            background: #3498db;
            color: white;
        }
        .btn-info:hover {
            background: #2980b9;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }

        .table-container {
            overflow-x: auto;
        }
        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .table th {
            text-align: left;
            padding: 15px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
            white-space: nowrap;
        }
        .table td {
            padding: 15px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td {
            border-bottom: none;
        }
        .table tbody tr:hover {
            background: #f8f9ff;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-enrolled { background: #d4edda; color: #155724; }
        .badge-not-enrolled { background: #fff3cd; color: #856404; }
        .badge-regular { background: #d1ecf1; color: #0c5460; }
        .badge-irregular { background: #f8d7da; color: #721c24; }
        .badge-probation { background: #fff3cd; color: #856404; }

        .pagination {
            padding: 20px;
            display: flex;
            justify-content: center;
            gap: 5px;
        }
        .page-link {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 4px;
            font-size: 13px;
            color: var(--text-dark);
            text-decoration: none;
            transition: all 0.2s;
        }
        .page-link:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .page-link.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .page-link.disabled {
            opacity: 0.5;
            pointer-events: none;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        .modal {
            display: none;
            position: fixed;
            z-index: 2000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background: rgba(0,0,0,0.5);
        }
        .modal-content {
            background: var(--white);
            margin: 30px auto;
            border-radius: 8px;
            width: 95%;
            max-width: 1000px;
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header {
            background: var(--primary);
            color: white;
            padding: 15px 25px;
            border-radius: 8px 8px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-title {
            font-size: 16px;
            font-weight: 600;
        }
        .modal-close {
            color: white;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            border: none;
            background: none;
        }
        .modal-close:hover {
            opacity: 0.8;
        }
        .modal-body {
            padding: 25px;
        }

        .student-profile {
            display: grid;
            grid-template-columns: 200px 1fr;
            gap: 25px;
            margin-bottom: 20px;
        }
        
        .profile-photo-section {
            text-align: center;
        }
        .profile-photo {
            width: 180px;
            height: 180px;
            border-radius: 8px;
            object-fit: cover;
            border: 3px solid var(--border);
            background: #f0f0f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 64px;
            color: #ccc;
        }
        .profile-photo img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 5px;
        }
        .student-name-display {
            margin-top: 10px;
            font-size: 14px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .student-number-display {
            font-size: 12px;
            color: var(--text-light);
            margin-top: 3px;
        }

        .profile-info-section {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .detail-section {
            margin-bottom: 0;
        }
        .detail-section-title {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
            margin-bottom: 12px;
            padding-bottom: 8px;
            border-bottom: 2px solid var(--border);
        }
        .detail-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
        }
        .detail-item {
            padding: 10px;
            background: #fafafa;
            border-radius: 5px;
            border: 1px solid var(--border);
        }
        .detail-label {
            font-size: 10px;
            color: var(--text-light);
            text-transform: uppercase;
            font-weight: 600;
            margin-bottom: 4px;
            letter-spacing: 0.5px;
        }
        .detail-value {
            font-size: 13px;
            color: var(--text-dark);
            font-weight: 500;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .detail-grid {
                grid-template-columns: 1fr;
            }
            .student-profile {
                grid-template-columns: 1fr;
            }
            .profile-photo {
                margin: 0 auto;
            }
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select,
            .filter-bar input {
                min-width: 100%;
            }
        }

        @media print {
            .navbar, .filter-bar, .btn, .modal, .action-bar { display: none !important; }
            .page-header { padding: 20px 0; }
            body { background: white !important; }
            .card { box-shadow: none !important; border: none !important; }
            .table { font-size: 11px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Student List
        </div>
        <div class="navbar-right">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link danger">Sign Out</a>
        </div>
    </nav>

    <div class="main-wrapper">
        <div class="page-header">
            <h1 class="page-title">Student Records</h1>
            <div class="page-meta">
                <?php echo htmlspecialchars($courseInfo['course_code'] . ' - ' . $courseInfo['course_name']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo htmlspecialchars($courseInfo['college_code']); ?>
                &nbsp;&bull;&nbsp;
                <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name']) : 'N/A'; ?>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['total_students']); ?></div>
                <div class="stat-label">Total Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['enrolled_count']); ?></div>
                <div class="stat-label">Enrolled</div>
            </div>
            <?php for ($i = 1; $i <= min(5, $courseInfo['program_duration']); $i++): ?>
                <div class="stat-card">
                    <div class="stat-value"><?php echo number_format($stats["year{$i}_count"]); ?></div>
                    <div class="stat-label">Year <?php echo $i; ?></div>
                </div>
            <?php endfor; ?>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Students (<?php echo $totalStudents; ?>)</div>
                <div class="action-bar">
                    <button onclick="exportToCSV()" class="btn btn-success btn-sm">Export CSV</button>
                    <button onclick="window.print()" class="btn btn-secondary btn-sm">Print</button>
                </div>
            </div>
            
            <form method="GET" class="filter-bar">
                <select name="year_level" onchange="this.form.submit()">
                    <option value="0">All Years</option>
                    <?php for ($i = 1; $i <= $courseInfo['program_duration']; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo $filterYearLevel == $i ? 'selected' : ''; ?>>
                            Year <?php echo $i; ?>
                        </option>
                    <?php endfor; ?>
                </select>
                
                <select name="semester" onchange="this.form.submit()">
                    <option value="0">All Sems</option>
                    <option value="1" <?php echo $filterSemester == 1 ? 'selected' : ''; ?>>Semester 1</option>
                    <option value="2" <?php echo $filterSemester == 2 ? 'selected' : ''; ?>>Semester 2</option>
                </select>
                
                <select name="section" onchange="this.form.submit()">
                    <option value="">All Sections</option>
                    <?php while ($sec = $sectionsResult->fetch_assoc()): ?>
                        <option value="<?php echo htmlspecialchars($sec['course_section']); ?>" 
                                <?php echo $filterSection == $sec['course_section'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sec['course_section']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                
                <select name="status" onchange="this.form.submit()">
                    <option value="">All Status</option>
                    <option value="enrolled" <?php echo $filterStatus == 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                    <option value="not_enrolled" <?php echo $filterStatus == 'not_enrolled' ? 'selected' : ''; ?>>Not Enrolled</option>
                    <option value="regular" <?php echo $filterStatus == 'regular' ? 'selected' : ''; ?>>Regular</option>
                    <option value="irregular" <?php echo $filterStatus == 'irregular' ? 'selected' : ''; ?>>Irregular</option>
                </select>
                
                <input type="text" name="search" placeholder="Search..." 
                       value="<?php echo htmlspecialchars($searchTerm); ?>" style="min-width: 200px;">
                
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <?php if ($filterYearLevel > 0 || $filterSemester > 0 || !empty($filterSection) || !empty($filterStatus) || !empty($searchTerm)): ?>
                    <a href="student_list.php" class="btn btn-secondary btn-sm">Clear</a>
                <?php endif; ?>
            </form>
            
            <div class="table-container">
                <?php if ($studentsResult->num_rows > 0): ?>
                    <table class="table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Student #</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Contact</th>
                                <th>Year/Sem</th>
                                <th>Section</th>
                                <th>Status</th>
                                <th>GPA</th>
                                <th>Units</th>
                                <th>Enrollment</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($student = $studentsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($student['student_number']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <td>
                                        <small><?php echo htmlspecialchars($student['email']); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($student['contact_number'] ?? 'N/A'); ?></td>
                                    <td>
                                        Y<?php echo $student['year_level']; ?><br>
                                        <small style="color: #666;">S<?php echo $student['semester']; ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($student['course_section'] ?? '-'); ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo strtolower($student['academic_status']); ?>">
                                            <?php echo ucfirst($student['academic_status']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $student['gpa'] ? number_format($student['gpa'], 2) : '-'; ?></td>
                                    <td>
                                        <?php echo $student['total_units_earned'] ?? '0'; ?> / 
                                        <?php echo $student['total_units_enrolled'] ?? '0'; ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $student['is_enrolled'] ? 'enrolled' : 'not-enrolled'; ?>">
                                            <?php echo $student['is_enrolled'] ? 'Enrolled' : 'Not Enrolled'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button onclick='viewDetails(<?php echo json_encode($student); ?>)' 
                                                class="btn btn-info btn-sm">View</button>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <div style="font-size: 48px; margin-bottom: 15px;">👨‍🎓</div>
                        <h3>No Students Found</h3>
                        <p>No students match your current filters.</p>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section=<?php echo urlencode($filterSection); ?>&status=<?php echo $filterStatus; ?>&search=<?php echo urlencode($searchTerm); ?>" class="page-link">&laquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&laquo;</span>
                    <?php endif; ?>
                    
                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    
                    for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <a href="?page=<?php echo $i; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section=<?php echo urlencode($filterSection); ?>&status=<?php echo $filterStatus; ?>&search=<?php echo urlencode($searchTerm); ?>" 
                           class="page-link <?php echo $i == $page ? 'active' : ''; ?>">
                            <?php echo $i; ?>
                        </a>
                    <?php endfor; ?>
                    
                    <?php if ($page < $totalPages): ?>
                        <a href="?page=<?php echo $page + 1; ?>&year_level=<?php echo $filterYearLevel; ?>&semester=<?php echo $filterSemester; ?>&section=<?php echo urlencode($filterSection); ?>&status=<?php echo $filterStatus; ?>&search=<?php echo urlencode($searchTerm); ?>" class="page-link">&raquo;</a>
                    <?php else: ?>
                        <span class="page-link disabled">&raquo;</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Student Details Modal -->
    <div id="detailsModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Student Details</div>
                <button class="modal-close" onclick="document.getElementById('detailsModal').style.display='none'">&times;</button>
            </div>
            <div class="modal-body">
                <div id="studentDetails"></div>
            </div>
        </div>
    </div>

    <script>
        function viewDetails(student) {
            // Construct photo path - photo_path already contains 'uploads/' prefix
            const photoPath = student.photo_path ? `../${student.photo_path}` : '';
            const photoHTML = photoPath ? 
                `<img src="${photoPath}" alt="${student.full_name}" onerror="this.parentElement.innerHTML='👤'">` : 
                '👤';
            
            const detailsHTML = `
                <div class="student-profile">
                    <div class="profile-photo-section">
                        <div class="profile-photo">
                            ${photoHTML}
                        </div>
                        <div class="student-name-display">${student.full_name}</div>
                        <div class="student-number-display">${student.student_number}</div>
                    </div>
                    
                    <div class="profile-info-section">
                        <div class="detail-section">
                            <div class="detail-section-title">Personal Information</div>
                            <div class="detail-grid">
                                <div class="detail-item">
                                    <div class="detail-label">User ID</div>
                                    <div class="detail-value">${student.user_id}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Date of Birth</div>
                                    <div class="detail-value">${student.date_of_birth || 'N/A'}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Contact Number</div>
                                    <div class="detail-value">${student.contact_number || 'N/A'}</div>
                                </div>
                            </div>
                        </div>

                        <div class="detail-section">
                            <div class="detail-section-title">Contact Information</div>
                            <div class="detail-grid">
                                <div class="detail-item">
                                    <div class="detail-label">Personal Email</div>
                                    <div class="detail-value" style="font-size: 11px;">${student.email}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">School Email</div>
                                    <div class="detail-value" style="font-size: 11px;">${student.school_email || 'Not Assigned'}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Address</div>
                                    <div class="detail-value" style="font-size: 11px;">${student.address || 'N/A'}</div>
                                </div>
                            </div>
                        </div>

                        <div class="detail-section">
                            <div class="detail-section-title">Academic Information</div>
                            <div class="detail-grid">
                                <div class="detail-item">
                                    <div class="detail-label">Year Level</div>
                                    <div class="detail-value">Year ${student.year_level}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Semester</div>
                                    <div class="detail-value">${student.semester == 1 ? '1st' : '2nd'} Semester</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Course Section</div>
                                    <div class="detail-value">${student.course_section || 'Not Assigned'}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Academic Status</div>
                                    <div class="detail-value">
                                        <span class="badge badge-${student.academic_status.toLowerCase()}">${student.academic_status.toUpperCase()}</span>
                                    </div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Admission Year</div>
                                    <div class="detail-value">${student.admission_year || 'N/A'}</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">GPA</div>
                                    <div class="detail-value">${student.gpa ? parseFloat(student.gpa).toFixed(2) : 'N/A'}</div>
                                </div>
                            </div>
                        </div>

                        <div class="detail-section">
                            <div class="detail-section-title">Enrollment Status</div>
                            <div class="detail-grid">
                                <div class="detail-item">
                                    <div class="detail-label">Units Earned</div>
                                    <div class="detail-value">${student.total_units_earned || '0'} units</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Units Enrolled</div>
                                    <div class="detail-value">${student.total_units_enrolled || '0'} units</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Total Subjects</div>
                                    <div class="detail-value">${student.total_enrollments || '0'} subjects</div>
                                </div>
                                <div class="detail-item">
                                    <div class="detail-label">Current Status</div>
                                    <div class="detail-value">
                                        <span class="badge badge-${student.is_enrolled ? 'enrolled' : 'not-enrolled'}">
                                            ${student.is_enrolled ? 'Enrolled' : 'Not Enrolled'}
                                        </span>
                                    </div>
                                </div>
                                ${student.enrollment_date ? `
                                <div class="detail-item">
                                    <div class="detail-label">Enrollment Date</div>
                                    <div class="detail-value">${student.enrollment_date}</div>
                                </div>` : ''}
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            document.getElementById('studentDetails').innerHTML = detailsHTML;
            document.getElementById('detailsModal').style.display = 'block';
        }
        
        function exportToCSV() {
            const table = document.getElementById('studentTable');
            let csv = [];
            const rows = table.querySelectorAll('tr');
            
            for (let i = 0; i < rows.length; i++) {
                const row = [];
                const cols = rows[i].querySelectorAll('td, th');
                
                for (let j = 0; j < cols.length - 1; j++) { // Exclude Actions column
                    let text = cols[j].innerText.replace(/\n/g, ' ').replace(/"/g, '""');
                    row.push('"' + text + '"');
                }
                
                csv.push(row.join(','));
            }
            
            const csvContent = csv.join('\n');
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            const url = URL.createObjectURL(blob);
            
            link.setAttribute('href', url);
            link.setAttribute('download', 'students_<?php echo $courseInfo['course_code']; ?>_<?php echo date('Y-m-d'); ?>.csv');
            link.style.visibility = 'hidden';
            
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('detailsModal');
            if (event.target == modal) {
                modal.style.display = 'none';
            }
        }
    </script>
</body>
</html>