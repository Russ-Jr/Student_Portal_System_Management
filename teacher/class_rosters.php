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

// Handle CSV Export
if (isset($_GET['export']) && isset($_GET['class'])) {
    $classId = intval($_GET['class']);
    
    // Verify this class belongs to the teacher
    $verifyQuery = "SELECT cs.*, s.subject_code, s.subject_name 
                    FROM class_sections cs
                    INNER JOIN subjects s ON cs.subject_id = s.id
                    WHERE cs.id = ? AND cs.teacher_id = ? AND cs.is_active = 1";
    $stmt = $conn->prepare($verifyQuery);
    $stmt->bind_param("ii", $classId, $user['id']);
    $stmt->execute();
    $classInfo = $stmt->get_result()->fetch_assoc();
    
    if ($classInfo) {
        // Get students
        $studentsQuery = "
            SELECT 
                u.student_number,
                CONCAT(u.last_name, ', ', u.first_name) as full_name,
                u.email,
                u.contact_number,
                u.year_level,
                u.semester,
                u.course_section,
                co.course_code,
                e.enrollment_date
            FROM enrollments e
            INNER JOIN users u ON e.student_id = u.id
            LEFT JOIN courses co ON u.course_id = co.id
            WHERE e.class_section_id = ?
            AND e.is_approved = 1
            AND u.is_active = 1
            ORDER BY u.last_name, u.first_name
        ";
        $stmt = $conn->prepare($studentsQuery);
        $stmt->bind_param("i", $classId);
        $stmt->execute();
        $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        // Set headers for CSV download
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="class_roster_' . $classInfo['subject_code'] . '_' . $classInfo['section_name'] . '_' . date('Y-m-d') . '.csv"');
        
        // Output CSV
        $output = fopen('php://output', 'w');
        
        // Add BOM for Excel UTF-8 compatibility
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
        
        // Header row
        fputcsv($output, [
            'Class Roster - ' . $classInfo['subject_code'] . ' - ' . $classInfo['subject_name']
        ]);
        fputcsv($output, [
            'Section: ' . $classInfo['section_name'],
            'Teacher: ' . $user['first_name'] . ' ' . $user['last_name']
        ]);
        fputcsv($output, [
            'Academic Year: ' . ($activeSchoolYear ? $activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester'] : 'N/A')
        ]);
        fputcsv($output, []); // Empty row
        
        // Column headers
        fputcsv($output, [
            'No.',
            'Student Number',
            'Last Name, First Name',
            'Course',
            'Year Level',
            'Section',
            'Email',
            'Contact Number',
            'Enrollment Date'
        ]);
        
        // Data rows
        foreach ($students as $index => $student) {
            fputcsv($output, [
                $index + 1,
                $student['student_number'],
                $student['full_name'],
                $student['course_code'] ?? 'N/A',
                $student['year_level'],
                $student['course_section'] ?? 'N/A',
                $student['email'],
                $student['contact_number'] ?? 'N/A',
                $student['enrollment_date'] ?? 'N/A'
            ]);
        }
        
        fclose($output);
        exit;
    }
}

// Filter parameters
$selectedClass = isset($_GET['class']) ? intval($_GET['class']) : 0;
$searchQuery = isset($_GET['search']) ? trim($_GET['search']) : '';
$sortBy = isset($_GET['sort']) ? $_GET['sort'] : 'name'; // name, number, course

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
            u.first_name,
            u.last_name,
            CONCAT(u.first_name, ' ', u.last_name) as full_name,
            u.email,
            u.contact_number,
            u.year_level,
            u.semester,
            u.course_section,
            u.address,
            u.date_of_birth,
            co.course_code,
            co.course_name,
            e.id as enrollment_id,
            e.enrollment_date,
            e.status as enrollment_status,
            sas.gpa
        FROM enrollments e
        INNER JOIN users u ON e.student_id = u.id
        LEFT JOIN courses co ON u.course_id = co.id
        LEFT JOIN student_academic_status sas ON u.id = sas.student_id AND sas.school_year_id = ?
        WHERE e.class_section_id = ?
        AND e.is_approved = 1
        AND u.is_active = 1
    ";
    
    $params = [$schoolYearId, $selectedClass];
    $types = "ii";
    
    // Add search filter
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
    
    // Add sorting
    if ($sortBy === 'number') {
        $studentsQuery .= " ORDER BY u.student_number";
    } elseif ($sortBy === 'course') {
        $studentsQuery .= " ORDER BY co.course_code, u.last_name, u.first_name";
    } else {
        $studentsQuery .= " ORDER BY u.last_name, u.first_name";
    }
    
    $stmt = $conn->prepare($studentsQuery);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $studentsResult = $stmt->get_result();
    
    while ($row = $studentsResult->fetch_assoc()) {
        $students[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Class Rosters - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #16a085;
            --primary-dark: #138d75;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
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

        /* Navbar */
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
        
        /* Page Header */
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
        
        /* Class List (Sidebar) */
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
        
        /* Info Card */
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
        }
        .info-card p { 
            color: var(--text-light); 
            margin-bottom: 5px; 
            font-size: 13px;
        }
        
        /* Action Bar */
        .action-bar { 
            background: var(--white); 
            border: 1px solid var(--border); 
            padding: 15px; 
            border-radius: 8px; 
            margin-bottom: 20px; 
            display: flex; 
            gap: 15px; 
            align-items: center; 
            flex-wrap: wrap; 
            justify-content: space-between; 
        }
        .filter-controls { display: flex; gap: 10px; flex: 1; flex-wrap: wrap; }
        .filter-controls input, .filter-controls select { 
            padding: 8px 12px; 
            border: 1px solid var(--border); 
            border-radius: 4px; 
            font-size: 14px; 
        }
        .filter-controls input:focus, .filter-controls select:focus { 
            outline: none; 
            border-color: var(--primary); 
        }
        
        /* Minimal Stats */
        .roster-stats { 
            display: flex; 
            gap: 20px; 
            margin-bottom: 20px; 
            padding: 15px; 
            background: var(--white); 
            border: 1px solid var(--border);
            border-radius: 8px;
            justify-content: space-around;
        }
        .stat-item { text-align: center; }
        .stat-item-label { font-size: 11px; color: var(--text-light); margin-bottom: 2px; text-transform: uppercase; font-weight: 600; }
        .stat-item-value { font-size: 18px; font-weight: 700; color: var(--text-dark); }
        
        /* Table */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .table thead { background-color: #f8f9fa; }
        .table th { 
            padding: 12px 18px; 
            text-align: left; 
            font-weight: 600; 
            color: var(--text-light); 
            font-size: 12px; 
            border-bottom: 1px solid var(--border); 
            text-transform: uppercase;
        }
        .table td { padding: 12px 18px; border-bottom: 1px solid #f0f0f0; color: var(--text-dark); }
        .table tbody tr:hover { background-color: #f9fbfd; }
        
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
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text-dark); }
        .btn-outline:hover { background: #f8f9fa; }
        
        /* Badges */
        .badge { padding: 3px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-year { background-color: #fce4ec; color: #ad1457; }
        .badge-gpa { background-color: #e6f7ff; color: #007bff; }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state-icon { font-size: 40px; margin-bottom: 15px; }
        
        .print-header { display: none; }
        
        /* PRINT STYLES */
        @media print {
            body { background: white; font-size: 12px; color: black; }
            .navbar, .action-bar, .class-list-container, .page-header, .logout-btn { display: none !important; }
            
            .content-grid { display: block; grid-template-columns: 1fr; }
            .class-list-container { display: none; } /* Hide Sidebar */
            
            .section { border: none; box-shadow: none; margin-bottom: 0; padding: 0; }
            .container { margin: 0; padding: 0; max-width: 100%; }
            
            .print-header { 
                display: block; 
                text-align: center; 
                margin-bottom: 20px; 
                padding-bottom: 10px; 
                border-bottom: 2px solid #000; 
            }
            .print-header h1 { font-size: 18px; margin: 0 0 5px 0; color: black; }
            .print-header p { margin: 2px 0; color: black; }
            
            .info-card { display: none; } /* Use print header instead */
            .roster-stats { border: 1px solid #ccc; page-break-inside: avoid; }
            
            .table th { background-color: #eee !important; color: black; border-bottom: 1px solid #000; }
            .table td { border-bottom: 1px solid #ccc; color: black; }
            
            .print-footer { 
                display: block !important; 
                margin-top: 40px; 
                padding-top: 20px; 
                page-break-inside: avoid; 
            }
        }
        
        @media (max-width: 1024px) {
            .content-grid { grid-template-columns: 1fr; }
            .class-list-container { display: none; } /* Hide sidebar on mobile/tablet default */
            .container { padding: 0 20px; }
            .navbar { padding: 0 20px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Class Rosters
        </div>
        <div class="user-menu">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">Class Rosters</h1>
            <p class="page-subtitle">
                Teacher: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong> |
                Term: <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?></strong>
            </p>
        </div>
        
        <div class="content-grid">
            <div class="class-list-container">
                <div class="section" style="position: sticky; top: 90px;">
                    <div class="section-header">
                        <h2 class="section-title">My Classes</h2>
                    </div>
                    
                    <?php if (count($classList) > 0): ?>
                        <div class="class-list">
                            <?php foreach ($classList as $class): ?>
                                <div class="class-card <?php echo $selectedClass == $class['id'] ? 'active' : ''; ?>" 
                                     onclick="window.location.href='?class=<?php echo $class['id']; ?>'">
                                    <div class="class-subject">
                                        <?php echo htmlspecialchars($class['subject_code']); ?>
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
                            <h3>No Classes</h3>
                            <p>You don't have any classes assigned.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div>
                <?php if ($selectedClass > 0 && $selectedClassInfo): ?>
                    <div class="section">
                        
                        <div class="print-header">
                            <h1><?php echo SITE_NAME; ?></h1>
                            <p><strong>OFFICIAL CLASS ROSTER</strong></p>
                            <p><?php echo htmlspecialchars($selectedClassInfo['subject_code'] . ' - ' . $selectedClassInfo['subject_name']); ?></p>
                            <p>Section: <?php echo htmlspecialchars($selectedClassInfo['section_name']); ?> | 
                            Teacher: <?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></p>
                            <p>A.Y. <?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?></p>
                            <p style="font-size: 10px; margin-top: 5px;">Generated: <?php echo date('F d, Y g:i A'); ?></p>
                        </div>
                        
                        <div class="info-card">
                            <h3>📚 <?php echo htmlspecialchars($selectedClassInfo['subject_code'] . ' - ' . $selectedClassInfo['subject_name']); ?></h3>
                            <p><strong>Section:</strong> <?php echo htmlspecialchars($selectedClassInfo['section_name']); ?> &bull; 
                            <strong>Schedule:</strong> <?php echo htmlspecialchars($selectedClassInfo['schedule_day']); ?>, 
                            <?php echo date('g:i A', strtotime($selectedClassInfo['schedule_time_start'])); ?> - 
                            <?php echo date('g:i A', strtotime($selectedClassInfo['schedule_time_end'])); ?></p>
                            <p><strong>Room:</strong> <?php echo htmlspecialchars($selectedClassInfo['room'] ?? 'TBA'); ?></p>
                            <?php if ($selectedClassInfo['course_name']): ?>
                                <p><strong>Program:</strong> <?php echo htmlspecialchars($selectedClassInfo['course_code'] . ' - ' . $selectedClassInfo['course_name']); ?></p>
                            <?php endif; ?>
                        </div>
                        
                        <div class="roster-stats">
                            <div class="stat-item">
                                <div class="stat-item-label">Enrolled</div>
                                <div class="stat-item-value"><?php echo count($students); ?></div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-item-label">Capacity</div>
                                <div class="stat-item-value"><?php echo $selectedClassInfo['max_students']; ?></div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-item-label">Slots Open</div>
                                <div class="stat-item-value"><?php echo $selectedClassInfo['max_students'] - count($students); ?></div>
                            </div>
                        </div>
                        
                        <div class="action-bar">
                            <form class="filter-controls" method="GET" action="">
                                <input type="hidden" name="class" value="<?php echo $selectedClass; ?>">
                                <input type="text" name="search" placeholder="Search student..." 
                                    value="<?php echo htmlspecialchars($searchQuery); ?>">
                                <select name="sort">
                                    <option value="name" <?php echo $sortBy === 'name' ? 'selected' : ''; ?>>Sort by Name</option>
                                    <option value="number" <?php echo $sortBy === 'number' ? 'selected' : ''; ?>>Sort by Number</option>
                                    <option value="course" <?php echo $sortBy === 'course' ? 'selected' : ''; ?>>Sort by Course</option>
                                </select>
                                <button type="submit" class="btn btn-primary">Apply</button>
                            </form>
                            
                            <div class="action-buttons">
                                <button onclick="window.print()" class="btn btn-success">
                                    🖨️ Print Roster
                                </button>
                                <a href="?class=<?php echo $selectedClass; ?>&export=csv<?php echo $searchQuery ? '&search=' . urlencode($searchQuery) : ''; ?><?php echo $sortBy !== 'name' ? '&sort=' . $sortBy : ''; ?>" 
                                class="btn btn-outline">
                                    📥 Export CSV
                                </a>
                            </div>
                        </div>
                        
                        <div class="section">
                            <div class="section-header">
                                <h2 class="section-title">Student List</h2>
                            </div>
                            
                            <?php if (count($students) > 0): ?>
                                <div class="table-container">
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>Student No.</th>
                                                <th>Last Name</th>
                                                <th>First Name</th>
                                                <th>Program</th>
                                                <th>Year/Sec</th>
                                                <th>Email</th>
                                                <th>Contact</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($students as $index => $student): ?>
                                                <tr>
                                                    <td><?php echo $index + 1; ?></td>
                                                    <td><?php echo htmlspecialchars($student['student_number'] ?? ""); ?></td>
                                                    <td><strong><?php echo htmlspecialchars($student['last_name']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($student['first_name']); ?></td>
                                                    <td><?php echo htmlspecialchars($student['course_code'] ?? 'N/A'); ?></td>
                                                    <td>
                                                        <span class="badge badge-year">Y<?php echo $student['year_level']; ?></span>
                                                        <?php echo htmlspecialchars($student['course_section'] ?? 'N/A'); ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($student['email']); ?></td>
                                                    <td><?php echo htmlspecialchars($student['contact_number'] ?? 'N/A'); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                
                                <div class="print-footer" style="display: none;">
                                    <div style="display: flex; justify-content: space-between; margin-top: 30px;">
                                        <div>
                                            <p>Certified Correct:</p>
                                            <br><br>
                                            <p style="border-top: 1px solid #000; padding-top: 5px; width: 200px;">
                                                <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong><br>
                                                Instructor
                                            </p>
                                        </div>
                                        <div>
                                            <p>Date Generated:</p>
                                            <br><br>
                                            <p style="border-top: 1px solid #000; padding-top: 5px; width: 150px;">
                                                <?php echo date('Y-m-d'); ?>
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="empty-state">
                                    <div class="empty-state-icon">🔍</div>
                                    <h3>No Students Found</h3>
                                    <?php if ($searchQuery): ?>
                                        <p>No students match your search criteria</p>
                                        <p style="margin-top: 15px;">
                                            <a href="?class=<?php echo $selectedClass; ?>" style="color: var(--primary); text-decoration: none;">
                                                Clear search
                                            </a>
                                        </p>
                                    <?php else: ?>
                                        <p>No students are enrolled in this class yet</p>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                     
                <?php else: ?>
                    <div class="section" style="min-height: 400px;">
                        <div class="empty-state">
                            <div class="empty-state-icon">👈</div>
                            <h3>Select a Class</h3>
                            <p>Click on a class from the list to view and print the roster.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>