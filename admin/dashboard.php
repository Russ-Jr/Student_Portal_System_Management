<?php
// admin portal
require_once '../config.php';
startSecureSession();
requireRole(['admin']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get comprehensive system statistics
$statsQuery = "SELECT 
    (SELECT COUNT(*) FROM users WHERE is_active = 1) as total_users,
    (SELECT COUNT(*) FROM users WHERE role = 'student' AND is_active = 1) as total_students,
    (SELECT COUNT(*) FROM users WHERE role IN ('teacher', 'professor') AND is_active = 1) as total_teachers,
    (SELECT COUNT(*) FROM users WHERE role = 'dean' AND is_active = 1) as total_deans,
    (SELECT COUNT(*) FROM users WHERE role = 'chairperson' AND is_active = 1) as total_chairpersons,
    (SELECT COUNT(*) FROM colleges WHERE is_active = 1) as total_colleges,
    (SELECT COUNT(*) FROM departments WHERE is_active = 1) as total_departments,
    (SELECT COUNT(*) FROM courses WHERE is_active = 1) as total_courses,
    (SELECT COUNT(*) FROM subjects WHERE is_active = 1) as total_subjects,
    (SELECT COUNT(*) FROM class_sections WHERE is_active = 1) as total_classes,
    (SELECT COUNT(*) FROM enrollments WHERE status = 'enrolled') as total_enrollments,
    (SELECT COUNT(*) FROM enrollments WHERE is_approved = 0) as pending_approvals,
    (SELECT COUNT(*) FROM enrollments WHERE enrollment_type = 'irregular') as irregular_students,
    (SELECT COUNT(*) FROM student_applications WHERE application_status = 'pending') as pending_applications";

$statsResult = $db->query($statsQuery);
$stats = $statsResult->fetch_assoc();

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Get recent activities (last 15)
$activitiesQuery = "SELECT al.*, u.user_id, u.first_name, u.last_name, u.role
FROM audit_logs al
LEFT JOIN users u ON al.user_id = u.id
ORDER BY al.created_at DESC
LIMIT 15";
$activitiesResult = $db->query($activitiesQuery);

// Get enrollment statistics by type
$enrollmentTypeQuery = "SELECT 
    enrollment_type, 
    COUNT(*) as count 
FROM enrollments 
WHERE status = 'enrolled' 
GROUP BY enrollment_type";
$enrollmentTypeResult = $db->query($enrollmentTypeQuery);
$enrollmentTypes = [];
while ($row = $enrollmentTypeResult->fetch_assoc()) {
    $enrollmentTypes[$row['enrollment_type']] = $row['count'];
}

// Get college statistics
$collegeStatsQuery = "SELECT 
    c.college_code,
    c.college_name,
    COUNT(DISTINCT u.id) as student_count,
    COUNT(DISTINCT co.id) as course_count
FROM colleges c
LEFT JOIN users u ON c.id = u.college_id AND u.role = 'student' AND u.is_active = 1
LEFT JOIN courses co ON c.id = co.college_id AND co.is_active = 1
WHERE c.is_active = 1
GROUP BY c.id
ORDER BY student_count DESC
LIMIT 5";
$collegeStatsResult = $db->query($collegeStatsQuery);

// Get class capacity summary
$capacityQuery = "SELECT 
    COUNT(*) as total_classes,
    SUM(max_students) as total_capacity,
    SUM(capacity_enrolled) as total_enrolled,
    SUM(max_students - capacity_enrolled) as available_slots
FROM class_sections 
WHERE is_active = 1";
$capacityResult = $db->query($capacityQuery);
$capacity = $capacityResult->fetch_assoc();

// Calculate utilization percentage
$utilization = $capacity['total_capacity'] > 0 ? round(($capacity['total_enrolled'] / $capacity['total_capacity']) * 100, 1) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        /* body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: url('../images/Tower.jpg') no-repeat center center fixed;
            background-size: cover; 
        }
         
        body::before {
            content: '';
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.6);  
            z-index: -1; 
        } */
        .navbar { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .navbar h1 { font-size: 20px; }
        .navbar-left { display:flex; align-items:center; gap:10px; }
        .navbar-right { display: flex; align-items: center; gap: 20px; }
        .user-info { display: flex; align-items: center; gap: 10px; }
        .logout-btn { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }
        .logout-btn:hover { background: rgba(255,255,255,0.3); }
        .container { margin: 30px; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); transition: transform 0.3s; border-left: 4px solid #667eea; position: relative; overflow: hidden; }
        .stat-card:hover { transform: translateY(-5px); box-shadow: 0 4px 15px rgba(0,0,0,0.15); }
        .stat-card.primary { border-left-color: #667eea; }
        .stat-card.success { border-left-color: #27ae60; }
        .stat-card.warning { border-left-color: #f39c12; }
        .stat-card.danger { border-left-color: #e74c3c; }
        .stat-card.info { border-left-color: #3498db; }
        .stat-icon { position: absolute; right: 20px; top: 20px; font-size: 48px; opacity: 0.1; }
        .stat-label { color: #666; font-size: 13px; margin-bottom: 8px; text-transform: uppercase; font-weight: 600; }
        .stat-value { font-size: 36px; font-weight: bold; color: #333; line-height: 1; }
        .stat-change { font-size: 12px; color: #27ae60; margin-top: 8px; }
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .section-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }
        .section-title { font-size: 20px; color: #333; font-weight: 600; }
        .quick-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 30px; }
        .action-btn { background: white; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); text-decoration: none; color: #333; transition: all 0.3s; text-align: center; font-weight: 600; border: 2px solid transparent; }
        .action-btn:hover { transform: translateY(-3px); box-shadow: 0 4px 15px rgba(0,0,0,0.15); border-color: #667eea; color: #667eea; }
        .action-icon { font-size: 32px; margin-bottom: 10px; display: block; }
        .year-info { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 10px; margin-bottom: 30px; }
        .year-info h3 { margin-bottom: 5px; font-size: 18px; }
        .year-info p { opacity: 0.9; font-size: 14px; }
        .activity-item { padding: 15px; border-left: 4px solid #667eea; background-color: #f8f9fa; margin-bottom: 10px; border-radius: 5px; }
        .activity-header { display: flex; justify-content: space-between; margin-bottom: 5px; }
        .activity-user { font-weight: 600; color: #333; font-size: 14px; }
        .activity-time { color: #999; font-size: 12px; }
        .activity-action { color: #666; font-size: 14px; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; display: inline-block; margin-left: 5px; }
        .badge-admin { background-color: #fee; color: #c33; }
        .badge-dean { background-color: #f8d7da; color: #721c24; }
        .badge-chairperson { background-color: #fff3cd; color: #856404; }
        .badge-teacher { background-color: #d4edda; color: #155724; }
        .badge-student { background-color: #d1ecf1; color: #0c5460; }
        .badge-warning { background-color: #fff3cd; color: #856404; }
        .college-list { list-style: none; }
        .college-item { padding: 12px; border-bottom: 1px solid #f0f0f0; display: flex; justify-content: space-between; align-items: center; }
        .college-item:last-child { border-bottom: none; }
        .college-name { font-weight: 600; color: #667eea; }
        .college-stats { display: flex; gap: 15px; font-size: 13px; color: #666; }
        .alert-box { background: #fff3cd; border-left: 4px solid #f39c12; padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-box strong { color: #856404; }
        .progress-bar { background: #e0e0e0; height: 10px; border-radius: 5px; overflow: hidden; margin-top: 8px; }
        .progress-fill { background: linear-gradient(90deg, #667eea 0%, #764ba2 100%); height: 100%; transition: width 0.3s; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-left">
            <img src="../images/NDAS-short-logo.png" alt="NDAS Logo" style="height:60px;">
            <h1>⚙️ <?php echo SITE_NAME; ?> - Admin Portal</h1>
        </div> 
        <div class="navbar-right">
            <div class="user-info">
                <span>Welcome, <strong><?php echo $user['first_name'] . ' ' . $user['last_name']; ?></strong></span>
            </div>
            <a href="../logout.php" class="logout-btn">Logout</a>
        </div>
    </nav>
    
    <div class="container">
        <?php if ($activeYear): ?>
        <div class="year-info">
            <h3>📅 Active Academic Period</h3>
            <p><?php echo $activeYear['year_name']; ?> - <?php echo $activeYear['semester']; ?></p>
            <small><?php echo formatDate($activeYear['start_date']); ?> to <?php echo formatDate($activeYear['end_date']); ?></small>
        </div>
        <?php endif; ?>
        
        <?php if ($stats['pending_approvals'] > 0 || $stats['pending_applications'] > 0): ?>
        <div class="alert-box">
            <strong>⚠️ Action Required:</strong>
            <?php if ($stats['pending_approvals'] > 0): ?>
                <a href="manage_enrollments.php?approval=pending" style="color: #856404; text-decoration: underline;">
                    <?php echo $stats['pending_approvals']; ?> enrollment(s) awaiting approval
                </a>
            <?php endif; ?>
            <?php if ($stats['pending_applications'] > 0): ?>
                <?php if ($stats['pending_approvals'] > 0) echo ' | '; ?>
                <a href="review_applications.php?status=pending" style="color: #856404; text-decoration: underline;">
                    <?php echo $stats['pending_applications']; ?> student application(s) pending review
                </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        
        <!-- Main Statistics -->
        <div class="stats-grid">
            <div class="stat-card primary">
                <div class="stat-icon">👥</div>
                <div class="stat-label">Total Users</div>
                <div class="stat-value"><?php echo number_format($stats['total_users']); ?></div>
            </div>
            <div class="stat-card info">
                <div class="stat-icon">🎓</div>
                <div class="stat-label">Total Students</div>
                <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                <?php if ($stats['irregular_students'] > 0): ?>
                    <div class="stat-change" style="color: #f39c12;">
                        <?php echo $stats['irregular_students']; ?> irregular
                    </div>
                <?php endif; ?>
            </div>
            <div class="stat-card success">
                <div class="stat-icon">👨‍🏫</div>
                <div class="stat-label">Teachers/Professors</div>
                <div class="stat-value"><?php echo number_format($stats['total_teachers']); ?></div>
            </div>
            <div class="stat-card warning">
                <div class="stat-icon">📋</div>
                <div class="stat-label">Active Enrollments</div>
                <div class="stat-value"><?php echo number_format($stats['total_enrollments']); ?></div>
                <?php if ($stats['pending_approvals'] > 0): ?>
                    <div class="stat-change" style="color: #e74c3c;">
                        <?php echo $stats['pending_approvals']; ?> pending approval
                    </div>
                <?php endif; ?>
            </div>
            <div class="stat-card primary">
                <div class="stat-icon">🏛️</div>
                <div class="stat-label">Colleges</div>
                <div class="stat-value"><?php echo number_format($stats['total_colleges']); ?></div>
            </div>
            <div class="stat-card info">
                <div class="stat-icon">🏢</div>
                <div class="stat-label">Departments</div>
                <div class="stat-value"><?php echo number_format($stats['total_departments']); ?></div>
            </div>
            <div class="stat-card success">
                <div class="stat-icon">📚</div>
                <div class="stat-label">Active Courses</div>
                <div class="stat-value"><?php echo number_format($stats['total_courses']); ?></div>
            </div>
            <div class="stat-card warning">
                <div class="stat-icon">📖</div>
                <div class="stat-label">Active Subjects</div>
                <div class="stat-value"><?php echo number_format($stats['total_subjects']); ?></div>
            </div>
            <div class="stat-card danger">
                <div class="stat-icon">🏫</div>
                <div class="stat-label">Class Sections</div>
                <div class="stat-value"><?php echo number_format($stats['total_classes']); ?></div>
            </div>
        </div>
        
        <!-- Class Capacity Overview -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">📊 Class Capacity Overview</h2>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                <div>
                    <div style="color: #666; font-size: 13px; margin-bottom: 5px;">Total Capacity</div>
                    <div style="font-size: 24px; font-weight: bold; color: #667eea;">
                        <?php echo number_format($capacity['total_capacity']); ?>
                    </div>
                </div>
                <div>
                    <div style="color: #666; font-size: 13px; margin-bottom: 5px;">Enrolled</div>
                    <div style="font-size: 24px; font-weight: bold; color: #27ae60;">
                        <?php echo number_format($capacity['total_enrolled']); ?>
                    </div>
                </div>
                <div>
                    <div style="color: #666; font-size: 13px; margin-bottom: 5px;">Available Slots</div>
                    <div style="font-size: 24px; font-weight: bold; color: #f39c12;">
                        <?php echo number_format($capacity['available_slots']); ?>
                    </div>
                </div>
                <div>
                    <div style="color: #666; font-size: 13px; margin-bottom: 5px;">Utilization Rate</div>
                    <div style="font-size: 24px; font-weight: bold; color: <?php echo $utilization >= 80 ? '#e74c3c' : ($utilization >= 60 ? '#f39c12' : '#27ae60'); ?>">
                        <?php echo $utilization; ?>%
                    </div>
                    <div class="progress-bar">
                        <div class="progress-fill" style="width: <?php echo $utilization; ?>%;"></div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Leadership Overview -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">👔 Leadership Overview</h2>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 20px; text-align: center;">
                <div>
                    <div style="font-size: 32px; font-weight: bold; color: #667eea;">
                        <?php echo $stats['total_deans']; ?>
                    </div>
                    <div style="color: #666; font-size: 14px;">Deans</div>
                </div>
                <div>
                    <div style="font-size: 32px; font-weight: bold; color: #667eea;">
                        <?php echo $stats['total_chairpersons']; ?>
                    </div>
                    <div style="color: #666; font-size: 14px;">Chairpersons</div>
                </div>
            </div>
        </div>
        
        <!-- Quick Actions -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">⚡ Quick Actions</h2>
            </div>
            <div class="quick-actions">
                <a href="manage_users.php" class="action-btn">
                    <div class="action-icon">👥</div>
                    <div>Manage Users</div>
                </a>
                <a href="manage_colleges.php" class="action-btn">
                    <div class="action-icon">🏛️</div>
                    <div>Colleges & Depts</div>
                </a>
                <a href="manage_courses.php" class="action-btn">
                    <div class="action-icon">📚</div>
                    <div>Manage Courses</div>
                </a>
                <a href="manage_subjects.php" class="action-btn">
                    <div class="action-icon">📖</div>
                    <div>Manage Subjects</div>
                </a>
                <a href="manage_curriculum.php" class="action-btn">
                    <div class="action-icon">📋</div>
                    <div>Build Curriculum</div>
                </a>
                <a href="manage_classes.php" class="action-btn">
                    <div class="action-icon">🏫</div>
                    <div>Manage Classes</div>
                </a>
                <a href="manage_enrollments.php" class="action-btn">
                    <div class="action-icon">📝</div>
                    <div>Enrollments</div>
                </a>
                <a href="review_applications.php" class="action-btn">
                    <div class="action-icon">📄</div>
                    <div>Applications</div>
                </a>
                <a href="manage_school_years.php" class="action-btn">
                    <div class="action-icon">📅</div>
                    <div>School Years</div>
                </a>
                <a href="reports.php" class="action-btn">
                    <div class="action-icon">📊</div>
                    <div>Reports</div>
                </a>
                <a href="backup.php" class="action-btn">
                    <div class="action-icon">💾</div>
                    <div>Backup Data</div>
                </a>
            </div>
        </div>
        
        <!-- Top Colleges by Student Count -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">🏆 Top Colleges by Enrollment</h2>
            </div>
            <?php if ($collegeStatsResult->num_rows > 0): ?>
                <ul class="college-list">
                    <?php while ($college = $collegeStatsResult->fetch_assoc()): ?>
                        <li class="college-item">
                            <div>
                                <div class="college-name"><?php echo $college['college_code']; ?></div>
                                <div style="font-size: 13px; color: #666;"><?php echo $college['college_name']; ?></div>
                            </div>
                            <div class="college-stats">
                                <span>👥 <?php echo number_format($college['student_count']); ?> students</span>
                                <span>📚 <?php echo $college['course_count']; ?> courses</span>
                            </div>
                        </li>
                    <?php endwhile; ?>
                </ul>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 20px;">No college data available</p>
            <?php endif; ?>
        </div>
        
        <!-- Recent Activities -->
        <div class="section">
            <div class="section-header">
                <h2 class="section-title">📋 Recent System Activities</h2>
            </div>
            <?php if ($activitiesResult->num_rows > 0): ?>
                <?php while ($activity = $activitiesResult->fetch_assoc()): ?>
                    <div class="activity-item">
                        <div class="activity-header">
                            <span class="activity-user">
                                <?php if ($activity['user_id']): ?>
                                    <?php echo $activity['first_name'] . ' ' . $activity['last_name']; ?>
                                    <span class="badge badge-<?php echo $activity['role']; ?>">
                                        <?php echo strtoupper($activity['role']); ?>
                                    </span>
                                <?php else: ?>
                                    System
                                <?php endif; ?>
                            </span>
                            <span class="activity-time">
                                <?php echo formatDate($activity['created_at'], 'M d, Y g:i A'); ?>
                            </span>
                        </div>
                        <div class="activity-action">
                            <?php echo htmlspecialchars($activity['action']); ?>
                            <?php if ($activity['table_name']): ?>
                                <span style="color: #999;">- <?php echo $activity['table_name']; ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 20px;">No recent activities</p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>