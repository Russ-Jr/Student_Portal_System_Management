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
$viewType = isset($_GET['view']) ? $_GET['view'] : 'week'; // week, day, list
$selectedDay = isset($_GET['day']) ? $_GET['day'] : date('l');

// Get Teacher's College Info
$collegeQuery = "SELECT c.college_name, c.college_code FROM colleges c WHERE c.id = ?";
$stmt = $conn->prepare($collegeQuery);
$stmt->bind_param("i", $user['college_id']);
$stmt->execute();
$collegeInfo = $stmt->get_result()->fetch_assoc();

// Get all classes
$classesQuery = "
    SELECT 
        cs.id, cs.section_name, s.subject_code, s.subject_name, s.units,
        cs.schedule_day, cs.schedule_time_start, cs.schedule_time_end,
        cs.room, cs.year_level, cs.semester, cs.class_type,
        cs.capacity_enrolled, cs.max_students, co.course_code
    FROM class_sections cs
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN courses co ON cs.course_id = co.id
    WHERE cs.teacher_id = ? AND cs.school_year_id = ? AND cs.is_active = 1
    ORDER BY 
        CASE cs.schedule_day
            WHEN 'Monday' THEN 1 WHEN 'Tuesday' THEN 2 WHEN 'Wednesday' THEN 3
            WHEN 'Thursday' THEN 4 WHEN 'Friday' THEN 5 WHEN 'Saturday' THEN 6 WHEN 'Sunday' THEN 7
        END,
        cs.schedule_time_start
";
$stmt = $conn->prepare($classesQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$classesResult = $stmt->get_result();

// Organize classes
$scheduleByDay = [
    'Monday' => [], 'Tuesday' => [], 'Wednesday' => [], 'Thursday' => [], 'Friday' => [], 'Saturday' => [], 'Sunday' => []
];

$allClasses = [];
while ($class = $classesResult->fetch_assoc()) {
    $allClasses[] = $class;
    $scheduleByDay[$class['schedule_day']][] = $class;
}

// Calculate statistics
$stats = [
    'total_classes' => count($allClasses),
    'total_students' => 0,
    'total_units' => 0,
    'teaching_days' => 0,
    'total_hours' => 0
];

$uniqueDays = [];
foreach ($allClasses as $class) {
    $stats['total_students'] += $class['capacity_enrolled'];
    $stats['total_units'] += $class['units'];
    if (!in_array($class['schedule_day'], $uniqueDays)) $uniqueDays[] = $class['schedule_day'];
    $hours = (strtotime($class['schedule_time_end']) - strtotime($class['schedule_time_start'])) / 3600;
    $stats['total_hours'] += $hours;
}
$stats['teaching_days'] = count($uniqueDays);

// Time slots (7 AM - 9 PM)
$timeSlots = [];
for ($hour = 7; $hour <= 21; $hour++) $timeSlots[] = sprintf("%02d:00:00", $hour);
$daysOfWeek = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

function isClassInTimeSlot($class, $timeSlot) {
    $slotStart = strtotime($timeSlot);
    $slotEnd = $slotStart + 3600;
    $classStart = strtotime($class['schedule_time_start']);
    $classEnd = strtotime($class['schedule_time_end']);
    return ($classStart < $slotEnd && $classEnd > $slotStart);
}

function formatTime($time) {
    return date('g:i A', strtotime($time));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Schedule - <?php echo SITE_NAME; ?></title>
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
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }
        .logout-btn { color: #e74c3c; }

        .container { 
            max-width: 1600px; 
            margin: 30px auto; 
            padding: 0 40px; 
        }
        
        /* Minimalist Page Header */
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

        /* Top Stats Row */
        .stats-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); 
            gap: 20px; 
            margin-bottom: 30px; 
        }
        .stat-card { 
            background: var(--white); 
            padding: 15px; 
            border-radius: 6px; 
            border: 1px solid var(--border);
            text-align: center;
        }
        .stat-label { 
            font-size: 11px; 
            color: var(--text-light); 
            margin-bottom: 5px; 
            text-transform: uppercase; 
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        .stat-value { 
            font-size: 24px; 
            font-weight: 700; 
            color: var(--text-dark); 
        }
        
        /* View Controls */
        .controls-container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            background: var(--white);
            padding: 10px 15px;
            border-radius: 6px;
            border: 1px solid var(--border);
            flex-wrap: wrap;
            gap: 15px;
        }
        
        .view-toggle {
            display: flex;
            background: #f1f3f5;
            padding: 3px;
            border-radius: 6px;
        }
        .toggle-btn {
            padding: 6px 15px;
            font-size: 13px;
            color: var(--text-light);
            text-decoration: none;
            border-radius: 4px;
            font-weight: 500;
            transition: all 0.2s;
        }
        .toggle-btn.active {
            background: var(--white);
            color: var(--text-dark);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        
        .day-select {
            padding: 6px 12px;
            border: 1px solid var(--border);
            border-radius: 4px;
            font-size: 13px;
            background: var(--white);
        }
        
        .btn-print {
            padding: 6px 15px;
            font-size: 13px;
            background: var(--text-dark);
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
        }
        
        /* Week View Grid */
        .schedule-container {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            overflow-x: auto;
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
        }
        .schedule-grid { 
            display: grid; 
            grid-template-columns: 80px repeat(7, 1fr); 
            min-width: 1000px;
        }
        .grid-header { 
            background: #f8f9fa; 
            padding: 12px; 
            text-align: center; 
            font-weight: 600; 
            color: var(--text-light); 
            font-size: 13px; 
            border-bottom: 1px solid var(--border);
            border-right: 1px solid var(--border);
        }
        .grid-header:last-child { border-right: none; }
        
        .grid-time { 
            background: #fcfcfc; 
            padding: 10px; 
            text-align: center; 
            font-size: 11px; 
            color: var(--text-light); 
            border-bottom: 1px solid var(--border);
            border-right: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        .grid-cell { 
            border-right: 1px solid var(--border); 
            border-bottom: 1px solid var(--border); 
            min-height: 70px; 
            padding: 4px;
            background: var(--white);
        }
        .grid-cell:last-child { border-right: none; }
        .grid-cell.has-class { background-color: #f9fbfd; }
        
        .class-block { 
            background: #e3f2fd; 
            color: #1565c0; 
            border-left: 3px solid #1976d2; 
            padding: 6px 8px; 
            border-radius: 4px; 
            font-size: 11px; 
            height: 100%; 
            cursor: pointer; 
            transition: all 0.2s;
            overflow: hidden;
        }
        .class-block:hover { 
            background: #bbdefb; 
            transform: translateY(-1px); 
        }
        .class-block-code { font-weight: 700; font-size: 12px; margin-bottom: 2px; }
        .class-block-name { opacity: 0.9; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .class-block-room { font-size: 10px; opacity: 0.8; }
        
        /* Day/List View Cards */
        .list-container { max-width: 900px; margin: 0 auto; }
        .day-group { margin-bottom: 30px; }
        .day-header { 
            font-size: 16px; 
            font-weight: 600; 
            color: var(--text-dark); 
            margin-bottom: 15px; 
            padding-bottom: 5px;
            border-bottom: 2px solid var(--border);
        }
        
        .class-card {
            background: var(--white);
            border: 1px solid var(--border);
            padding: 20px;
            border-radius: 6px;
            margin-bottom: 15px;
            transition: all 0.2s;
            border-left: 3px solid var(--primary);
            cursor: pointer;
        }
        .class-card:hover {
            box-shadow: 0 4px 10px rgba(0,0,0,0.03);
            border-color: var(--primary);
        }
        .class-header { display: flex; justify-content: space-between; margin-bottom: 10px; }
        .class-time { font-size: 13px; font-weight: 600; color: var(--primary); }
        .class-room { font-size: 13px; color: var(--text-light); }
        .class-title { font-size: 16px; font-weight: 600; color: var(--text-dark); margin-bottom: 5px; }
        .class-meta { font-size: 13px; color: var(--text-light); display: flex; gap: 15px; }
        .meta-item { display: flex; align-items: center; gap: 5px; }
        
        .badge { padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; background: #f1f3f5; color: var(--text-dark); }
        
        .empty-state { text-align: center; padding: 60px 20px; color: #999; }
        .empty-state h3 { font-size: 18px; color: var(--text-dark); margin-bottom: 5px; }

        @media print {
            .navbar, .controls-container, .logout-btn { display: none; }
            .container { padding: 0; margin: 0; max-width: 100%; }
            .schedule-container { border: none; box-shadow: none; }
            body { background: white; -webkit-print-color-adjust: exact; }
            .class-block { background: #e3f2fd !important; border-left-color: #1565c0 !important; }
        }
        
        @media (max-width: 768px) {
            .navbar { padding: 0 20px; }
            .container { padding: 0 20px; }
            .grid-header { font-size: 11px; padding: 5px; }
            .grid-time { font-size: 10px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            My Schedule
        </div>
        <div class="user-menu">
            <a href="dashboard.php" class="nav-link">Dashboard</a>
            <a href="../logout.php" class="nav-link logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">Teaching Schedule</h1>
            <p class="page-subtitle">
                Teacher: <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong> |
                Term: <strong><?php echo $activeSchoolYear ? htmlspecialchars($activeSchoolYear['year_name'] . ' - ' . $activeSchoolYear['semester']) : 'N/A'; ?></strong>
            </p>
        </div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">Classes</div>
                <div class="stat-value"><?php echo $stats['total_classes']; ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Students</div>
                <div class="stat-value" style="color: #27ae60;"><?php echo $stats['total_students']; ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Units</div>
                <div class="stat-value" style="color: #f39c12;"><?php echo $stats['total_units']; ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Hours/Week</div>
                <div class="stat-value" style="color: #9b59b6;"><?php echo number_format($stats['total_hours'], 1); ?></div>
            </div>
        </div>
        
        <div class="controls-container">
            <div class="view-toggle">
                <a href="?view=week" class="toggle-btn <?php echo $viewType === 'week' ? 'active' : ''; ?>">📊 Week</a>
                <a href="?view=day" class="toggle-btn <?php echo $viewType === 'day' ? 'active' : ''; ?>">📆 Day</a>
                <a href="?view=list" class="toggle-btn <?php echo $viewType === 'list' ? 'active' : ''; ?>">📋 List</a>
            </div>
            
            <?php if ($viewType === 'day'): ?>
                <select class="day-select" onchange="window.location.href='?view=day&day=' + this.value">
                    <?php foreach ($daysOfWeek as $day): ?>
                        <option value="<?php echo $day; ?>" <?php echo $selectedDay === $day ? 'selected' : ''; ?>><?php echo $day; ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            
            <button class="btn-print" onclick="window.print()">🖨️ Print</button>
        </div>
        
        <?php if (count($allClasses) === 0): ?>
            <div class="empty-state">
                <h3>No Classes Assigned</h3>
                <p>You don't have any classes assigned for this academic year yet.</p>
            </div>
        <?php else: ?>
            
            <?php if ($viewType === 'week'): ?>
                <div class="schedule-container">
                    <div class="schedule-grid">
                        <div class="grid-header">Time</div>
                        <?php foreach ($daysOfWeek as $day): ?>
                            <div class="grid-header">
                                <?php echo substr($day, 0, 3); ?>
                                <?php if($day == date('l')): ?><span style="display:block; font-size:10px; color:var(--primary);">Today</span><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        
                        <?php foreach ($timeSlots as $timeSlot): ?>
                            <div class="grid-time"><?php echo date('g A', strtotime($timeSlot)); ?></div>
                            <?php foreach ($daysOfWeek as $day): ?>
                                <?php
                                $cellClasses = $scheduleByDay[$day];
                                $hasClass = false; $classInSlot = null;
                                foreach ($cellClasses as $class) {
                                    if (isClassInTimeSlot($class, $timeSlot)) { $hasClass = true; $classInSlot = $class; break; }
                                }
                                ?>
                                <div class="grid-cell <?php echo $hasClass ? 'has-class' : ''; ?>">
                                    <?php if ($hasClass && $classInSlot && date('H', strtotime($classInSlot['schedule_time_start'])) == date('H', strtotime($timeSlot))): ?>
                                        <div class="class-block" onclick="window.location.href='view_students.php?class=<?php echo $classInSlot['id']; ?>'">
                                            <div class="class-block-code"><?php echo htmlspecialchars($classInSlot['subject_code']); ?></div>
                                            <div class="class-block-name"><?php echo htmlspecialchars($classInSlot['section_name']); ?></div>
                                            <div class="class-block-room">📍 <?php echo htmlspecialchars($classInSlot['room'] ?? 'TBA'); ?></div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
                
            <?php elseif ($viewType === 'day'): ?>
                <div class="list-container">
                    <div class="day-group">
                        <div class="day-header"><?php echo $selectedDay; ?></div>
                        <?php if (count($scheduleByDay[$selectedDay]) > 0): ?>
                            <?php foreach ($scheduleByDay[$selectedDay] as $class): ?>
                                <div class="class-card" onclick="window.location.href='view_students.php?class=<?php echo $class['id']; ?>'">
                                    <div class="class-header">
                                        <div class="class-time">
                                            🕐 <?php echo formatTime($class['schedule_time_start']); ?> - <?php echo formatTime($class['schedule_time_end']); ?>
                                        </div>
                                        <div class="class-room">📍 <?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?></div>
                                    </div>
                                    <div class="class-title">
                                        <?php echo htmlspecialchars($class['subject_code']); ?> - <?php echo htmlspecialchars($class['subject_name']); ?>
                                    </div>
                                    <div class="class-meta">
                                        <span class="badge">Section: <?php echo htmlspecialchars($class['section_name']); ?></span>
                                        <span class="badge"><?php echo $class['units']; ?> Units</span>
                                        <span class="badge"><?php echo $class['capacity_enrolled']; ?> Students</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <p>No classes scheduled for today.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
            <?php else: ?>
                <div class="list-container">
                    <?php foreach ($daysOfWeek as $day): ?>
                        <?php if (count($scheduleByDay[$day]) > 0): ?>
                            <div class="day-group">
                                <div class="day-header"><?php echo $day; ?></div>
                                <?php foreach ($scheduleByDay[$day] as $class): ?>
                                    <div class="class-card" onclick="window.location.href='view_students.php?class=<?php echo $class['id']; ?>'">
                                        <div class="class-header">
                                            <div class="class-time">
                                                🕐 <?php echo formatTime($class['schedule_time_start']); ?> - <?php echo formatTime($class['schedule_time_end']); ?>
                                            </div>
                                            <div class="class-room">📍 <?php echo htmlspecialchars($class['room'] ?? 'TBA'); ?></div>
                                        </div>
                                        <div class="class-title">
                                            <?php echo htmlspecialchars($class['subject_code']); ?> - <?php echo htmlspecialchars($class['subject_name']); ?>
                                        </div>
                                        <div class="class-meta">
                                            <span class="badge"><?php echo htmlspecialchars($class['section_name']); ?></span>
                                            <span class="meta-item">👥 <?php echo $class['capacity_enrolled']; ?>/<?php echo $class['max_students']; ?></span>
                                            <?php if ($class['course_code']): ?>
                                                <span class="meta-item">🎓 <?php echo htmlspecialchars($class['course_code']); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            
        <?php endif; ?>
    </div>
</body>
</html>