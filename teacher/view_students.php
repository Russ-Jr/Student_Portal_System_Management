<?php
require_once '../config.php';
startSecureSession();
requireRole(['teacher', 'professor']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get Active School Year
$activeSchoolYear = getActiveSchoolYear();
$schoolYearId = $activeSchoolYear['id'] ?? 0;

// Filter parameters
$selectedClass = isset($_GET['class']) ? intval($_GET['class']) : 0;
$searchQuery = isset($_GET['search']) ? trim($_GET['search']) : '';

// Get all classes assigned to this teacher
$classesQuery = "
    SELECT 
        cs.id,
        cs.section_name,
        s.subject_code,
        s.subject_name,
        s.units,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.room,
        cs.year_level,
        cs.semester,
        cs.capacity_enrolled,
        cs.max_students,
        co.course_code,
        co.course_name,
        col.college_name
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses co ON cs.course_id = co.id
    LEFT JOIN colleges col ON cs.college_id = col.id
    WHERE cs.teacher_id = ?
    AND cs.school_year_id = ?
    AND cs.is_active = 1
    ORDER BY cs.schedule_day, cs.schedule_time_start
";
$stmt = $conn->prepare($classesQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$classesResult = $stmt->get_result();
$classList = [];
while ($row = $classesResult->fetch_assoc()) {
    $classList[] = $row;
}

// Get selected class details
$selectedClassInfo = null;
if ($selectedClass > 0) {
    foreach ($classList as $class) {
        if ($class['id'] == $selectedClass) {
            $selectedClassInfo = $class;
            break;
        }
    }
}

// Get students for selected class
$students = [];
if ($selectedClass > 0) {
    $studentsQuery = "
        SELECT 
            u.id,
            u.student_number,
            CONCAT(u.first_name, ' ', u.last_name) as full_name,
            u.email,
            u.contact_number,
            u.year_level,
            u.semester,
            u.course_section,
            co.course_code,
            co.course_name,
            e.id as enrollment_id,
            e.enrollment_date,
            e.status as enrollment_status,
            g.midterm_grade,
            g.final_grade,
            g.overall_grade,
            g.is_finalized,
            sas.total_units_enrolled
        FROM enrollments e
        INNER JOIN users u ON e.student_id = u.id
        LEFT JOIN courses co ON u.course_id = co.id
        LEFT JOIN grades g ON e.id = g.enrollment_id
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
        WHERE e.class_section_id = ?
        AND e.is_approved = 1
        AND u.is_active = 1
    ";
    
    $params = [$schoolYearId, $selectedClass];
    $types = "ii";
    
    // Add search filter if provided
    if ($searchQuery) {
        $studentsQuery .= " AND (
            u.student_number LIKE ? OR
            u.first_name LIKE ? OR
            u.last_name LIKE ? OR
            CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR
            u.email LIKE ?
        )";
        $searchTerm = "%{$searchQuery}%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        $types .= "sssss";
    }
    
    $studentsQuery .= " ORDER BY u.last_name, u.first_name";
    
    $stmt = $conn->prepare($studentsQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $studentsResult = $stmt->get_result();
    
    while ($row = $studentsResult->fetch_assoc()) {
        $students[] = $row;
    }
}

// Calculate class statistics
$classStats = [
    'total_students' => count($students),
    'graded_count' => 0,
    'pending_count' => 0,
    'average_grade' => 0
];

$totalGrades = 0;
$gradeCount = 0;

foreach ($students as $student) {
    if ($student['is_finalized']) {
        $classStats['graded_count']++;
        if ($student['overall_grade']) {
            $totalGrades += $student['overall_grade'];
            $gradeCount++;
        }
    } else {
        $classStats['pending_count']++;
    }
}

if ($gradeCount > 0) {
    $classStats['average_grade'] = round($totalGrades / $gradeCount, 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Students - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085; /* Soft Green */
            --primary-dark: #138d75;
            --text-dark: #2c3e50; /* Dark Blue */
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd; /* Very Light Grey/Blue */
            --white: #ffffff;
            --border: #eaedf0;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            min-height: 100vh;
        }

        /* Minimal Navbar */
        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }
        .logout-btn { color: #e74c3c; }

        .container { 
            max-width: 1400px; 
            margin: 30px auto; 
            padding: 0 40px; 
        }
        
        /* Page Header - Minimalist */
        .page-header { 
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title { 
            font-size: 28px; 
            font-weight: 300; 
            color: var(--text-dark); 
            margin-bottom: 5px; 
        }
        .page-subtitle { 
            color: var(--text-light); 
            font-size: 13px;
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }
        
        /* Content Grid */
        .content-grid { 
            display: grid; 
            grid-template-columns: 300px 1fr; 
            gap: 30px; 
        }
        
        .section { 
            background: var(--white); 
            border: 1px solid var(--border);
            border-radius: 8px; 
            overflow: hidden; 
            margin-bottom: 25px; 
        }
        .section-header { 
            padding: 15px 25px; 
            border-bottom: 1px solid var(--border); 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
        }
        .section-title { 
            font-size: 16px; 
            color: var(--text-dark); 
            font-weight: 600; 
        }
        
        /* Class List */
        .class-list { 
            max-height: calc(100vh - 200px); 
            overflow-y: auto; 
            padding: 0 15px 15px 15px;
        }
        .class-card { 
            padding: 12px; 
            border: 1px solid var(--border); 
            border-radius: 6px; 
            margin-top: 15px; 
            cursor: pointer; 
            transition: all 0.2s; 
            background: #ffffff;
            border-left: 3px solid transparent;
        }
        .class-card:hover { 
            border-color: var(--primary); 
            box-shadow: 0 4px 10px rgba(0,0,0,0.05); 
            transform: translateY(-1px);
        }
        .class-card.active { 
            border-color: var(--primary); 
            background: #f4fffe;
        }
        .class-subject { 
            font-weight: 600; 
            color: var(--text-dark); 
            font-size: 14px; 
            margin-bottom: 4px; 
        }
        .class-name { 
            font-size: 12px; 
            color: var(--text-light); 
            margin-bottom: 8px; 
        }
        .class-meta { 
            display: flex; 
            flex-wrap: wrap; 
            gap: 8px; 
            font-size: 11px; 
        }
        .meta-badge { 
            padding: 3px 8px; 
            border-radius: 12px; 
            background: #e3f2fd; 
            color: #1976d2;
            font-weight: 500;
        }
        
        /* Minimal Stats Grid (Smaller/Minimalist) */
        .stats-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); 
            gap: 15px; 
            margin-bottom: 20px; 
        }
        .stat-card { 
            background: var(--white); 
            padding: 15px; 
            border-radius: 8px; 
            border: 1px solid var(--border);
            text-align: left;
            line-height: 1.3;
        }
        .stat-label { 
            font-size: 11px; 
            color: var(--text-light); 
            margin-bottom: 5px; 
            font-weight: 600;
            text-transform: uppercase;
        }
        .stat-value { 
            font-size: 24px; 
            font-weight: 700; 
            color: var(--text-dark);
            line-height: 1;
        }
        .stat-value.students-value { color: #3498db; }
        .stat-value.graded-value { color: #27ae60; }
        .stat-value.pending-value { color: #e74c3c; }
        .stat-value.average-value { color: #f39c12; }
        
        /* Class Info Card - Minimalist */
        .info-card { 
            background: var(--white); 
            border: 1px solid var(--border);
            padding: 20px; 
            border-radius: 8px; 
            margin-bottom: 25px; 
            box-shadow: 0 4px 10px rgba(0,0,0,0.02);
            border-left: 4px solid var(--primary);
        }
        .info-card h3 { 
            color: var(--text-dark); 
            margin-bottom: 10px; 
            font-size: 16px; 
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .info-card p { 
            color: var(--text-light); 
            margin-bottom: 5px; 
            font-size: 13px;
        }
        .info-card strong { color: var(--text-dark); font-weight: 500; }
        
        /* Filter/Search Bar */
        .filter-bar { 
            background: #f8f9fa; 
            padding: 15px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            display: flex; 
            gap: 10px; 
            align-items: center; 
        }
        .filter-bar input { 
            flex: 1; 
            padding: 8px 12px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            font-size: 14px; 
        }
        .filter-bar input:focus { 
            outline: none; 
            border-color: var(--primary); 
        }
        
        /* Minimal Table */
        .table-container { overflow-x: auto; }
        .table { 
            width: 100%; 
            border-collapse: collapse; 
            font-size: 13px; 
        }
        .table thead { background-color: #f8f9fa; }
        .table th { 
            padding: 12px 18px; 
            text-align: left; 
            font-weight: 600; 
            color: var(--text-light); 
            font-size: 12px; 
            border-bottom: 1px solid var(--border); 
            white-space: nowrap; 
            text-transform: uppercase;
        }
        .table td { 
            padding: 12px 18px; 
            border-bottom: 1px solid #f0f0f0; 
            color: var(--text-dark);
        }
        .table tbody tr:hover { background-color: #f9fbfd; }
        .table tbody tr:last-child td { border-bottom: none; }
        
        /* Badges */
        .badge { 
            padding: 4px 8px; 
            border-radius: 4px; 
            font-size: 11px; 
            font-weight: 600; 
            display: inline-block; 
        }
        .badge-enrolled { background-color: #d4edda; color: #155724; }
        .badge-graded { background-color: #e6f7ff; color: #007bff; }
        .badge-pending { background-color: #fffbe6; color: #faad14; }
        .badge-year { background-color: #fce4ec; color: #ad1457; }
        
        .empty-state { 
            text-align: center; 
            padding: 40px 20px; 
            color: #999; 
        }
        .empty-state-icon { font-size: 40px; margin-bottom: 15px; }
        .empty-state h3 { font-size: 16px; color: var(--text-dark); margin-bottom: 5px; }
        .empty-state p { font-size: 13px; }
        
        /* Buttons */
        .btn { 
            padding: 8px 16px; 
            border-radius: 4px; 
            border: none; 
            font-size: 13px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s; 
        }
        .btn-primary { background-color: var(--text-dark); color: white; }
        .btn-primary:hover { background-color: var(--text-light); }
        .btn-success { background-color: var(--primary); color: white; }
        .btn-success:hover { background-color: var(--primary-dark); }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        .clear-btn { background: #95a5a6 !important; }
        .clear-btn:hover { background: #7f8c8d !important; }

        .action-buttons { display: flex; gap: 10px; margin-top: 15px; }

        /* Media Queries */
        @media (max-width: 1024px) {
            .content-grid { grid-template-columns: 1fr; }
            .container { padding: 0 20px; }
            .navbar { padding: 0 20px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Student Roster
        </div>
        <div class="user-menu">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">Enrolled Students</h1>
            <p class="page-subtitle">
                Teacher: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong> |
                Academic Year: <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?></strong>
            </p>
        </div>
        
        <div class="content-grid">
            <div>
                <div class="section" style="position: sticky; top: 90px;">
                    <div class="section-header">
                        <h2 class="section-title">My Classes (<?php echo count($classList); ?>)</h2>
                    </div>
                    
                    <?php if (count($classList) > 0): ?>
                        <div class="class-list">
                            <?php foreach ($classList as $class): ?>
                                <div class="class-card <?php echo $selectedClass == $class['id'] ? 'active' : ''; ?>" 
                                     onclick="window.location.href='?class=<?php echo $class['id']; ?>'">
                                    <div class="class-subject">
                                        <?php echo htmlspecialchars($class['subject_code']); ?> - Sec. <?php echo htmlspecialchars($class['section_name']); ?>
                                    </div>
                                    <div class="class-name"><?php echo htmlspecialchars($class['subject_name']); ?></div>
                                    <div class="class-meta">
                                        <span class="meta-badge">
                                            📅 <?php echo htmlspecialchars($class['schedule_day']); ?>
                                        </span>
                                        <span class="meta-badge">
                                            👥 <?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?>
                                        </span>
                                        <?php if ($class['year_level']): ?>
                                            <span class="meta-badge badge-year">
                                                Y<?php echo $class['year_level']; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-state-icon">📚</div>
                            <h3>No Classes Assigned</h3>
                            <p>You don't have any classes assigned yet</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div>
                <?php if ($selectedClass > 0 && $selectedClassInfo): ?>
                    <div class="info-card">
                        <h3>
                            📚 <?php echo htmlspecialchars($selectedClassInfo['subject_code'] . ' - ' . $selectedClassInfo['subject_name']); ?>
                        </h3>
                        <p><strong>Section:</strong> <?php echo htmlspecialchars($selectedClassInfo['section_name']); ?></p>
                        <p><strong>Schedule:</strong> <?php echo htmlspecialchars($selectedClassInfo['schedule_day']); ?>, 
                           <?php echo date('g:i A', strtotime($selectedClassInfo['schedule_time_start'])); ?> - 
                           <?php echo date('g:i A', strtotime($selectedClassInfo['schedule_time_end'])); ?></p>
                        <p><strong>Room:</strong> <?php echo htmlspecialchars($selectedClassInfo['room'] ?? 'TBA'); ?> &bull; <strong>Units:</strong> <?php echo $selectedClassInfo['units']; ?></p>
                        <?php if ($selectedClassInfo['course_name']): ?>
                            <p><strong>Program:</strong> <?php echo htmlspecialchars($selectedClassInfo['course_code'] . ' - ' . $selectedClassInfo['course_name']); ?></p>
                        <?php endif; ?>
                        
                        <div class="action-buttons">
                            <a href="manage_grades.php?class=<?php echo $selectedClass; ?>" class="btn btn-success btn-sm">
                                📝 Manage Grades
                            </a>
                            <button onclick="window.print()" class="btn btn-primary btn-sm">
                                🖨️ Print Roster
                            </button>
                        </div>
                    </div>
                    
                    <div class="section">
                        <div class="section-header">
                            <h2 class="section-title">Class Statistics</h2>
                        </div>
                        <div class="stats-grid" style="padding: 20px;">
                            <div class="stat-card">
                                <div class="stat-label">Total Students</div>
                                <div class="stat-value students-value"><?php echo $classStats['total_students']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Graded</div>
                                <div class="stat-value graded-value"><?php echo $classStats['graded_count']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Pending</div>
                                <div class="stat-value pending-value"><?php echo $classStats['pending_count']; ?></div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">Class Average</div>
                                <div class="stat-value average-value"><?php echo $classStats['average_grade']; ?></div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="section">
                        <div class="section-header">
                            <h2 class="section-title">Student List</h2>
                        </div>
                        
                        <form class="filter-bar" method="GET" action="">
                            <input type="hidden" name="class" value="<?php echo $selectedClass; ?>">
                            <input type="text" name="search" placeholder="Search by name, student number, or email..." 
                                   value="<?php echo htmlspecialchars($searchQuery); ?>">
                            <button type="submit" class="btn btn-primary btn-sm">Search</button>
                            <?php if ($searchQuery): ?>
                                <button type="button" class="btn clear-btn btn-sm" onclick="window.location.href='?class=<?php echo $selectedClass; ?>'">Clear</button>
                            <?php endif; ?>
                        </form>
                        
                        <?php if (count($students) > 0): ?>
                            <div class="table-container">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>Student Number</th>
                                            <th>Name</th>
                                            <th>Program</th>
                                            <th>Yr/Sect</th>
                                            <th>Overall</th>
                                            <th>Status</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($students as $index => $student): ?>
                                            <tr>
                                                <td><?php echo $index + 1; ?></td>
                                                <td><code><?php echo htmlspecialchars($student['student_number'] ?? ""); ?></code></td>
                                                <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                                <td><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></td>
                                                <td>
                                                    <span class="badge badge-year">Y<?php echo $student['year_level']; ?></span>
                                                    <?php echo htmlspecialchars($student['course_section'] ?? 'N/A'); ?>
                                                </td>
                                                <td>
                                                    <strong><?php echo $student['overall_grade'] ? number_format($student['overall_grade'], 2) : '-'; ?></strong>
                                                </td>
                                                <td>
                                                    <span class="badge badge-<?php echo $student['is_finalized'] ? 'graded' : 'pending'; ?>">
                                                        <?php echo $student['is_finalized'] ? 'Graded' : 'Pending'; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <a href="manage_grades.php?class=<?php echo $selectedClass; ?>&enrollment=<?php echo $student['enrollment_id']; ?>" class="btn btn-success btn-sm">
                                                        Grade
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-state-icon">🔍</div>
                                <h3>No Students Found</h3>
                                <?php if ($searchQuery): ?>
                                    <p>No students match your search criteria</p>
                                    <p style="margin-top: 15px;">
                                        <a href="?class=<?php echo $selectedClass; ?>" style="color: var(--primary); text-decoration: none; font-weight: 600;">
                                            Clear search
                                        </a>
                                    </p>
                                <?php else: ?>
                                    <p>No students are enrolled in this class yet</p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="section" style="min-height: 400px;">
                        <div class="empty-state">
                            <div class="empty-state-icon">👈</div>
                            <h3>Select a Class</h3>
                            <p>Click on a class from the list on the left to view enrolled students.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>