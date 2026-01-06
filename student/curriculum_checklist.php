<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get student's course - FIXED: Prioritize student_applications for proper course assignment
$courseQuery = "SELECT c.*, col.college_name 
                FROM student_applications sa
                INNER JOIN courses c ON sa.assigned_course_id = c.id
                LEFT JOIN colleges col ON c.college_id = col.id
                WHERE sa.student_number = '" . $user['student_number'] . "'
                AND sa.application_status = 'enrolled'
                LIMIT 1";
$courseResult = $db->query($courseQuery);
$studentCourse = $courseResult->fetch_assoc();

// If no course found from applications, show error
if (!$studentCourse) {
    die('<script>alert("No course assigned to your account. Please contact the registrar\'s office."); window.location.href="dashboard.php";</script>');
}

// Check curriculum assignment status
$statusQuery = "SELECT curriculum_assigned, curriculum_assigned_at 
                FROM student_academic_status 
                WHERE student_id = '" . $user['id'] . "' 
                ORDER BY id DESC LIMIT 1";
$statusResult = $db->query($statusQuery);
$curriculumStatus = $statusResult->fetch_assoc();

$showCurriculumWarning = (!$curriculumStatus || $curriculumStatus['curriculum_assigned'] != 1);

// Get complete curriculum for student's course
$curriculumQuery = "SELECT 
    curr.id as curriculum_id,
    curr.year_level,
    curr.semester,
    curr.is_required,
    curr.prerequisite_subject_id,
    s.id as subject_id,
    s.subject_code,
    s.subject_name,
    s.units,
    s.subject_type,
    prereq.subject_code as prerequisite_code,
    prereq.subject_name as prerequisite_name
    FROM curriculum curr
    INNER JOIN subjects s ON curr.subject_id = s.id
    LEFT JOIN subjects prereq ON curr.prerequisite_subject_id = prereq.id
    WHERE curr.course_id = '" . $studentCourse['id'] . "' 
    AND curr.is_active = 1
    ORDER BY curr.year_level, curr.semester, curr.is_required DESC, s.subject_code";
$curriculumResult = $db->query($curriculumQuery);

// Get subjects the student has completed (passed)
$completedQuery = "SELECT 
    s.id as subject_id,
    s.subject_code,
    s.units,
    g.overall_grade,
    g.letter_grade,
    sy.year_name,
    sy.semester
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN grades g ON e.id = g.enrollment_id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    WHERE e.student_id = '" . $user['id'] . "' 
    AND g.overall_grade IS NOT NULL
    AND g.overall_grade >= 75
    AND e.status = 'completed'";
$completedResult = $db->query($completedQuery);

$completedSubjects = [];
while ($row = $completedResult->fetch_assoc()) {
    $completedSubjects[$row['subject_id']] = $row;
}

// Get currently enrolled subjects
$enrolledQuery = "SELECT 
    s.id as subject_id,
    s.subject_code,
    cs.section_name,
    sy.year_name,
    sy.semester
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    WHERE e.student_id = '" . $user['id'] . "' 
    AND e.status = 'enrolled'";
$enrolledResult = $db->query($enrolledQuery);

$enrolledSubjects = [];
while ($row = $enrolledResult->fetch_assoc()) {
    $enrolledSubjects[$row['subject_id']] = $row;
}

// Get failed subjects (need to retake)
$failedQuery = "SELECT 
    s.id as subject_id,
    s.subject_code,
    s.subject_name,
    g.overall_grade,
    sy.year_name,
    sy.semester
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN grades g ON e.id = g.enrollment_id
    INNER JOIN school_years sy ON cs.school_year_id = sy.id
    WHERE e.student_id = '" . $user['id'] . "' 
    AND g.overall_grade < 75
    AND e.status = 'completed'
    AND s.id NOT IN (
        SELECT DISTINCT s2.id 
        FROM enrollments e2
        INNER JOIN class_sections cs2 ON e2.class_section_id = cs2.id
        INNER JOIN subjects s2 ON cs2.subject_id = s2.id
        INNER JOIN grades g2 ON e2.id = g2.enrollment_id
        WHERE e2.student_id = '" . $user['id'] . "' 
        AND g2.overall_grade >= 75
        AND e2.status = 'completed'
    )";
$failedResult = $db->query($failedQuery);

$failedSubjects = [];
while ($row = $failedResult->fetch_assoc()) {
    $failedSubjects[$row['subject_id']] = $row;
}

// Organize curriculum by year and semester
$curriculumData = [];
$totalUnits = 0;
$completedUnits = 0;
$totalSubjects = 0;
$completedSubjectsCount = 0;

while ($row = $curriculumResult->fetch_assoc()) {
    $year = $row['year_level'];
    $sem = $row['semester'];
    
    if (!isset($curriculumData[$year])) {
        $curriculumData[$year] = [];
    }
    if (!isset($curriculumData[$year][$sem])) {
        $curriculumData[$year][$sem] = [];
    }
    
    // Check status
    $status = 'not_taken';
    $grade = null;
    $completedTerm = null;
    
    if (isset($completedSubjects[$row['subject_id']])) {
        $status = 'completed';
        $grade = $completedSubjects[$row['subject_id']]['overall_grade'];
        $completedTerm = $completedSubjects[$row['subject_id']]['year_name'] . ' - ' . 
                        $completedSubjects[$row['subject_id']]['semester'];
        $completedUnits += $row['units'];
        $completedSubjectsCount++;
    } elseif (isset($enrolledSubjects[$row['subject_id']])) {
        $status = 'enrolled';
        $completedTerm = $enrolledSubjects[$row['subject_id']]['year_name'] . ' - ' . 
                        $enrolledSubjects[$row['subject_id']]['semester'];
    } elseif (isset($failedSubjects[$row['subject_id']])) {
        $status = 'failed';
        $grade = $failedSubjects[$row['subject_id']]['overall_grade'];
    }
    
    $row['status'] = $status;
    $row['grade'] = $grade;
    $row['completed_term'] = $completedTerm;
    
    $curriculumData[$year][$sem][] = $row;
    $totalUnits += $row['units'];
    $totalSubjects++;
}

// Calculate progress percentage
$progressPercentage = $totalSubjects > 0 ? round(($completedSubjectsCount / $totalSubjects) * 100, 1) : 0;
$unitsPercentage = $totalUnits > 0 ? round(($completedUnits / $totalUnits) * 100, 1) : 0;

// Calculate GPA
$gpaQuery = "SELECT AVG(g.overall_grade) as gpa
             FROM enrollments e
             INNER JOIN grades g ON e.id = g.enrollment_id
             WHERE e.student_id = '" . $user['id'] . "' 
             AND g.overall_grade IS NOT NULL
             AND g.overall_grade >= 75
             AND e.status = 'completed'";
$gpaResult = $db->query($gpaQuery);
$gpaData = $gpaResult->fetch_assoc();
$gpa = $gpaData['gpa'] ? number_format($gpaData['gpa'], 2) : 'N/A';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Curriculum Checklist - <?php echo SITE_NAME; ?></title>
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

        /* Alerts */
        .alert-warning { 
            background: #fff8e1; 
            border: 1px solid #f39c12; 
            color: #d35400; 
            padding: 15px; 
            border-radius: 6px; 
            margin-bottom: 25px;
            font-size: 14px;
        }

        /* Cards */
        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 25px;
            margin-bottom: 30px;
        }

        /* Progress Card */
        .progress-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .progress-title { font-size: 18px; font-weight: 600; color: var(--text-dark); }
        .progress-percentage { font-size: 32px; font-weight: bold; color: var(--primary); }
        
        .progress-bars { display: grid; gap: 20px; }
        .progress-item { background: #f8fafc; padding: 15px; border-radius: 6px; border: 1px solid var(--border); }
        .progress-label { display: flex; justify-content: space-between; margin-bottom: 10px; font-size: 13px; font-weight: 500; color: var(--text-dark); }
        .progress-bar { width: 100%; height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; background: var(--primary); border-radius: 4px; transition: width 1s ease; }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 20px;
            margin-top: 25px;
        }
        .stat-card {
            background: #f8fafc;
            padding: 15px;
            border-radius: 6px;
            border: 1px solid var(--border);
            text-align: center;
        }
        .stat-label { font-size: 11px; color: var(--text-light); text-transform: uppercase; margin-bottom: 5px; font-weight: 600; }
        .stat-value { font-size: 24px; font-weight: 700; color: var(--text-dark); }

        /* Legend */
        .legend { display: flex; gap: 15px; flex-wrap: wrap; margin-top: 25px; justify-content: center; }
        .legend-item { display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--text-light); }
        .legend-dot { width: 10px; height: 10px; border-radius: 50%; }
        .legend-dot.completed { background: #27ae60; }
        .legend-dot.enrolled { background: #3498db; }
        .legend-dot.failed { background: #e74c3c; }
        .legend-dot.not-taken { background: #cbd5e0; }

        /* Curriculum Grid */
        .curriculum-grid { display: grid; gap: 30px; }
        .year-section { margin-bottom: 20px; }
        .year-header { 
            font-size: 18px; 
            font-weight: 600; 
            color: var(--text-dark); 
            margin-bottom: 15px; 
            padding-bottom: 10px; 
            border-bottom: 2px solid var(--border); 
        }
        
        .semester-grid { 
            display: grid; 
            grid-template-columns: 1fr 1fr; 
            gap: 30px; 
        }
        .semester-column { background: var(--white); }
        .semester-header { 
            font-size: 14px; 
            font-weight: 600; 
            color: var(--text-light); 
            text-transform: uppercase; 
            margin-bottom: 15px; 
            display: flex; 
            justify-content: space-between; 
        }

        /* Subject Item */
        .subject-item {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 15px;
            margin-bottom: 10px;
            border-left: 3px solid #cbd5e0; /* Default Gray */
            transition: transform 0.2s;
        }
        .subject-item:hover { transform: translateX(2px); }
        
        .subject-item.completed { border-left-color: #27ae60; background-color: #fcfdfd; }
        .subject-item.enrolled { border-left-color: #3498db; background-color: #fbfdff; }
        .subject-item.failed { border-left-color: #e74c3c; background-color: #fffafa; }
        
        .subject-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 5px; }
        .subject-code { font-weight: 600; font-size: 14px; color: var(--text-dark); }
        .subject-name { font-size: 13px; color: var(--text-light); margin-bottom: 8px; }
        
        .subject-meta { display: flex; gap: 10px; font-size: 11px; flex-wrap: wrap; }
        .meta-tag { background: #f1f5f9; padding: 2px 8px; border-radius: 4px; color: var(--text-light); }
        
        .grade-display { 
            margin-top: 10px; 
            padding-top: 8px; 
            border-top: 1px dashed var(--border); 
            font-size: 12px; 
            display: flex; 
            justify-content: space-between; 
        }
        .grade-val { font-weight: 700; color: var(--text-dark); }
        .grade-val.pass { color: #27ae60; }
        .grade-val.fail { color: #e74c3c; }

        .prerequisite { font-size: 11px; color: #d97706; margin-top: 5px; }

        .empty-state { padding: 30px; text-align: center; color: var(--text-light); font-size: 13px; font-style: italic; }

        @media (max-width: 1000px) {
            .navbar { padding: 0 20px; }
            .main-wrapper { padding: 20px; }
            .semester-grid { grid-template-columns: 1fr; }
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
            <h1 class="page-title">Curriculum Checklist</h1>
            <div class="page-subtitle">
                <?php echo htmlspecialchars($studentCourse['course_name']); ?> (<?php echo htmlspecialchars($studentCourse['course_code']); ?>)
            </div>
        </div>

        <?php if ($showCurriculumWarning): ?>
            <div class="alert-warning">
                <strong>⚠️ Notice:</strong> Curriculum assignment pending. Contact Registrar if issues persist.
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="progress-header">
                <div class="progress-title">Overall Progress</div>
                <div class="progress-percentage"><?php echo $progressPercentage; ?>%</div>
            </div>
            
            <div class="progress-bars">
                <div class="progress-item">
                    <div class="progress-label">
                        <span>Subjects Completed</span>
                        <span><?php echo $completedSubjectsCount; ?> / <?php echo $totalSubjects; ?></span>
                    </div>
                    <div class="progress-bar">
                        <div class="progress-fill" style="width: <?php echo $progressPercentage; ?>%;"></div>
                    </div>
                </div>
            </div>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-label">Total Units</div>
                    <div class="stat-value"><?php echo $totalUnits; ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">Completed</div>
                    <div class="stat-value" style="color: #27ae60;"><?php echo $completedSubjectsCount; ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">Remaining</div>
                    <div class="stat-value" style="color: #f39c12;"><?php echo $totalSubjects - $completedSubjectsCount; ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">Current GPA</div>
                    <div class="stat-value" style="color: #3498db;"><?php echo $gpa; ?></div>
                </div>
            </div>

            <div class="legend">
                <div class="legend-item"><div class="legend-dot completed"></div> Passed</div>
                <div class="legend-item"><div class="legend-dot enrolled"></div> Enrolled</div>
                <div class="legend-item"><div class="legend-dot failed"></div> Failed</div>
                <div class="legend-item"><div class="legend-dot not-taken"></div> Not Taken</div>
            </div>
        </div>

        <?php if (count($curriculumData) > 0): ?>
            <div class="curriculum-grid">
                <?php for ($year = 1; $year <= ($studentCourse['program_duration'] ?? 4); $year++): ?>
                    <div class="year-section">
                        <div class="year-header">Year Level <?php echo $year; ?></div>
                        
                        <div class="semester-grid">
                            <?php for ($sem = 1; $sem <= 2; $sem++): ?>
                                <div class="semester-column">
                                    <div class="semester-header">
                                        <span>Semester <?php echo $sem; ?></span>
                                        <span>
                                            <?php
                                            $semUnits = 0;
                                            if (isset($curriculumData[$year][$sem])) {
                                                foreach ($curriculumData[$year][$sem] as $subject) $semUnits += $subject['units'];
                                            }
                                            echo $semUnits . ' Units';
                                            ?>
                                        </span>
                                    </div>
                                    
                                    <div class="subject-list">
                                        <?php if (isset($curriculumData[$year][$sem]) && count($curriculumData[$year][$sem]) > 0): ?>
                                            <?php foreach ($curriculumData[$year][$sem] as $subject): ?>
                                                <div class="subject-item <?php echo $subject['status']; ?>">
                                                    <div class="subject-header">
                                                        <div class="subject-code"><?php echo htmlspecialchars($subject['subject_code']); ?></div>
                                                        <?php if ($subject['status'] == 'completed'): ?>
                                                            <span style="color:#27ae60; font-size:14px;">✔</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    
                                                    <div class="subject-name"><?php echo htmlspecialchars($subject['subject_name']); ?></div>
                                                    
                                                    <div class="subject-meta">
                                                        <span class="meta-tag"><?php echo $subject['units']; ?> Units</span>
                                                        <span class="meta-tag"><?php echo $subject['is_required'] ? 'Major' : 'Elective'; ?></span>
                                                    </div>

                                                    <?php if ($subject['prerequisite_code']): ?>
                                                        <div class="prerequisite">
                                                            📌 Pre-req: <?php echo htmlspecialchars($subject['prerequisite_code']); ?>
                                                        </div>
                                                    <?php endif; ?>

                                                    <?php if ($subject['status'] != 'not_taken'): ?>
                                                        <div class="grade-display">
                                                            <?php if ($subject['status'] == 'completed'): ?>
                                                                <span>Grade: <span class="grade-val pass"><?php echo number_format($subject['grade'], 2); ?></span></span>
                                                                <span style="color:#999;"><?php echo htmlspecialchars($subject['completed_term']); ?></span>
                                                            <?php elseif ($subject['status'] == 'enrolled'): ?>
                                                                <span style="color:#3498db; font-weight:600;">Currently Enrolled</span>
                                                            <?php elseif ($subject['status'] == 'failed'): ?>
                                                                <span>Grade: <span class="grade-val fail"><?php echo number_format($subject['grade'], 2); ?></span></span>
                                                                <span style="color:#e74c3c;">Retake Required</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div class="empty-state">No subjects for this semester</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                <?php endfor; ?>
            </div>
        <?php else: ?>
            <div class="card">
                <div class="empty-state" style="padding: 60px;">
                    <div style="font-size: 40px; margin-bottom: 20px;">📂</div>
                    <h3>Curriculum Not Found</h3>
                    <p>No curriculum data available. Please contact the Registrar.</p>
                </div>
            </div>
        <?php endif; ?>

    </div>

</body>
</html>