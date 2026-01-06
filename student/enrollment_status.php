<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Check for success message
if (isset($_GET['success'])) {
    $enrolledCount = isset($_GET['enrolled']) ? (int)$_GET['enrolled'] : 0;
    $message = "Enrollment successful! You have been enrolled in {$enrolledCount} subject(s).";
    $messageType = 'success';
}

// Get student complete information
$studentQuery = "SELECT u.*, c.course_name, c.course_code, c.id as course_id,
                 col.college_name, col.college_code,
                 u.course_section, u.year_level, u.semester
                 FROM users u
                 LEFT JOIN courses c ON u.course_id = c.id
                 LEFT JOIN colleges col ON u.college_id = col.id
                 WHERE u.id = ? AND u.role = 'student'";
$stmt = $conn->prepare($studentQuery);
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Check if student has complete information (course, year, section)
$hasCompleteInfo = !empty($student['course_id']) && 
                   !empty($student['year_level']) && 
                   !empty($student['course_section']);

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Get enrolled classes
$enrolledClasses = [];
$totalUnits = 0;
$totalSubjects = 0;
$approvedCount = 0;
$pendingCount = 0;

if ($hasCompleteInfo) {
    $schoolYearId = $activeYear['id'] ?? 0;
    
    $enrollQuery = "SELECT 
        e.id as enrollment_id,
        e.enrollment_date,
        e.status,
        e.is_approved,
        cs.id as class_id,
        cs.section_name,
        cs.room,
        cs.schedule_day,
        cs.schedule_time_start,
        cs.schedule_time_end,
        cs.class_type,
        s.subject_code,
        s.subject_name,
        s.units,
        CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
        t.email as teacher_email,
        g.midterm_grade,
        g.final_grade,
        g.overall_grade,
        g.is_finalized
        FROM enrollments e
        INNER JOIN class_sections cs ON e.class_section_id = cs.id
        INNER JOIN subjects s ON cs.subject_id = s.id
        INNER JOIN users t ON cs.teacher_id = t.id
        LEFT JOIN course_sections csec ON cs.course_section_id = csec.id
        LEFT JOIN grades g ON e.id = g.enrollment_id
        WHERE e.student_id = ? 
        AND cs.school_year_id = ?
        AND e.status = 'enrolled'
        AND (csec.section_code = ? OR cs.course_section_id IS NULL)
        ORDER BY s.subject_code";
    
    $stmt = $conn->prepare($enrollQuery);
    $stmt->bind_param("iis", $user['id'], $schoolYearId, $student['course_section']);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $enrolledClasses[] = $row;
        $totalUnits += $row['units'];
        $totalSubjects++;
        if ($row['is_approved']) {
            $approvedCount++;
        } else {
            $pendingCount++;
        }
    }
    $stmt->close();
}

// Organize by day for schedule view
$scheduleByDay = [
    'Monday' => [], 'Tuesday' => [], 'Wednesday' => [], 
    'Thursday' => [], 'Friday' => [], 'Saturday' => []
];

foreach ($enrolledClasses as $class) {
    if ($class['schedule_day']) {
        $days = explode(',', $class['schedule_day']);
        foreach ($days as $day) {
            $day = trim($day);
            if (isset($scheduleByDay[$day])) {
                $scheduleByDay[$day][] = $class;
            }
        }
    }
}

$maxUnits = $student['academic_status'] == 'regular' ? 24 : 27;

// Sort classes by time
foreach ($scheduleByDay as $day => $classes) {
    usort($scheduleByDay[$day], function($a, $b) {
        return strtotime($a['schedule_time_start']) - strtotime($b['schedule_time_start']);
    });
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enrollment Status - <?php echo SITE_NAME; ?></title>
    <style>
        :root {
            --primary: #27ae60;
            --primary-dark: #219150;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --sidebar-width: 250px;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            min-height: 100vh;
            overflow-x: hidden;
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
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .logout-link { color: #e74c3c; text-decoration: none; font-weight: 500; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }

        /* Sidebar */
        .sidebar-container {
            position: fixed;
            left: 0;
            top: 60px;
            bottom: 0;
            width: 15px;
            z-index: 2000;
            transition: width 0.3s ease;
        }
        .sidebar-content {
            background: var(--text-dark);
            height: 100%;
            width: var(--sidebar-width);
            position: absolute;
            left: calc(0px - var(--sidebar-width));
            transition: left 0.3s ease;
            padding: 20px 0;
            overflow-y: auto;
            box-shadow: 5px 0 15px rgba(0,0,0,0.1);
        }
        .sidebar-header {
            color: #bdc3c7;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 1px;
            padding: 10px 25px;
            margin-bottom: 10px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }
        .sidebar-container:hover { width: var(--sidebar-width); }
        .sidebar-container:hover .sidebar-content { left: 0; }
        
        .body-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.6);
            z-index: 1500;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s ease;
        }
        .sidebar-container:hover ~ .body-overlay { opacity: 1; pointer-events: auto; }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
        }
        .side-link:hover {
            background: rgba(255,255,255,0.05);
            border-left-color: var(--primary);
        }
        .side-icon { width: 25px; margin-right: 10px; text-align: center; }
        .sidebar-trigger-cue {
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 40px;
            background: var(--primary);
            border-radius: 0 4px 4px 0;
            opacity: 0.6;
        }

        /* Main Content */
        .main-wrapper { 
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Page Header */
        .page-header { 
            text-align: center;
            margin-bottom: 30px;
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

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: var(--white);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
        }
        .stat-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
            margin-bottom: 5px;
        }
        .stat-value {
            font-size: 28px;
            font-weight: 700;
            color: var(--text-dark);
        }

        /* Alerts */
        .alert { 
            padding: 15px 20px; 
            border-radius: 6px; 
            margin-bottom: 25px; 
            font-size: 14px; 
            display: flex; 
            align-items: center; 
            gap: 10px; 
        }
        .alert-success { background: #e6f7ef; border: 1px solid var(--primary); color: var(--primary-dark); }
        .alert-warning { background: #fff8e1; border: 1px solid #f39c12; color: #d35400; }

        /* Card System */
        .card { 
            background: var(--white); 
            border: 1px solid var(--border);
            border-radius: 8px; 
            margin-bottom: 30px; 
            overflow: hidden;
        }
        .card-header {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        /* Tabs */
        .tab-group {
            display: flex;
            background: #f1f3f5;
            padding: 3px;
            border-radius: 6px;
        }
        .tab-btn {
            padding: 8px 20px;
            border: none;
            background: transparent;
            font-size: 13px;
            font-weight: 500;
            color: var(--text-light);
            cursor: pointer;
            border-radius: 4px;
            transition: all 0.2s;
        }
        .tab-btn.active {
            background: var(--white);
            color: var(--text-dark);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }

        /* Table Styles */
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .table th { 
            padding: 12px 20px; 
            text-align: left; 
            font-weight: 600; 
            color: var(--text-light); 
            border-bottom: 1px solid var(--border); 
            text-transform: uppercase;
            font-size: 12px;
        }
        .table td { 
            padding: 12px 20px; 
            border-bottom: 1px solid var(--border); 
            color: var(--text-dark);
            vertical-align: middle;
        }
        .table tr:last-child td { border-bottom: none; }
        
        /* Badges */
        .badge { padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; }
        .badge-approved { background: #e6f7ef; color: var(--primary); }
        .badge-pending { background: #fff8e1; color: #f39c12; }
        .badge-lecture { background: #e7f3ff; color: #3498db; }
        .badge-lab { background: #fef0f0; color: #e74c3c; }

        /* Schedule Grid */
        .schedule-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            padding: 20px;
        }
        .day-column {
            background: #f8fafc;
            border-radius: 6px;
            border: 1px solid var(--border);
            overflow: hidden;
        }
        .day-header {
            background: #fff;
            padding: 10px;
            text-align: center;
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            color: var(--text-dark);
        }
        .class-block {
            background: var(--white);
            margin: 10px;
            padding: 10px;
            border-radius: 4px;
            border-left: 3px solid var(--primary);
            box-shadow: 0 2px 4px rgba(0,0,0,0.03);
            font-size: 13px;
        }
        .block-time { font-weight: 600; color: var(--primary); margin-bottom: 3px; font-size: 12px; }
        .block-subject { font-weight: 600; color: var(--text-dark); }
        .block-meta { font-size: 12px; color: var(--text-light); margin-top: 2px; }

        /* View Control */
        .view-section { display: none; }
        .view-section.active { display: block; }

        @media (max-width: 1000px) {
            .navbar { padding: 0 20px; }
            .main-wrapper { padding: 20px; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Student Portal
        </div>
        <div class="user-menu">
            <span><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>
        <div class="sidebar-content">
            <div class="sidebar-header">Quick Actions</div>
            <a href="enroll.php" class="side-link">
                <span class="side-icon">📝</span> Enroll Subjects
            </a>
            <a href="enrollment_status.php" class="side-link">
                <span class="side-icon">📚</span> My Schedule
            </a>
            <a href="curriculum_checklist.php" class="side-link">
                <span class="side-icon">📋</span> Curriculum
            </a>
            <a href="print_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Print COR
            </a>
            <a href="profile.php" class="side-link">
                <span class="side-icon">👤</span> My Profile
            </a>
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <h1 class="page-title">Enrollment Status</h1>
            <div class="page-subtitle">
                <?php if ($activeYear): ?>
                    Term: <strong><?php echo $activeYear['year_name']; ?> - <?php echo $activeYear['semester']; ?></strong>
                <?php else: ?>
                    No Active Term
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : 'ℹ️'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Total Subjects</div>
                <div class="stat-value"><?php echo $totalSubjects; ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Units</div>
                <div class="stat-value"><?php echo $totalUnits; ?> <span style="font-size:14px; color:#999; font-weight:400;">/ <?php echo $maxUnits; ?></span></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Pending Approval</div>
                <div class="stat-value" style="color: <?php echo $pendingCount > 0 ? '#f39c12' : '#2ecc71'; ?>">
                    <?php echo $pendingCount; ?>
                </div>
            </div>
        </div>

        <?php if ($totalSubjects > 0): ?>
            <div class="card">
                <div class="card-header">
                    <div class="card-title">Enrolled Classes</div>
                    <div class="tab-group">
                        <button class="tab-btn active" onclick="switchView('list', this)">📋 List View</button>
                        <button class="tab-btn" onclick="switchView('schedule', this)">📅 Schedule View</button>
                    </div>
                </div>

                <div id="listView" class="view-section active">
                    <div class="table-container">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Subject Code</th>
                                    <th>Subject Name</th>
                                    <th>Section</th>
                                    <th>Schedule</th>
                                    <th>Units</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($enrolledClasses as $class): ?>
                                    <tr>
                                        <td style="font-weight:600;"><?php echo htmlspecialchars($class['subject_code']); ?></td>
                                        <td>
                                            <?php echo htmlspecialchars($class['subject_name']); ?>
                                            <div style="font-size:11px; color:var(--text-light); margin-top:2px;">
                                                Type: <?php echo ucfirst($class['class_type']); ?>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($class['section_name']); ?></td>
                                        <td>
                                            <div style="font-size:13px;">
                                                <?php echo htmlspecialchars($class['schedule_day']); ?>
                                            </div>
                                            <div style="font-size:12px; color:var(--text-light);">
                                                <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                                <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                            </div>
                                            <div style="font-size:11px; color:var(--text-light);">
                                                Room: <?php echo htmlspecialchars($class['room']); ?>
                                            </div>
                                        </td>
                                        <td><?php echo $class['units']; ?></td>
                                        <td>
                                            <span class="badge <?php echo $class['is_approved'] ? 'badge-approved' : 'badge-pending'; ?>">
                                                <?php echo $class['is_approved'] ? 'Approved' : 'Pending'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="scheduleView" class="view-section">
                    <div class="schedule-grid">
                        <?php foreach ($scheduleByDay as $day => $classes): ?>
                            <div class="day-column">
                                <div class="day-header"><?php echo $day; ?></div>
                                <?php if (empty($classes)): ?>
                                    <div style="padding:20px; text-align:center; color:#ccc; font-size:12px;">No classes</div>
                                <?php else: ?>
                                    <?php foreach ($classes as $class): ?>
                                        <div class="class-block">
                                            <div class="block-time">
                                                <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?> - 
                                                <?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                            </div>
                                            <div class="block-subject">
                                                <?php echo htmlspecialchars($class['subject_code']); ?>
                                            </div>
                                            <div class="block-meta">
                                                <?php echo htmlspecialchars($class['section_name']); ?> • <?php echo htmlspecialchars($class['room']); ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="card">
                <div class="card-body" style="text-align:center; padding:50px;">
                    <div style="font-size:40px; margin-bottom:10px;">📂</div>
                    <h3 style="color:var(--text-dark); margin-bottom:10px;">No Classes Enrolled</h3>
                    <p style="color:var(--text-light); margin-bottom:20px;">You have not enrolled in any subjects for this semester yet.</p>
                    <a href="enroll.php" class="btn btn-primary" style="background:var(--primary); color:white; padding:10px 20px; text-decoration:none; border-radius:4px;">Go to Enrollment</a>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <script>
        function switchView(viewName, btn) {
            // Hide all views
            document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
            // Show selected view
            document.getElementById(viewName + 'View').classList.add('active');
            
            // Update buttons
            document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
            btn.classList.add('active');
        }
    </script>

</body>
</html>